<?php

defined( 'ABSPATH' ) || exit;

final class Spacefast_Static_Publisher {
	const OPTION = 'spacefast_wordpress_publish_state';
	const UPLOAD_OPTION = 'spacefast_wordpress_publish_upload';
	const CONFIG_PUBLIC_OPTION = 'spacefast_wordpress_config_public_grant';
	// Consecutive transient failures tolerated before a publish gives up, with
	// an exponential wait between them (2s doubling, capped at a minute, about
	// four minutes in all). Simply Static runs background steps back to back,
	// so without the wait every retry would land within the same second.
	const MAX_TRANSIENT_RETRIES = 8;
	const MAX_RETRY_DELAY_SECONDS = 60;
	// Upload rounds the completion check may request before the publish gives
	// up on files the runtime keeps reporting as missing.
	const MAX_COMPLETION_ROUNDS = 3;
	// Bound how many files upload per Simply Static step before checkpointing
	// progress, so large exports neither trip host option-write limiters nor
	// exceed a single background request's time budget.
	const UPLOAD_BATCH_MAX_FILES = 25;
	const UPLOAD_BATCH_MAX_SECONDS = 5.0;

	/**
	 * Advance one bounded step of a Simply Static publish.
	 *
	 * @return array{done:bool,version_id:string,uploaded:int,total:int,status:string}
	 */
	public static function step(
		string $archive_dir,
		?Spacefast_Client $client = null,
		string $publish_mode = 'snapshot',
		?string $channel = 'live'
	): array {
		if ( ! in_array( $publish_mode, array( 'additive', 'snapshot' ), true ) ) {
			throw new InvalidArgumentException( 'Static publish mode is invalid.' );
		}
		$root = self::archive_root( $archive_dir );
		$client = $client ?? new Spacefast_Client();
		$state = get_option( self::OPTION, array() );
		$state = is_array( $state ) ? $state : array();
		if ( array_key_exists( 'upload', $state ) ) {
			self::save_upload( $state, ! empty( $state['resume_pending'] ) );
		} else {
			$state['upload'] = get_option( self::UPLOAD_OPTION, null );
		}
		$resuming = (string) ( $state['archive_dir'] ?? '' ) === $root
			&& (string) ( $state['publish_mode'] ?? '' ) === $publish_mode;
		$wait = (int) ( $state['retry_at'] ?? 0 ) - time();
		if ( $resuming && $wait > 0 ) {
			// Hold the background step briefly instead of spinning it.
			sleep( min( $wait, 1 ) );
			return array(
				'done' => false,
				'version_id' => (string) ( $state['version_id'] ?? '' ),
				'uploaded' => (int) ( $state['uploaded'] ?? 0 ),
				'total' => (int) ( $state['total'] ?? 0 ),
				'status' => 'finalizing' === ( $state['phase'] ?? '' ) ? 'finalizing' : 'uploading',
			);
		}
		if ( $resuming && 'finalizing' === ( $state['phase'] ?? '' ) ) {
			return self::poll_version( $state, $client );
		}

		if (
			(string) ( $state['archive_dir'] ?? '' ) !== $root
			|| (string) ( $state['publish_mode'] ?? '' ) !== $publish_mode
			|| 'preflight' === ( $state['phase'] ?? '' )
		) {
			if ( ! self::has_export_config( $root ) ) {
				$share = $client->get_space_share();
				$needs_public_config = false;
				if ( $share['ok'] ) {
					$needs_public_config = self::relies_on_config_public_grant( $share );
					update_option( self::CONFIG_PUBLIC_OPTION, $needs_public_config ? 1 : 0, false );
				} elseif ( self::is_share_permission_error( $share ) ) {
					$cached = get_option( self::CONFIG_PUBLIC_OPTION, null );
					if ( null !== $cached && false !== $cached ) {
						$needs_public_config = (bool) $cached;
					} else {
						$sync_state = Spacefast_Sync_State::get();
						$needs_public_config = '' !== (string) ( $sync_state['last_version_id'] ?? '' )
							|| 0 < (int) ( $sync_state['last_success_at'] ?? 0 );
						update_option( self::CONFIG_PUBLIC_OPTION, $needs_public_config ? 1 : 0, false );
					}
				} elseif ( $share['retryable'] ) {
					$state['archive_dir'] = $root;
					$state['publish_mode'] = $publish_mode;
					$state['phase'] = 'preflight';
					return self::retry_or_throw( $state, $share, 'uploading' );
				} else {
					throw new RuntimeException( $share['message'] );
				}
				if ( $needs_public_config ) {
					self::write_public_config( $root );
				}
			}
			$manifest = self::manifest( $root );
			$event_id = (string) wp_generate_uuid4();
			$result = $client->create_static_version( $manifest, $event_id, $publish_mode, $channel );
			if ( ! $result['ok'] ) {
				throw new RuntimeException( $result['message'] );
			}
			$version_id = (string) ( $result['data']['versionId'] ?? '' );
			if ( '' === $version_id ) {
				self::reset();
				return array(
					'done' => true,
					'version_id' => '',
					'uploaded' => 0,
					'total' => count( $manifest ),
					'status' => 'unchanged',
				);
			}
			if ( ! preg_match( '/^ver_[A-Za-z0-9_-]+$/', $version_id ) ) {
				throw new RuntimeException( 'Spacefast returned an invalid version receipt.' );
			}
			$upload = $result['data']['upload'] ?? null;
			if ( null !== $upload && ! is_array( $upload ) ) {
				throw new RuntimeException( 'Spacefast returned invalid upload instructions.' );
			}
			$state = array(
				'archive_dir' => $root,
				'publish_mode' => $publish_mode,
				'channel' => $channel,
				'event_id' => $event_id,
				'version_id' => $version_id,
				'upload' => $upload,
				'phase' => 'uploading',
				'next_target' => 0,
				'uploaded' => 0,
				'total' => is_array( $upload )
					? (int) ( $upload['summary']['upload'] ?? count( $manifest ) )
					: 0,
				'pages' => 0,
				'polls' => 0,
			);
			self::save_upload( $state );
			if ( null === $upload ) {
				return self::begin_finalizing( $state );
			}
		}

		// An expired upload session whose refresh failed transiently: refresh
		// again before sending bytes on the stale targets.
		if ( ! empty( $state['resume_pending'] ) ) {
			return self::resume( $state, $client );
		}
		$upload = $state['upload'] ?? null;
		if ( ! is_array( $upload ) ) {
			return self::begin_finalizing( $state );
		}
		$targets = isset( $upload['targets'] ) && is_array( $upload['targets'] )
			? array_values( $upload['targets'] )
			: array();
		$next_target = max( 0, (int) ( $state['next_target'] ?? 0 ) );

		if ( isset( $targets[ $next_target ] ) && is_array( $targets[ $next_target ] ) ) {
			$batch_start = microtime( true );
			$batch_count = 0;
			while (
				$batch_count < self::UPLOAD_BATCH_MAX_FILES
				&& isset( $targets[ $next_target ] )
				&& is_array( $targets[ $next_target ] )
			) {
				if ( $batch_count > 0 && ( microtime( true ) - $batch_start ) >= self::UPLOAD_BATCH_MAX_SECONDS ) {
					break;
				}
				$target = $targets[ $next_target ];
				$path = self::target_file( $root, (string) ( $target['path'] ?? '' ) );
				$result = $client->upload_static_file( $target, $path );
				if ( ! $result['ok'] ) {
					if ( in_array( $result['code'], array( 'upload_http_401', 'upload_http_403' ), true ) ) {
						$state['resume_pending'] = true;
						return self::resume( $state, $client );
					}
					return self::retry_or_throw( $state, $result, 'uploading' );
				}
				$state['retries'] = 0;
				$next_target++;
				$state['next_target'] = $next_target;
				$state['uploaded'] = (int) ( $state['uploaded'] ?? 0 ) + 1;
				$batch_count++;
			}
			self::save_state( $state );
			return array(
				'done' => false,
				'version_id' => (string) $state['version_id'],
				'uploaded' => (int) $state['uploaded'],
				'total' => (int) $state['total'],
				'status' => 'uploading',
			);
		}

		$remaining = (int) ( $upload['summary']['upload'] ?? count( $targets ) );
		if ( $remaining > count( $targets ) ) {
			return self::resume( $state, $client );
		}

		return self::begin_finalizing( $state );
	}

	/**
	 * @return array<int,array{path:string,size:int,sha256:string,contentType:string}>
	 */
	public static function manifest( string $archive_dir ): array {
		$root = self::archive_root( $archive_dir );
		$files = array();
		$iterator = new RecursiveIteratorIterator(
			new RecursiveDirectoryIterator( $root, FilesystemIterator::SKIP_DOTS )
		);
		foreach ( $iterator as $file ) {
			if ( ! $file->isFile() || $file->isLink() ) {
				continue;
			}
			if ( ! $file->isReadable() ) {
				throw new RuntimeException( 'A generated export file is not readable.' );
			}
			$absolute = $file->getPathname();
			$relative = str_replace( DIRECTORY_SEPARATOR, '/', substr( $absolute, strlen( $root ) + 1 ) );
			$size = $file->getSize();
			$digest = hash_file( 'sha256', $absolute );
			if ( '' === $relative || false === $digest || $size < 0 ) {
				throw new RuntimeException( 'A generated export file could not be read.' );
			}
			$files[] = array(
				'path' => $relative,
				'size' => $size,
				'sha256' => $digest,
				'contentType' => Spacefast_Client::content_type_for_file( $absolute ),
			);
		}
		if ( array() === $files ) {
			throw new RuntimeException( 'Simply Static generated no files to publish.' );
		}
		usort(
			$files,
			static fn( array $left, array $right ): int => strcmp( $left['path'], $right['path'] )
		);
		return $files;
	}

	public static function reset(): void {
		delete_option( self::OPTION );
		delete_option( self::UPLOAD_OPTION );
	}

	private static function save_upload( array &$state, bool $resume_pending = false ): void {
		// A crash between the receipt and cursor writes must refresh the page,
		// never apply the previous page's cursor to the replacement targets.
		$state['resume_pending'] = true;
		self::save_state( $state );
		self::save_option( self::UPLOAD_OPTION, $state['upload'] );
		$state['resume_pending'] = $resume_pending;
		self::save_state( $state );
	}

	private static function save_state( array $state ): void {
		// Signed target pages can be megabytes. Per-file checkpoints must not
		// rewrite them or Atomic's single-option write limiter blocks progress.
		unset( $state['upload'] );
		self::save_option( self::OPTION, $state );
	}

	private static function save_option( string $name, $value ): void {
		if ( ! update_option( $name, $value, false ) && get_option( $name, null ) !== $value ) {
			throw new RuntimeException( 'Spacefast could not save publish progress. Ask your hosting support to check for blocked option updates before retrying.' );
		}
	}

	private static function has_export_config( string $root ): bool {
		$config = $root . DIRECTORY_SEPARATOR . 'sf.jsonc';
		return file_exists( $config ) || is_link( $config );
	}

	/** @param array{ok:bool,retryable:bool,code:string,message:string,data:array<string,mixed>} $share */
	private static function is_share_permission_error( array $share ): bool {
		return in_array(
			(string) ( $share['code'] ?? '' ),
			array( 'space_management_required', 'insufficient_scope', 'forbidden', 'http_403' ),
			true
		);
	}

	/** @param array<string,mixed> $share Response from GET /v1/spaces/{id}/share. */
	private static function relies_on_config_public_grant( array $share ): bool {
		if ( empty( $share['ok'] ) || ! is_array( $share['data'] ?? null ) ) {
			return false;
		}
		$general = is_array( $share['data']['general'] ?? null ) ? $share['data']['general'] : array();
		$public = is_array( $general['public'] ?? null ) ? $general['public'] : array();
		if ( ! empty( $public['on'] ) ) {
			return false;
		}
		$rules = is_array( $general['publicRules'] ?? null ) ? $general['publicRules'] : array();
		foreach ( $rules as $rule ) {
			if ( ! is_array( $rule ) ) {
				continue;
			}
			$source = is_array( $rule['source'] ?? null ) ? $rule['source'] : array();
			if ( 'config' !== (string) ( $source['kind'] ?? '' ) ) {
				continue;
			}
			$paths = is_array( $rule['paths'] ?? null ) ? $rule['paths'] : array();
			$exclude = is_array( $rule['exclude'] ?? null ) ? $rule['exclude'] : array();
			if ( ( in_array( '/', $paths, true ) || in_array( '/**', $paths, true ) ) && array() === $exclude ) {
				return true;
			}
		}
		return false;
	}

	private static function write_public_config( string $root ): void {
		$config = $root . DIRECTORY_SEPARATOR . 'sf.jsonc';
		$written = file_put_contents( $config, "{\n  \"access\": \"public\"\n}\n", LOCK_EX );
		if ( false === $written ) {
			throw new RuntimeException( 'The generated export could not preserve public access on Spacefast.' );
		}
	}

	private static function archive_root( string $archive_dir ): string {
		$root = realpath( $archive_dir );
		if ( false === $root || ! is_dir( $root ) || ! is_readable( $root ) ) {
			throw new RuntimeException( 'The Simply Static export directory is not readable.' );
		}
		return untrailingslashit( $root );
	}

	private static function target_file( string $root, string $path ): string {
		if ( '' === $path || str_contains( $path, "\0" ) || str_contains( $path, '\\' ) ) {
			throw new RuntimeException( 'Spacefast requested an invalid export path.' );
		}
		$absolute = realpath( $root . DIRECTORY_SEPARATOR . str_replace( '/', DIRECTORY_SEPARATOR, $path ) );
		if (
			false === $absolute
			|| ! is_file( $absolute )
			|| ! is_readable( $absolute )
			|| ! str_starts_with( $absolute, $root . DIRECTORY_SEPARATOR )
		) {
			throw new RuntimeException( 'Spacefast requested a file outside the generated export.' );
		}
		return $absolute;
	}

	/**
	 * @param array<string,mixed> $state State.
	 * @return array{done:bool,version_id:string,uploaded:int,total:int,status:string}
	 */
	private static function resume( array $state, Spacefast_Client $client ): array {
		$pages = (int) ( $state['pages'] ?? 0 ) + 1;
		if ( $pages > 10000 ) {
			throw new RuntimeException( 'Spacefast returned too many upload instruction pages.' );
		}
		$result = $client->resume_static_upload( (string) $state['version_id'] );
		if ( ! $result['ok'] ) {
			return self::retry_or_throw( $state, $result, 'uploading' );
		}
		$state['retries'] = 0;
		$state['resume_pending'] = false;
		$upload = $result['data']['upload'] ?? null;
		if ( null !== $upload && ! is_array( $upload ) ) {
			throw new RuntimeException( 'Spacefast returned invalid upload instructions.' );
		}
		if ( null === $upload || empty( $upload['targets'] ) ) {
			return self::begin_finalizing( $state );
		}
		$state['upload'] = $upload;
		$state['next_target'] = 0;
		$state['pages'] = $pages;
		self::save_upload( $state );
		return array(
			'done' => false,
			'version_id' => (string) $state['version_id'],
			'uploaded' => (int) $state['uploaded'],
			'total' => (int) $state['total'],
			'status' => 'uploading',
		);
	}

	/**
	 * @param array<string,mixed> $state State.
	 * @return array{done:bool,version_id:string,uploaded:int,total:int,status:string}
	 */
	private static function begin_finalizing( array $state ): array {
		$state['phase'] = 'finalizing';
		$state['upload'] = null;
		$state['polls'] = 0;
		self::save_state( $state );
		delete_option( self::UPLOAD_OPTION );
		return array(
			'done' => false,
			'version_id' => (string) ( $state['version_id'] ?? '' ),
			'uploaded' => (int) ( $state['uploaded'] ?? 0 ),
			'total' => (int) ( $state['total'] ?? 0 ),
			'status' => 'finalizing',
		);
	}

	/**
	 * @param array<string,mixed> $state State.
	 * @return array{done:bool,version_id:string,uploaded:int,total:int,status:string}
	 */
	private static function poll_version( array $state, Spacefast_Client $client ): array {
		$polls = (int) ( $state['polls'] ?? 0 ) + 1;
		if ( $polls > 300 ) {
			throw new RuntimeException( 'Spacefast did not finish publishing the version.' );
		}
		if ( empty( $state['completion_confirmed'] ) ) {
			// Ask Spacefast which files it still lacks. When none are missing, the
			// refresh runs the same completion the runtime's upload callback runs,
			// so a lost callback cannot strand the version; when some are, upload
			// them before waiting.
			$refresh = $client->resume_static_upload( (string) $state['version_id'] );
			if ( ! $refresh['ok'] && $refresh['retryable'] ) {
				return self::retry_or_throw( $state, $refresh, 'finalizing' );
			}
			$missing = $refresh['ok'] ? ( $refresh['data']['upload'] ?? null ) : null;
			if ( is_array( $missing ) && ! empty( $missing['targets'] ) ) {
				$rounds = (int) ( $state['completion_rounds'] ?? 0 ) + 1;
				if ( $rounds > self::MAX_COMPLETION_ROUNDS ) {
					throw new RuntimeException( 'Spacefast kept reporting uploaded files as missing.' );
				}
				$state['completion_rounds'] = $rounds;
				$state['phase'] = 'uploading';
				$state['upload'] = $missing;
				$state['next_target'] = 0;
				$state['retries'] = 0;
				self::save_upload( $state );
				return array(
					'done' => false,
					'version_id' => (string) $state['version_id'],
					'uploaded' => (int) $state['uploaded'],
					'total' => (int) $state['total'],
					'status' => 'uploading',
				);
			}
			// A refusal means the version already left the draft states; the
			// status poll below reports what it settled to.
			$state['completion_confirmed'] = true;
			$state['retries'] = 0;
			self::save_state( $state );
		}
		$result = $client->get_static_version( (string) $state['version_id'] );
		if ( ! $result['ok'] ) {
			if ( $result['retryable'] ) {
				$state['polls'] = $polls;
				self::save_state( $state );
				return array(
					'done' => false,
					'version_id' => (string) $state['version_id'],
					'uploaded' => (int) $state['uploaded'],
					'total' => (int) $state['total'],
					'status' => 'finalizing',
				);
			}
			throw new RuntimeException( $result['message'] );
		}
		$status = (string) ( $result['data']['status'] ?? '' );
		if ( 'ready' === $status ) {
			self::reset();
			return array(
				'done' => true,
				'version_id' => (string) $state['version_id'],
				'uploaded' => (int) $state['uploaded'],
				'total' => (int) $state['total'],
				'status' => true === ( $result['data']['isCurrentProduction'] ?? false )
					? 'live'
					: ( array_key_exists( 'channel', $state ) && null === $state['channel'] ? 'staged' : 'ready' ),
			);
		}
		if ( in_array( $status, array( 'failed', 'canceled', 'expired' ), true ) ) {
			throw new RuntimeException( 'Spacefast could not publish the generated version.' );
		}
		$state['polls'] = $polls;
		self::save_state( $state );
		return array(
			'done' => false,
			'version_id' => (string) $state['version_id'],
			'uploaded' => (int) $state['uploaded'],
			'total' => (int) $state['total'],
			'status' => 'finalizing',
		);
	}

	/**
	 * Keep the publish state and try the same step again on a transient failure,
	 * up to MAX_TRANSIENT_RETRIES in a row. Anything else ends the publish.
	 *
	 * @param array<string,mixed> $state State.
	 * @param array{ok:bool,retryable:bool,code:string,message:string,data:array<string,mixed>} $result Failed result.
	 * @return array{done:bool,version_id:string,uploaded:int,total:int,status:string}
	 */
	private static function retry_or_throw( array $state, array $result, string $status ): array {
		$retries = (int) ( $state['retries'] ?? 0 ) + 1;
		if ( ! $result['retryable'] || $retries > self::MAX_TRANSIENT_RETRIES ) {
			throw new RuntimeException( $result['message'] );
		}
		$state['retries'] = $retries;
		$state['retry_at'] = time() + min( self::MAX_RETRY_DELAY_SECONDS, 2 ** $retries );
		self::save_state( $state );
		return array(
			'done' => false,
			'version_id' => (string) ( $state['version_id'] ?? '' ),
			'uploaded' => (int) ( $state['uploaded'] ?? 0 ),
			'total' => (int) ( $state['total'] ?? 0 ),
			'status' => $status,
		);
	}
}
