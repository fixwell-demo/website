<?php
/**
 * Settable clock.
 *
 * @package Fixwell\Connect
 */

declare(strict_types=1);

namespace Fixwell\Connect\Tests\Unit;

use DateTimeImmutable;
use Fixwell\Connect\Support\Clock;

/**
 * A clock that says what the test set.
 */
final class FakeClock implements Clock {

	/**
	 * Current time.
	 *
	 * @var DateTimeImmutable
	 */
	private DateTimeImmutable $now;

	/**
	 * Starts at a time.
	 *
	 * @param string $time Any date and time string with an offset.
	 */
	public function __construct( string $time ) {
		$this->set( $time );
	}

	/**
	 * Moves the clock.
	 *
	 * @param string $time Any date and time string with an offset.
	 */
	public function set( string $time ): void {
		$this->now = new DateTimeImmutable( $time );
	}

	/**
	 * Lets time pass.
	 *
	 * @param int $seconds Seconds.
	 */
	public function advance( int $seconds ): void {
		$this->now = $this->now->modify( "+$seconds seconds" );
	}

	/**
	 * The set time.
	 */
	public function now(): DateTimeImmutable {
		return $this->now;
	}
}
