<?php
/**
 * Configuration of the WordPress test library. The library empties every table with the prefix
 * below, so it refuses to run against the site's own database.
 *
 * @package Fixwell\Connect
 */

// The name is also in the root Makefile, which creates the database when it is missing and keeps it:
// it stays in the development database volume and is used again.
$fixwell_test_db = 'wordpress_test';

if ( getenv( 'WORDPRESS_DB_NAME' ) === $fixwell_test_db ) {
	echo 'The site uses the database reserved for the tests: not running.' . PHP_EOL;
	exit( 1 );
}

define( 'DB_NAME', $fixwell_test_db );
define( 'DB_USER', (string) getenv( 'WORDPRESS_DB_USER' ) );
define( 'DB_PASSWORD', (string) getenv( 'WORDPRESS_DB_PASSWORD' ) );
define( 'DB_HOST', (string) getenv( 'WORDPRESS_DB_HOST' ) );
define( 'DB_CHARSET', 'utf8mb4' );
define( 'DB_COLLATE', '' );

$table_prefix = 'wptests_'; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited

define( 'ABSPATH', '/var/www/html/' );
define( 'WP_DEBUG', true );
define( 'WP_TESTS_DOMAIN', 'example.org' );
define( 'WP_TESTS_EMAIL', 'admin@example.com' );
define( 'WP_TESTS_TITLE', 'Fixwell test site' );
define( 'WP_PHP_BINARY', 'php' );

// Salts for this process only.
foreach ( array( 'AUTH_KEY', 'SECURE_AUTH_KEY', 'LOGGED_IN_KEY', 'NONCE_KEY', 'AUTH_SALT', 'SECURE_AUTH_SALT', 'LOGGED_IN_SALT', 'NONCE_SALT' ) as $fixwell_key ) {
	define( $fixwell_key, hash( 'sha256', $fixwell_key . 'test-only' ) );
}
