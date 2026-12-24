<?php
/**
 * Counter storage.
 *
 * @package Fixwell\Connect
 */

declare(strict_types=1);

namespace Fixwell\Connect\Security;

/**
 * Expiring counters. Keys are at most 100 characters of [a-z0-9_].
 */
interface CounterStore {

	/**
	 * The count, 0 when the key is unknown or expired.
	 *
	 * @param string $key Key.
	 */
	public function get( string $key ): int;

	/**
	 * Adds one and returns the new count.
	 *
	 * @param string $key         Key.
	 * @param int    $ttl_seconds How long the counter must be kept.
	 */
	public function increment( string $key, int $ttl_seconds ): int;
}
