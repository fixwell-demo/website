<?php
/**
 * Delivery log.
 *
 * @package Fixwell\Connect
 */

declare(strict_types=1);

namespace Fixwell\Connect\Webhook;

use DateTimeImmutable;
use DateTimeZone;

/**
 * The last 50 deliveries, newest first, in one option. It is public: callers pass masked text only.
 *
 * The list is one row written in one statement, so it cannot be left half written. A named database
 * lock makes reading and writing it one step, so deliveries that run at once do not drop each
 * other's entry.
 */
final class RunLog {

	public const OPTION = 'fixwell_connect_runs';

	private const LIMIT       = 50;
	private const LINE_LENGTH = 500;

	/** Seconds to wait for the lock; after that the run is written without it. */
	private const LOCK_WAIT = 2;

	/**
	 * Adds a run.
	 *
	 * @param string            $input       What came in, masked.
	 * @param string            $output      What went out.
	 * @param int               $duration_ms Time taken.
	 * @param bool              $ok          Whether it succeeded.
	 * @param DateTimeImmutable $at          When.
	 */
	public function add( string $input, string $output, int $duration_ms, bool $ok, DateTimeImmutable $at ): void {
		global $wpdb;

		// Lock names are shared by the whole database server.
		$lock = 'fixwell_runs_' . md5( DB_NAME . $wpdb->prefix );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, %d)', $lock, self::LOCK_WAIT ) );

		// Another request may have written since this one last read the option.
		wp_cache_delete( self::OPTION, 'options' );
		wp_cache_delete( 'notoptions', 'options' );

		$runs = $this->all();
		array_unshift(
			$runs,
			array(
				'at'          => $at->setTimezone( new DateTimeZone( 'UTC' ) )->format( 'Y-m-d\TH:i:s\Z' ),
				'input'       => mb_substr( $input, 0, self::LINE_LENGTH, 'UTF-8' ),
				'output'      => mb_substr( $output, 0, self::LINE_LENGTH, 'UTF-8' ),
				'duration_ms' => max( 0, $duration_ms ),
				'result'      => $ok ? 'ok' : 'error',
			)
		);
		update_option( self::OPTION, array_slice( $runs, 0, self::LIMIT ), false );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $lock ) );
	}

	/**
	 * The runs, newest first.
	 *
	 * @return array<int, array{at: string, input: string, output: string, duration_ms: int, result: string}>
	 */
	public function all(): array {
		$runs = get_option( self::OPTION, array() );

		return is_array( $runs ) ? array_values( $runs ) : array();
	}

	/**
	 * Empties the log.
	 */
	public function clear(): void {
		delete_option( self::OPTION );
	}
}
