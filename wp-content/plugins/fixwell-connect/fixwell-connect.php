<?php
/**
 * Plugin Name: Fixwell Connect
 * Description: Stores contact form inquiries and sends them to other systems as signed webhooks.
 * Version: 0.1.0
 * Requires at least: 7.1
 * Requires PHP: 8.2
 * Author: Andrei Hurjui
 * License: MIT
 * Text Domain: fixwell-connect
 * Domain Path: /languages
 *
 * @package Fixwell\Connect
 */

declare(strict_types=1);

defined( 'ABSPATH' ) || exit;

define( 'FIXWELL_CONNECT_VERSION', '0.1.0' );
define( 'FIXWELL_CONNECT_FILE', __FILE__ );
define( 'FIXWELL_CONNECT_DIR', __DIR__ );

if ( ! is_readable( FIXWELL_CONNECT_DIR . '/vendor/autoload.php' ) ) {
	add_action(
		'admin_notices',
		static function (): void {
			if ( ! current_user_can( 'activate_plugins' ) ) {
				return;
			}

			printf(
				'<div class="notice notice-error"><p>%s</p></div>',
				esc_html__( 'Fixwell Connect is not running: its dependencies are not installed. Run "composer install" in the plugin directory.', 'fixwell-connect' )
			);
		}
	);

	return;
}

require FIXWELL_CONNECT_DIR . '/vendor/autoload.php';

// The plugin's hooks are registered from here.
( new Fixwell\Connect\Plugin() )->register();
