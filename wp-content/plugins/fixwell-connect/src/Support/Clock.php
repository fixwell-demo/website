<?php
/**
 * Clock.
 *
 * @package Fixwell\Connect
 */

declare(strict_types=1);

namespace Fixwell\Connect\Support;

use DateTimeImmutable;

/**
 * The current time, replaceable in tests.
 */
interface Clock {

	/**
	 * Now.
	 */
	public function now(): DateTimeImmutable;
}
