<?php

defined( 'ABSPATH' ) || exit;

final class Spacefast_Plugin {
	const AUTOMATIC_DEBOUNCE_SECONDS = MINUTE_IN_SECONDS;
	const STATIC_DELIVERY_STALE_SECONDS = 2 * HOUR_IN_SECONDS;
	const LOCK_OPTION = 'spacefast_wordpress_worker_lock';
	const NOTICE_TRANSIENT = 'spacefast_wordpress_admin_notice';
	const APPROVAL_OPTION = 'spacefast_wordpress_pending_approval';

	/** @var bool */
	private static $change_recorded = false;

	public static function boot(): void {
		add_action( 'admin_menu', array( __CLASS__, 'admin_menu' ) );
		add_action( 'admin_init', array( __CLASS__, 'oauth_callback' ) );
		add_action( 'admin_post_spacefast_wordpress_oauth_start', array( __CLASS__, 'oauth_start' ) );
		add_action( 'admin_post_spacefast_wordpress_select_space', array( __CLASS__, 'select_space' ) );
		add_action( 'admin_post_spacefast_wordpress_create_space', array( __CLASS__, 'create_space' ) );
		add_action( 'admin_post_spacefast_wordpress_prepare_static', array( __CLASS__, 'prepare_static' ) );
		add_action( 'admin_post_spacefast_wordpress_change_space', array( __CLASS__, 'change_space' ) );
		add_action( 'admin_post_spacefast_wordpress_disconnect', array( __CLASS__, 'disconnect' ) );
		add_action( 'admin_post_spacefast_wordpress_test', array( __CLASS__, 'test_connection' ) );
		add_action( 'admin_post_spacefast_wordpress_build', array( __CLASS__, 'manual_build' ) );
		add_action( 'admin_post_spacefast_wordpress_publish', array( __CLASS__, 'manual_static_publish' ) );
		add_action( 'admin_post_spacefast_wordpress_save_settings', array( __CLASS__, 'save_settings' ) );
		add_action( 'admin_post_spacefast_wordpress_sync_settings', array( __CLASS__, 'manual_settings_sync' ) );
		foreach ( array( 'go_live', 'rollback', 'discard', 'preview', 'finish_approval', 'cancel_approval' ) as $action ) {
			add_action( 'admin_post_spacefast_wordpress_' . $action, array( __CLASS__, $action ) );
		}
		add_action( Spacefast_Sync_State::HOOK, array( __CLASS__, 'deliver' ) );
		add_action( 'init', array( __CLASS__, 'register_simply_static' ), 20 );
		add_action( 'transition_post_status', array( __CLASS__, 'post_transition' ), 10, 3 );
		add_action( 'before_delete_post', array( __CLASS__, 'post_deleted' ), 10, 2 );
		add_action( 'save_post_attachment', array( __CLASS__, 'attachment_changed' ) );
		add_action( 'edit_attachment', array( __CLASS__, 'attachment_changed' ) );
		add_action( 'add_attachment', array( __CLASS__, 'attachment_changed' ) );
		add_action( 'delete_attachment', array( __CLASS__, 'deletion_changed' ) );
		add_action( 'created_term', array( __CLASS__, 'term_changed' ) );
		add_action( 'edited_term', array( __CLASS__, 'term_changed' ) );
		add_action( 'delete_term', array( __CLASS__, 'deletion_changed' ) );
		add_action( 'wp_update_nav_menu', array( __CLASS__, 'menu_changed' ) );
		add_action( 'profile_update', array( __CLASS__, 'user_changed' ) );
		add_action( 'user_register', array( __CLASS__, 'user_changed' ) );
		add_action( 'deleted_user', array( __CLASS__, 'user_changed' ) );
		add_action( 'update_option_blogname', array( __CLASS__, 'wordpress_setting_changed' ), 10, 3 );
		add_action( 'update_option_blogdescription', array( __CLASS__, 'wordpress_setting_changed' ), 10, 3 );
		add_action( 'update_option_blog_public', array( __CLASS__, 'wordpress_setting_changed' ), 10, 3 );
		add_action( 'update_option_home', array( __CLASS__, 'wordpress_setting_changed' ), 10, 3 );
		add_filter( 'site_status_tests', array( __CLASS__, 'site_health_tests' ) );
	}

	public static function activate( bool $network_wide = false ): void {
		if ( $network_wide ) {
			wp_die(
				esc_html__( 'Activate Spacefast separately on each WordPress site.', 'spacefast-wordpress' )
			);
		}
		if ( false === get_option( Spacefast_Sync_State::OPTION, false ) ) {
			add_option( Spacefast_Sync_State::OPTION, Spacefast_Sync_State::defaults(), '', false );
		}
		$state = Spacefast_Sync_State::get();
		$active_delivery = 'building' === (string) $state['last_status']
			&& '' !== (string) $state['last_build_id'];
		$active_export = self::static_delivery_active( $state );
		if ( $active_delivery || $active_export ) {
			self::schedule( time() + 1 );
		} elseif ( (int) $state['desired'] > (int) $state['delivered'] ) {
			self::schedule_after_change( (int) $state['last_change_at'] );
		}
	}

	public static function deactivate(): void {
		wp_clear_scheduled_hook( Spacefast_Sync_State::HOOK );
		delete_option( self::LOCK_OPTION );
	}

	public static function admin_menu(): void {
		$capability = 'manage_options';
		if ( ! current_user_can( 'manage_options' ) && self::can_view() ) {
			// The filter alone can grant promotion, so the role may lack edit_others_posts.
			$capability = self::can_promote() ? 'read' : 'edit_others_posts';
		}
		add_options_page(
			__( 'Spacefast', 'spacefast-wordpress' ),
			__( 'Spacefast', 'spacefast-wordpress' ),
			$capability,
			'spacefast-wordpress',
			array( __CLASS__, 'render_admin' )
		);
	}

	private static function assert_admin( string $action ): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You are not allowed to manage Spacefast.', 'spacefast-wordpress' ), 403 );
		}
		check_admin_referer( $action );
	}

	public static function can_promote(): bool {
		return (bool) apply_filters( 'spacefast_wordpress_can_promote', current_user_can( 'manage_options' ) );
	}

	public static function can_stage(): bool {
		return current_user_can( 'manage_options' ) || (
			Spacefast_Settings::MODE_STATIC === Spacefast_Settings::mode()
			&& Spacefast_Settings::configured()
			&& ! empty( Spacefast_Settings::get()['review_before_live'] )
			&& current_user_can( 'edit_others_posts' )
		);
	}

	/** Page access only: each action still checks its own capability. */
	private static function can_view(): bool {
		return self::can_stage() || self::can_promote();
	}

	/** Authorize every entry point before using the stored Team credential. */
	/**
	 * @param array<string,mixed>|null $approval Pending approval being finished; its caller checked the nonce.
	 */
	private static function version_action( string $action, ?Spacefast_Client $client = null, ?array $approval = null ): array {
		$allowed = in_array( $action, array( 'go_live', 'rollback', 'discard' ), true ) ? self::can_promote() : self::can_stage();
		if ( ! $allowed ) {
			wp_die( esc_html__( 'You are not allowed to manage this version.', 'spacefast-wordpress' ), 403 );
		}
		if ( null === $approval ) {
			check_admin_referer( 'spacefast_wordpress_' . $action );
			$version_id = isset( $_POST['version_id'] ) && is_string( $_POST['version_id'] ) ? wp_unslash( $_POST['version_id'] ) : '';
		} else {
			$version_id = (string) $approval['version_id'];
		}
		$state = Spacefast_Sync_State::get();
		if ( Spacefast_Settings::MODE_STATIC !== Spacefast_Settings::mode() || ! Spacefast_Settings::selected()
			|| ! preg_match( '/^ver_[A-Za-z0-9_-]+$/', $version_id )
			// A stored approval names its own version, which a newer staged one may have replaced.
			|| ( null === $approval && in_array( $action, array( 'go_live', 'discard', 'preview' ), true ) && $version_id !== $state['staged_version_id'] ) ) {
			return array( 'ok' => false, 'message' => __( 'This version is no longer available for this action. Reload the page.', 'spacefast-wordpress' ) );
		}
		if ( ! Spacefast_OAuth::has_scope( 'publish:write' ) ) {
			return array( 'ok' => false, 'message' => __( 'Reconnect Spacefast to enable previews, promotion, and rollback.', 'spacefast-wordpress' ) );
		}
		$client = $client ?? new Spacefast_Client();
		// Check the server, not the cached card: another publisher may have made it live.
		$version = $client->get_static_version( $version_id );
		if ( ! $version['ok'] ) return $version;
		$ready = 'ready' === ( $version['data']['status'] ?? '' );
		$already_live = ! empty( $version['data']['isCurrentProduction'] );
		// A Finish retry may find the version already live when the previous
		// promote succeeded after the client timed out. Replay with the stored key.
		if ( ! $ready || ( $already_live && null === $approval ) ) {
			return array( 'ok' => false, 'message' => __( 'Choose a ready version that is not currently live.', 'spacefast-wordpress' ) );
		}
		if ( 'preview' === $action ) return $client->preview_session( $version_id, '/' );
		if ( 'discard' === $action ) {
			$result = $client->delete_version( $version_id );
		} else {
			// Only one approval request is stored. A new one would replace the token
			// and key that can still finish the open one.
			if ( null === $approval && null !== self::pending_approval() ) return self::approval_unfinished();
			$idempotency_key = null === $approval ? wp_generate_uuid4() : (string) $approval['idempotency_key'];
			$result = $client->promote_version( $version_id, $idempotency_key, null === $approval ? '' : (string) $approval['token'] );
			if ( ! $result['ok'] && 'confirmation_required' === $result['code'] && null === $approval ) {
				return self::remember_approval( $action, $version_id, $idempotency_key, $result );
			}
			if ( ! $result['ok'] && 'confirmation_token_required' === $result['code'] && null === $approval ) {
				// An earlier request for this exact action is still open in Spacefast.
				return array( 'ok' => false, 'code' => 'approval_open', 'message' => __( 'Spacefast already has an approval request open for this action. Decide it in Spacefast or wait for it to expire, then try again.', 'spacefast-wordpress' ) );
			}
			if ( ! $result['ok'] && null !== $approval && in_array( $result['code'], array( 'confirmation_required', 'confirmation_pending', 'confirmation_token_required' ), true ) ) {
				return array( 'ok' => false, 'code' => 'approval_pending', 'message' => __( 'Spacefast has not recorded an approval yet. Approve it in Spacefast, then choose Finish again.', 'spacefast-wordpress' ) );
			}
		}
		if ( ! $result['ok'] ) return $result;
		if ( 'discard' !== $action && ( 'ready' !== ( $result['data']['status'] ?? '' ) || true !== ( $result['data']['isCurrentProduction'] ?? false )
			|| ! preg_match( '/^ver_[A-Za-z0-9_-]+$/', (string) ( $result['data']['id'] ?? '' ) ) ) ) {
			return array( 'ok' => false, 'message' => __( 'Promotion is not confirmed yet. Reload Versions to check before retrying.', 'spacefast-wordpress' ) );
		}
		Spacefast_Sync_State::mutate(
			static function ( array $current ) use ( $action, $version_id, $result ): array {
				if ( $current['staged_version_id'] === $version_id ) {
					$current['staged_version_id'] = '';
					$current['staged_publish_mode'] = '';
					$current['staged_deletion'] = '';
				}
				if ( 'discard' !== $action ) {
					$current['last_version_id'] = $result['data']['id'];
					$current['last_success_at'] = time();
					$current['version_sources'][ $result['data']['id'] ] = $current['version_sources'][ $result['data']['id'] ] ?? 'manual';
					$current['version_sources'] = array_slice( $current['version_sources'], -20, null, true );
				}
				// Do not acknowledge queued edits or overwrite an active export.
				if ( ! self::static_delivery_active( $current ) && (int) $current['desired'] <= (int) $current['delivered'] ) {
					$current['last_status'] = 'discard' === $action ? 'idle' : 'live';
				}
				return $current;
			}
		);
		if ( 'discard' !== $action ) {
			Spacefast_Settings::merge( array( 'verified_at' => time() ) );
			if ( $version_id === $state['staged_version_id'] && 'snapshot' === $state['staged_publish_mode'] ) {
				self::release_deletion_guard( $state['staged_deletion'] );
			}
		}
		return $result;
	}

	/**
	 * Spacefast can ask a person to approve a promotion before it runs. Keep the
	 * continuation token server-side and resend the identical request later.
	 *
	 * @param array<string,mixed> $result confirmation_required response.
	 */
	private static function remember_approval( string $action, string $version_id, string $idempotency_key, array $result ): array {
		$details = $result['details'] ?? array();
		$url = (string) ( $details['url'] ?? '' );
		$token = (string) ( $details['continuationToken'] ?? '' );
		if ( 'https' !== wp_parse_url( $url, PHP_URL_SCHEME ) || '' === $token ) {
			return array( 'ok' => false, 'code' => 'confirmation_required', 'message' => __( 'Spacefast asked for an approval it did not describe. Try again from Spacefast.', 'spacefast-wordpress' ) );
		}
		$expires_at = strtotime( (string) ( $details['expiresAt'] ?? '' ) );
		// add_option() refuses an existing row, so a concurrent request cannot replace it.
		$stored = add_option(
			self::APPROVAL_OPTION,
			array(
				'action' => $action,
				'version_id' => $version_id,
				'idempotency_key' => $idempotency_key,
				'token' => $token,
				'url' => $url,
				'expires_at' => false === $expires_at ? time() + 10 * MINUTE_IN_SECONDS : $expires_at,
			),
			'',
			false
		);
		if ( ! $stored ) {
			if ( null !== self::pending_approval() ) return self::approval_unfinished();
			// The write itself failed, so there is no token left to finish with.
			return array( 'ok' => false, 'code' => 'approval_store_failed', 'message' => __( 'WordPress could not save the approval request, so it cannot be finished here. The live site did not change. Ask your hosting support to check for blocked option updates, then start again once the request expires in Spacefast.', 'spacefast-wordpress' ) );
		}
		return array(
			'ok' => false,
			'code' => 'approval_required',
			'message' => 'rollback' === $action
				? __( 'Spacefast needs a person to approve this rollback. Approve it in Spacefast, then choose Finish.', 'spacefast-wordpress' )
				: __( 'Spacefast needs a person to approve going live. Approve it in Spacefast, then choose Finish.', 'spacefast-wordpress' ),
		);
	}

	/** @return array<string,mixed> */
	private static function approval_unfinished(): array {
		return array( 'ok' => false, 'code' => 'approval_unfinished', 'message' => __( 'Another approval request is still open. Finish or cancel it before starting a new one.', 'spacefast-wordpress' ) );
	}

	/** @return array<string,mixed>|null */
	public static function pending_approval(): ?array {
		$approval = get_option( self::APPROVAL_OPTION, null );
		if ( ! is_array( $approval ) || ! in_array( $approval['action'] ?? '', array( 'go_live', 'rollback' ), true ) ) return null;
		if ( (int) ( $approval['expires_at'] ?? 0 ) <= time() ) {
			Spacefast_Sync_State::compare_and_delete_option( self::APPROVAL_OPTION, $approval );
			return null;
		}
		return $approval;
	}

	/**
	 * A non-secret identity for one approval request, so a stale Finish or
	 * Cancel form cannot act on a newer request that replaced it.
	 *
	 * @param array<string,mixed> $approval Stored approval request.
	 */
	private static function approval_request_id( array $approval ): string {
		return substr( hash( 'sha256', implode( '|', array( (string) ( $approval['action'] ?? '' ), (string) ( $approval['version_id'] ?? '' ), (string) ( $approval['idempotency_key'] ?? '' ) ) ) ), 0, 32 );
	}

	private static function approval_request_matches( array $approval ): bool {
		$posted = isset( $_POST['approval_request'] ) ? sanitize_text_field( wp_unslash( (string) $_POST['approval_request'] ) ) : '';
		return '' !== $posted && hash_equals( self::approval_request_id( $approval ), $posted );
	}

	private static function finish_approval_action( ?Spacefast_Client $client = null ): array {
		if ( ! self::can_promote() ) {
			wp_die( esc_html__( 'You are not allowed to manage this version.', 'spacefast-wordpress' ), 403 );
		}
		check_admin_referer( 'spacefast_wordpress_finish_approval' );
		$approval = self::pending_approval();
		if ( null === $approval ) {
			return array( 'ok' => false, 'message' => __( 'The approval request expired. Start the action again.', 'spacefast-wordpress' ) );
		}
		if ( ! self::approval_request_matches( $approval ) ) {
			return array( 'ok' => false, 'code' => 'approval_changed', 'message' => __( 'A different approval request is open now. Reload this page and check it before choosing Finish.', 'spacefast-wordpress' ) );
		}
		$result = self::version_action( (string) $approval['action'], $client, $approval );
		// Keep the token and idempotency key while a retry can still finish it: the
		// approval is pending, or a network error, 429 or 5xx stopped this attempt.
		// Another request can store a newer approval during the remote call, so
		// delete only the one this Finish used.
		if ( 'approval_pending' !== ( $result['code'] ?? '' ) && empty( $result['retryable'] ) ) {
			Spacefast_Sync_State::compare_and_delete_option( self::APPROVAL_OPTION, $approval );
		}
		return $result + array( 'action' => $approval['action'] );
	}

	public static function finish_approval(): void {
		$result = self::finish_approval_action();
		self::notice( $result['ok'] ? 'success' : 'error', $result['ok'] ? __( 'The selected version is now live.', 'spacefast-wordpress' ) : $result['message'] );
		self::redirect();
	}

	private static function cancel_approval_action(): array {
		if ( ! self::can_promote() ) {
			wp_die( esc_html__( 'You are not allowed to manage this version.', 'spacefast-wordpress' ), 403 );
		}
		check_admin_referer( 'spacefast_wordpress_cancel_approval' );
		$approval = self::pending_approval();
		// A failed delete with an approval still stored means a newer one replaced it.
		if ( null !== $approval && ( ! self::approval_request_matches( $approval )
			|| ( ! Spacefast_Sync_State::compare_and_delete_option( self::APPROVAL_OPTION, $approval ) && null !== self::pending_approval() ) ) ) {
			return array( 'ok' => false, 'code' => 'approval_changed', 'message' => __( 'A different approval request is open now. Reload this page and check it before choosing Cancel.', 'spacefast-wordpress' ) );
		}
		return array( 'ok' => true, 'message' => __( 'Approval request dismissed. Nothing changed.', 'spacefast-wordpress' ) );
	}

	public static function cancel_approval(): void {
		$result = self::cancel_approval_action();
		self::notice( $result['ok'] ? 'success' : 'error', $result['message'] );
		self::redirect();
	}

	private static function handle_version_action( string $action ): void {
		$result = self::version_action( $action );
		self::notice( $result['ok'] ? 'success' : ( 'approval_required' === ( $result['code'] ?? '' ) ? 'warning' : 'error' ), $result['ok']
			? ( 'discard' === $action ? __( 'Staged version discarded.', 'spacefast-wordpress' ) : __( 'The selected version is now live.', 'spacefast-wordpress' ) )
			: $result['message'] );
		self::redirect();
	}

	public static function go_live(): void {
		self::handle_version_action( 'go_live' );
	}

	public static function rollback(): void {
		self::handle_version_action( 'rollback' );
	}

	public static function discard(): void {
		self::handle_version_action( 'discard' );
	}

	public static function preview(): void {
		$result = self::version_action( 'preview' );
		nocache_headers();
		if ( ! $result['ok'] ) wp_send_json_error( array( 'message' => $result['message'] ), 400 );
		$url = (string) ( $result['data']['url'] ?? '' );
		if ( 'https' !== wp_parse_url( $url, PHP_URL_SCHEME ) ) {
			wp_send_json_error( array( 'message' => __( 'Spacefast returned an invalid preview URL.', 'spacefast-wordpress' ) ), 502 );
		}
		wp_send_json_success( array( 'url' => $url, 'expiresAt' => (string) ( $result['data']['expiresAt'] ?? '' ) ) );
	}

	private static function redirect(): void {
		wp_safe_redirect( admin_url( 'options-general.php?page=spacefast-wordpress' ) );
		exit;
	}

	private static function notice( string $type, string $message ): void {
		set_transient(
			self::NOTICE_TRANSIENT,
			array(
				'type' => $type,
				'message' => $message,
			),
			MINUTE_IN_SECONDS
		);
	}

	public static function oauth_start(): void {
		self::assert_admin( 'spacefast_wordpress_oauth_start' );
		$mode = isset( $_POST['mode'] ) ? sanitize_key( wp_unslash( $_POST['mode'] ) ) : '';
		try {
			$result = ( new Spacefast_OAuth() )->begin( $mode );
			if ( ! $result['ok'] ) throw new RuntimeException( $result['message'] );
			wp_redirect( esc_url_raw( (string) $result['url'] ) );
			exit;
		} catch ( Throwable $error ) {
			self::notice( 'error', $error->getMessage() );
			self::redirect();
		}
	}

	public static function prepare_static(): void {
		self::assert_admin( 'spacefast_wordpress_prepare_static' );
		$result = self::install_simply_static();
		if ( ! $result['ok'] ) {
			self::notice( 'error', $result['message'] );
			self::redirect();
		}
		try {
			$oauth = ( new Spacefast_OAuth() )->begin( Spacefast_Settings::MODE_STATIC );
			if ( ! $oauth['ok'] ) throw new RuntimeException( $oauth['message'] );
			wp_redirect( esc_url_raw( (string) $oauth['url'] ) );
			exit;
		} catch ( Throwable $error ) {
			self::notice( 'error', $error->getMessage() );
			self::redirect();
		}
	}

	public static function oauth_callback(): void {
		if ( 'callback' !== ( $_GET['spacefast_oauth'] ?? '' ) ) return;
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You are not allowed to manage Spacefast.', 'spacefast-wordpress' ), 403 );
		}
		if ( isset( $_GET['error'] ) ) {
			self::notice( 'error', sanitize_text_field( wp_unslash( $_GET['error_description'] ?? $_GET['error'] ) ) );
			self::redirect();
		}
		$code = sanitize_text_field( wp_unslash( $_GET['code'] ?? '' ) );
		$state = sanitize_text_field( wp_unslash( $_GET['state'] ?? '' ) );
		$result = ( new Spacefast_OAuth() )->finish( $code, $state );
		if ( $result['ok'] && ! empty( $result['resumed'] ) ) {
			self::mark_settings_pending();
			$sync = self::sync_space_settings();
			self::notice(
				$sync['ok'] ? 'success' : 'error',
				$sync['ok']
					? __( 'Spacefast reconnected and WordPress settings are in sync.', 'spacefast-wordpress' )
					: $sync['message']
			);
			self::redirect();
		}
		self::notice(
			$result['ok'] ? 'success' : 'error',
			$result['ok']
				? __( 'Team authorized. Choose the Space WordPress should use.', 'spacefast-wordpress' )
				: $result['message']
		);
		self::redirect();
	}

	public static function select_space(): void {
		self::assert_admin( 'spacefast_wordpress_select_space' );
		$space_id = sanitize_text_field( wp_unslash( $_POST['space_id'] ?? '' ) );
		$choices = get_option( Spacefast_OAuth::CHOICES_OPTION, array() );
		if ( ! preg_match( '/^spc_[A-Za-z0-9_-]+$/', $space_id ) || time() > (int) ( $choices['expires_at'] ?? 0 ) ) {
			self::notice( 'error', __( 'Space choices expired. Authorize again.', 'spacefast-wordpress' ) );
			self::redirect();
		}
		$spaces = is_array( $choices['spaces'] ?? null ) ? $choices['spaces'] : array();
		$teams = is_array( $choices['teams'] ?? null ) ? $choices['teams'] : array();
		$space = null;
		foreach ( $spaces as $candidate ) {
			if ( is_array( $candidate ) && hash_equals( (string) ( $candidate['id'] ?? '' ), $space_id ) ) $space = $candidate;
		}
		if ( ! is_array( $space ) ) {
			self::notice( 'error', __( 'That Space is no longer available. Authorize again.', 'spacefast-wordpress' ) );
			self::redirect();
		}
		$team_id = (string) ( $space['teamId'] ?? '' );
		$team = null;
		foreach ( $teams as $candidate ) {
			if ( is_array( $candidate ) && hash_equals( (string) ( $candidate['id'] ?? '' ), $team_id ) ) $team = $candidate;
		}
		$result = self::connect_space( $space, is_array( $team ) ? $team : array() );
		self::notice(
			$result['ok'] ? 'success' : 'error',
			$result['ok'] ? self::setup_started_message() : $result['message']
		);
		self::redirect();
	}

	public static function create_space(): void {
		self::assert_admin( 'spacefast_wordpress_create_space' );
		if ( Spacefast_Settings::MODE_STATIC !== Spacefast_Settings::mode() ) {
			self::notice( 'error', __( 'New headless Spaces need a connected repository. Create one in Spacefast, then choose it here.', 'spacefast-wordpress' ) );
			self::redirect();
		}
		if ( ! Spacefast_OAuth::has_scope( 'spaces:write' ) ) {
			self::notice( 'error', __( 'Reauthorize Spacefast before creating a Space.', 'spacefast-wordpress' ) );
			self::redirect();
		}
		$choices = get_option( Spacefast_OAuth::CHOICES_OPTION, array() );
		$teams = is_array( $choices['teams'] ?? null ) ? array_values( $choices['teams'] ) : array();
		if ( time() > (int) ( $choices['expires_at'] ?? 0 ) || 1 !== count( $teams ) || ! is_array( $teams[0] ) ) {
			self::notice( 'error', __( 'Team authorization expired. Start again.', 'spacefast-wordpress' ) );
			self::redirect();
		}
		$team = $teams[0];
		$team_id = (string) ( $team['id'] ?? '' );
		$creation = get_option( Spacefast_OAuth::CREATION_OPTION, array() );
		$creation = is_array( $creation ) ? $creation : array();
		$reuse_creation = $team_id === (string) ( $creation['team_id'] ?? '' )
			&& 1 === preg_match( '/^wordpress-space-[0-9a-f-]{36}$/', (string) ( $creation['idempotency_key'] ?? '' ) );
		if ( $reuse_creation ) {
			$title = (string) ( $creation['title'] ?? '' );
			$idempotency_key = (string) $creation['idempotency_key'];
		} else {
			$title = sanitize_text_field( wp_unslash( $_POST['space_title'] ?? '' ) );
			if ( '' === $title ) $title = sanitize_text_field( (string) get_bloginfo( 'name' ) );
			$idempotency_key = 'wordpress-space-' . wp_generate_uuid4();
			$creation = array(
				'team_id' => $team_id,
				'title' => $title,
				'idempotency_key' => $idempotency_key,
			);
		}
		if ( ! self::valid_space_creation_identity( $team_id, $title ) ) {
			self::notice( 'error', __( 'Spacefast could not determine the Team or Space name.', 'spacefast-wordpress' ) );
			self::redirect();
		}
		if ( ! $reuse_creation ) update_option( Spacefast_OAuth::CREATION_OPTION, $creation, false );
		$space = $creation['space'] ?? null;
		if ( ! is_array( $space ) || ! preg_match( '/^spc_[A-Za-z0-9_-]+$/', (string) ( $space['id'] ?? '' ) ) ) {
			$created = ( new Spacefast_Client() )->create_space( $team_id, $title, $idempotency_key );
			$space = $created['data']['space'] ?? null;
			if ( ! $created['ok'] || ! is_array( $space ) || ! preg_match( '/^spc_[A-Za-z0-9_-]+$/', (string) ( $space['id'] ?? '' ) ) ) {
				self::notice( 'error', $created['ok'] ? __( 'Spacefast returned an invalid Space.', 'spacefast-wordpress' ) : $created['message'] );
				self::redirect();
			}
			$creation['space'] = $space;
			update_option( Spacefast_OAuth::CREATION_OPTION, $creation, false );
		}
		Spacefast_OAuth::remember_space_choice( $space );
		$result = self::connect_space( $space, $team );
		self::notice(
			$result['ok'] ? 'success' : 'error',
			$result['ok'] ? self::setup_started_message() : $result['message']
		);
		self::redirect();
	}

	private static function valid_space_creation_identity( string $team_id, string $title ): bool {
		// Team IDs are opaque API identifiers. Do not impose a client-side prefix
		// that can drift from the control plane's current identifier format.
		return '' !== trim( $team_id ) && '' !== trim( $title );
	}

	/**
	 * @param array<string,mixed> $space Spacefast Space.
	 * @param array<string,mixed> $team Authorized Team.
	 * @return array{ok:bool,retryable:bool,code:string,message:string,data:array<string,mixed>}
	 */
	private static function connect_space( array $space, array $team ): array {
		$current_settings = Spacefast_Settings::get();
		if ( ! hash_equals( (string) $current_settings['space_id'], (string) $space['id'] ) ) {
			wp_clear_scheduled_hook( Spacefast_Sync_State::HOOK );
			Spacefast_Sync_State::save( Spacefast_Sync_State::defaults() );
			Spacefast_Static_Publisher::reset();
			delete_option( Spacefast_Static_Publisher::CONFIG_PUBLIC_OPTION );
			self::$change_recorded = false;
		}
		Spacefast_Settings::merge(
			array(
				'team_id' => (string) ( $space['teamId'] ?? $team['id'] ?? '' ),
				'team_name' => (string) ( $team['name'] ?? $space['teamSlug'] ?? '' ),
				'team_slug' => (string) ( $team['slug'] ?? $space['teamSlug'] ?? '' ),
				'space_id' => (string) $space['id'],
				'space_name' => (string) ( $space['title'] ?? $space['name'] ?? $space['slug'] ?? '' ),
				'space_slug' => (string) ( $space['slug'] ?? '' ),
				'live_url' => (string) ( $space['liveUrl'] ?? '' ),
				'verified_at' => 0,
			)
		);
		self::mark_settings_pending();
		$settings_sync = self::sync_space_settings();
		if ( ! $settings_sync['ok'] && 'reauthorization_required' !== $settings_sync['code'] ) {
			self::static_publish_failed( $settings_sync['message'] );
			return $settings_sync;
		}
		$result = ( new Spacefast_Client() )->health();
		if ( ! $result['ok'] ) {
			self::static_publish_failed( $result['message'] );
			return $result;
		}
		delete_option( Spacefast_OAuth::CHOICES_OPTION );
		delete_option( Spacefast_OAuth::CREATION_OPTION );
		self::configure_simply_static();
		self::record_change( 'first_publish', true );
		wp_clear_scheduled_hook( Spacefast_Sync_State::HOOK );
		self::deliver();
		return array(
			'ok' => true,
			'retryable' => false,
			'code' => 'setup_started',
			'message' => '',
			'data' => array(),
		);
	}

	private static function setup_started_message(): string {
		return Spacefast_Settings::MODE_STATIC === Spacefast_Settings::mode()
			? __( 'Generating and publishing the first version now.', 'spacefast-wordpress' )
			: __( 'Space selected. Building the first version now.', 'spacefast-wordpress' );
	}

	public static function change_space(): void {
		self::assert_admin( 'spacefast_wordpress_change_space' );
		$result = ( new Spacefast_OAuth() )->load_choices();
		if ( $result['ok'] ) {
			Spacefast_Settings::merge(
				array(
					'space_id' => '',
					'space_name' => '',
					'space_slug' => '',
					'live_url' => '',
					'verified_at' => 0,
				)
			);
		}
		self::notice(
			$result['ok'] ? 'success' : 'error',
			$result['ok']
				? __( 'Choose the new Space for this WordPress site.', 'spacefast-wordpress' )
				: $result['message']
		);
		self::redirect();
	}

	public static function disconnect(): void {
		self::assert_admin( 'spacefast_wordpress_disconnect' );
		( new Spacefast_OAuth() )->revoke();
		Spacefast_Settings::disconnect();
		self::notice( 'success', __( 'Spacefast disconnected and its refresh access was revoked.', 'spacefast-wordpress' ) );
		self::redirect();
	}

	public static function test_connection(): void {
		self::assert_admin( 'spacefast_wordpress_test' );
		$result = ( new Spacefast_Client() )->health();
		self::notice(
			$result['ok'] ? 'success' : 'error',
			$result['ok']
				? ( Spacefast_Settings::MODE_STATIC === Spacefast_Settings::mode()
					? __( 'Connection healthy. Static exports can publish to this Space.', 'spacefast-wordpress' )
					: __( 'Connection healthy. WordPress and the production repository are ready.', 'spacefast-wordpress' ) )
				: $result['message']
		);
		self::redirect();
	}

	public static function manual_build(): void {
		self::assert_admin( 'spacefast_wordpress_build' );
		if ( Spacefast_Settings::MODE_HEADLESS !== Spacefast_Settings::mode() ) {
			self::notice( 'error', __( 'Switch to Headless CMS to trigger repository builds.', 'spacefast-wordpress' ) );
			self::redirect();
		}
		self::record_change( 'manual', true );
		wp_clear_scheduled_hook( Spacefast_Sync_State::HOOK );
		self::deliver();
		self::redirect();
	}

	public static function manual_static_publish(): void {
		if ( ! self::can_stage() ) wp_die( esc_html__( 'You are not allowed to publish.', 'spacefast-wordpress' ), 403 );
		check_admin_referer( 'spacefast_wordpress_publish' );
		if ( Spacefast_Settings::MODE_STATIC !== Spacefast_Settings::mode() ) {
			self::notice( 'error', __( 'Switch to Static WordPress to publish an export.', 'spacefast-wordpress' ) );
			self::redirect();
		}
		if ( ! self::simply_static_available() ) {
			self::notice( 'error', __( 'Install and activate Simply Static before publishing.', 'spacefast-wordpress' ) );
			self::redirect();
		}
		$before = Spacefast_Sync_State::get();
		$was_active = self::static_delivery_active( $before );
		$previous_attempt = (int) $before['last_attempt_at'];
		self::record_change( 'manual', true );
		wp_clear_scheduled_hook( Spacefast_Sync_State::HOOK );
		self::deliver();
		$state = Spacefast_Sync_State::get();
		$active = self::static_delivery_active( $state );
		$started = $active && ( ! $was_active || (int) $state['last_attempt_at'] > $previous_attempt );
		$message = $started
			? __( 'Publishing started. You can leave this page.', 'spacefast-wordpress' )
			: ( $active
				? __( 'A publish is already running. Your latest changes will publish next.', 'spacefast-wordpress' )
				: ( (string) $state['last_message'] ?: __( 'The publish could not start. The current live version is safe.', 'spacefast-wordpress' ) )
			);
		self::notice(
			$active ? 'success' : 'error',
			$message
		);
		self::redirect();
	}

	public static function save_settings(): void {
		self::assert_admin( 'spacefast_wordpress_save_settings' );
		Spacefast_Settings::merge(
			array(
				'automatic_sync' => isset( $_POST['automatic_sync'] ),
				'review_before_live' => isset( $_POST['review_before_live'] ),
				'sync_title' => isset( $_POST['sync_title'] ),
				'sync_visibility' => isset( $_POST['sync_visibility'] ),
				'sync_source' => isset( $_POST['sync_source'] ),
			)
		);
		self::mark_settings_pending();
		$result = self::sync_space_settings();
		self::notice(
			$result['ok'] ? 'success' : 'error',
			$result['ok']
				? __( 'WordPress settings synced to the Space.', 'spacefast-wordpress' )
				: $result['message']
		);
		self::redirect();
	}

	public static function manual_settings_sync(): void {
		self::assert_admin( 'spacefast_wordpress_sync_settings' );
		self::mark_settings_pending();
		$result = self::sync_space_settings();
		self::notice(
			$result['ok'] ? 'success' : 'error',
			$result['ok']
				? __( 'WordPress settings synced to the Space.', 'spacefast-wordpress' )
				: $result['message']
		);
		self::redirect();
	}

	public static function wordpress_setting_changed(): void {
		$settings = Spacefast_Settings::get();
		if ( empty( $settings['automatic_sync'] ) || ! Spacefast_Settings::selected() ) return;
		if ( ! Spacefast_OAuth::has_scope( 'spaces:write' ) ) {
			self::record_change( 'settings' );
			return;
		}
		self::mark_settings_pending();
		self::record_change( 'settings' );
	}

	private static function mark_settings_pending(): void {
		Spacefast_Sync_State::mutate(
			static function ( array $state ): array {
				$state['settings_pending'] = true;
				return $state;
			}
		);
	}

	/** @return array{ok:bool,retryable:bool,code:string,message:string,data:array<string,mixed>} */
	private static function sync_space_settings(): array {
		if ( ! Spacefast_Settings::selected() ) {
			return array(
				'ok' => false,
				'retryable' => false,
				'code' => 'space_required',
				'message' => __( 'Choose a Space before syncing settings.', 'spacefast-wordpress' ),
				'data' => array(),
			);
		}
		if ( ! Spacefast_OAuth::has_scope( 'spaces:write' ) ) {
			return array(
				'ok' => false,
				'retryable' => false,
				'code' => 'reauthorization_required',
				'message' => __( 'Reconnect Spacefast to sync WordPress settings.', 'spacefast-wordpress' ),
				'data' => array(),
			);
		}
		$client = new Spacefast_Client();
		for ( $attempt = 0; $attempt < 2; $attempt++ ) {
			$current = $client->get_space();
			if ( ! $current['ok'] ) return $current;
			$space = $current['data'];
			$settings = Spacefast_Settings::get();
			$snapshot = Spacefast_Site_Settings::snapshot();
			$mode = Spacefast_Settings::mode();
			$body = Spacefast_Site_Settings::patch(
				$space,
				$settings,
				$snapshot,
				$mode
			);
			$result = $client->update_space( $body );
			if ( ! $result['ok'] && 'name_managed_by_config' === $result['code'] && isset( $body['title'] ) ) {
				unset( $body['title'] );
				$result = $client->update_space( $body );
			}
			if ( $result['ok'] ) {
				if ( Spacefast_Settings::MODE_HEADLESS === $mode && ! empty( $settings['sync_source'] ) && '' !== $snapshot['source_url'] ) {
					$variable = $client->set_space_variable( 'WORDPRESS_URL', $snapshot['source_url'], false );
					if ( ! $variable['ok'] ) return $variable;
				}
				$updated = $result['data'];
				Spacefast_Settings::merge(
					array(
						'space_name' => (string) ( $updated['title'] ?? Spacefast_Settings::get()['space_name'] ),
						'live_url' => (string) ( $updated['liveUrl'] ?? Spacefast_Settings::get()['live_url'] ),
						'last_settings_sync_at' => time(),
					)
				);
				Spacefast_Sync_State::mutate(
					static fn( array $state ): array => Spacefast_Sync_State::acknowledge_settings_sync( $state )
				);
				return $result;
			}
			if ( 'publish_base_changed' !== $result['code'] ) return $result;
		}
		return array(
			'ok' => false,
			'retryable' => true,
			'code' => 'publish_base_changed',
			'message' => __( 'Space settings changed at the same time. Nothing was overwritten; try again.', 'spacefast-wordpress' ),
			'data' => array(),
		);
	}

	/** @return array{ok:bool,message:string} */
	private static function install_simply_static(): array {
		if ( self::simply_static_available() ) return array( 'ok' => true, 'message' => '' );
		$plugin = 'simply-static/simply-static.php';
		if ( ! function_exists( 'is_plugin_active' ) ) require_once ABSPATH . 'wp-admin/includes/plugin.php';
		if ( ! file_exists( WP_PLUGIN_DIR . '/' . $plugin ) ) {
			if ( ! current_user_can( 'install_plugins' ) ) {
				return array( 'ok' => false, 'message' => __( 'Ask an administrator to install Simply Static.', 'spacefast-wordpress' ) );
			}
			require_once ABSPATH . 'wp-admin/includes/class-wp-upgrader.php';
			require_once ABSPATH . 'wp-admin/includes/plugin-install.php';
			$info = plugins_api( 'plugin_information', array( 'slug' => 'simply-static', 'fields' => array( 'sections' => false ) ) );
			if ( is_wp_error( $info ) || ! is_object( $info ) || empty( $info->download_link ) ) {
				return array( 'ok' => false, 'message' => __( 'Simply Static could not be downloaded. Try again from Plugins.', 'spacefast-wordpress' ) );
			}
			$installed = ( new Plugin_Upgrader( new Automatic_Upgrader_Skin() ) )->install( $info->download_link );
			if ( true !== $installed ) {
				return array( 'ok' => false, 'message' => __( 'Simply Static could not be installed. Try again from Plugins.', 'spacefast-wordpress' ) );
			}
		}
		if ( ! is_plugin_active( $plugin ) ) {
			if ( ! current_user_can( 'activate_plugins' ) ) {
				return array( 'ok' => false, 'message' => __( 'Ask an administrator to activate Simply Static.', 'spacefast-wordpress' ) );
			}
			$error = activate_plugin( $plugin );
			if ( is_wp_error( $error ) ) {
				return array( 'ok' => false, 'message' => __( 'Simply Static could not be activated. Try again from Plugins.', 'spacefast-wordpress' ) );
			}
		}
		return array( 'ok' => true, 'message' => '' );
	}

	public static function post_transition( string $new_status, string $old_status, WP_Post $post ): void {
		if ( wp_is_post_revision( $post ) || wp_is_post_autosave( $post ) ) {
			return;
		}
		$post_type = get_post_type_object( $post->post_type );
		if (
			! $post_type
			|| ! $post_type->public
			|| ( Spacefast_Settings::MODE_HEADLESS === Spacefast_Settings::mode() && ! $post_type->show_in_rest )
		) {
			return;
		}
		if ( 'publish' !== $new_status && 'publish' !== $old_status ) {
			return;
		}
		self::record_change( 'post_' . $new_status );
	}

	public static function post_deleted( int $post_id, WP_Post $post ): void {
		unset( $post_id );
		$post_type = get_post_type_object( $post->post_type );
		if (
			! $post_type
			|| ! $post_type->public
			|| ( Spacefast_Settings::MODE_HEADLESS === Spacefast_Settings::mode() && ! $post_type->show_in_rest )
		) {
			return;
		}
		if ( 'publish' === $post->post_status ) {
			self::deletion_changed();
		}
	}

	public static function deletion_changed(): void {
		if ( Spacefast_Settings::MODE_STATIC === Spacefast_Settings::mode() ) {
			// A new value per deletion tells which exports started after it, even
			// when automatic sync is off and the change counters stand still.
			update_option( 'spacefast_wordpress_snapshot_required', wp_generate_uuid4(), false );
		}
		self::record_change( 'deleted' );
	}

	/** Partial exports stay blocked when content was deleted after the full export started. */
	public static function release_deletion_guard( string $covered ): void {
		if ( '' !== $covered ) Spacefast_Sync_State::compare_and_delete_option( 'spacefast_wordpress_snapshot_required', $covered );
	}

	public static function term_changed(): void {
		self::record_change( 'taxonomy' );
	}

	public static function menu_changed(): void {
		self::record_change( 'navigation' );
	}

	public static function attachment_changed(): void {
		self::record_change( 'media' );
	}

	public static function user_changed(): void {
		self::record_change( 'user' );
	}

	private static function record_change( string $reason, bool $force = false ): void {
		if (
			self::$change_recorded
			|| ! Spacefast_Settings::selected()
			|| ( ! $force && empty( Spacefast_Settings::get()['automatic_sync'] ) )
		) {
			return;
		}
		self::$change_recorded = true;
		$event_id = (string) wp_generate_uuid4();
		$state = Spacefast_Sync_State::mutate(
			static fn( array $state ): array => Spacefast_Sync_State::record_change(
				$state,
				$reason,
				$event_id
			)
		);
		self::schedule_after_change( (int) $state['last_change_at'] );
	}

	private static function schedule_after_change( int $changed_at ): void {
		$timestamp = max( time() + 1, $changed_at + self::AUTOMATIC_DEBOUNCE_SECONDS );
		$scheduled = wp_next_scheduled( Spacefast_Sync_State::HOOK );
		if ( $scheduled === $timestamp ) {
			return;
		}
		if ( $scheduled ) {
			wp_unschedule_event( $scheduled, Spacefast_Sync_State::HOOK );
		}
		wp_schedule_single_event( $timestamp, Spacefast_Sync_State::HOOK );
	}

	private static function schedule( int $timestamp ): void {
		$scheduled = wp_next_scheduled( Spacefast_Sync_State::HOOK );
		if ( $scheduled && $scheduled <= $timestamp ) {
			return;
		}
		if ( $scheduled ) {
			wp_unschedule_event( $scheduled, Spacefast_Sync_State::HOOK );
		}
		wp_schedule_single_event( $timestamp, Spacefast_Sync_State::HOOK );
	}

	public static function deliver(): void {
		if ( ! Spacefast_Settings::selected() ) return;
		$now = time();
		$owner = (string) wp_generate_uuid4();
		if ( ! Spacefast_Sync_State::claim_lock( self::LOCK_OPTION, $owner, $now ) ) {
			self::schedule( $now + 60 );
			return;
		}

		try {
			$snapshot = Spacefast_Sync_State::get();
			if ( ! empty( $snapshot['settings_pending'] ) && Spacefast_OAuth::has_scope( 'spaces:write' ) ) {
				$settings_sync = self::sync_space_settings();
				if ( ! $settings_sync['ok'] ) {
					$tracking_build = 'building' === (string) $snapshot['last_status'] && '' !== (string) $snapshot['last_build_id'];
					Spacefast_Sync_State::mutate(
						static function ( array $state ) use ( $settings_sync ): array {
							if ( 'building' !== (string) $state['last_status'] || '' === (string) $state['last_build_id'] ) {
								$state['last_status'] = 'blocked';
							}
							$state['last_message'] = $settings_sync['message'];
							return $state;
						}
					);
					if ( $settings_sync['retryable'] || $tracking_build ) self::schedule( time() + 60 );
					return;
				}
				$snapshot = Spacefast_Sync_State::get();
			}
			if ( Spacefast_Settings::MODE_STATIC === Spacefast_Settings::mode() ) {
				self::deliver_static( $snapshot );
				return;
			}
			if ( 'building' === (string) $snapshot['last_status'] && '' !== (string) $snapshot['last_build_id'] ) {
				self::poll_headless_build( $snapshot );
				return;
			}
			$generation = (int) $snapshot['desired'];
			if ( $generation <= (int) $snapshot['delivered'] || '' === $snapshot['event_id'] ) {
				return;
			}
			Spacefast_Sync_State::mutate(
				static function ( array $state ): array {
					$state['last_attempt_at'] = time();
					return $state;
				}
			);
			$result = ( new Spacefast_Client() )->trigger_build( (string) $snapshot['event_id'] );
			$current = Spacefast_Sync_State::get();
			if ( $result['ok'] ) {
				$build = isset( $result['data']['build'] ) && is_array( $result['data']['build'] )
					? $result['data']['build']
					: array();
				$current = Spacefast_Sync_State::mutate(
					static fn( array $state ): array => Spacefast_Sync_State::acknowledge(
						$state,
						$generation,
						(string) $build['id']
					)
				);
				self::schedule( time() + 15 );
				return;
			}

			$current = Spacefast_Sync_State::mutate(
				static function ( array $state ) use ( $result ): array {
					$state['last_status'] = $result['retryable'] ? 'retrying' : 'blocked';
					$state['last_message'] = $result['message'];
					if ( $result['retryable'] ) {
						$state['attempts'] = (int) $state['attempts'] + 1;
						$state['next_at'] = time() + Spacefast_Sync_State::retry_delay( $state['attempts'] );
					}
					return $state;
				}
			);
			if ( $result['retryable'] ) {
				self::schedule( (int) $current['next_at'] );
			}
		} catch ( Throwable ) {
			self::schedule( time() + 60 );
		} finally {
			Spacefast_Sync_State::release_lock( self::LOCK_OPTION, $owner );
		}
	}

	/** @param array<string,mixed> $snapshot Current delivery state. */
	private static function poll_headless_build( array $snapshot ): void {
		$result = ( new Spacefast_Client() )->get_build( (string) $snapshot['last_build_id'] );
		if ( ! $result['ok'] ) {
			if ( $result['retryable'] ) self::schedule( time() + 60 );
			else self::static_publish_failed( $result['message'] );
			return;
		}
		$build = $result['data'];
		$status = (string) ( $build['status'] ?? '' );
		if ( in_array( $status, array( 'queued', 'running', 'waiting_for_source', 'uploading_source' ), true ) ) {
			self::schedule( time() + 15 );
			return;
		}
		if ( ! in_array( $status, array( 'succeeded', 'failed', 'canceled', 'skipped' ), true ) ) {
			self::schedule( time() + 60 );
			return;
		}
		$diagnostics = isset( $build['diagnostics'] ) && is_array( $build['diagnostics'] ) ? $build['diagnostics'] : array();
		$message = '';
		foreach ( $diagnostics as $diagnostic ) {
			if ( is_array( $diagnostic ) && 'error' === ( $diagnostic['severity'] ?? '' ) ) {
				$message = sanitize_text_field( (string) ( $diagnostic['message'] ?? '' ) );
				break;
			}
		}
		$current = Spacefast_Sync_State::mutate(
			static fn( array $state ): array => Spacefast_Sync_State::acknowledge_build_terminal( $state, $status, $message )
		);
		if ( 'succeeded' === $status ) {
			Spacefast_Settings::merge( array( 'verified_at' => time() ) );
		}
		if ( (int) $current['desired'] > (int) $current['delivered'] ) {
			self::schedule_after_change( (int) $current['last_change_at'] );
		}
	}

	/** @param array<string,mixed> $snapshot Current delivery state. */
	private static function deliver_static( array $snapshot ): void {
		if ( self::static_delivery_active( $snapshot ) ) {
			if ( ! self::static_delivery_stale( $snapshot ) ) {
				self::schedule( max( time() + 60, (int) $snapshot['last_attempt_at'] + self::STATIC_DELIVERY_STALE_SECONDS ) );
				return;
			}
			Spacefast_Static_Publisher::reset();
			$snapshot = Spacefast_Sync_State::mutate(
				static function ( array $state ): array {
					$state['last_status'] = 'pending';
					$state['last_message'] = '';
					$state['active_generation'] = 0;
					return $state;
				}
			);
		}
		if ( (int) $snapshot['desired'] <= (int) $snapshot['delivered'] ) return;
		if ( ! self::simply_static_available() ) {
			self::static_publish_failed( __( 'Simply Static is required. Install it, then retry; the current live version is safe.', 'spacefast-wordpress' ) );
			return;
		}
		self::configure_simply_static();
		try {
			Spacefast_Sync_State::mutate(
				static function ( array $state ): array {
					$state['last_attempt_at'] = time();
					$state['active_source'] = $state['pending_source'];
					$state['active_review'] = ! empty( Spacefast_Settings::get()['review_before_live'] );
					return $state;
				}
			);
			$started = \Simply_Static\Plugin::instance()->run_static_export();
			if ( ! $started ) {
				Spacefast_Sync_State::mutate(
					static function ( array $state ): array {
						$state['active_review'] = null;
						$state['active_source'] = 'manual';
						return $state;
					}
				);
				self::schedule( time() + 60 );
				return;
			}
			Spacefast_Sync_State::mutate(
				static function ( array $state ): array {
					$state['last_status'] = 'exporting';
					$state['last_message'] = '';
					$state['last_attempt_at'] = time();
					return $state;
				}
			);
		} catch ( Throwable $error ) {
			self::static_publish_failed( $error->getMessage() );
		}
	}

	/** @param array<string,mixed> $state Current delivery state. */
	private static function static_delivery_active( array $state ): bool {
		return in_array( (string) $state['last_status'], array( 'exporting', 'uploading', 'finalizing' ), true );
	}

	/** @param array<string,mixed> $state Current delivery state. */
	private static function static_delivery_stale( array $state ): bool {
		$last_attempt = (int) $state['last_attempt_at'];
		return 0 === $last_attempt || $last_attempt + self::STATIC_DELIVERY_STALE_SECONDS <= time();
	}

	public static function register_simply_static(): void {
		if ( ! self::simply_static_available() ) {
			return;
		}
		self::configure_simply_static();
		require_once dirname( __DIR__ ) . '/includes/class-spacefast-simply-static-task.php';
		add_filter( 'simplystatic.archive_creation_job.task_list', array( __CLASS__, 'simply_static_tasks' ), 20, 2 );
		add_filter( 'simply_static_class_name', array( __CLASS__, 'simply_static_task_class' ), 20, 2 );
		add_filter( 'ss_additional_urls', array( __CLASS__, 'simply_static_archive_urls' ), 20 );
		add_action( 'ss_archive_creation_job_after_start_queue', array( __CLASS__, 'static_export_started' ), 20 );
	}

	private static function configure_simply_static(): void {
		if ( Spacefast_Settings::MODE_STATIC !== Spacefast_Settings::mode() || ! self::simply_static_available() ) return;
		$live_url = (string) Spacefast_Settings::get()['live_url'];
		$parts = wp_parse_url( $live_url );
		if ( ! is_array( $parts ) || empty( $parts['scheme'] ) || empty( $parts['host'] ) ) return;
		$host = (string) $parts['host'] . ( isset( $parts['port'] ) ? ':' . (int) $parts['port'] : '' );
		\Simply_Static\Options::instance()
			->set( 'destination_url_type', 'absolute' )
			->set( 'destination_scheme', (string) $parts['scheme'] . '://' )
			->set( 'destination_host', $host )
			->save();
	}

	public static function simply_static_available(): bool {
		return class_exists( '\\Simply_Static\\Plugin' )
			&& class_exists( '\\Simply_Static\\Task' )
			&& class_exists( '\\Simply_Static\\Options' );
	}

	/**
	 * @param array<int,string> $tasks Tasks.
	 * @return array<int,string>
	 */
	public static function simply_static_tasks( array $tasks, string $delivery_method ): array {
		unset( $delivery_method );
		if (
			Spacefast_Settings::MODE_STATIC !== Spacefast_Settings::mode()
			|| ! Spacefast_Settings::selected()
			|| in_array( 'spacefast_publish', $tasks, true )
		) {
			return $tasks;
		}
		$wrapup = array_search( 'wrapup', $tasks, true );
		$position = false === $wrapup ? count( $tasks ) : $wrapup;
		array_splice( $tasks, $position, 0, array( 'spacefast_publish' ) );
		return $tasks;
	}

	public static function simply_static_task_class( string $class_name, string $task_name ): string {
		return 'spacefast_publish' === $task_name
			? Spacefast_Simply_Static_Publish_Task::class
			: $class_name;
	}

	/**
	 * Simply Static discovers custom post entries but not every custom post type
	 * archive. Include those archive routes so navigation links cannot publish as
	 * broken pages.
	 *
	 * @param array<int,string> $urls Additional source URLs.
	 * @return array<int,string>
	 */
	public static function simply_static_archive_urls( array $urls ): array {
		if ( Spacefast_Settings::MODE_STATIC !== Spacefast_Settings::mode() ) {
			return $urls;
		}
		$options = get_option( 'simply-static', array() );
		$options = is_array( $options ) ? $options : array();
		$selected = isset( $options['post_types'] ) && is_array( $options['post_types'] )
			? $options['post_types']
			: array();
		$configured = ! empty( $options['post_types_configured'] ) || array() !== $selected;
		$post_types = get_post_types( array( 'public' => true ), 'objects' );
		foreach ( $post_types as $name => $post_type ) {
			if (
				'attachment' === $name
				|| empty( $post_type->has_archive )
				|| ( $configured && ! in_array( $name, $selected, true ) )
			) {
				continue;
			}
			$archive_url = get_post_type_archive_link( $name );
			if ( is_string( $archive_url ) && '' !== $archive_url ) {
				$urls[] = $archive_url;
			}
		}
		return array_values( array_unique( $urls ) );
	}

	public static function static_export_started( int $blog_id = 0 ): void {
		unset( $blog_id );
		if (
			Spacefast_Settings::MODE_STATIC !== Spacefast_Settings::mode()
			|| ! Spacefast_Settings::selected()
		) {
			return;
		}
		Spacefast_Static_Publisher::reset();
		$deletion = (string) get_option( 'spacefast_wordpress_snapshot_required', '' );
		Spacefast_Sync_State::mutate(
			static function ( array $state ) use ( $deletion ): array {
				$next = Spacefast_Sync_State::record_change(
					$state,
					'static_export',
					(string) wp_generate_uuid4()
				);
				$next['last_status'] = 'exporting';
				$next['active_review'] = ! empty( Spacefast_Settings::get()['review_before_live'] );
				$next['active_source'] = null !== $state['active_review'] ? $state['active_source'] : 'manual';
				$next['active_generation'] = (int) $next['desired'];
				$next['active_deletion'] = $deletion;
				$next['last_attempt_at'] = time();
				return $next;
			}
		);
	}

	public static function static_publish_progress( string $status ): void {
		if ( ! in_array( $status, array( 'uploading', 'finalizing' ), true ) ) return;
		Spacefast_Sync_State::mutate(
			static function ( array $state ) use ( $status ): array {
				$state['last_status'] = $status;
				$state['last_attempt_at'] = time();
				return $state;
			}
		);
	}

	public static function static_publish_completed( string $version_id, string $status, string $publish_mode = 'snapshot' ): void {
		$current = Spacefast_Sync_State::mutate(
			static function ( array $state ) use ( $version_id, $status, $publish_mode ): array {
				$state = Spacefast_Sync_State::acknowledge_static( $state, $version_id, $status );
				if ( 'staged' === $status ) {
					$state['staged_publish_mode'] = $publish_mode;
					$state['staged_deletion'] = $state['active_deletion'];
				}
				return $state;
			}
		);
		if ( 'live' === $status ) Spacefast_Settings::merge( array( 'verified_at' => time() ) );
		if ( (int) $current['desired'] > (int) $current['delivered'] ) {
			self::schedule_after_change( (int) $current['last_change_at'] );
		}
	}

	public static function static_publish_failed( string $message ): void {
		Spacefast_Sync_State::mutate(
			static function ( array $state ) use ( $message ): array {
				$state['last_status'] = 'blocked';
				$state['last_message'] = $message;
				$state['active_generation'] = 0;
				// The aborted export no longer owns the next one, so an export
				// started directly in Simply Static is recorded as manual.
				$state['active_review'] = null;
				$state['active_source'] = 'manual';
				return $state;
			}
		);
	}

	/**
	 * @param array<string,mixed> $tests Tests.
	 * @return array<string,mixed>
	 */
	public static function site_health_tests( array $tests ): array {
		$tests['direct']['spacefast_connection'] = array(
			'label' => __( 'Spacefast connection', 'spacefast-wordpress' ),
			'test' => array( __CLASS__, 'site_health_result' ),
		);
		if ( Spacefast_Settings::MODE_HEADLESS === Spacefast_Settings::mode() ) {
			$tests['direct']['spacefast_cron'] = array(
				'label' => __( 'Spacefast background delivery', 'spacefast-wordpress' ),
				'test' => array( __CLASS__, 'site_health_cron_result' ),
			);
		}
		return $tests;
	}

	/** @return array<string,mixed> */
	public static function site_health_cron_result(): array {
		$state = Spacefast_Sync_State::get();
		$pending = (int) $state['desired'] > (int) $state['delivered'];
		$disabled = defined( 'DISABLE_WP_CRON' ) && DISABLE_WP_CRON;
		$missing = $pending && false === wp_next_scheduled( Spacefast_Sync_State::HOOK );
		$delayed = $pending && ( $missing || ( 0 < (int) $state['next_at'] && (int) $state['next_at'] + 300 < time() ) );
		$healthy = ! $disabled && ! $delayed;
		return array(
			'label' => $healthy
				? __( 'Spacefast background delivery is ready', 'spacefast-wordpress' )
				: __( 'Spacefast background delivery needs attention', 'spacefast-wordpress' ),
			'status' => $healthy ? 'good' : 'recommended',
			'badge' => array( 'label' => 'Spacefast', 'color' => 'blue' ),
			'description' => '<p>' . esc_html(
				$disabled
					? __( 'WP-Cron is disabled. Configure the server to request wp-cron.php regularly so content changes trigger builds.', 'spacefast-wordpress' )
					: ( $delayed
						? __( 'A build trigger is delayed. The current live site is safe; open Settings → Spacefast and retry.', 'spacefast-wordpress' )
						: __( 'WordPress can deliver content changes in the background.', 'spacefast-wordpress' ) )
			) . '</p>',
			'test' => 'spacefast_cron',
		);
	}

	public static function status_label( string $status, bool $static_mode ): string {
		$labels = array(
			'idle' => __( 'Ready', 'spacefast-wordpress' ),
			'pending' => $static_mode ? __( 'Waiting for export', 'spacefast-wordpress' ) : __( 'Changes waiting to build', 'spacefast-wordpress' ),
			'building' => __( 'Building the new version', 'spacefast-wordpress' ),
			'exporting' => __( 'Generating static site', 'spacefast-wordpress' ),
			'uploading' => __( 'Publishing files', 'spacefast-wordpress' ),
			'finalizing' => __( 'Activating new version', 'spacefast-wordpress' ),
			'live' => __( 'Published live', 'spacefast-wordpress' ),
			'ready' => __( 'Version ready', 'spacefast-wordpress' ),
			'staged' => __( 'Staged for review', 'spacefast-wordpress' ),
			'unchanged' => __( 'Already up to date', 'spacefast-wordpress' ),
			'retrying' => __( 'Retrying automatically', 'spacefast-wordpress' ),
			'blocked' => __( 'Needs attention', 'spacefast-wordpress' ),
		);
		return (string) ( $labels[ $status ] ?? __( 'Unknown', 'spacefast-wordpress' ) );
	}

	/**
	 * @return array<string,mixed>
	 */
	public static function site_health_result(): array {
		$connected = Spacefast_Settings::configured();
		$selected = Spacefast_Settings::selected();
		$result = $selected
			? ( new Spacefast_Client() )->health()
			: array( 'ok' => false );
		$healthy = $connected && true === ( $result['ok'] ?? false );
		return array(
			'label' => $healthy
				? __( 'Spacefast is connected', 'spacefast-wordpress' )
				: ( $selected ? __( 'Spacefast is finishing setup', 'spacefast-wordpress' ) : __( 'Spacefast needs attention', 'spacefast-wordpress' ) ),
			'status' => $healthy ? 'good' : ( $selected ? 'recommended' : 'critical' ),
			'badge' => array(
				'label' => 'Spacefast',
				'color' => 'blue',
			),
			'description' => '<p>' . esc_html(
				$healthy
					? ( Spacefast_Settings::MODE_STATIC === Spacefast_Settings::mode()
						? __( 'Simply Static exports can publish to this Space.', 'spacefast-wordpress' )
						: __( 'Public content changes can trigger repository builds.', 'spacefast-wordpress' ) )
					: ( $selected
						? __( 'The first publish or build has not completed yet. The previous live version, if any, is safe.', 'spacefast-wordpress' )
						: __( 'Open Settings → Spacefast to repair the connection.', 'spacefast-wordpress' ) )
			) . '</p>',
			'test' => 'spacefast_connection',
		);
	}

	public static function render_admin(): void {
		if ( ! self::can_view() ) {
			return;
		}
		$notice = get_transient( self::NOTICE_TRANSIENT );
		delete_transient( self::NOTICE_TRANSIENT );
		if ( ! current_user_can( 'manage_options' ) ) {
			echo '<div class="wrap"><h1>' . esc_html__( 'Spacefast', 'spacefast-wordpress' ) . '</h1>';
			if ( is_array( $notice ) ) echo '<p role="status">' . esc_html( $notice['message'] ) . '</p>';
			echo '<p>' . esc_html( self::status_label( Spacefast_Sync_State::get()['last_status'], true ) ) . '</p>';
			if ( self::can_stage() ) self::action_form( 'spacefast_wordpress_publish', __( 'Stage now', 'spacefast-wordpress' ), 'primary' );
			self::render_versions();
			echo '</div>';
			return;
		}
		$state = Spacefast_Sync_State::get();
		$settings = Spacefast_Settings::get();
		$authorized = Spacefast_Settings::authorized();
		$selected = Spacefast_Settings::selected();
		$configured = Spacefast_Settings::configured();
		$mode = Spacefast_Settings::mode();
		$static_mode = Spacefast_Settings::MODE_STATIC === $mode;
		$can_create_space = Spacefast_OAuth::has_scope( 'spaces:write' );
		?>
		<div class="wrap">
			<h1><?php esc_html_e( 'Spacefast', 'spacefast-wordpress' ); ?></h1>
			<p><?php esc_html_e( 'Publish this WordPress site to a fast, static Space.', 'spacefast-wordpress' ); ?></p>
			<?php if ( is_array( $notice ) ) : ?>
				<div class="notice notice-<?php echo esc_attr( in_array( $notice['type'], array( 'error', 'warning' ), true ) ? $notice['type'] : 'success' ); ?> is-dismissible"><p><?php echo esc_html( $notice['message'] ); ?></p></div>
			<?php endif; ?>
			<?php if ( ! $authorized ) : ?>
				<div class="card" style="max-width:720px;padding:24px">
					<h2 style="margin-top:0"><?php esc_html_e( 'Publish with Spacefast', 'spacefast-wordpress' ); ?></h2>
					<p><?php esc_html_e( 'We will prepare a static copy, create a Space, and publish the first version.', 'spacefast-wordpress' ); ?></p>
					<p><?php esc_html_e( 'You will sign in to Spacefast and authorize exactly one Team.', 'spacefast-wordpress' ); ?></p>
					<?php if ( self::simply_static_available() ) : ?>
						<?php self::oauth_action_form( Spacefast_Settings::MODE_STATIC, __( 'Publish with Spacefast', 'spacefast-wordpress' ), 'primary' ); ?>
					<?php elseif ( current_user_can( 'install_plugins' ) || ( file_exists( WP_PLUGIN_DIR . '/simply-static/simply-static.php' ) && current_user_can( 'activate_plugins' ) ) ) : ?>
						<?php self::action_form( 'spacefast_wordpress_prepare_static', __( 'Install Simply Static and continue', 'spacefast-wordpress' ), 'primary' ); ?>
					<?php else : ?>
						<div class="notice notice-warning inline"><p><?php esc_html_e( 'Ask an administrator to install and activate Simply Static, then return here.', 'spacefast-wordpress' ); ?></p></div>
					<?php endif; ?>
				</div>
				<?php $issues = self::preflight_issues(); ?>
				<?php if ( $issues ) : ?><div class="notice notice-warning inline" style="max-width:720px"><p><strong><?php esc_html_e( 'Before the first publish', 'spacefast-wordpress' ); ?></strong></p><ul style="list-style:disc;padding-left:20px"><?php foreach ( $issues as $issue ) : ?><li><?php echo esc_html( $issue ); ?></li><?php endforeach; ?></ul></div><?php endif; ?>
				<details style="max-width:720px;margin-top:20px"><summary><strong><?php esc_html_e( 'Use WordPress as a CMS for a repository site', 'spacefast-wordpress' ); ?></strong></summary>
					<p><?php esc_html_e( 'Choose this when an Astro or other repository project reads the WordPress REST API during builds.', 'spacefast-wordpress' ); ?></p>
					<?php self::oauth_action_form( Spacefast_Settings::MODE_HEADLESS, __( 'Connect a repository Space', 'spacefast-wordpress' ) ); ?>
				</details>
			<?php elseif ( ! $selected ) : ?>
				<h2><?php esc_html_e( 'Choose a Space', 'spacefast-wordpress' ); ?></h2>
				<p><?php esc_html_e( 'Only Spaces from the Team you authorized are shown.', 'spacefast-wordpress' ); ?></p>
				<?php $choices = get_option( Spacefast_OAuth::CHOICES_OPTION, array() ); $spaces = is_array( $choices['spaces'] ?? null ) ? $choices['spaces'] : array(); ?>
				<?php $creation = get_option( Spacefast_OAuth::CREATION_OPTION, array() ); $creation = is_array( $creation ) ? $creation : array(); $created_space = is_array( $creation['space'] ?? null ) ? $creation['space'] : null; ?>
				<?php if ( $static_mode && $can_create_space && ! $created_space ) : ?>
					<div class="card" style="max-width:720px;padding:24px">
						<h3 style="margin-top:0"><?php esc_html_e( 'Create a new Space', 'spacefast-wordpress' ); ?></h3>
						<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
							<input type="hidden" name="action" value="spacefast_wordpress_create_space">
							<?php wp_nonce_field( 'spacefast_wordpress_create_space' ); ?>
							<label for="spacefast-space-title"><strong><?php esc_html_e( 'Space name', 'spacefast-wordpress' ); ?></strong></label><br>
							<input id="spacefast-space-title" name="space_title" type="text" class="regular-text" maxlength="255" required value="<?php echo esc_attr( (string) ( $creation['title'] ?? get_bloginfo( 'name' ) ) ); ?>">
							<?php submit_button( __( 'Create Space and publish', 'spacefast-wordpress' ), 'primary', 'submit', false ); ?>
						</form>
					</div>
				<?php elseif ( $static_mode && $created_space ) : ?>
					<div class="notice notice-warning inline"><p><?php esc_html_e( 'The Space was created, but the first publish did not start. Choose it below to retry safely.', 'spacefast-wordpress' ); ?></p></div>
				<?php elseif ( $static_mode ) : ?>
					<div class="notice notice-warning inline"><p><?php esc_html_e( 'Reconnect Spacefast to create a Space from WordPress.', 'spacefast-wordpress' ); ?></p></div>
					<?php self::oauth_action_form( Spacefast_Settings::MODE_STATIC, __( 'Reconnect Spacefast', 'spacefast-wordpress' ) ); ?>
				<?php endif; ?>
				<?php if ( $spaces ) : ?>
					<?php if ( $static_mode ) : ?><details style="max-width:720px;margin-top:20px"><summary><?php esc_html_e( 'Use an existing Space', 'spacefast-wordpress' ); ?></summary><?php endif; ?>
					<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" style="max-width:720px;margin-top:12px">
						<input type="hidden" name="action" value="spacefast_wordpress_select_space">
						<?php wp_nonce_field( 'spacefast_wordpress_select_space' ); ?>
						<label for="spacefast-space"><strong><?php esc_html_e( 'Space', 'spacefast-wordpress' ); ?></strong></label><br>
						<select id="spacefast-space" name="space_id" class="regular-text" required>
							<option value=""><?php esc_html_e( 'Choose a Space…', 'spacefast-wordpress' ); ?></option>
							<?php foreach ( $spaces as $space ) : if ( ! is_array( $space ) ) continue; ?>
								<option value="<?php echo esc_attr( (string) ( $space['id'] ?? '' ) ); ?>"><?php echo esc_html( (string) ( $space['title'] ?? $space['name'] ?? $space['slug'] ?? '' ) ); ?></option>
							<?php endforeach; ?>
						</select>
						<?php submit_button( $static_mode ? __( 'Use this Space and publish', 'spacefast-wordpress' ) : __( 'Connect and build', 'spacefast-wordpress' ) ); ?>
					</form>
					<?php if ( $static_mode ) : ?></details><?php endif; ?>
				<?php else : ?>
					<?php if ( ! $static_mode ) : ?><div class="notice notice-error inline"><p><?php esc_html_e( 'No repository-backed Spaces are available. Create one in Spacefast, connect its repository, then reconnect.', 'spacefast-wordpress' ); ?></p></div><?php endif; ?>
				<?php endif; ?>
				<?php self::action_form( 'spacefast_wordpress_disconnect', __( 'Start over', 'spacefast-wordpress' ), 'secondary' ); ?>
			<?php else : ?>
				<div class="card" style="max-width:720px;padding:24px">
					<h2 style="margin-top:0"><?php echo esc_html( $configured ? self::status_label( (string) $state['last_status'], $static_mode ) : __( 'Finishing setup', 'spacefast-wordpress' ) ); ?></h2>
					<p><strong><?php echo esc_html( (string) $settings['space_name'] ); ?></strong> · <?php echo esc_html( (string) $settings['team_name'] ); ?></p>
					<?php if ( $state['last_message'] ) : ?><div class="notice notice-error inline"><p><?php echo esc_html( (string) $state['last_message'] ); ?></p></div><?php endif; ?>
					<?php if ( $settings['live_url'] ) : ?><p><a class="button button-secondary" href="<?php echo esc_url( (string) $settings['live_url'] ); ?>" target="_blank" rel="external noreferrer noopener"><?php esc_html_e( 'Open live site', 'spacefast-wordpress' ); ?></a></p><?php endif; ?>
					<?php if ( $state['last_success_at'] ) : ?><p class="description"><?php echo esc_html( sprintf( __( 'Last published %s', 'spacefast-wordpress' ), wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), (int) $state['last_success_at'] ) ) ); ?></p><?php endif; ?>
					<?php if ( max( 0, (int) $state['desired'] - (int) $state['delivered'] ) ) : ?><p><?php esc_html_e( 'Changes are waiting. Spacefast will combine them into the next publish.', 'spacefast-wordpress' ); ?></p><?php endif; ?>
					<div style="display:flex;gap:8px;flex-wrap:wrap;margin-top:16px">
						<?php if ( $static_mode ) : ?><?php self::action_form( 'spacefast_wordpress_publish', $configured ? __( 'Publish now', 'spacefast-wordpress' ) : __( 'Retry publish', 'spacefast-wordpress' ), 'primary' ); ?>
						<?php else : ?><?php self::action_form( 'spacefast_wordpress_build', $configured ? __( 'Build now', 'spacefast-wordpress' ) : __( 'Retry build', 'spacefast-wordpress' ), 'primary' ); ?><?php endif; ?>
					</div>
				</div>
				<?php if ( $static_mode ) self::render_versions(); ?>
				<h2><?php esc_html_e( 'WordPress sync', 'spacefast-wordpress' ); ?></h2>
				<?php if ( ! Spacefast_OAuth::has_scope( 'spaces:write' ) || ( ! $static_mode && ! Spacefast_OAuth::has_scope( 'publish:write' ) ) ) : ?>
					<div class="notice notice-warning inline" style="max-width:720px"><p><?php esc_html_e( 'Reconnect once to update Spacefast permissions for this Space.', 'spacefast-wordpress' ); ?></p><?php self::oauth_action_form( $mode, __( 'Reconnect Spacefast', 'spacefast-wordpress' ) ); ?></div>
				<?php endif; ?>
				<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" style="max-width:720px">
					<input type="hidden" name="action" value="spacefast_wordpress_save_settings">
					<?php wp_nonce_field( 'spacefast_wordpress_save_settings' ); ?>
					<?php if ( $static_mode ) : ?><label style="display:block;margin:10px 0"><input type="checkbox" name="review_before_live" value="1" <?php checked( ! empty( $settings['review_before_live'] ) ); ?>> <strong><?php esc_html_e( 'Review before going live', 'spacefast-wordpress' ); ?></strong><br><span class="description"><?php esc_html_e( 'Manual and automatic exports wait for approval. Editors can stage; administrators can make versions live.', 'spacefast-wordpress' ); ?></span></label><?php endif; ?>
					<label style="display:block;margin:10px 0"><input type="checkbox" name="automatic_sync" value="1" <?php checked( ! empty( $settings['automatic_sync'] ) ); ?>> <strong><?php esc_html_e( 'Publish automatically when WordPress changes', 'spacefast-wordpress' ); ?></strong><br><span class="description" style="margin-left:24px"><?php esc_html_e( 'A 60-second quiet window combines a batch of edits into one publish.', 'spacefast-wordpress' ); ?></span></label>
					<label style="display:block;margin:10px 0"><input type="checkbox" name="sync_title" value="1" <?php checked( ! empty( $settings['sync_title'] ) ); ?>> <?php esc_html_e( 'Sync the site title and description', 'spacefast-wordpress' ); ?></label>
					<label style="display:block;margin:10px 0"><input type="checkbox" name="sync_visibility" value="1" <?php checked( ! empty( $settings['sync_visibility'] ) ); ?>> <?php esc_html_e( 'Sync search engine visibility', 'spacefast-wordpress' ); ?></label>
					<?php if ( ! $static_mode ) : ?><label style="display:block;margin:10px 0"><input type="checkbox" name="sync_source" value="1" <?php checked( ! empty( $settings['sync_source'] ) ); ?>> <?php esc_html_e( 'Use this site as the repository build’s WordPress source', 'spacefast-wordpress' ); ?></label><?php else : ?><input type="hidden" name="sync_source" value="1"><?php endif; ?>
					<?php submit_button( __( 'Save and sync', 'spacefast-wordpress' ), 'secondary', 'submit', false ); ?>
				</form>
				<?php if ( $settings['last_settings_sync_at'] ) : ?><p class="description"><?php echo esc_html( sprintf( __( 'Settings last synced %s', 'spacefast-wordpress' ), wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), (int) $settings['last_settings_sync_at'] ) ) ); ?></p><?php endif; ?>
				<details style="max-width:720px;margin-top:12px"><summary><?php esc_html_e( 'Technical details', 'spacefast-wordpress' ); ?></summary><p><?php echo esc_html( $static_mode ? __( 'Version ID:', 'spacefast-wordpress' ) : __( 'Build ID:', 'spacefast-wordpress' ) ); ?> <code><?php echo esc_html( (string) ( $static_mode ? ( $state['last_version_id'] ?: '—' ) : ( $state['last_build_id'] ?: '—' ) ) ); ?></code></p></details>
				<?php if ( $static_mode && ! self::simply_static_available() ) : ?>
					<div class="notice notice-warning inline"><p><?php esc_html_e( 'Static WordPress needs the free Simply Static plugin.', 'spacefast-wordpress' ); ?> <?php echo wp_kses_post( self::simply_static_action_link() ); ?></p></div>
				<?php endif; ?>
				<details style="max-width:720px;margin-top:16px"><summary><?php esc_html_e( 'Change connection', 'spacefast-wordpress' ); ?></summary>
					<div style="display:flex;gap:8px;margin-top:12px">
						<?php self::action_form( 'spacefast_wordpress_test', __( 'Run connection check', 'spacefast-wordpress' ), 'secondary' ); ?>
						<?php self::action_form( 'spacefast_wordpress_sync_settings', __( 'Sync settings now', 'spacefast-wordpress' ), 'secondary' ); ?>
						<?php self::action_form( 'spacefast_wordpress_change_space', __( 'Change Space', 'spacefast-wordpress' ), 'secondary' ); ?>
						<?php self::oauth_action_form( $mode, __( 'Reauthorize Team', 'spacefast-wordpress' ) ); ?>
						<?php self::oauth_action_form( $static_mode ? Spacefast_Settings::MODE_HEADLESS : Spacefast_Settings::MODE_STATIC, $static_mode ? __( 'Switch to Headless CMS', 'spacefast-wordpress' ) : __( 'Switch to Static WordPress', 'spacefast-wordpress' ) ); ?>
					</div>
					<div style="margin-top:12px"><?php self::action_form( 'spacefast_wordpress_disconnect', __( 'Disconnect', 'spacefast-wordpress' ), 'delete' ); ?></div>
				</details>
				<p class="description"><?php esc_html_e( 'OAuth tokens are stored as non-autoloaded WordPress options and are never displayed.', 'spacefast-wordpress' ); ?></p>
			<?php endif; ?>
		</div>
		<?php
	}

	private static function render_versions(): void {
		$client = new Spacefast_Client();
		$state = Spacefast_Sync_State::get();
		$scoped = Spacefast_OAuth::has_scope( 'publish:write' );
		if ( ! $scoped ) {
			echo '<div class="notice notice-warning inline"><p>' . esc_html__( 'Reconnect Spacefast to enable previews, promotion, and rollback.', 'spacefast-wordpress' ) . '</p>';
			if ( current_user_can( 'manage_options' ) ) self::oauth_action_form( Spacefast_Settings::MODE_STATIC, __( 'Reconnect Spacefast', 'spacefast-wordpress' ) );
			echo '</div>';
		}
		$history = $client->list_versions( 20 );
		$versions = $history['ok'] ? $history['data'] : array();
		$staged = null;
		foreach ( $versions as $version ) {
			if ( is_array( $version ) && ( $version['id'] ?? '' ) === $state['staged_version_id'] ) $staged = $version;
		}
		if ( null === $staged && '' !== $state['staged_version_id'] ) {
			$result = $client->get_static_version( $state['staged_version_id'] );
			if ( $result['ok'] ) $staged = $result['data'];
			else echo '<div class="notice notice-error inline"><p>' . esc_html( $result['message'] ) . '</p></div>';
		}
		$approval = $scoped && self::can_promote() ? self::pending_approval() : null;
		if ( null !== $approval ) :
			$approval_label = '';
			foreach ( $versions as $version ) {
				if ( is_array( $version ) && ( $version['id'] ?? '' ) === $approval['version_id'] ) $approval_label = (string) ( $version['ref'] ?? '' );
			}
			$approval_label = '' !== $approval_label ? $approval_label : (string) $approval['version_id'];
			?>
			<div class="card" style="max-width:720px;padding:24px">
				<h2><?php esc_html_e( 'Waiting for approval', 'spacefast-wordpress' ); ?></h2>
				<p><?php echo esc_html( sprintf( 'rollback' === $approval['action'] ? __( 'Rolling back to %s needs a person to approve it in Spacefast.', 'spacefast-wordpress' ) : __( 'Making %s live needs a person to approve it in Spacefast.', 'spacefast-wordpress' ), $approval_label ) ); ?></p>
				<p><?php echo esc_html( sprintf( __( 'The request expires at %s.', 'spacefast-wordpress' ), wp_date( get_option( 'time_format' ), (int) $approval['expires_at'] ) ) ); ?></p>
				<p style="display:flex;gap:8px;flex-wrap:wrap">
					<a class="button button-primary" href="<?php echo esc_url( $approval['url'] ); ?>" target="_blank" rel="noopener noreferrer"><?php esc_html_e( 'Approve in Spacefast', 'spacefast-wordpress' ); ?></a>
					<?php self::version_form( 'finish_approval', (string) $approval['version_id'], __( 'Finish', 'spacefast-wordpress' ), self::approval_request_id( $approval ) ); ?>
					<?php self::version_form( 'cancel_approval', (string) $approval['version_id'], __( 'Cancel', 'spacefast-wordpress' ), self::approval_request_id( $approval ) ); ?>
				</p>
			</div>
			<?php
		endif;
		if ( is_array( $staged ) && 'ready' === ( $staged['status'] ?? '' ) && empty( $staged['isCurrentProduction'] ) ) :
			$version_id = (string) $staged['id'];
			?>
			<div class="card" style="max-width:720px;padding:24px">
				<h2><?php esc_html_e( 'Staged version', 'spacefast-wordpress' ); ?></h2>
				<p><code><?php echo esc_html( $version_id ); ?></code></p>
				<p><?php echo esc_html( sprintf( __( '%1$s files added, %2$s changed, %3$s removed.', 'spacefast-wordpress' ), $staged['filesAddedCount'] ?? '—', $staged['filesChangedCount'] ?? '—', $staged['filesRemovedCount'] ?? '—' ) ); ?></p>
				<?php if ( $scoped ) : ?>
					<?php if ( self::can_stage() ) : ?>
					<form id="spacefast-preview" method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
						<input type="hidden" name="action" value="spacefast_wordpress_preview">
						<input type="hidden" name="version_id" value="<?php echo esc_attr( $version_id ); ?>">
						<?php wp_nonce_field( 'spacefast_wordpress_preview' ); ?>
						<button type="button" class="button" data-preview="open"><?php esc_html_e( 'Open preview', 'spacefast-wordpress' ); ?></button>
						<button type="button" class="button" data-preview="copy"><?php esc_html_e( 'Copy preview link', 'spacefast-wordpress' ); ?></button>
						<p><?php esc_html_e( 'Preview links grant access to this version for 10 minutes. Share only with your reviewers.', 'spacefast-wordpress' ); ?></p>
						<input type="text" class="large-text" readonly hidden aria-label="<?php esc_attr_e( 'Preview link', 'spacefast-wordpress' ); ?>">
						<p role="status" aria-live="polite"></p>
					</form>
					<?php endif; ?>
					<div style="display:flex;gap:8px;margin-top:12px">
						<?php if ( self::can_promote() ) : ?>
							<?php self::version_form( 'go_live', $version_id, __( 'Go live', 'spacefast-wordpress' ) ); ?>
							<?php self::version_form( 'discard', $version_id, __( 'Discard', 'spacefast-wordpress' ) ); ?>
						<?php endif; ?>
					</div>
				<?php endif; ?>
			</div>
			<script>
			(function () {
				const form = document.getElementById('spacefast-preview');
				if (!form) return;
				form.addEventListener('click', async function (event) {
					const button = event.target.closest('[data-preview]');
					if (!button || button.disabled) return;
					const buttons = form.querySelectorAll('button');
					const status = form.querySelector('[role="status"]');
					const field = form.querySelector('input[type="text"]');
					const preview = button.dataset.preview === 'open' ? window.open('about:blank', '_blank') : null;
					if (preview) preview.opener = null;
					buttons.forEach(item => item.disabled = true);
					field.hidden = true;
					status.textContent = '';
					try {
						const response = await fetch(form.action, { method: 'POST', body: new FormData(form), credentials: 'same-origin' });
						const result = await response.json();
						if (!result.success) throw new Error(result.data.message);
						const url = new URL(result.data.url);
						if (url.protocol !== 'https:') throw new Error(<?php echo wp_json_encode( __( 'Invalid preview URL.', 'spacefast-wordpress' ) ); ?>);
						if (preview) preview.location.replace(url.href);
						else {
							field.value = url.href;
							field.hidden = false;
							field.select();
							try { await navigator.clipboard.writeText(url.href); }
							catch (_) { field.focus(); field.select(); }
						}
						status.textContent = <?php echo wp_json_encode( __( 'Preview link expires at: ', 'spacefast-wordpress' ) ); ?> + result.data.expiresAt;
					} catch (error) {
						if (preview) preview.close();
						status.textContent = error.message;
					} finally {
						buttons.forEach(item => item.disabled = false);
					}
				});
			}());
			</script>
		<?php endif; ?>
		<div class="card" style="max-width:720px;padding:24px">
			<h2><?php esc_html_e( 'Versions', 'spacefast-wordpress' ); ?></h2>
			<p><?php esc_html_e( 'The last 20 versions. Choose Make live to restore an earlier version.', 'spacefast-wordpress' ); ?></p>
			<?php if ( ! $history['ok'] ) : ?><p role="alert"><?php echo esc_html( $history['message'] ); ?></p>
			<?php elseif ( ! $versions ) : ?><p><?php esc_html_e( 'No versions yet.', 'spacefast-wordpress' ); ?></p>
			<?php else : ?>
			<table class="widefat striped">
				<thead><tr><th><?php esc_html_e( 'Version', 'spacefast-wordpress' ); ?></th><th><?php esc_html_e( 'Time', 'spacefast-wordpress' ); ?></th><th><?php esc_html_e( 'Source', 'spacefast-wordpress' ); ?></th><th><?php esc_html_e( 'Files', 'spacefast-wordpress' ); ?></th><th><?php esc_html_e( 'Status', 'spacefast-wordpress' ); ?></th></tr></thead>
				<tbody><?php foreach ( $versions as $version ) : if ( ! is_array( $version ) ) continue;
					$id = (string) ( $version['id'] ?? '' );
					$source = $state['version_sources'][ $id ] ?? '';
					$created = strtotime( (string) ( $version['createdAt'] ?? '' ) );
					?>
					<tr><td><code><?php echo esc_html( (string) ( $version['ref'] ?? $id ) ); ?></code></td>
					<td><?php echo esc_html( $created ? wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $created ) : '—' ); ?></td>
					<td><?php echo esc_html( 'manual' === $source ? __( 'Manual', 'spacefast-wordpress' ) : ( 'auto' === $source ? __( 'Auto', 'spacefast-wordpress' ) : __( 'Unknown', 'spacefast-wordpress' ) ) ); ?></td>
					<td><?php echo esc_html( (string) ( $version['fileCount'] ?? '—' ) ); ?></td>
					<td><?php if ( ! empty( $version['isCurrentProduction'] ) ) : ?>
						<strong><?php esc_html_e( 'Live', 'spacefast-wordpress' ); ?></strong>
					<?php elseif ( 'ready' === ( $version['status'] ?? '' ) && self::can_promote() && $scoped ) : ?>
						<?php self::version_form( 'rollback', $id, __( 'Make live', 'spacefast-wordpress' ) ); ?>
					<?php else : ?><?php echo esc_html( (string) ( $version['status'] ?? '' ) ); ?><?php endif; ?></td></tr>
				<?php endforeach; ?></tbody>
			</table>
			<?php endif; ?>
		</div>
		<?php
	}

	private static function version_form( string $action, string $version_id, string $label, string $approval_request = '' ): void {
		$action = 'spacefast_wordpress_' . $action;
		?>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
			<input type="hidden" name="action" value="<?php echo esc_attr( $action ); ?>">
			<input type="hidden" name="version_id" value="<?php echo esc_attr( $version_id ); ?>">
			<?php if ( '' !== $approval_request ) : ?>
				<input type="hidden" name="approval_request" value="<?php echo esc_attr( $approval_request ); ?>">
			<?php endif; ?>
			<?php wp_nonce_field( $action ); ?>
			<button type="submit" class="button"><?php echo esc_html( $label ); ?></button>
		</form>
		<?php
	}

	private static function simply_static_action_link(): string {
		$plugin = 'simply-static/simply-static.php';
		if ( file_exists( WP_PLUGIN_DIR . '/' . $plugin ) ) {
			if ( ! current_user_can( 'activate_plugins' ) ) return esc_html__( 'Ask an administrator to activate it.', 'spacefast-wordpress' );
			$url = wp_nonce_url( self_admin_url( 'plugins.php?action=activate&plugin=' . rawurlencode( $plugin ) ), 'activate-plugin_' . $plugin );
			return '<a href="' . esc_url( $url ) . '">' . esc_html__( 'Activate Simply Static', 'spacefast-wordpress' ) . '</a>';
		}
		if ( ! current_user_can( 'install_plugins' ) ) return esc_html__( 'Ask an administrator to install it.', 'spacefast-wordpress' );
		$url = wp_nonce_url( self_admin_url( 'update.php?action=install-plugin&plugin=simply-static' ), 'install-plugin_simply-static' );
		return '<a href="' . esc_url( $url ) . '">' . esc_html__( 'Install Simply Static', 'spacefast-wordpress' ) . '</a>';
	}

	/** @return array<int,string> */
	private static function preflight_issues(): array {
		$issues = array();
		$parts = wp_parse_url( home_url() );
		if ( ! is_array( $parts ) || 'https' !== strtolower( (string) ( $parts['scheme'] ?? '' ) ) || empty( $parts['host'] ) ) {
			$issues[] = __( 'Use a public HTTPS WordPress address before connecting.', 'spacefast-wordpress' );
		}
		$uploads = wp_upload_dir();
		if ( ! empty( $uploads['error'] ) || empty( $uploads['basedir'] ) || ! is_writable( (string) $uploads['basedir'] ) ) {
			$issues[] = __( 'Make the WordPress uploads directory writable so the static export can be generated.', 'spacefast-wordpress' );
		}
		if ( defined( 'DISABLE_WP_CRON' ) && DISABLE_WP_CRON ) {
			$issues[] = __( 'WP-Cron is disabled. Configure a server cron for wp-cron.php so automatic publishing keeps running.', 'spacefast-wordpress' );
		}
		return $issues;
	}

	private static function action_form( string $action, string $label, string $class ): void {
		?>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
			<input type="hidden" name="action" value="<?php echo esc_attr( $action ); ?>">
			<?php wp_nonce_field( $action ); ?>
			<button type="submit" class="button button-<?php echo esc_attr( $class ); ?>"><?php echo esc_html( $label ); ?></button>
		</form>
		<?php
	}

	private static function oauth_action_form( string $mode, string $label, string $class = 'secondary' ): void {
		?>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
			<input type="hidden" name="action" value="spacefast_wordpress_oauth_start">
			<input type="hidden" name="mode" value="<?php echo esc_attr( $mode ); ?>">
			<?php wp_nonce_field( 'spacefast_wordpress_oauth_start' ); ?>
			<button type="submit" class="button button-<?php echo esc_attr( $class ); ?>"><?php echo esc_html( $label ); ?></button>
		</form>
		<?php
	}
}
