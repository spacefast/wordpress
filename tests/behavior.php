<?php

declare( strict_types=1 );

define( 'ABSPATH', __DIR__ . '/' );
define( 'DAY_IN_SECONDS', 86400 );
define( 'HOUR_IN_SECONDS', 3600 );
define( 'MINUTE_IN_SECONDS', 60 );
define( 'SPACEFAST_WORDPRESS_VERSION', '0.1.0-test' );

$GLOBALS['spacefast_options'] = array();
$GLOBALS['spacefast_cached_options'] = array();
$GLOBALS['spacefast_cache_enabled'] = array();
$GLOBALS['spacefast_scheduled'] = array();
$GLOBALS['spacefast_before_query'] = null;
$GLOBALS['spacefast_post_types'] = array();
$GLOBALS['spacefast_hooks'] = array();
$GLOBALS['spacefast_remote_handler'] = null;

final class WP_Post {
	public string $post_type;
	public string $post_status;

	public function __construct( string $post_type, string $post_status ) {
		$this->post_type   = $post_type;
		$this->post_status = $post_status;
	}
}

function untrailingslashit( string $value ): string {
	return rtrim( $value, "/\\" );
}
function __( string $value ): string {
	return $value;
}
function sanitize_text_field( string $value ): string {
	return trim( strip_tags( $value ) );
}
function get_bloginfo( string $field ): string {
	return 'description' === $field ? 'Demo description' : 'Demo WordPress';
}
function add_action( string $hook, $callback, int $priority = 10, int $accepted_args = 1 ): void {
	$GLOBALS['spacefast_hooks'][ $hook ] = array( $callback, $priority, $accepted_args );
}
function add_filter( string $hook, $callback, int $priority = 10, int $accepted_args = 1 ): void {
	$GLOBALS['spacefast_hooks'][ $hook ] = array( $callback, $priority, $accepted_args );
}
function remove_filter( string $hook, $callback, int $priority = 10 ): void {
	unset( $GLOBALS['spacefast_hooks'][ $hook ] );
}
function remove_action( string $hook, $callback, int $priority = 10 ): void {
	remove_filter( $hook, $callback, $priority );
}
function wp_parse_url( string $value ) {
	return parse_url( $value );
}
function wp_check_filetype( string $path ): array {
	return array(
		'ext' => pathinfo( $path, PATHINFO_EXTENSION ),
		'type' => match ( strtolower( pathinfo( $path, PATHINFO_EXTENSION ) ) ) {
			'html' => 'text/html',
			'js' => 'text/javascript',
			'png' => 'image/png',
			default => false,
		},
	);
}
function sanitize_key( string $value ): string {
	return preg_replace( '/[^a-z0-9_\\-]/', '', strtolower( $value ) ) ?? '';
}
function get_option( string $name, $default = false ) {
	if ( ! empty( $GLOBALS['spacefast_cache_enabled'][ $name ] ) ) {
		if ( array_key_exists( $name, $GLOBALS['spacefast_cached_options'] ) ) {
			return $GLOBALS['spacefast_cached_options'][ $name ];
		}
		$value = $GLOBALS['spacefast_options'][ $name ] ?? $default;
		$GLOBALS['spacefast_cached_options'][ $name ] = $value;
		return $value;
	}
	return $GLOBALS['spacefast_options'][ $name ] ?? $default;
}
function update_option( string $name, $value ): bool {
	if ( ! empty( $GLOBALS['spacefast_blocked_options'][ $name ] ) ) {
		return false;
	}
	if ( ( $GLOBALS['spacefast_options'][ $name ] ?? null ) === $value ) {
		return false;
	}
	$GLOBALS['spacefast_option_writes'][ $name ][] = strlen( serialize( $value ) );
	$GLOBALS['spacefast_options'][ $name ] = $value;
	return true;
}
function add_option( string $name, $value ): bool {
	if ( array_key_exists( $name, $GLOBALS['spacefast_options'] ) ) {
		return false;
	}
	$GLOBALS['spacefast_options'][ $name ] = $value;
	return true;
}
function delete_option( string $name ): bool {
	unset( $GLOBALS['spacefast_options'][ $name ] );
	return true;
}
function wp_clear_scheduled_hook( string $hook ): void {
	unset( $GLOBALS['spacefast_scheduled'][ $hook ] );
}
function wp_next_scheduled( string $hook ) {
	return $GLOBALS['spacefast_scheduled'][ $hook ] ?? false;
}
function wp_schedule_single_event( int $timestamp, string $hook ): bool {
	$GLOBALS['spacefast_scheduled'][ $hook ] = $timestamp;
	return true;
}
function wp_unschedule_event( int $timestamp, string $hook ): bool {
	if ( ( $GLOBALS['spacefast_scheduled'][ $hook ] ?? null ) === $timestamp ) {
		unset( $GLOBALS['spacefast_scheduled'][ $hook ] );
	}
	return true;
}
function maybe_serialize( $value ): string {
	return serialize( $value );
}
function wp_cache_delete( string $name ): void {
	unset( $GLOBALS['spacefast_cached_options'][ $name ] );
}
function wp_json_encode( $value ): string {
	return (string) json_encode( $value, JSON_UNESCAPED_SLASHES );
}
function get_post_type_object( string $post_type ) {
	return $GLOBALS['spacefast_post_types'][ $post_type ] ?? null;
}
function get_post_types( array $args = array(), string $output = 'names' ): array {
	$post_types = array_filter(
		$GLOBALS['spacefast_post_types'],
		static fn( object $post_type ): bool => ! isset( $args['public'] ) || $post_type->public === $args['public']
	);
	return 'objects' === $output ? $post_types : array_keys( $post_types );
}
function get_post_type_archive_link( string $post_type ) {
	return $GLOBALS['spacefast_post_types'][ $post_type ]->archive_link ?? false;
}
function wp_generate_uuid4(): string {
	return '00000000-0000-4000-8000-000000000001';
}
function wp_generate_password( int $length ): string {
	return str_repeat( 'a', $length );
}
function admin_url( string $path = '' ): string {
	return 'https://wp.example.test/wp-admin/' . ltrim( $path, '/' );
}
function add_query_arg( array $args, string $url ): string {
	// WordPress build_query() leaves values unencoded. This matters when a
	// query argument is itself a URL with its own query string.
	$pairs = array();
	foreach ( $args as $key => $value ) {
		$pairs[] = $key . '=' . $value;
	}
	return $url . ( str_contains( $url, '?' ) ? '&' : '?' ) . implode( '&', $pairs );
}
function home_url(): string {
	return 'https://wp.example.test';
}
function get_current_blog_id(): int {
	return 1;
}
function is_wp_error( $value ): bool {
	return $value instanceof Spacefast_Test_Wp_Error;
}
function wp_remote_retrieve_response_code( array $response ): int {
	return (int) $response['response']['code'];
}
function wp_remote_retrieve_body( array $response ): string {
	return (string) $response['body'];
}
function wp_safe_remote_request( string $url, array $args ) {
	$handler = $GLOBALS['spacefast_remote_handler'];
	return is_callable( $handler ) ? $handler( $url, $args ) : new Spacefast_Test_Wp_Error();
}

final class Spacefast_Test_Wp_Error {}
final class Spacefast_Test_Wpdb {
	public string $options = 'wp_options';

	public function prepare( string $sql, ...$args ): array {
		return array( $sql, $args );
	}

	public function query( array $prepared ): int {
		if ( is_callable( $GLOBALS['spacefast_before_query'] ) ) {
			$before = $GLOBALS['spacefast_before_query'];
			$GLOBALS['spacefast_before_query'] = null;
			$before();
		}
		list( $sql, $args ) = $prepared;
		if ( str_starts_with( trim( $sql ), 'UPDATE' ) ) {
			list( $next, $option, $expected ) = $args;
			$current = $GLOBALS['spacefast_options'][ $option ] ?? false;
			if ( maybe_serialize( $current ) !== $expected ) {
				return 0;
			}
			if ( $next === $expected ) {
				return 0;
			}
			$GLOBALS['spacefast_options'][ $option ] = unserialize( $next );
			return 1;
		}
		list( $option, $expected ) = $args;
		$current = $GLOBALS['spacefast_options'][ $option ] ?? false;
		if ( maybe_serialize( $current ) !== $expected ) {
			return 0;
		}
		unset( $GLOBALS['spacefast_options'][ $option ] );
		return 1;
	}
}
$wpdb = new Spacefast_Test_Wpdb();

require_once dirname( __DIR__ ) . '/includes/class-spacefast-sync-state.php';
require_once dirname( __DIR__ ) . '/includes/class-spacefast-settings.php';
require_once dirname( __DIR__ ) . '/includes/class-spacefast-site-settings.php';
require_once dirname( __DIR__ ) . '/includes/class-spacefast-oauth.php';
require_once dirname( __DIR__ ) . '/includes/class-spacefast-client.php';
require_once dirname( __DIR__ ) . '/includes/class-spacefast-static-publisher.php';
require_once dirname( __DIR__ ) . '/includes/class-spacefast-plugin.php';

function check( bool $condition, string $message ): void {
	if ( ! $condition ) {
		throw new RuntimeException( $message );
	}
}

function response( int $status, array $data = array() ): array {
	return array(
		'response' => array( 'code' => $status ),
		'body' => json_encode( array( 'data' => $data ) ),
	);
}

function skip_publish_retry_wait(): void {
	$state = get_option( Spacefast_Static_Publisher::OPTION, array() );
	$state['retry_at'] = 0;
	update_option( Spacefast_Static_Publisher::OPTION, $state );
}

function paginated_response( array $data, ?string $next_cursor = null ): array {
	return array(
		'response' => array( 'code' => 200 ),
		'body' => json_encode(
			array(
				'data' => $data,
				'pagination' => array(
					'nextCursor' => $next_cursor,
					'hasMore' => null !== $next_cursor,
				),
			)
		),
	);
}

function raw_response( int $status, array $data = array() ): array {
	return array(
		'response' => array( 'code' => $status ),
		'body' => json_encode( $data ),
	);
}

Spacefast_Plugin::boot();
check( isset( $GLOBALS['spacefast_hooks']['update_option_home'] ), 'changing the WordPress Site Address queues settings sync' );

check(
	array( 'teams:read', 'spaces:read', 'spaces:write', 'spaces:publish', 'offline_access' ) === Spacefast_OAuth::scopes( Spacefast_Settings::MODE_STATIC ),
	'static OAuth asks for Team discovery, Space creation and discovery, publishing, and refresh access'
);
check(
	array( 'teams:read', 'spaces:read', 'spaces:write', 'publish:write', 'offline_access' ) === Spacefast_OAuth::scopes( Spacefast_Settings::MODE_HEADLESS ),
	'headless OAuth requests publish:write and Space management scopes'
);
Spacefast_Settings::merge( array( 'scope' => 'teams:read spaces:read spaces:publish offline_access' ) );
check( ! Spacefast_OAuth::has_scope( 'spaces:write' ), 'upgraded static authorization does not imply Space management access' );
Spacefast_Settings::merge( array( 'scope' => 'teams:read spaces:read spaces:write spaces:publish offline_access' ) );
check( Spacefast_OAuth::has_scope( 'spaces:write' ), 'recognizes granted Space management access' );
check(
	strlen( Spacefast_OAuth::pkce_challenge( str_repeat( 'v', 64 ) ) ) === 43,
	'PKCE challenge uses an unpadded SHA-256 base64url value'
);

$oauth_requests = array();
$oauth_transport = static function ( string $url, array $args ) use ( &$oauth_requests ): array {
	$oauth_requests[] = array( $url, $args );
	if ( str_ends_with( $url, '/oauth2/register' ) ) {
		return raw_response( 201, array( 'client_id' => 'client_wordpress' ) );
	}
	if ( str_ends_with( $url, '/oauth2/token' ) ) {
		return raw_response(
			200,
			array(
				'access_token' => 'oauth_access',
				'refresh_token' => 'oauth_refresh',
				'expires_in' => 900,
				'scope' => 'teams:read spaces:read spaces:write publish:write offline_access',
			)
		);
	}
	if ( str_contains( $url, '/v1/teams' ) ) {
		return paginated_response( array( array( 'id' => 'team_demo', 'name' => 'Demo Team', 'slug' => 'demo-team' ) ) );
	}
	if ( str_contains( $url, 'cursor=space%20cursor%2F2' ) ) {
		return paginated_response(
			array(
				array(
					'id' => 'spc_second',
					'teamId' => 'team_demo',
					'teamSlug' => 'demo-team',
					'slug' => 'second-space',
					'title' => 'Second Space',
					'liveUrl' => 'https://second.spacefast.site',
				),
			)
		);
	}
	return paginated_response(
		array(
			array(
				'id' => 'spc_demo',
				'teamId' => 'team_demo',
				'teamSlug' => 'demo-team',
				'slug' => 'demo-space',
				'title' => 'Demo Space',
				'liveUrl' => 'https://demo.spacefast.site',
			),
		),
		'space cursor/2'
	);
};
$oauth = new Spacefast_OAuth( $oauth_transport );
$authorization = $oauth->begin( Spacefast_Settings::MODE_HEADLESS );
check( true === $authorization['ok'], 'dynamic client registration starts OAuth' );
$registration_body = json_decode( $oauth_requests[0][1]['body'], true );
check( 'none' === $registration_body['token_endpoint_auth_method'], 'registers a public PKCE client' );
check( 'Spacefast for WordPress (wp.example.test)' === $registration_body['client_name'], 'identifies this WordPress installation in Connected Apps' );
check(
	array( Spacefast_Settings::api_url() . '/v1' ) === $registration_body['resources'],
	'binds tokens to the Spacefast API resource'
);
check( str_contains( (string) $authorization['url'], 'code_challenge_method=S256' ), 'authorization uses PKCE S256' );
$authorization_query = array();
parse_str( (string) parse_url( (string) $authorization['url'], PHP_URL_QUERY ), $authorization_query );
check(
	Spacefast_OAuth::callback_url() === ( $authorization_query['redirect_uri'] ?? '' ),
	'authorization preserves the complete query-bearing WordPress callback URI'
);
$pending = get_option( Spacefast_OAuth::PENDING_OPTION );
$finished = $oauth->finish( 'authorization-code', (string) $pending['state'] );
check( true === $finished['ok'], 'valid callback exchanges its code and loads Team-scoped choices' );
check( 'oauth_refresh' === Spacefast_Settings::get()['refresh_token'], 'stores the rotating refresh token' );
check( 2 === count( get_option( Spacefast_OAuth::CHOICES_OPTION )['spaces'] ), 'loads every paginated Space choice into WordPress' );
check(
	str_contains( implode( ' ', array_column( $oauth_requests, 0 ) ), 'cursor=space%20cursor%2F2' ),
	'encodes and follows the opaque Space cursor'
);
check( ! Spacefast_Settings::configured(), 'authorization alone is not presented as Connected' );

$create_requests = array();
$creating_client = new Spacefast_Client(
	static function ( string $url, array $args ) use ( &$create_requests ): array {
		$create_requests[] = array( $url, $args );
		return response(
			201,
			array(
				'space' => array(
					'id' => 'spc_created',
					'teamId' => 'team_demo',
					'slug' => 'spacefast-launchpad',
					'title' => 'Spacefast Launchpad',
					'liveUrl' => 'https://spacefast-launchpad.view.fast',
				),
			)
		);
	}
);
$created_space = $creating_client->create_space( 'team_demo', 'Spacefast Launchpad', 'wordpress-space-operation' );
check( true === $created_space['ok'], 'creates a Space with the authorized OAuth token' );
check( '/v1/spaces' === parse_url( $create_requests[0][0], PHP_URL_PATH ), 'uses the canonical Space creation endpoint' );
check( 'wordpress-space-operation' === $create_requests[0][1]['headers']['Idempotency-Key'], 'makes Space creation safe to retry' );
check(
	array( 'teamId' => 'team_demo', 'title' => 'Spacefast Launchpad' ) === json_decode( $create_requests[0][1]['body'], true ),
	'creates the Space in the authorized Team with the WordPress site name'
);
$valid_space_creation_identity = new ReflectionMethod( Spacefast_Plugin::class, 'valid_space_creation_identity' );
check(
	true === $valid_space_creation_identity->invoke( null, 'A7bc9DeF2gHi3JkLmN4pQrStUvWxYz01', 'Spacefast Launchpad' ),
	'accepts the opaque Team identifiers returned by Spacefast when creating a Space'
);
check(
	false === $valid_space_creation_identity->invoke( null, '', 'Spacefast Launchpad' ),
	'rejects Space creation when the authorized Team is missing'
);
$choices_before_creation = get_option( Spacefast_OAuth::CHOICES_OPTION );
Spacefast_OAuth::remember_space_choice( $created_space['data']['space'] );
Spacefast_OAuth::remember_space_choice( $created_space['data']['space'] );
$remembered_choices = get_option( Spacefast_OAuth::CHOICES_OPTION );
check( count( $choices_before_creation['spaces'] ) + 1 === count( $remembered_choices['spaces'] ), 'keeps a created Space selectable without adding duplicates' );
check( 'spc_created' === end( $remembered_choices['spaces'] )['id'], 'persists the created Space receipt before connection verification' );

$reauthorization = $oauth->begin( Spacefast_Settings::MODE_HEADLESS );
$reauthorization_pending = get_option( Spacefast_OAuth::PENDING_OPTION );
$reauthorized = $oauth->finish( 'replacement-code', (string) $reauthorization_pending['state'] );
check( true === $reauthorized['ok'], 'reauthorization replaces a connection only after the callback succeeds' );
check(
	2 === count( array_filter( $oauth_requests, static fn( array $request ): bool => str_ends_with( $request[0], '/oauth2/revoke' ) ) ),
	'reauthorization revokes the replaced refresh and access tokens'
);

Spacefast_Settings::merge( array( 'expires_at' => 1 ) );
$refresh_requests = array();
$refreshing_oauth = new Spacefast_OAuth(
	static function ( string $url, array $args ) use ( &$refresh_requests ): array {
		$refresh_requests[] = array( $url, $args );
		return raw_response(
			200,
			array(
				'access_token' => 'rotated_access',
				'refresh_token' => 'rotated_refresh',
				'expires_in' => 900,
			)
		);
	}
);
check( 'rotated_access' === $refreshing_oauth->access_token(), 'refreshes before an access token expires' );
check( 'rotated_refresh' === Spacefast_Settings::get()['refresh_token'], 'persists refresh-token rotation' );
$revoke_requests = array();
( new Spacefast_OAuth(
	static function ( string $url, array $args ) use ( &$revoke_requests ): array {
		$revoke_requests[] = array( $url, $args );
		return raw_response( 200 );
	}
) )->revoke();
check( 2 === count( $revoke_requests ), 'disconnect can revoke refresh and access tokens remotely' );

$connection = array(
	'mode' => Spacefast_Settings::MODE_HEADLESS,
	'client_id' => 'client_wordpress',
	'access_token' => 'access_secret',
	'refresh_token' => 'refresh_secret',
	'expires_at' => time() + 3600,
	'scope' => 'teams:read spaces:read spaces:write publish:write offline_access',
	'team_id' => 'team_demo',
	'team_name' => 'Demo Team',
	'team_slug' => 'demo-team',
	'space_id' => 'spc_demo',
	'space_name' => 'Demo Space',
	'space_slug' => 'demo-space',
	'live_url' => 'https://demo.spacefast.site',
	'verified_at' => time(),
);
Spacefast_Settings::merge( $connection );
$resume_authorization = $oauth->begin( Spacefast_Settings::MODE_HEADLESS );
check( true === $resume_authorization['ok'], 'connected installations can reauthorize in place' );
$resume_pending = get_option( Spacefast_OAuth::PENDING_OPTION );
$resumed = $oauth->finish( 'resume-code', (string) $resume_pending['state'] );
check( true === ( $resumed['resumed'] ?? false ), 'reauthorization resumes the existing accessible Space' );
check( 'spc_demo' === Spacefast_Settings::get()['space_id'], 'reauthorization does not force another Space selection' );

Spacefast_Settings::merge(
	array_merge(
		$connection,
		array( 'scope' => 'teams:read spaces:read publish:write offline_access' )
	)
);
Spacefast_Sync_State::save(
	array_merge(
		Spacefast_Sync_State::defaults(),
		array(
			'desired' => 8,
			'delivered' => 8,
			'last_status' => 'building',
			'last_build_id' => 'bld_previous_space',
		)
	)
);
$connection_requests = array();
$GLOBALS['spacefast_remote_handler'] = static function ( string $url, array $args ) use ( &$connection_requests ): array {
	$connection_requests[] = array( $url, $args );
	if ( 'POST' === $args['method'] && str_ends_with( $url, '/builds' ) ) {
		return response( 201, array( 'build' => array( 'id' => 'bld_new_space', 'status' => 'queued' ) ) );
	}
	if ( 'GET' === $args['method'] && str_ends_with( $url, '/source/connection' ) ) {
		return response( 200, array( 'id' => 'rpc_new_space', 'providerAccessStatus' => 'active' ) );
	}
	return response( 200, array( 'ready' => true ) );
};
$change_recorded = new ReflectionProperty( Spacefast_Plugin::class, 'change_recorded' );
$change_recorded->setValue( null, false );
$connect_space = new ReflectionMethod( Spacefast_Plugin::class, 'connect_space' );
$connected_new_space = $connect_space->invoke(
	null,
	array(
		'id' => 'spc_new',
		'teamId' => 'team_demo',
		'title' => 'New Space',
		'slug' => 'new-space',
		'liveUrl' => 'https://new.spacefast.site',
	),
	array( 'id' => 'team_demo', 'name' => 'Demo Team', 'slug' => 'demo-team' )
);
check( true === $connected_new_space['ok'], 'an upgraded token can select a Space before settings reauthorization' );
$new_space_state = Spacefast_Sync_State::get();
check( 'bld_new_space' === $new_space_state['last_build_id'], 'a new Space starts its own first build instead of polling the previous Space' );
check( 1 === $new_space_state['desired'], 'switching Spaces resets the previous delivery generation' );
check(
	! str_contains( implode( ' ', array_column( $connection_requests, 0 ) ), 'bld_previous_space' ),
	'switching Spaces discards the previous active build receipt'
);
check( true === $new_space_state['settings_pending'], 'settings remain queued until the upgraded token is reauthorized' );

Spacefast_Settings::merge( $connection );
$GLOBALS['spacefast_remote_handler'] = null;
Spacefast_Sync_State::save( Spacefast_Sync_State::defaults() );

$state = Spacefast_Sync_State::record_change(
	Spacefast_Sync_State::defaults(),
	'Post Published',
	'event-one'
);
$state = Spacefast_Sync_State::record_change( $state, 'taxonomy', 'event-two' );
check( 2 === $state['desired'], 'increments desired generation' );
check( 'event-two' === $state['event_id'], 'keeps latest stable event id' );
check( array( 'postpublished', 'taxonomy' ) === $state['reasons'], 'coalesces reasons' );
check( 0 < $state['last_change_at'], 'records when the latest public content change happened' );
$state['desired'] = 3;
$ack = Spacefast_Sync_State::acknowledge( $state, 2, 'bld_test' );
check( 2 === $ack['delivered'], 'acknowledges only observed generation' );
check( 'building' === $ack['last_status'], 'keeps the active build visible until it reaches a terminal state' );
$terminal = Spacefast_Sync_State::acknowledge_build_terminal( $ack, 'succeeded' );
check( 'pending' === $terminal['last_status'], 'queues one successor when an edit arrived during the build' );
check( '' === $terminal['last_build_id'], 'terminal builds clear their active polling receipt' );
check( 60 === Spacefast_Sync_State::retry_delay( 1 ), 'starts bounded backoff' );
check( DAY_IN_SECONDS === Spacefast_Sync_State::retry_delay( 99 ), 'caps backoff' );

Spacefast_Sync_State::save(
	array_merge(
		Spacefast_Sync_State::defaults(),
		array(
			'desired' => 1,
			'event_id' => 'event-one',
		)
	)
);
$GLOBALS['spacefast_before_query'] = static function (): void {
	$current = $GLOBALS['spacefast_options'][ Spacefast_Sync_State::OPTION ];
	$current['desired'] = 2;
	$current['event_id'] = 'event-two';
	$GLOBALS['spacefast_options'][ Spacefast_Sync_State::OPTION ] = $current;
};
$GLOBALS['spacefast_cache_enabled'][ Spacefast_Sync_State::OPTION ] = true;
$GLOBALS['spacefast_cached_options'][ Spacefast_Sync_State::OPTION ] = Spacefast_Sync_State::get();
$cas_ack = Spacefast_Sync_State::mutate(
	static fn( array $current ): array => Spacefast_Sync_State::acknowledge(
		$current,
		1,
		'bld_first'
	)
);
check( 2 === $cas_ack['desired'], 'CAS preserves a concurrent content generation' );
check( 1 === $cas_ack['delivered'], 'CAS acknowledges only the delivered generation' );
check( 'event-two' === $cas_ack['event_id'], 'CAS preserves the successor event id' );
check( 'building' === $cas_ack['last_status'], 'CAS keeps the accepted build active while preserving its successor' );
unset( $GLOBALS['spacefast_cache_enabled'][ Spacefast_Sync_State::OPTION ] );
unset( $GLOBALS['spacefast_cached_options'][ Spacefast_Sync_State::OPTION ] );
$unchanged_state = Spacefast_Sync_State::mutate( static fn( array $current ): array => $current );
check( $cas_ack === $unchanged_state, 'an unchanged journal transition succeeds without becoming a false CAS conflict' );

$invalid_response = new Spacefast_Client(
	static fn(): array => array(
		'response' => array( 'code' => 200 ),
		'body' => '{"data":{"config":',
	)
);
$invalid_space = $invalid_response->get_space();
check( ! $invalid_space['ok'], 'a truncated successful Space response is never patched as empty config' );
check( 'invalid_response_body' === $invalid_space['code'], 'truncated JSON has a stable retryable error' );

$large_response = new Spacefast_Client(
	static function ( string $url, array $args ): array {
		unset( $url );
		$body = json_encode( array( 'data' => array( 'receipt' => str_repeat( 'x', 2 * 1024 * 1024 ) ) ) );
		$limit = (int) ( $args['limit_response_size'] ?? 0 );
		return array(
			'response' => array( 'code' => 200 ),
			'body' => substr( (string) $body, 0, $limit ),
		);
	}
);
$large_space = $large_response->get_space();
check( true === $large_space['ok'], 'large upload-instruction responses remain complete JSON' );
check(
	2 * 1024 * 1024 === strlen( (string) ( $large_space['data']['receipt'] ?? '' ) ),
	'keeps the complete large upload receipt available to the publisher'
);

$poll_build = new ReflectionMethod( Spacefast_Plugin::class, 'poll_headless_build' );
$GLOBALS['spacefast_scheduled'] = array();
$failed_build_state = array_merge(
	Spacefast_Sync_State::defaults(),
	array(
		'desired' => 2,
		'delivered' => 1,
		'event_id' => 'event-successor',
		'last_status' => 'building',
		'last_build_id' => 'bld_failed',
		'last_change_at' => time() - 120,
	)
);
Spacefast_Sync_State::save( $failed_build_state );
$GLOBALS['spacefast_remote_handler'] = static fn(): array => response(
	200,
	array( 'id' => 'bld_failed', 'status' => 'failed', 'diagnostics' => array() )
);
$poll_build->invoke( null, $failed_build_state );
check( 'blocked' === Spacefast_Sync_State::get()['last_status'], 'a failed build keeps its safe failure state visible' );
check( false !== wp_next_scheduled( Spacefast_Sync_State::HOOK ), 'a content change queued during a failed build schedules one successor' );

$GLOBALS['spacefast_scheduled'] = array();
$unknown_build_state = array_merge(
	Spacefast_Sync_State::defaults(),
	array(
		'desired' => 1,
		'delivered' => 1,
		'last_status' => 'building',
		'last_build_id' => 'bld_unknown',
	)
);
Spacefast_Sync_State::save( $unknown_build_state );
$GLOBALS['spacefast_remote_handler'] = static fn(): array => response(
	200,
	array( 'id' => 'bld_unknown', 'status' => 'observing' )
);
$poll_build->invoke( null, $unknown_build_state );
check( 'building' === Spacefast_Sync_State::get()['last_status'], 'an unknown build status does not become a false failure' );
check( false !== wp_next_scheduled( Spacefast_Sync_State::HOOK ), 'an unknown build status is polled again' );
$GLOBALS['spacefast_remote_handler'] = null;

$mapping = Spacefast_Site_Settings::patch(
	array(
		'title' => 'Old title',
		'noindex' => false,
		'settingsDigest' => str_repeat( 'a', 64 ),
		'config' => array(
			'cleanUrls' => true,
			'dataSources' => array(
				'catalog' => array( 'kind' => 'wordpress', 'url' => 'https://catalog.example.test' ),
			),
		),
	),
	array( 'sync_title' => true, 'sync_visibility' => true, 'sync_source' => true ),
	array(
		'title' => 'New WordPress title',
		'description' => 'A synced description.',
		'noindex' => true,
		'source_url' => 'https://wp.example.test',
	),
	Spacefast_Settings::MODE_HEADLESS
);
check( true === $mapping['config']['cleanUrls'], 'settings sync preserves unrelated Space config' );
check( isset( $mapping['config']['dataSources']['catalog'] ), 'settings sync preserves unrelated data sources' );
check( ! isset( $mapping['config']['dataSources']['wordpress'] ), 'settings sync does not write retired WordPress data sources' );
check( ! isset( $mapping['config']['defaultDataSource'] ), 'settings sync does not write retired defaultDataSource' );
check( true === $mapping['noindex'], 'settings sync mirrors WordPress search visibility' );
check( str_repeat( 'a', 64 ) === $mapping['baseSettingsDigest'], 'settings sync uses the current compare-and-swap base' );

$settings_sync_requests = array();
$GLOBALS['spacefast_remote_handler'] = static function ( string $url, array $args ) use ( &$settings_sync_requests ): array {
	$settings_sync_requests[] = array( $url, $args );
	if ( 'GET' === $args['method'] && str_ends_with( $url, '/spaces/spc_demo' ) ) {
		return response( 200, array( 'id' => 'spc_demo', 'title' => 'Old', 'config' => array(), 'settingsDigest' => str_repeat( 'b', 64 ) ) );
	}
	if ( 'PATCH' === $args['method'] && str_ends_with( $url, '/spaces/spc_demo' ) ) {
		return response( 200, array( 'id' => 'spc_demo', 'title' => 'Demo Blog', 'liveUrl' => 'https://demo.spacefast.site' ) );
	}
	if ( 'PUT' === $args['method'] && str_ends_with( $url, '/spaces/spc_demo/variables/WORDPRESS_URL' ) ) {
		return response( 200, array( 'name' => 'WORDPRESS_URL', 'value' => 'https://wp.example.test', 'secret' => false ) );
	}
	return response( 404, array( 'code' => 'not_found' ) );
};
$sync_space_settings = new ReflectionMethod( Spacefast_Plugin::class, 'sync_space_settings' );
$sync_settings_result = $sync_space_settings->invoke( null );
check( true === $sync_settings_result['ok'], 'headless settings sync succeeds without writing retired dataSources' );
check(
	3 === count( $settings_sync_requests )
		&& 'PUT' === $settings_sync_requests[2][1]['method']
		&& str_ends_with( $settings_sync_requests[2][0], '/spaces/spc_demo/variables/WORDPRESS_URL' ),
	'headless settings sync writes WORDPRESS_URL as a Space variable'
);
$wp_url_var = json_decode( $settings_sync_requests[2][1]['body'], true );
check(
	array( 'value' => 'https://wp.example.test', 'secret' => false ) === $wp_url_var,
	'WORDPRESS_URL variable is synced as a non-secret Space variable'
);
Spacefast_Sync_State::save(
	array_merge(
		Spacefast_Sync_State::defaults(),
		array(
			'desired' => 2,
			'delivered' => 2,
			'settings_pending' => true,
			'last_status' => 'building',
			'last_build_id' => 'bld_inflight',
		)
	)
);
$GLOBALS['spacefast_scheduled'] = array();
$GLOBALS['spacefast_remote_handler'] = static function ( string $url, array $args ): array {
	if ( 'GET' === $args['method'] && str_ends_with( $url, '/spaces/spc_demo' ) ) {
		return response( 200, array( 'id' => 'spc_demo', 'title' => 'Old', 'config' => array(), 'settingsDigest' => str_repeat( 'c', 64 ) ) );
	}
	if ( 'PATCH' === $args['method'] && str_ends_with( $url, '/spaces/spc_demo' ) ) {
		return response( 200, array( 'id' => 'spc_demo', 'title' => 'Demo Blog', 'liveUrl' => 'https://demo.spacefast.site' ) );
	}
	if ( 'PUT' === $args['method'] && str_ends_with( $url, '/spaces/spc_demo/variables/WORDPRESS_URL' ) ) {
		return response( 503, array( 'code' => 'service_unavailable', 'detail' => 'Temporary variable outage.' ) );
	}
	return response( 404, array( 'code' => 'not_found' ) );
};
Spacefast_Plugin::deliver();
$inflight_state = Spacefast_Sync_State::get();
check(
	'building' === $inflight_state['last_status'] && 'bld_inflight' === $inflight_state['last_build_id'],
	'a settings-sync failure during an active headless build preserves build tracking'
);
check(
	false !== wp_next_scheduled( Spacefast_Sync_State::HOOK ),
	'a settings-sync failure during an active headless build stays scheduled for polling and retry'
);
$GLOBALS['spacefast_remote_handler'] = null;

Spacefast_Sync_State::save( Spacefast_Sync_State::defaults() );
check(
	Spacefast_Sync_State::claim_lock( 'spacefast_test_lock', 'owner-a', 100 ),
	'first worker claims lock'
);
check(
	! Spacefast_Sync_State::claim_lock( 'spacefast_test_lock', 'owner-b', 101 ),
	'second worker cannot steal live lock'
);
Spacefast_Sync_State::release_lock( 'spacefast_test_lock', 'owner-b' );
check(
	'owner-a' === get_option( 'spacefast_test_lock' )['owner'],
	'non-owner cannot release lock'
);
Spacefast_Sync_State::release_lock( 'spacefast_test_lock', 'owner-a' );
check( false === get_option( 'spacefast_test_lock', false ), 'owner releases lock' );

$debounce = new ReflectionMethod( Spacefast_Plugin::class, 'schedule_after_change' );
$changed_at = time();
$GLOBALS['spacefast_scheduled'][ Spacefast_Sync_State::HOOK ] = $changed_at + 10;
$debounce->invoke( null, $changed_at );
check(
	$changed_at + MINUTE_IN_SECONDS === $GLOBALS['spacefast_scheduled'][ Spacefast_Sync_State::HOOK ],
	'public content waits for a 60-second quiet window'
);
$later_change = $changed_at + 20;
$debounce->invoke( null, $later_change );
check(
	$later_change + MINUTE_IN_SECONDS === $GLOBALS['spacefast_scheduled'][ Spacefast_Sync_State::HOOK ],
	'a later content change restarts the quiet window'
);

Spacefast_Sync_State::save(
	array_merge(
		Spacefast_Sync_State::defaults(),
		array(
			'desired' => 3,
			'delivered' => 2,
			'event_id' => 'event-reactivate',
		)
	)
);
Spacefast_Plugin::deactivate();
check(
	false === wp_next_scheduled( Spacefast_Sync_State::HOOK ),
	'deactivation clears the worker'
);
Spacefast_Plugin::activate();
check(
	false !== wp_next_scheduled( Spacefast_Sync_State::HOOK ),
	'reactivation recovers pending work'
);

$GLOBALS['spacefast_scheduled'] = array();
Spacefast_Sync_State::save(
	array_merge(
		Spacefast_Sync_State::defaults(),
		array(
			'desired' => 1,
			'delivered' => 1,
			'last_status' => 'building',
			'last_build_id' => 'bld_reactivate',
		)
	)
);
Spacefast_Plugin::activate();
check( false !== wp_next_scheduled( Spacefast_Sync_State::HOOK ), 'reactivation resumes terminal polling for an accepted build' );

Spacefast_Settings::disconnect();
Spacefast_Settings::merge( $connection );
$reconnected = Spacefast_Sync_State::mutate(
	static fn( array $current ): array => Spacefast_Sync_State::record_change(
		$current,
		'manual',
		'event-reconnected'
	)
);
check( 1 === $reconnected['desired'], 'reconnect restores durable sync state' );

$GLOBALS['spacefast_post_types']['internal'] = (object) array(
	'public'       => false,
	'show_in_rest' => false,
);
$GLOBALS['spacefast_post_types']['post']     = (object) array(
	'public'       => true,
	'show_in_rest' => true,
);
$GLOBALS['spacefast_post_types']['legacy_public'] = (object) array(
	'public'       => true,
	'show_in_rest' => false,
);
$before_delete = Spacefast_Sync_State::get();
Spacefast_Plugin::post_deleted( 1, new WP_Post( 'internal', 'publish' ) );
check(
	$before_delete['desired'] === Spacefast_Sync_State::get()['desired'],
	'ignores deletion of non-public post types'
);
$change_recorded = new ReflectionProperty( Spacefast_Plugin::class, 'change_recorded' );
$change_recorded->setValue( null, false );
Spacefast_Plugin::post_deleted( 2, new WP_Post( 'post', 'publish' ) );
check(
	$before_delete['desired'] + 1 === Spacefast_Sync_State::get()['desired'],
	'rebuilds after deleting a public REST-visible post'
);
$headless_generation = Spacefast_Sync_State::get()['desired'];
$change_recorded->setValue( null, false );
Spacefast_Plugin::post_deleted( 3, new WP_Post( 'legacy_public', 'publish' ) );
check(
	$headless_generation === Spacefast_Sync_State::get()['desired'],
	'headless mode ignores public content unavailable through the REST API'
);
Spacefast_Settings::merge( array( 'mode' => Spacefast_Settings::MODE_STATIC ) );
$change_recorded->setValue( null, false );
Spacefast_Plugin::post_deleted( 4, new WP_Post( 'legacy_public', 'publish' ) );
check(
	$headless_generation + 1 === Spacefast_Sync_State::get()['desired'],
	'static mode republishes public content even when it is not REST-visible'
);

Spacefast_Settings::merge( $connection );
$requests = array();
$transport = static function ( string $url, array $args ) use ( &$requests ) {
	$requests[] = array( $url, $args );
	if ( 'GET' === $args['method'] ) {
		return response( 200, array( 'id' => 'rpc_demo', 'providerAccessStatus' => 'active' ) );
	}
	return response( 201, array( 'build' => array( 'id' => 'bld_demo' ) ) );
};
$result = ( new Spacefast_Client( $transport ) )->trigger_build( 'wp-event-123' );
check( true === $result['ok'], 'healthy connection triggers a build' );
check( 2 === count( $requests ), 'verifies the repository connection before the build' );
check(
	str_ends_with( $requests[0][0], '/source/connection' ),
	'checks the Space source connection before triggering a build'
);
$build_request = $requests[1][1];
check(
	'wp-event-123' === $build_request['headers']['Idempotency-Key'],
	'reuses the stable event as idempotency key'
);
$build_body = json_decode( $build_request['body'], true );
check(
	array( 'kind' => 'repository', 'repositoryConnectionId' => 'rpc_demo' ) === ( $build_body['input'] ?? null ),
	'triggers a repository build using the Space source connection'
);
check(
	array( 'channel' => 'live' ) === ( $build_body['target'] ?? null ),
	'promotes headless repository builds to the live channel'
);
check(
	str_ends_with( $requests[1][0], '/builds' ),
	'uses the current Spacefast build endpoint'
);
check(
	'Bearer access_secret' === $build_request['headers']['Authorization'],
	'authenticates with the current OAuth access token'
);

$missing_repo = new Spacefast_Client(
	static fn(): array => array(
		'response' => array( 'code' => 404 ),
		'body' => json_encode(
			array(
				'type' => 'https://spacefast.com/docs/errors/not_found',
				'title' => 'Not found',
				'status' => 404,
				'detail' => 'Repository connection not found.',
				'code' => 'not_found',
			)
		),
	)
);
$missing_repo_result = $missing_repo->health();
check(
	false === $missing_repo_result['ok'] && str_contains( $missing_repo_result['message'], 'Connect a Git repository' ),
	'reports a clear message when no repository is connected'
);
check( false === $missing_repo_result['retryable'], 'does not hot-loop missing repository configuration errors' );

$revoked_repo = new Spacefast_Client(
	static fn(): array => response( 200, array( 'id' => 'rpc_demo', 'providerAccessStatus' => 'revoked' ) )
);
$revoked_repo_result = $revoked_repo->health();
check(
	'repository_access_revoked' === $revoked_repo_result['code'] && false === $revoked_repo_result['retryable'],
	'blocks builds when repository provider access is revoked'
);

$network = new Spacefast_Client( static fn(): Spacefast_Test_Wp_Error => new Spacefast_Test_Wp_Error() );
$network_result = $network->health();
check( true === $network_result['retryable'], 'retries transport failures' );

$invalid_receipt_requests = 0;
$invalid_receipt = new Spacefast_Client(
	static function ( string $url ) use ( &$invalid_receipt_requests ): array {
		++$invalid_receipt_requests;
		return 1 === $invalid_receipt_requests
			? response( 200, array( 'id' => 'rpc_demo', 'providerAccessStatus' => 'active' ) )
			: response( 204 );
	}
);
$invalid_receipt_result = $invalid_receipt->trigger_build( 'wp-event-invalid' );
check( false === $invalid_receipt_result['ok'], 'rejects an empty success response' );
check( true === $invalid_receipt_result['retryable'], 'retries invalid build receipts' );

Spacefast_Settings::merge(
	array(
		'mode' => Spacefast_Settings::MODE_STATIC,
		'scope' => 'teams:read spaces:read spaces:publish offline_access',
		'verified_at' => time(),
	)
);
check( 'static' === Spacefast_Settings::mode(), 'stores the selected static publishing mode' );
check(
	array( 'setup', 'fetch_urls', 'spacefast_publish', 'wrapup' ) === Spacefast_Plugin::simply_static_tasks(
		array( 'setup', 'fetch_urls', 'wrapup' ),
		'zip'
	),
	'publishes after export delivery and before cleanup'
);
$GLOBALS['spacefast_post_types']['case_study'] = (object) array(
	'public' => true,
	'has_archive' => 'case-studies',
	'archive_link' => 'https://wp.example.test/case-studies/',
);
$GLOBALS['spacefast_post_types']['private_story'] = (object) array(
	'public' => false,
	'has_archive' => 'private-stories',
	'archive_link' => 'https://wp.example.test/private-stories/',
);
check(
	array( 'https://wp.example.test/manual/', 'https://wp.example.test/case-studies/' )
		=== Spacefast_Plugin::simply_static_archive_urls(
			array( 'https://wp.example.test/manual/', 'https://wp.example.test/case-studies/' )
		),
	'includes public custom post archives once in static exports'
);
$GLOBALS['spacefast_options']['simply-static'] = array(
	'post_types' => array( 'post' ),
	'post_types_configured' => true,
);
check(
	array( 'https://wp.example.test/manual/' )
		=== Spacefast_Plugin::simply_static_archive_urls( array( 'https://wp.example.test/manual/' ) ),
	'respects the Simply Static post type selection for archives'
);
unset( $GLOBALS['spacefast_options']['simply-static'] );

$archive = sys_get_temp_dir() . '/spacefast-wordpress-static-' . uniqid();
mkdir( $archive );
mkdir( $archive . '/assets' );
file_put_contents( $archive . '/index.html', '<h1>Spacefast</h1>' );
file_put_contents( $archive . '/assets/app.js', 'console.log("spacefast")' );
$manifest = Spacefast_Static_Publisher::manifest( $archive );
check(
	array( 'assets/app.js', 'index.html' ) === array_column( $manifest, 'path' ),
	'builds a sorted snapshot manifest without injecting sf.jsonc'
);
check(
	! file_exists( $archive . '/sf.jsonc' ),
	'does not write a synthetic sf.jsonc that would override Space access'
);
check(
	hash_file( 'sha256', $archive . '/index.html' ) === $manifest[1]['sha256'],
	'hashes the generated bytes instead of trusting exporter metadata'
);
check( 'text/javascript' === $manifest[0]['contentType'], 'declares generated asset media types in the publish manifest' );
$custom_archive = sys_get_temp_dir() . '/spacefast-wordpress-custom-config-' . uniqid();
mkdir( $custom_archive );
file_put_contents( $custom_archive . '/index.html', '<h1>Custom</h1>' );
file_put_contents( $custom_archive . '/sf.jsonc', '{"access":{"public":["/docs/**"]}}' );
$custom_manifest = Spacefast_Static_Publisher::manifest( $custom_archive );
check(
	'{"access":{"public":["/docs/**"]}}' === file_get_contents( $custom_archive . '/sf.jsonc' ),
	'preserves an explicit Spacefast access configuration'
);
check(
	'application/json' === $custom_manifest[1]['contentType'],
	'declares an explicit Spacefast config as JSON'
);
check( 'image/png' === Spacefast_Client::content_type_for_file( '/tmp/preview.png' ), 'sends binary uploads with their media type' );
check(
	'application/octet-stream' === Spacefast_Client::content_type_for_file( '/tmp/unknown.custom' ),
	'uses a safe binary media type when WordPress does not recognize the extension'
);

$static_requests = array();
$static_client = new Spacefast_Client(
	static function ( string $url, array $args ) use ( &$static_requests ): array {
		$static_requests[] = array( $url, $args );
		if ( 'GET' === $args['method'] && str_ends_with( $url, '/share' ) ) {
			return response(
				200,
				array(
					'general' => array(
						'level' => 'private',
						'public' => array( 'on' => false, 'id' => null ),
						'publicRules' => array(),
					),
				)
			);
		}
		if ( 'GET' === $args['method'] ) {
			return response(
				200,
				array(
					'id' => 'ver_static',
					'status' => 'ready',
					'isCurrentProduction' => true,
				)
			);
		}
		if ( str_contains( $url, '/uploads/refresh' ) ) {
			// The completion check after the last page finds nothing missing.
			if ( count( array_filter( $static_requests, static fn ( array $request ): bool => str_contains( $request[0], '/uploads/refresh' ) ) ) > 1 ) {
				return response( 200, array( 'upload' => null ) );
			}
			return response(
				200,
				array(
					'upload' => array(
						'id' => 'upl_static',
						'mode' => 'dist',
						'expiresAt' => '2030-01-01T00:00:00.000Z',
					'summary' => array( 'upload' => 1, 'reused' => 1, 'ignored' => 0 ),
						'targets' => array(
							array(
								'path' => 'assets/app.js',
								'method' => 'PUT',
								'url' => 'https://uploads.example.test/file-2',
								'headers' => array( 'X-Upload' => 'signed-2' ),
							),
						),
						'links' => array( 'resume' => '/resume', 'finalize' => '/finalize' ),
					),
				)
			);
		}
		return response(
			201,
			array(
				'versionId' => 'ver_static',
				'upload' => array(
					'id' => 'upl_static',
					'mode' => 'dist',
					'expiresAt' => '2030-01-01T00:00:00.000Z',
				'summary' => array( 'upload' => 2, 'reused' => 1, 'ignored' => 0 ),
				'targets' => array(
					array(
						'path' => 'index.html',
							'method' => 'PUT',
							'url' => 'https://uploads.example.test/file',
							'headers' => array( 'X-Upload' => 'signed' ),
						),
					),
					'links' => array( 'resume' => '/resume', 'finalize' => '/finalize' ),
				),
			)
		);
	},
	static function ( string $url, string $method, array $headers, string $file ) use ( &$static_requests ): array {
		$static_requests[] = array( $url, $method, $headers, $file );
		return response( 204 );
	}
);
$publish_step = Spacefast_Static_Publisher::step( $archive, $static_client );
check( false === $publish_step['done'], 'uploads a bounded target per background step' );
check( 1 === $publish_step['uploaded'], 'records completed generated-file uploads' );
$publish_done = Spacefast_Static_Publisher::step( $archive, $static_client );
check( false === $publish_done['done'], 'resumes a paged upload after the first instruction page' );
$publish_done = Spacefast_Static_Publisher::step( $archive, $static_client );
check( 2 === $publish_done['uploaded'], 'uploads the file from the resumed instruction page' );
$publish_done = Spacefast_Static_Publisher::step( $archive, $static_client );
check( false === $publish_done['done'], 'waits for Spacefast activation after every target lands' );
$publish_done = Spacefast_Static_Publisher::step( $archive, $static_client );
check( true === $publish_done['done'], 'finishes only after the version is ready' );
check( 'ver_static' === $publish_done['version_id'], 'retains the Spacefast version receipt' );
check( 'live' === $publish_done['status'], 'distinguishes live activation from upload acceptance' );
$create_body = json_decode( $static_requests[1][1]['body'], true );
check( 'snapshot' === $create_body['publishMode'], 'publishes the export as an exact snapshot' );
check( array( 'channel' => 'live' ) === $create_body['finalize'], 'requests live auto-finalize up front' );
check(
	'https://wp.example.test' === $create_body['source']['metadata']['siteUrl'],
	'attributes the published version to its public WordPress site'
);
check(
	str_ends_with( $static_requests[2][3], '/index.html' ),
	'uploads only the file named by the opaque server target'
);
check(
	str_ends_with( $static_requests[4][3], '/assets/app.js' ),
	'uploads the next opaque target after resuming'
);
check(
	! file_exists( $archive . '/sf.jsonc' ),
	'a private Space does not receive a synthetic sf.jsonc during snapshot publish'
);

$config_public_archive = sys_get_temp_dir() . '/spacefast-wordpress-config-public-' . uniqid();
mkdir( $config_public_archive );
file_put_contents( $config_public_archive . '/index.html', '<h1>Legacy Public</h1>' );
$config_public_manifest_paths = array();
$config_public_client = new Spacefast_Client(
	static function ( string $url, array $args ) use ( &$config_public_manifest_paths ): array {
		if ( 'GET' === $args['method'] && str_ends_with( $url, '/share' ) ) {
			return response(
				200,
				array(
					'general' => array(
						'level' => 'private',
						'public' => array( 'on' => false, 'id' => null ),
						'publicRules' => array(
							array(
								'id' => 'grt_cfg',
								'paths' => array( '/' ),
								'exclude' => array(),
								'role' => 'viewer',
								'source' => array( 'kind' => 'config', 'editable' => false, 'label' => 'sf.jsonc' ),
							),
						),
					),
				)
			);
		}
		if ( 'POST' === $args['method'] && str_ends_with( $url, '/versions' ) ) {
			$decoded = json_decode( (string) $args['body'], true );
			$config_public_manifest_paths = array_column( $decoded['files'] ?? array(), 'path' );
			return response( 201, array( 'versionId' => 'ver_cfg_public', 'upload' => null ) );
		}
		return response( 200, array( 'id' => 'ver_cfg_public', 'status' => 'ready', 'isCurrentProduction' => true ) );
	}
);
Spacefast_Static_Publisher::reset();
Spacefast_Static_Publisher::step( $config_public_archive, $config_public_client );
check(
	in_array( 'sf.jsonc', $config_public_manifest_paths, true )
		&& 'public' === ( json_decode( (string) file_get_contents( $config_public_archive . '/sf.jsonc' ), true )['access'] ?? '' ),
	'a previously public Space relying on a config grant stays public after an upgraded snapshot publish'
);
Spacefast_Static_Publisher::reset();
unlink( $config_public_archive . '/index.html' );
unlink( $config_public_archive . '/sf.jsonc' );
rmdir( $config_public_archive );

$share_failed_creates = 0;
$share_attempts = 0;
$share_failed_client = new Spacefast_Client(
	static function ( string $url, array $args ) use ( &$share_failed_creates, &$share_attempts ): array {
		if ( 'GET' === $args['method'] && str_ends_with( $url, '/share' ) ) {
			$share_attempts++;
			if ( 1 === $share_attempts ) {
				return raw_response( 503, array( 'code' => 'service_unavailable', 'detail' => 'Share service unavailable.' ) );
			}
			return response(
				200,
				array(
					'general' => array(
						'level' => 'private',
						'public' => array( 'on' => false, 'id' => null ),
						'publicRules' => array(),
					),
				)
			);
		}
		if ( 'POST' === $args['method'] && str_ends_with( $url, '/versions' ) ) {
			$share_failed_creates++;
		}
		return response( 201, array( 'versionId' => 'ver_after_share_retry', 'upload' => null ) );
	}
);
$share_retry_step = Spacefast_Static_Publisher::step( $archive, $share_failed_client );
check(
	false === $share_retry_step['done'] && 0 === $share_failed_creates && 'preflight' === ( get_option( Spacefast_Static_Publisher::OPTION )['phase'] ?? '' ),
	'a transient 503 share lookup retries in place without creating a version'
);
$preflight_state = get_option( Spacefast_Static_Publisher::OPTION );
$preflight_state['retry_at'] = time() - 1;
update_option( Spacefast_Static_Publisher::OPTION, $preflight_state, false );
$share_recovered_step = Spacefast_Static_Publisher::step( $archive, $share_failed_client );
check(
	1 === $share_failed_creates && 'ver_after_share_retry' === $share_recovered_step['version_id'],
	'publishing proceeds once the transient share lookup recovers'
);
Spacefast_Static_Publisher::reset();

$publish_only_creates = 0;
$publish_only_paths = array();
$publish_only_client = new Spacefast_Client(
	static function ( string $url, array $args ) use ( &$publish_only_creates, &$publish_only_paths ): array {
		if ( 'GET' === $args['method'] && str_ends_with( $url, '/share' ) ) {
			return raw_response( 403, array( 'code' => 'space_management_required', 'detail' => 'Access management required.' ) );
		}
		if ( 'POST' === $args['method'] && str_ends_with( $url, '/versions' ) ) {
			$publish_only_creates++;
			$decoded = json_decode( (string) $args['body'], true );
			$publish_only_paths = array_column( $decoded['files'] ?? array(), 'path' );
			return response( 201, array( 'versionId' => 'ver_publish_only', 'upload' => null ) );
		}
		return response( 200, array( 'id' => 'ver_publish_only', 'status' => 'ready', 'isCurrentProduction' => true ) );
	}
);
delete_option( Spacefast_Static_Publisher::CONFIG_PUBLIC_OPTION );
Spacefast_Sync_State::save( Spacefast_Sync_State::defaults() );
Spacefast_Static_Publisher::step( $archive, $publish_only_client );
check(
	1 === $publish_only_creates && ! in_array( 'sf.jsonc', $publish_only_paths, true ) && ! file_exists( $archive . '/sf.jsonc' ),
	'a fresh publish-only install (403 on /share, no prior publish) publishes without injecting sf.jsonc'
);
Spacefast_Static_Publisher::reset();
Spacefast_Sync_State::save(
	array_merge(
		Spacefast_Sync_State::defaults(),
		array( 'last_version_id' => 'ver_publish_only', 'last_success_at' => time() )
	)
);
Spacefast_Static_Publisher::step( $archive, $publish_only_client );
check(
	2 === $publish_only_creates && ! in_array( 'sf.jsonc', $publish_only_paths, true ) && ! file_exists( $archive . '/sf.jsonc' ),
	'a fresh publish-only install stays private on its second publish instead of being misclassified as a legacy upgrade'
);
Spacefast_Static_Publisher::reset();
delete_option( Spacefast_Static_Publisher::CONFIG_PUBLIC_OPTION );
Spacefast_Sync_State::save(
	array_merge(
		Spacefast_Sync_State::defaults(),
		array( 'last_version_id' => 'ver_legacy_058', 'last_success_at' => time() - 3600 )
	)
);
$legacy_publish_only_archive = sys_get_temp_dir() . '/spacefast-wordpress-legacy-publish-only-' . uniqid();
mkdir( $legacy_publish_only_archive );
file_put_contents( $legacy_publish_only_archive . '/index.html', '<h1>Legacy Publish-Only</h1>' );
Spacefast_Static_Publisher::step( $legacy_publish_only_archive, $publish_only_client );
check(
	in_array( 'sf.jsonc', $publish_only_paths, true ),
	'an upgraded publish-only install (403 on /share, prior publish, no cached option) preserves sf.jsonc'
);
Spacefast_Static_Publisher::reset();
Spacefast_Sync_State::save( Spacefast_Sync_State::defaults() );
unlink( $legacy_publish_only_archive . '/index.html' );
unlink( $legacy_publish_only_archive . '/sf.jsonc' );
rmdir( $legacy_publish_only_archive );
update_option( Spacefast_Static_Publisher::CONFIG_PUBLIC_OPTION, 1, false );
$publish_only_fallback_archive = sys_get_temp_dir() . '/spacefast-wordpress-publish-only-fallback-' . uniqid();
mkdir( $publish_only_fallback_archive );
file_put_contents( $publish_only_fallback_archive . '/index.html', '<h1>Fallback Public</h1>' );
Spacefast_Static_Publisher::step( $publish_only_fallback_archive, $publish_only_client );
check(
	in_array( 'sf.jsonc', $publish_only_paths, true ),
	'a publish-only account preserves sf.jsonc when the Space was previously observed relying on a config public grant'
);
Spacefast_Static_Publisher::reset();
delete_option( Spacefast_Static_Publisher::CONFIG_PUBLIC_OPTION );
unlink( $publish_only_fallback_archive . '/index.html' );
unlink( $publish_only_fallback_archive . '/sf.jsonc' );
rmdir( $publish_only_fallback_archive );

$large_targets = array();
for ( $i = 0; $i < 1000; $i++ ) {
	$large_targets[] = array(
		'path' => 'index.html',
		'method' => 'PUT',
		'url' => 'https://uploads.example.test/large-' . $i,
		'headers' => array( 'X-Signed' => str_repeat( 's', 1024 ) ),
	);
}
$large_upload = array( 'targets' => $large_targets, 'summary' => array( 'upload' => 1000 ) );
$large_uploaded = array();
$large_creates = 0;
$large_client = new Spacefast_Client(
	static function ( string $url, array $args ) use ( $large_upload, &$large_creates ): array {
		if ( 'GET' === $args['method'] ) {
			return response( 200, array( 'id' => 'ver_large', 'status' => 'ready', 'isCurrentProduction' => true ) );
		}
		if ( str_contains( $url, '/uploads/refresh' ) ) {
			return response( 200, array( 'upload' => null ) );
		}
		$large_creates++;
		return response( 201, array( 'versionId' => 'ver_large', 'upload' => $large_upload ) );
	},
	static function ( string $url ) use ( &$large_uploaded ): array {
		$large_uploaded[] = $url;
		return response( 204 );
	}
);
$GLOBALS['spacefast_option_writes'] = array();
$large_steps = 0;
do {
	$large_step = Spacefast_Static_Publisher::step( $archive, $large_client );
	$large_steps++;
	if ( 1 === $large_steps ) {
		check( ! isset( get_option( Spacefast_Static_Publisher::OPTION )['upload'] ), 'large upload receipts are not embedded in progress checkpoints' );
		check( Spacefast_Static_Publisher::UPLOAD_BATCH_MAX_FILES === $large_step['uploaded'], 'uploads a bounded batch of targets per background step' );
	}
} while ( 'uploading' === $large_step['status'] && $large_step['uploaded'] < 1000 && $large_steps < 100 );
check( 1000 === $large_step['uploaded'] && 1000 === count( array_unique( $large_uploaded ) ), 'batched background steps upload every large-page target exactly once' );
check( 40 === $large_steps, '1,000 targets complete in 40 batched steps rather than 1,000' );
$checkpoint_sizes = $GLOBALS['spacefast_option_writes'][ Spacefast_Static_Publisher::OPTION ];
check( count( $checkpoint_sizes ) <= 45, 'batched checkpointing keeps option-write count low for large exports' );
check( max( $checkpoint_sizes ) < 2048 && array_sum( $checkpoint_sizes ) < 128 * 1024, 'batched checkpoint write volume stays tiny for a megabyte receipt' );
check( 1 === count( $GLOBALS['spacefast_option_writes'][ Spacefast_Static_Publisher::UPLOAD_OPTION ] ), 'a large target page is written only once, not after every file' );
Spacefast_Static_Publisher::step( $archive, $large_client );
check( null === get_option( Spacefast_Static_Publisher::UPLOAD_OPTION, null ), 'signed upload instructions are removed before polling' );
check( Spacefast_Static_Publisher::step( $archive, $large_client )['done'], 'a large export completes after compact checkpointing' );
check( null === get_option( Spacefast_Static_Publisher::OPTION, null ), 'completion removes the progress checkpoint' );

$legacy_state = array(
	'archive_dir' => realpath( $archive ),
	'publish_mode' => 'snapshot',
	'version_id' => 'ver_large',
	'upload' => $large_upload,
	'phase' => 'uploading',
	'next_target' => 970,
	'uploaded' => 970,
	'total' => 1000,
);
update_option( Spacefast_Static_Publisher::OPTION, $legacy_state );
$legacy_step = Spacefast_Static_Publisher::step( $archive, $large_client );
check( 995 === $legacy_step['uploaded'] && 1 === $large_creates, 'legacy inline state migrates without creating a new version or losing its cursor' );
check( ! isset( get_option( Spacefast_Static_Publisher::OPTION )['upload'] ), 'migration removes the legacy inline receipt' );

$GLOBALS['spacefast_blocked_options'][ Spacefast_Static_Publisher::OPTION ] = true;
try {
	Spacefast_Static_Publisher::step( $archive, $large_client );
	check( false, 'blocked progress writes must stop publishing' );
} catch ( RuntimeException $error ) {
	check( str_contains( $error->getMessage(), 'blocked option updates' ), 'blocked writes report an actionable error instead of repeating an upload indefinitely' );
}
$GLOBALS['spacefast_blocked_options'] = array();
Spacefast_Static_Publisher::reset();
check( null === get_option( Spacefast_Static_Publisher::UPLOAD_OPTION, null ), 'reset removes the separate upload page' );
$legacy_state['resume_pending'] = true;
update_option( Spacefast_Static_Publisher::OPTION, $legacy_state );
$uploads_before_migration = count( $large_uploaded );
$migrated_pending = Spacefast_Static_Publisher::step( $archive, $large_client );
check( $uploads_before_migration === count( $large_uploaded ) && 'finalizing' === $migrated_pending['status'], 'legacy migration preserves a pending refresh instead of sending expired targets' );
Spacefast_Static_Publisher::reset();
$GLOBALS['spacefast_blocked_options'][ Spacefast_Static_Publisher::UPLOAD_OPTION ] = true;
$uploads_before_block = count( $large_uploaded );
try {
	Spacefast_Static_Publisher::step( $archive, $large_client );
	check( false, 'blocked target-page writes must stop publishing' );
} catch ( RuntimeException $error ) {
	check( $uploads_before_block === count( $large_uploaded ), 'a target-page save failure stops before any file uploads' );
	check( true === get_option( Spacefast_Static_Publisher::OPTION )['resume_pending'], 'an interrupted page replacement retains a durable refresh checkpoint' );
}
$GLOBALS['spacefast_blocked_options'] = array();
Spacefast_Static_Publisher::step( $archive, $large_client );
check( $uploads_before_block === count( $large_uploaded ), 'an interrupted page replacement refreshes instead of reusing stale targets' );
Spacefast_Static_Publisher::reset();

Spacefast_Sync_State::save(
	array_merge( Spacefast_Sync_State::defaults(), array( 'desired' => 2, 'active_generation' => 1 ) )
);
$static_ack = Spacefast_Sync_State::acknowledge_static(
	Spacefast_Sync_State::get(),
	'ver_static',
	'live'
);
check( 'pending' === $static_ack['last_status'], 'a change during export remains queued for one successor publish' );
check( 1 === $static_ack['delivered'], 'static publishing acknowledges only the generation that was exported' );
check( 'ver_static' === $static_ack['last_version_id'], 'keeps the last static version id' );

$fallback_static_ack = Spacefast_Sync_State::acknowledge_static(
	array_merge(
		Spacefast_Sync_State::defaults(),
		array( 'desired' => 4, 'delivered' => 3, 'active_generation' => 0 )
	),
	'ver_without_start_hook',
	'live'
);
check( 4 === $fallback_static_ack['delivered'], 'static completion falls back to the desired generation when the exporter start hook is absent' );
check( 'live' === $fallback_static_ack['last_status'], 'a missing exporter start hook cannot create a publish loop' );

Spacefast_Settings::disconnect();
Spacefast_Sync_State::save( Spacefast_Sync_State::defaults() );
check( ! Spacefast_Plugin::do_manual_build()['ok'], 'manual build rejects a disconnected site' );
check( ! Spacefast_Plugin::do_manual_settings_sync()['ok'], 'manual settings sync rejects a disconnected site' );
Spacefast_Settings::merge( array_merge( $connection, array( 'mode' => Spacefast_Settings::MODE_STATIC ) ) );
check( ! Spacefast_Plugin::do_manual_build()['ok'], 'manual build rejects static mode' );
check( ! Spacefast_Plugin::do_manual_static_publish()['ok'], 'manual publish requires Simply Static' );

eval(
	'namespace Simply_Static {
		class Task {}
		class Options {
			private static $instance;
			public static function instance() { return self::$instance ??= new self(); }
			public static function reinstance() { self::$instance = null; return self::instance(); }
			public function set($key, $value) { return $this; }
			public function save() { return true; }
		}
		class Plugin {
			public static $runs = 0;
			public static $job;
			public static $start;
			private static $instance;
			public static function instance() { return self::$instance ??= new self(); }
			public function run_static_export() {
				self::$runs++;
				return is_callable(self::$start) ? call_user_func(self::$start) : true;
			}
			public function get_archive_creation_job() { return self::$job; }
			public function set_options($options) {}
		}
	}'
);
$static_connection = array_merge(
	$connection,
	array(
		'mode' => Spacefast_Settings::MODE_STATIC,
		'scope' => 'teams:read spaces:read spaces:write spaces:publish offline_access',
	)
);
Spacefast_Settings::merge( $static_connection );
$deliver_static = new ReflectionMethod( Spacefast_Plugin::class, 'deliver_static' );
$stale_export = array_merge(
	Spacefast_Sync_State::defaults(),
	array(
		'desired' => 1,
		'last_status' => 'exporting',
		'last_attempt_at' => time() - Spacefast_Plugin::STATIC_DELIVERY_STALE_SECONDS - 1,
	)
);
Spacefast_Sync_State::save( $stale_export );
$deliver_static->invoke( null, $stale_export );
check( 1 === \Simply_Static\Plugin::$runs, 'an abandoned static export is restarted after the bounded stale window' );
check( 'exporting' === Spacefast_Sync_State::get()['last_status'], 'a recovered static export returns to an active state' );
check( time() - 2 <= Spacefast_Sync_State::get()['last_attempt_at'], 'a recovered static export records a fresh heartbeat' );

\Simply_Static\Plugin::$runs = 0;
$GLOBALS['spacefast_scheduled'] = array();
$recent_export = array_merge(
	$stale_export,
	array( 'last_attempt_at' => time() )
);
Spacefast_Sync_State::save( $recent_export );
$deliver_static->invoke( null, $recent_export );
check( 0 === \Simply_Static\Plugin::$runs, 'a recent active export is not started twice' );
check( false !== wp_next_scheduled( Spacefast_Sync_State::HOOK ), 'an active export retains a stale-recovery watchdog' );
Spacefast_Plugin::static_publish_progress( 'uploading' );
check( 'uploading' === Spacefast_Sync_State::get()['last_status'], 'static upload progress refreshes the delivery heartbeat' );

Spacefast_Static_Publisher::reset();
$retry_requests = array();
$retry_uploads = 0;
$retry_target = array(
	'path' => 'index.html',
	'method' => 'PUT',
	'url' => 'https://uploads.example.test/retry',
	'headers' => array(),
);
$retry_client = new Spacefast_Client(
	static function ( string $url, array $args ) use ( &$retry_requests, $retry_target ): array {
		$retry_requests[] = array( $url, $args['method'] );
		if ( 'GET' === $args['method'] ) {
			return response( 200, array( 'id' => 'ver_retry', 'status' => 'ready', 'isCurrentProduction' => true ) );
		}
		if ( str_contains( $url, '/uploads/refresh' ) ) {
			return response( 200, array( 'upload' => null ) );
		}
		return response(
			201,
			array(
				'versionId' => 'ver_retry',
				'upload' => array(
					'summary' => array( 'upload' => 1, 'reused' => 0, 'ignored' => 0 ),
					'targets' => array( $retry_target ),
				),
			)
		);
	},
	static function () use ( &$retry_uploads ): array {
		$retry_uploads++;
		return response( 1 === $retry_uploads ? 503 : 204 );
	}
);
$retry_step = Spacefast_Static_Publisher::step( $archive, $retry_client );
check( false === $retry_step['done'] && 0 === $retry_step['uploaded'], 'a transient upload failure keeps the publish running' );
check( 'ver_retry' === $retry_step['version_id'], 'a transient upload failure keeps the same Spacefast version' );
$retry_state = get_option( Spacefast_Static_Publisher::OPTION, array() );
check( $retry_state['retry_at'] > time(), 'a transient failure schedules its retry instead of firing it at once' );
$retry_step = Spacefast_Static_Publisher::step( $archive, $retry_client );
check( 1 === $retry_uploads && 0 === $retry_step['uploaded'], 'a step inside the retry wait sends nothing' );
skip_publish_retry_wait();
$retry_step = Spacefast_Static_Publisher::step( $archive, $retry_client );
check( 1 === $retry_step['uploaded'] && 2 === $retry_uploads, 'the next step retries the same upload target' );
$retry_step = Spacefast_Static_Publisher::step( $archive, $retry_client );
check( 'finalizing' === $retry_step['status'], 'a finished upload waits for activation' );
$retry_step = Spacefast_Static_Publisher::step( $archive, $retry_client );
check( true === $retry_step['done'] && 'live' === $retry_step['status'], 'the retried publish goes live' );
$retry_creates = array_filter(
	$retry_requests,
	static fn ( array $request ): bool => 'POST' === $request[1] && str_ends_with( $request[0], '/versions' )
);
$retry_confirms = array_filter(
	$retry_requests,
	static fn ( array $request ): bool => str_contains( $request[0], '/versions/ver_retry/uploads/refresh' )
);
$retry_finalizes = array_filter(
	$retry_requests,
	static fn ( array $request ): bool => str_contains( $request[0], '/finalize' )
);
check( 1 === count( $retry_creates ), 'a retried publish never declares a second version' );
check( 1 === count( $retry_confirms ), 'a finished upload confirms the missing set once before waiting' );
check( 0 === count( $retry_finalizes ), 'the plugin never calls finalize, which its scopes do not grant' );

Spacefast_Static_Publisher::reset();
$expired_uploads = 0;
$expired_resumes = 0;
$expired_client = new Spacefast_Client(
	static function ( string $url, array $args ) use ( &$expired_resumes, $retry_target ): array {
		if ( 'GET' === $args['method'] ) {
			return response( 200, array( 'id' => 'ver_expired', 'status' => 'ready', 'isCurrentProduction' => true ) );
		}
		$upload = array(
			'summary' => array( 'upload' => 1, 'reused' => 0, 'ignored' => 0 ),
			'targets' => array( $retry_target ),
		);
		if ( str_contains( $url, '/uploads/refresh' ) ) {
			$expired_resumes++;
			if ( 1 === $expired_resumes ) return response( 503 );
			return response( 200, array( 'upload' => 2 === $expired_resumes ? $upload : null ) );
		}
		return response( 201, array( 'versionId' => 'ver_expired', 'upload' => $upload ) );
	},
	static function () use ( &$expired_uploads ): array {
		$expired_uploads++;
		return response( 1 === $expired_uploads ? 401 : 204 );
	}
);
$expired_step = Spacefast_Static_Publisher::step( $archive, $expired_client );
check( false === $expired_step['done'] && 1 === $expired_resumes, 'an expired upload session asks for fresh targets' );
skip_publish_retry_wait();
$expired_step = Spacefast_Static_Publisher::step( $archive, $expired_client );
check( 2 === $expired_resumes && 1 === $expired_uploads, 'a failed refresh is retried before any stale target is sent again' );
$expired_step = Spacefast_Static_Publisher::step( $archive, $expired_client );
check( 2 === $expired_uploads && 1 === $expired_step['uploaded'], 'the refreshed target uploads' );

Spacefast_Static_Publisher::reset();
$missing_uploads = 0;
$missing_resumes = 0;
$missing_client = new Spacefast_Client(
	static function ( string $url, array $args ) use ( &$missing_resumes, $retry_target ): array {
		if ( 'GET' === $args['method'] ) {
			return response( 200, array( 'id' => 'ver_missing', 'status' => 'ready', 'isCurrentProduction' => true ) );
		}
		$upload = array(
			'summary' => array( 'upload' => 1, 'reused' => 0, 'ignored' => 0 ),
			'targets' => array( $retry_target ),
		);
		if ( str_contains( $url, '/uploads/refresh' ) ) {
			$missing_resumes++;
			return response( 200, array( 'upload' => 1 === $missing_resumes ? $upload : null ) );
		}
		return response( 201, array( 'versionId' => 'ver_missing', 'upload' => $upload ) );
	},
	static function () use ( &$missing_uploads ): array {
		$missing_uploads++;
		return response( 204 );
	}
);
for ( $i = 0; $i < 6; $i++ ) {
	$missing_step = Spacefast_Static_Publisher::step( $archive, $missing_client );
	if ( $missing_step['done'] ) break;
}
check( true === $missing_step['done'] && 2 === $missing_uploads, 'a file the server still lacks is uploaded again before waiting' );
check( 2 === $missing_resumes, 'the completion check runs again after the missing file lands' );

Spacefast_Static_Publisher::reset();
$stuck_client = new Spacefast_Client(
	static function ( string $url, array $args ) use ( $retry_target ): array {
		$upload = array(
			'summary' => array( 'upload' => 1, 'reused' => 0, 'ignored' => 0 ),
			'targets' => array( $retry_target ),
		);
		if ( str_contains( $url, '/uploads/refresh' ) ) {
			return response( 200, array( 'upload' => $upload ) );
		}
		return response( 201, array( 'versionId' => 'ver_stuck', 'upload' => $upload ) );
	},
	static fn (): array => response( 204 )
);
$stuck = false;
try {
	for ( $i = 0; $i < 20; $i++ ) {
		Spacefast_Static_Publisher::step( $archive, $stuck_client );
	}
} catch ( RuntimeException $error ) {
	$stuck = 'Spacefast kept reporting uploaded files as missing.' === $error->getMessage();
}
check( $stuck, 'a file the runtime never records ends the publish after bounded upload rounds' );

Spacefast_Static_Publisher::reset();
$rejecting_client = new Spacefast_Client(
	static function ( string $url, array $args ) use ( $retry_target ): array {
		return response(
			201,
			array(
				'versionId' => 'ver_rejected',
				'upload' => array(
					'summary' => array( 'upload' => 1, 'reused' => 0, 'ignored' => 0 ),
					'targets' => array( $retry_target ),
				),
			)
		);
	},
	static fn (): array => response( 400 )
);
$rejected = false;
try {
	Spacefast_Static_Publisher::step( $archive, $rejecting_client );
} catch ( RuntimeException $error ) {
	$rejected = 'Spacefast rejected a generated file upload.' === $error->getMessage();
}
check( $rejected, 'a rejected upload still ends the publish' );
Spacefast_Static_Publisher::reset();

Spacefast_Settings::merge( $connection );

unlink( $archive . '/assets/app.js' );
rmdir( $archive . '/assets' );
unlink( $archive . '/index.html' );
rmdir( $archive );
unlink( $custom_archive . '/index.html' );
unlink( $custom_archive . '/sf.jsonc' );
rmdir( $custom_archive );
Spacefast_Static_Publisher::reset();

// Exercise CLI failures as exceptions; the real WP-CLI maps error() to exit 1.
final class WP_CLI {
	public static array $lines = array();
	public static array $commands = array();
	public static array $confirmation = array();
	public static function add_command( string $name, $command ): void { self::$commands[ $name ] = $command; }
	public static function line( string $line ): void { self::$lines[] = $line; }
	public static function success( string $line ): void { self::$lines[] = $line; }
	public static function error( string $line ): void { throw new RuntimeException( $line ); }
	public static function confirm( string $line, array $args ): void { self::$confirmation = $args; }
}
require_once dirname( __DIR__ ) . '/includes/class-spacefast-cli.php';
check( Spacefast_CLI::class === WP_CLI::$commands['spacefast'], 'registers the spacefast command' );
$cli = new Spacefast_CLI();
$cli_error = static function ( callable $command, string $expected ): void {
	try {
		$command();
	} catch ( RuntimeException $error ) {
		check( str_contains( $error->getMessage(), $expected ), 'unexpected CLI error: ' . $error->getMessage() );
		return;
	}
	throw new RuntimeException( 'Expected CLI error: ' . $expected );
};
Spacefast_Settings::merge( $connection );
Spacefast_Sync_State::save( Spacefast_Sync_State::defaults() );
$cli->status( array(), array( 'format' => 'json' ) );
$json = end( WP_CLI::$lines );
$status = json_decode( $json, true, 512, JSON_THROW_ON_ERROR );
check( 'idle' === $status['state'] && false === $status['pending'], 'status JSON includes typed local delivery state' );
foreach ( array( 'access_token', 'refresh_token', 'client_id', $connection['access_token'], $connection['refresh_token'] ) as $secret ) {
	check( ! str_contains( $json, $secret ), 'status excludes credentials' );
}
$cli_error( static fn() => $cli->status( array(), array( 'format' => 'yaml' ) ), 'Format must' );
foreach ( array( '0', '-1', 'no', '1.5' ) as $timeout ) {
	$cli_error( static fn() => $cli->publish( array(), array( 'timeout' => $timeout ) ), 'positive integer' );
}
$cli_error( static fn() => $cli->publish( array(), array() ), 'Static WordPress' );

$build_requests = 0;
$build_status = 'succeeded';
$GLOBALS['spacefast_remote_handler'] = static function ( string $url, array $args ) use ( &$build_requests, &$build_status ): array {
	if ( 'POST' === $args['method'] ) {
		$build_requests++;
		return response( 201, array( 'build' => array( 'id' => 'bld_cli' ) ) );
	}
	if ( str_contains( $url, '/v1/builds/' ) ) return response( 200, array( 'status' => $build_status ) );
	return response( 200, array( 'id' => 'rpc_cli', 'providerAccessStatus' => 'active', 'ready' => true ) );
};
$cli->build( array(), array() );
check( 1 === $build_requests && 'building' === Spacefast_Sync_State::get()['last_status'], 'manual build starts immediately' );
$cli->build( array(), array( 'wait' => true ) );
check( 2 === $build_requests && 'live' === Spacefast_Sync_State::get()['last_status'], 'wait includes the requested successor of an active build' );
$build_status = 'failed';
$cli_error( static fn() => $cli->build( array(), array( 'wait' => true ) ), 'did not finish successfully' );
$GLOBALS['spacefast_remote_handler'] = static fn(): array => response( 403 );
$cli_error( static fn() => $cli->build( array(), array() ), 'no longer authorized' );

$patch = array();
$GLOBALS['spacefast_remote_handler'] = static function ( string $url, array $args ) use ( &$patch ): array {
	if ( 'PATCH' === $args['method'] ) $patch = json_decode( $args['body'], true );
	return response( 200, array( 'config' => array( 'keep' => true ), 'settingsDigest' => 'digest-cli' ) );
};
Spacefast_Settings::merge( array( 'scope' => 'spaces:write offline_access', 'sync_title' => true, 'sync_visibility' => true ) );
$cli->sync_settings( array(), array() );
check( 'Demo WordPress' === $patch['title'] && 'Demo description' === $patch['config']['meta']['description'], 'extracted sync sends site title and description' );
check( isset( $patch['noindex'] ) && true === $patch['config']['keep'] && 'digest-cli' === $patch['baseSettingsDigest'], 'extracted sync preserves unrelated settings and digest' );
check( ! Spacefast_Sync_State::get()['settings_pending'], 'extracted sync acknowledges settings' );

// A small queue double checks the adapter uses the worker lifecycle, not AJAX.
eval( 'namespace Simply_Static {
	class Archive_Creation_Job {
		public $queue = 0;
		public $processing = false;
		public $paused = false;
		public $canceled = false;
		public $steps = 0;
		public $dispatches = 0;
		public $perform;
		public function set_current_site_id($site_id) {}
		public function set_options($options) {}
		public function dispatch() { $this->dispatches++; return array(); }
		public function is_queued() { return $this->queue > 0; }
		public function is_processing() { return $this->processing; }
		public function is_paused() { return $this->paused; }
		public function is_cancelled() { return $this->canceled; }
		public $pages = 0;
		public $pages_per_task = 0;
		public $tasks_per_handle = 1;
		public function should_continue() {
			$filter = $GLOBALS["spacefast_hooks"]["wp_archive_creation_job_should_continue"][0] ?? null;
			return $filter ? $filter(true) : true;
		}
		protected function task($item) {
			// Like Simply Static fetch_urls: ask should_continue before every page.
			for ($page = 0; $page < $this->pages_per_task && $this->should_continue(); $page++) $this->pages++;
			return false;
		}
		protected function handle() {
			// Like Simply Static: run tasks, checking should_continue between them.
			for ($run = 0; $run < $this->tasks_per_handle && $this->is_queued(); $run++) {
				$this->steps++;
				$this->queue--;
				$this->task("fetch_urls");
				if (is_callable($this->perform)) call_user_func($this->perform);
				if (!$this->should_continue()) break;
			}
			if ($this->is_queued()) $this->dispatch();
		}
	}
}' );
$worker_filter = $GLOBALS['spacefast_hooks']['ss_archive_creation_job_class'][0];
check( 'Custom_Worker' === $worker_filter( 'Custom_Worker' ), 'does not replace a custom exporter worker' );
$worker_class = $worker_filter( '\\Simply_Static\\Archive_Creation_Job' );
$job = new $worker_class();
\Simply_Static\Plugin::$job = $job;
$job->queue = 1;
$job->processing = true;
check( ! $job->run_step() && 0 === $job->steps, 'inline worker respects an existing worker lock' );
$job->processing = false;
$job->paused = true;
$cli_error( static fn() => $job->run_step(), 'paused or canceled' );
$job->paused = false;
$job->canceled = true;
$cli_error( static fn() => $job->run_step(), 'paused or canceled' );
$job->canceled = false;
$job->queue = 2;
$job->pages_per_task = 3;
$job->tasks_per_handle = 2;
check( $job->run_step() && 3 === $job->pages && 1 === $job->steps && 1 === $job->queue, 'inline step lets a task process its pages, then yields before the next task' );
$job->queue = 0;
$job->pages = 0;
$job->pages_per_task = 0;
$job->tasks_per_handle = 1;
$job->steps = 0;
$job->dispatches = 0;

Spacefast_Settings::merge( $static_connection );
Spacefast_Sync_State::save( Spacefast_Sync_State::defaults() );
\Simply_Static\Plugin::$start = static function () use ( $job ): bool {
	call_user_func( $GLOBALS['spacefast_hooks']['ss_before_static_export'][0] );
	$job->queue = 2;
	$job->dispatch();
	Spacefast_Plugin::static_export_started();
	return true;
};
$job->perform = static function (): void { Spacefast_Plugin::static_publish_completed( 'ver_cli', 'live' ); };
update_option( 'simply-static-use-single', 42 );
update_option( 'simply-static-use-build', 42 );
update_option( 'simply-static-404-only', true );
$cli->publish( array(), array( 'wait' => true, 'timeout' => '5' ) );
check( ! get_option( 'simply-static-use-single' ) && ! get_option( 'simply-static-use-build' ) && ! get_option( 'simply-static-404-only' ), 'CLI starts a full export despite previous partial scope' );
check( 2 === $job->steps && 0 === $job->dispatches, 'publish wait drains tasks and cleanup inline without async dispatch' );
check( 'ver_cli' === Spacefast_Sync_State::get()['last_version_id'], 'publish wait saves the live version' );
check( ! Spacefast_CLI_Export_Job::$inline, 'publish restores ordinary background dispatch' );
$cli->publish( array(), array() );
check( 1 === $job->dispatches && 2 === $job->queue, 'publish without wait leaves background work queued' );

Spacefast_Sync_State::save( Spacefast_Sync_State::defaults() );
$job->perform = static function (): void { Spacefast_Plugin::static_publish_failed( 'Export failed in test' ); };
$cli_error( static fn() => $cli->publish( array(), array( 'wait' => true ) ), 'Export failed in test' );
check( ! Spacefast_CLI_Export_Job::$inline, 'failure restores ordinary background dispatch' );
Spacefast_Sync_State::save( Spacefast_Sync_State::defaults() );
$job->processing = true;
$cli_error( static fn() => $cli->publish( array(), array( 'wait' => true, 'timeout' => '1' ) ), 'Timed out' );
check( $job->is_queued() && ! Spacefast_CLI_Export_Job::$inline, 'timeout preserves queued work and restores dispatch' );
$job->processing = false;

$wait = new ReflectionMethod( Spacefast_CLI::class, 'wait' );
Spacefast_Sync_State::save( array_merge( Spacefast_Sync_State::defaults(), array( 'desired' => 1, 'delivered' => 1, 'last_status' => 'ready', 'last_version_id' => 'ver_ready' ) ) );
$GLOBALS['spacefast_remote_handler'] = static fn(): array => response( 200, array( 'status' => 'ready', 'isCurrentProduction' => false ) );
$cli_error( static fn() => $wait->invoke( $cli, 1, microtime( true ) + 0.01 ), 'Timed out' );
$GLOBALS['spacefast_remote_handler'] = static fn(): array => response( 200, array( 'status' => 'ready', 'isCurrentProduction' => true ) );
$wait->invoke( $cli, 1, microtime( true ) + 1 );
check( 'live' === Spacefast_Sync_State::get()['last_status'], 'ready version waits for production activation' );

$revoked = false;
$GLOBALS['spacefast_remote_handler'] = static function ( string $url ) use ( &$revoked ): array {
	$revoked = str_ends_with( $url, '/oauth2/revoke' );
	return response( 200 );
};
$cli->disconnect( array(), array( 'yes' => true ) );
check( array( 'yes' => true ) === WP_CLI::$confirmation, 'disconnect forwards confirmation options' );
check( $revoked && ! Spacefast_Settings::authorized(), 'disconnect revokes refresh access and clears credentials' );
check( false === wp_next_scheduled( Spacefast_Sync_State::HOOK ), 'disconnect clears scheduled work' );
$cli->status( array(), array( 'format' => 'json' ) );
check( 'disconnected' === json_decode( end( WP_CLI::$lines ), true )['connection'], 'disconnected status remains valid JSON' );

fwrite( STDOUT, "Spacefast WordPress behavior tests: PASS\n" );
