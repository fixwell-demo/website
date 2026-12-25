<?php
/**
 * Removal of the plugin's transients.
 *
 * @package Fixwell\Connect
 */

declare(strict_types=1);

namespace Fixwell\Connect\Support;

/**
 * Every transient of the plugin starts with one of these prefixes. uninstall.php loads this file
 * without the autoloader, so it depends on nothing but WordPress.
 */
final class Transients {

	public const PREFIXES = array( 'fixwell_rl_', 'fixwell_form_', 'fixwell_replay_' );

	/**
	 * Removes them all. With a persistent object cache they are not in the database and simply
	 * expire.
	 */
	public static function delete_all(): void {
		global $wpdb;

		foreach ( self::PREFIXES as $prefix ) {
			// There is no API that lists transients; deleting goes through it, for the cache.
			$names = $wpdb->get_col( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
				$wpdb->prepare(
					"SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s",
					$wpdb->esc_like( '_transient_' . $prefix ) . '%'
				)
			);
			foreach ( $names as $name ) {
				delete_transient( substr( $name, strlen( '_transient_' ) ) );
			}
		}
	}
}
