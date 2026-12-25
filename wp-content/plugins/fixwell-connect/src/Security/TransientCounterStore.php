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
 * two steps: the caller holds a lock around them (see SubmissionHandler).
 */
final class TransientCounterStore implements CounterStore {

	/**
	 * The count.
	 *
	 * @param string $key Key.
	 */
	public function get( string $key ): int {
		// Another request may have counted since this one last read the value. With a persistent
		// object cache the transient is shared there, and deleting it would lose the count.
		if ( ! wp_using_ext_object_cache() ) {
			wp_cache_delete( '_transient_' . $key, 'options' );
			wp_cache_delete( '_transient_timeout_' . $key, 'options' );
			wp_cache_delete( 'notoptions', 'options' );
		}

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
