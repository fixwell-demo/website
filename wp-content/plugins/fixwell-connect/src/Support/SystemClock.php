<?php
/**
 * System clock.
 *
 * @package Fixwell\Connect
 */

declare(strict_types=1);

namespace Fixwell\Connect\Support;

use DateTimeImmutable;
use DateTimeZone;

/**
 * The server's clock, in UTC.
 */
final class SystemClock implements Clock {

	/**
	 * Now.
	 */
	public function now(): DateTimeImmutable {
		return new DateTimeImmutable( 'now', new DateTimeZone( 'UTC' ) );
	}
}
