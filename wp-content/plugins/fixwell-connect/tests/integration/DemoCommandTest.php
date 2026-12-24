<?php
/**
 * DemoCommand tests.
 *
 * @package Fixwell\Connect
 */

declare(strict_types=1);

namespace Fixwell\Connect\Tests\Integration;

use RuntimeException;
use WP_CLI;

require_once __DIR__ . '/WpCliStub.php';

/**
 * `wp fixwell demo seed` and `reset`.
 */
final class DemoCommandTest extends IntegrationTestCase {

	/**
	 * Set up.
	 */
	public function set_up(): void {
		parent::set_up();
		WP_CLI::$messages = array();
	}

	/**
	 * Seed stores and sends three fictional inquiries once.
	 */
	public function test_seed_stores_and_sends_three_fictional_inquiries_once(): void {
		$this->plugin->demo_command()->seed( array(), array() );
		$this->plugin->demo_command()->seed( array(), array() );

		$this->assertCount( 3, $this->stored() );
		$this->assertCount( 3, $this->requests );
		$this->assertCount( 3, $this->plugin->run_log()->all() );
		foreach ( $this->plugin->repository()->latest( 10 ) as $inquiry ) {
			$this->assertStringEndsWith( '@example.com', $inquiry->email );
			$this->assertTrue( null === $inquiry->phone || str_starts_with( $inquiry->phone, '555-01' ) );
		}
		$this->assertStringContainsString( 'nothing to do', WP_CLI::$messages[1] );
		$this->assertStringNotContainsString( self::SECRET, implode( ' ', WP_CLI::$messages ) );
	}

	/**
	 * Force seeds again.
	 */
	public function test_force_seeds_again(): void {
		$this->plugin->demo_command()->seed( array(), array() );
		$this->plugin->demo_command()->seed( array(), array( 'force' => true ) );

		$this->assertCount( 6, $this->stored() );
	}

	/**
	 * Seed says when nothing could be sent.
	 */
	public function test_seed_says_when_nothing_could_be_sent(): void {
		$this->configure( self::URL, null );

		$this->plugin->demo_command()->seed( array(), array() );

		$this->assertStringContainsString( 'Nothing was sent', WP_CLI::$messages[0] );
		$this->assertSame( array(), $this->requests );
	}

	/**
	 * Reset needs yes.
	 */
	public function test_reset_needs_yes(): void {
		$this->plugin->demo_command()->seed( array(), array() );

		try {
			$this->plugin->demo_command()->reset( array(), array() );
			$this->fail( 'Reset without --yes.' );
		} catch ( RuntimeException $exception ) {
			$this->assertCount( 3, $this->stored() );
		}
	}

	/**
	 * Reset removes inquiries runs retries and transients.
	 */
	public function test_reset_removes_inquiries_runs_retries_and_transients(): void {
		$this->answer = 500;
		$this->submit( $this->post() );
		$this->submit( $this->post( array( 'email' => 'x' ) ) );
		set_transient( 'fixwell_replay_e_x', 1, 60 );
		set_transient( 'other_plugin', 1, 60 );
		$id = $this->stored()[0];
		wp_trash_post( $this->stored()[0] );

		$this->plugin->demo_command()->reset( array(), array( 'yes' => true ) );

		global $wpdb;
		$this->assertSame( array(), $this->stored() );
		$this->assertNull( get_post( $id ) );
		$this->assertSame( array(), $this->plugin->run_log()->all() );
		$this->assertFalse( wp_next_scheduled( 'fixwell_connect_retry', array( $id, 2 ) ) );
		$this->assertSame( '0', $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->options} WHERE option_name LIKE '%transient%fixwell\\_%'" ) );
		$this->assertEquals( 1, get_transient( 'other_plugin' ) );
	}
}
