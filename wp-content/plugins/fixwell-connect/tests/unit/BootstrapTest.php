<?php
/**
 * Plugin file test.
 *
 * @package Fixwell\Connect
 */

declare(strict_types=1);

namespace Fixwell\Connect\Tests\Unit;

use PHPUnit\Framework\TestCase;

/**
 * The main file without its dependencies installed. Run in a process of its own, with the few
 * WordPress functions it needs stood in.
 */
final class BootstrapTest extends TestCase {

	/**
	 * A notice for those who can act on it, and nothing else.
	 */
	public function test_without_vendor_there_is_a_notice_and_no_fatal_error(): void {
		$directory = sys_get_temp_dir() . '/fixwell-connect-' . bin2hex( random_bytes( 6 ) );
		mkdir( $directory );
		copy( dirname( __DIR__, 2 ) . '/fixwell-connect.php', $directory . '/fixwell-connect.php' );
		$script = <<<'CODE'
			define( 'ABSPATH', '/' );
			function add_action( $hook, $callback ) { $GLOBALS['notice'] = array( $hook, $callback ); }
			function current_user_can( $capability ) { return 'activate_plugins' === $capability; }
			function esc_html__( $text ) { return $text; }
			require $argv[1];
			echo $GLOBALS['notice'][0], "\n";
			$GLOBALS['notice'][1]();
			CODE;

		exec( escapeshellarg( PHP_BINARY ) . ' -d display_errors=1 -r ' . escapeshellarg( $script ) . ' ' . escapeshellarg( $directory . '/fixwell-connect.php' ) . ' 2>&1', $output, $status );
		unlink( $directory . '/fixwell-connect.php' );
		rmdir( $directory );

		$this->assertSame( 0, $status );
		$this->assertSame( 'admin_notices', $output[0] );
		$this->assertStringContainsString( 'notice-error', $output[1] );
		$this->assertStringContainsString( 'composer install', $output[1] );
	}
}
