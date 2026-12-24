<?php
/**
 * In-memory counter store.
 *
 * @package Fixwell\Connect
 */

declare(strict_types=1);

namespace Fixwell\Connect\Tests\Unit;

use Fixwell\Connect\Security\CounterStore;

/**
 * Counters in an array; expiry is recorded, not applied.
 */
final class InMemoryCounterStore implements CounterStore {

	/**
	 * Count per key.
	 *
	 * @var array<string, int>
	 */
	public array $counts = array();

	/**
	 * Lifetime per key.
	 *
	 * @var array<string, int>
	 */
	public array $ttls = array();

	/**
	 * The count, 0 when unknown.
	 *
	 * @param string $key Key.
	 */
	public function get( string $key ): int {
		return $this->counts[ $key ] ?? 0;
	}

	/**
	 * Adds one.
	 *
	 * @param string $key         Key.
	 * @param int    $ttl_seconds Lifetime.
	 */
	public function increment( string $key, int $ttl_seconds ): int {
		$this->ttls[ $key ]   = $ttl_seconds;
		$this->counts[ $key ] = $this->get( $key ) + 1;

		return $this->counts[ $key ];
	}
}
