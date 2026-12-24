<?php
/**
 * Counters in transients.
 *
 * @package Fixwell\Connect
 */

declare(strict_types=1);

namespace Fixwell\Connect\Security;

/**
 * Keeps the submission counters in transients, so they outlast a restart. Reading and writing are
 * two steps: submissions that arrive at the same instant can pass a limit by their number.
 */
final class TransientCounterStore implements CounterStore {

	/**
	 * The count.
	 *
	 * @param string $key Key.
	 */
	public function get( string $key ): int {
		return (int) get_transient( $key );
	}

	/**
	 * Adds one.
	 *
	 * @param string $key         Key.
	 * @param int    $ttl_seconds Life of the counter.
	 */
	public function increment( string $key, int $ttl_seconds ): int {
		$count = $this->get( $key ) + 1;
		set_transient( $key, $count, $ttl_seconds );

		return $count;
	}
}
