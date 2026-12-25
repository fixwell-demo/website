<?php
/**
 * Production configuration: everything comes from the environment. WP-CLI reads it too and
 * may load it twice, so it declares no named functions.
 *
 * @package Fixwell
 */

$fixwell_env = static function ( $name, $min_length = 1 ) {
	$value = (string) getenv( $name );
	if ( strlen( $value ) >= $min_length ) {
		return $value;
	}
	// The name only, never the value.
	$message = "fixwell: $name is missing or shorter than $min_length characters";
	if ( 'cli' === PHP_SAPI ) {
		fwrite( STDERR, "$message\n" ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- WordPress is not loaded.
		exit( 1 );
	}
	error_log( $message ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- The only log there is at this point.
	http_response_code( 500 );
	exit;
};

define( 'DB_NAME', $fixwell_env( 'WORDPRESS_DB_NAME' ) );
define( 'DB_USER', $fixwell_env( 'WORDPRESS_DB_USER' ) );
define( 'DB_PASSWORD', $fixwell_env( 'WORDPRESS_DB_PASSWORD' ) );
define( 'DB_HOST', $fixwell_env( 'WORDPRESS_DB_HOST' ) );
define( 'DB_CHARSET', 'utf8mb4' );
define( 'DB_COLLATE', '' );

foreach ( array( 'AUTH_KEY', 'SECURE_AUTH_KEY', 'LOGGED_IN_KEY', 'NONCE_KEY', 'AUTH_SALT', 'SECURE_AUTH_SALT', 'LOGGED_IN_SALT', 'NONCE_SALT' ) as $fixwell_salt ) {
	define( $fixwell_salt, $fixwell_env( "WORDPRESS_$fixwell_salt", 32 ) );
}

$table_prefix = 'wp_'; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- This is where it is set.

define( 'WP_HOME', $fixwell_env( 'WP_HOME' ) );
define( 'WP_SITEURL', WP_HOME );
// TLS ends at the proxy.
if ( isset( $_SERVER['HTTP_X_FORWARDED_PROTO'] ) && 'https' === $_SERVER['HTTP_X_FORWARDED_PROTO'] ) {
	$_SERVER['HTTPS'] = 'on';
}
define( 'FORCE_SSL_ADMIN', 0 === strpos( WP_HOME, 'https://' ) );

// The code is read-only: updates arrive as a new image.
define( 'DISALLOW_FILE_MODS', true );
define( 'AUTOMATIC_UPDATER_DISABLED', true );
// entrypoint.sh runs what is due every minute, without a request to the site's public address.
define( 'DISABLE_WP_CRON', true );
define( 'WP_ENVIRONMENT_TYPE', 'production' );
define( 'WP_DEBUG', false );
define( 'WP_DEBUG_DISPLAY', false );

if ( ! defined( 'ABSPATH' ) ) {
	define( 'ABSPATH', __DIR__ . '/' );
}
require_once ABSPATH . 'wp-settings.php';
