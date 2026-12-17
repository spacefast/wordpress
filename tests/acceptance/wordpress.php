<?php

if ( ! function_exists( 'is_plugin_active' ) ) {
	require_once ABSPATH . 'wp-admin/includes/plugin.php';
}

function spacefast_accept( bool $condition, string $message ): void {
	if ( ! $condition ) {
		throw new RuntimeException( $message );
	}
}

global $wp_version;
spacefast_accept( str_starts_with( $wp_version, '6.5.' ), 'Acceptance is not running WordPress 6.5.' );
spacefast_accept( is_plugin_active( 'spacefast-wordpress/spacefast-wordpress.php' ), 'Plugin is not active.' );
spacefast_accept(
	10 === has_action( 'admin_post_spacefast_wordpress_oauth_start', array( 'Spacefast_Plugin', 'oauth_start' ) ),
	'OAuth start handler is not registered.'
);
spacefast_accept(
	10 === has_action( 'admin_post_spacefast_wordpress_select_space', array( 'Spacefast_Plugin', 'select_space' ) ),
	'Space selection handler is not registered.'
);
spacefast_accept(
	10 === has_action( 'admin_post_spacefast_wordpress_create_space', array( 'Spacefast_Plugin', 'create_space' ) ),
	'Space creation handler is not registered.'
);
spacefast_accept(
	10 === has_action( 'admin_post_spacefast_wordpress_prepare_static', array( 'Spacefast_Plugin', 'prepare_static' ) ),
	'Simply Static setup handler is not registered.'
);
spacefast_accept(
	10 === has_action( 'admin_post_spacefast_wordpress_save_settings', array( 'Spacefast_Plugin', 'save_settings' ) ),
	'WordPress settings sync handler is not registered.'
);
spacefast_accept(
	10 === has_action( 'admin_post_spacefast_wordpress_change_space', array( 'Spacefast_Plugin', 'change_space' ) ),
	'Space change handler is not registered.'
);
spacefast_accept(
	array( 'teams:read', 'spaces:read', 'spaces:write', 'spaces:publish', 'offline_access' ) === Spacefast_OAuth::scopes( Spacefast_Settings::MODE_STATIC ),
	'Static mode requested unexpected OAuth scopes.'
);
spacefast_accept(
	array( 'teams:read', 'spaces:read', 'spaces:write', 'publish:write', 'offline_access' ) === Spacefast_OAuth::scopes( Spacefast_Settings::MODE_HEADLESS ),
	'Headless mode requested unexpected OAuth scopes.'
);

wp_set_current_user( 1 );
ob_start();
Spacefast_Plugin::render_admin();
$first_use_markup = (string) ob_get_clean();
spacefast_accept( str_contains( $first_use_markup, 'Publish with Spacefast' ), 'First use does not lead with publishing.' );
spacefast_accept( str_contains( $first_use_markup, 'Install Simply Static and continue' ), 'First use does not offer exporter setup.' );
spacefast_accept( str_contains( $first_use_markup, '<details' ), 'Repository CMS setup is not progressively disclosed.' );
spacefast_accept( ! str_contains( $first_use_markup, 'Choose how WordPress publishes' ), 'The old mode-first wizard is still rendered.' );

Spacefast_Settings::merge(
	array(
		'client_id' => 'acceptance-client',
		'access_token' => 'acceptance-access',
		'refresh_token' => 'acceptance-refresh',
		'expires_at' => time() + 900,
		'team_id' => 'team_acceptance',
		'team_name' => 'Acceptance Team',
		'space_id' => 'spc_acceptance',
		'space_name' => 'Acceptance Space',
		'live_url' => 'https://acceptance.example.test',
		'scope' => 'teams:read spaces:read spaces:write publish:write offline_access',
		'verified_at' => time(),
	)
);
global $wpdb;
$autoload = $wpdb->get_var(
	$wpdb->prepare(
		"SELECT autoload FROM {$wpdb->options} WHERE option_name = %s",
		Spacefast_Settings::OPTION
	)
);
spacefast_accept( ! in_array( $autoload, array( 'yes', 'on', 'auto-on' ), true ), 'OAuth tokens are autoloaded.' );

$changed_at = time();
$post_id = wp_insert_post(
	array(
		'post_title' => 'Debounce acceptance',
		'post_status' => 'publish',
		'post_type' => 'post',
	)
);
spacefast_accept( ! is_wp_error( $post_id ), 'Could not publish acceptance content.' );
$scheduled_at = wp_next_scheduled( Spacefast_Sync_State::HOOK );
spacefast_accept( false !== $scheduled_at, 'Publishing public content did not schedule a build.' );
spacefast_accept(
	$scheduled_at >= $changed_at + 59 && $scheduled_at <= time() + 61,
	'Public content did not receive the 60-second quiet window.'
);

ob_start();
Spacefast_Plugin::render_admin();
$connected_markup = (string) ob_get_clean();
spacefast_accept( str_contains( $connected_markup, 'WordPress sync' ), 'Connected UI does not expose WordPress-owned sync settings.' );
spacefast_accept( str_contains( $connected_markup, 'Open live site' ), 'Connected UI does not expose the live result.' );
spacefast_accept( str_contains( $connected_markup, 'Technical details' ), 'Connected UI cannot disclose its receipt on demand.' );

Spacefast_Settings::merge( array( 'mode' => Spacefast_Settings::MODE_STATIC ) );
$change_recorded = new ReflectionProperty( Spacefast_Plugin::class, 'change_recorded' );
$change_recorded->setValue( null, false );
wp_clear_scheduled_hook( Spacefast_Sync_State::HOOK );
wp_update_post( array( 'ID' => $post_id, 'post_title' => 'Static debounce acceptance' ) );
spacefast_accept(
	false !== wp_next_scheduled( Spacefast_Sync_State::HOOK ),
	'Updating public content did not schedule a static publish.'
);

$plugin = get_plugin_data( WP_PLUGIN_DIR . '/spacefast-wordpress/spacefast-wordpress.php', false, false );
spacefast_accept( '0.5.9' === $plugin['Version'], 'Unexpected plugin version.' );
spacefast_accept( 'https://github.com/spacefast/wordpress' === $plugin['UpdateURI'], 'Update URI is missing.' );

$archive = sys_get_temp_dir() . '/spacefast-acceptance-' . wp_generate_uuid4();
mkdir( $archive );
file_put_contents( $archive . '/index.html', '<h1>Acceptance</h1>' );
$upload_calls = 0;
$batch_plus_one = Spacefast_Static_Publisher::UPLOAD_BATCH_MAX_FILES + 1;
$publish_client = new Spacefast_Client(
	static function ( string $url, array $args ) use ( $batch_plus_one ): array {
		return array(
			'response' => array( 'code' => 201 ),
			'body' => wp_json_encode(
				array(
					'versionId' => 'ver_acceptance',
					'upload' => array(
						'summary' => array( 'upload' => $batch_plus_one ),
						'targets' => array_fill( 0, $batch_plus_one, array(
							'path' => 'index.html',
							'method' => 'PUT',
							'url' => 'https://uploads.example.test/file',
							'headers' => array( 'X-Signed' => str_repeat( 's', 1024 ) ),
						) ),
					),
				)
			),
		);
	},
	static function () use ( &$upload_calls ): array {
		$upload_calls++;
		return array( 'response' => array( 'code' => 204 ), 'body' => '' );
	}
);
Spacefast_Static_Publisher::reset();
$publish_step = Spacefast_Static_Publisher::step( $archive, $publish_client );
spacefast_accept( Spacefast_Static_Publisher::UPLOAD_BATCH_MAX_FILES === $publish_step['uploaded'], 'The first batch of files did not upload.' );
spacefast_accept( ! file_exists( $archive . '/sf.jsonc' ), 'Static publish unexpectedly created sf.jsonc.' );
spacefast_accept( ! isset( get_option( Spacefast_Static_Publisher::OPTION )['upload'] ), 'Progress still contains signed targets.' );
$upload_autoload = $wpdb->get_var( $wpdb->prepare(
	"SELECT autoload FROM {$wpdb->options} WHERE option_name = %s",
	Spacefast_Static_Publisher::UPLOAD_OPTION
) );
spacefast_accept( ! in_array( $upload_autoload, array( 'yes', 'on', 'auto-on' ), true ), 'Signed upload targets are autoloaded.' );

$block_progress = static fn ( $value, $old_value ) => $old_value;
add_filter( 'pre_update_option_' . Spacefast_Static_Publisher::OPTION, $block_progress, 10, 2 );
$blocked = false;
try {
	Spacefast_Static_Publisher::step( $archive, $publish_client );
} catch ( RuntimeException $error ) {
	$blocked = str_contains( $error->getMessage(), 'blocked option updates' );
}
remove_filter( 'pre_update_option_' . Spacefast_Static_Publisher::OPTION, $block_progress, 10 );
spacefast_accept( $blocked, 'A host-blocked progress write did not stop publishing.' );
spacefast_accept( Spacefast_Static_Publisher::UPLOAD_BATCH_MAX_FILES === get_option( Spacefast_Static_Publisher::OPTION )['uploaded'], 'A blocked write incorrectly advanced the persisted cursor.' );
$publish_step = Spacefast_Static_Publisher::step( $archive, $publish_client );
spacefast_accept( $batch_plus_one === $publish_step['uploaded'] && ( $batch_plus_one + 1 ) === $upload_calls, 'Publishing did not resume from the last durable cursor.' );
Spacefast_Static_Publisher::reset();
spacefast_accept( false === get_option( Spacefast_Static_Publisher::UPLOAD_OPTION ), 'Reset retained signed upload targets.' );
unlink( $archive . '/index.html' );
rmdir( $archive );

Spacefast_Settings::disconnect();
fwrite( STDOUT, "Spacefast WordPress container acceptance: PASS\n" );
