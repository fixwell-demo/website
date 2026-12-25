<?php
/**
 * Test of uninstall.php.
 *
 * @package Fixwell\Connect
 */

declare(strict_types=1);

namespace Fixwell\Connect\Tests\Integration;

/**
 * Nothing of the plugin is left behind.
 */
final class UninstallTest extends IntegrationTestCase {

	/**
	 * Uninstall removes everything.
	 */
	public function test_uninstall_removes_everything(): void {
		$this->answer = 500;
		$this->submit( $this->post() );
		$this->submit( $this->post( array( 'email' => 'x' ) ) );
		$this->plugin->ensure_sweep();
		update_option( 'fixwell_connect_settings', array( 'notice' => 'x' ) );
		// As on a real uninstall, the post type is not registered.
		unregister_post_type( 'fixwell_inquiry' );

		if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
			define( 'WP_UNINSTALL_PLUGIN', 'fixwell-connect/fixwell-connect.php' );
		}
		require FIXWELL_CONNECT_DIR . '/uninstall.php';

		global $wpdb;
		wp_cache_flush();
		$this->assertFalse( get_option( 'fixwell_connect_runs' ) );
		$this->assertFalse( get_option( 'fixwell_connect_settings' ) );
		$this->assertSame( '0', $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_type = 'fixwell_inquiry'" ) );
		$this->assertSame( '0', $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->postmeta} WHERE meta_key LIKE '\\_fixwell\\_%'" ) );
		$this->assertSame( '0', $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->options} WHERE option_name LIKE '%transient%fixwell\\_%'" ) );
		$this->assertStringNotContainsString( 'fixwell_connect_sweep', (string) wp_json_encode( _get_cron_array() ) );
	}
}
