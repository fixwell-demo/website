<?php
/**
 * Bootstrap of the integration suite: the WordPress test library with this plugin loaded.
 *
 * Needs the WordPress core files and a database of its own (see wp-tests-config.php).
 *
 * @package Fixwell\Connect
 */

declare(strict_types=1);

$fixwell_plugin = dirname( __DIR__, 2 );

require $fixwell_plugin . '/vendor/autoload.php';

// The configuration under test comes from each test, not from the machine that runs it.
putenv( 'FIXWELL_WEBHOOK_URL' );
putenv( 'FIXWELL_WEBHOOK_SECRET' );
putenv( 'FIXWELL_LIMIT_PER_CLIENT_PER_HOUR' );
putenv( 'FIXWELL_LIMIT_PER_SITE_PER_DAY' );
putenv( 'FIXWELL_LIMIT_REFUSED_PER_CLIENT_PER_HOUR' );

define( 'WP_TESTS_CONFIG_FILE_PATH', __DIR__ . '/wp-tests-config.php' );
define( 'WP_TESTS_PHPUNIT_POLYFILLS_PATH', $fixwell_plugin . '/vendor/yoast/phpunit-polyfills' );

require $fixwell_plugin . '/vendor/wp-phpunit/wp-phpunit/includes/functions.php';

tests_add_filter(
	'muplugins_loaded',
	static function () use ( $fixwell_plugin ): void {
		require $fixwell_plugin . '/fixwell-connect.php';
	}
);

require $fixwell_plugin . '/vendor/wp-phpunit/wp-phpunit/includes/bootstrap.php';
