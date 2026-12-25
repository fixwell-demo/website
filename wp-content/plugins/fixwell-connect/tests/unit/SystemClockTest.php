<?php
/**
 * SystemClock tests.
 *
 * @package Fixwell\Connect
 */

declare(strict_types=1);

namespace Fixwell\Connect\Tests\Unit;

use Fixwell\Connect\Support\SystemClock;
use PHPUnit\Framework\TestCase;

/**
 * The real clock.
 */
final class SystemClockTest extends TestCase {

	/**
	 * Now, in UTC.
	 */
	public function test_gives_the_current_time_in_utc(): void {
		$before = time();
		$now    = ( new SystemClock() )->now();

		$this->assertSame( 'UTC', $now->getTimezone()->getName() );
		$this->assertGreaterThanOrEqual( $before, $now->getTimestamp() );
		$this->assertLessThanOrEqual( time(), $now->getTimestamp() );
	}
}
