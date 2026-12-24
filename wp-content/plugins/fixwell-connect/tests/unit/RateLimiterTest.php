<?php
/**
 * RateLimiter tests.
 *
 * @package Fixwell\Connect
 */

declare(strict_types=1);

namespace Fixwell\Connect\Tests\Unit;

use Fixwell\Connect\Security\RateLimiter;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

/**
 * Submission limits per client and for the site.
 */
final class RateLimiterTest extends TestCase {

	/**
	 * Counters.
	 *
	 * @var InMemoryCounterStore
	 */
	private InMemoryCounterStore $store;

	/**
	 * Time.
	 *
	 * @var FakeClock
	 */
	private FakeClock $clock;

	/**
	 * Fresh fakes.
	 */
	protected function setUp(): void {
		$this->store = new InMemoryCounterStore();
		$this->clock = new FakeClock( '2027-06-15T10:30:00Z' );
	}

	/**
	 * Counts submissions.
	 *
	 * @param RateLimiter $limiter Limiter.
	 * @param string      $client  Client key.
	 * @param int         $times   How many.
	 */
	private static function hit( RateLimiter $limiter, string $client, int $times ): void {
		for ( $i = 0; $i < $times; $i++ ) {
			$limiter->hit( $client );
		}
	}

	/**
	 * Default client limit.
	 */
	public function test_allows_the_fifth_submission_of_an_hour_and_refuses_the_sixth(): void {
		$limiter = new RateLimiter( $this->store, $this->clock );
		self::hit( $limiter, 'a', 4 );

		$this->assertSame( 'ok', $limiter->check( 'a' ) );
		$limiter->hit( 'a' );
		$this->assertSame( 'client_limit', $limiter->check( 'a' ) );
		$this->assertSame( 'ok', $limiter->check( 'b' ) );
	}

	/**
	 * Checking is free.
	 */
	public function test_check_does_not_count(): void {
		$limiter = new RateLimiter( $this->store, $this->clock, 1 );
		$limiter->check( 'a' );
		$limiter->check( 'a' );

		$this->assertSame( 'ok', $limiter->check( 'a' ) );
		$this->assertSame( array(), $this->store->counts );
	}

	/**
	 * Default site limit.
	 */
	public function test_refuses_everyone_after_200_submissions_in_a_day(): void {
		$limiter = new RateLimiter( $this->store, $this->clock );
		for ( $i = 0; $i < 199; $i++ ) {
			$limiter->hit( "client-$i" );
		}

		$this->assertSame( 'ok', $limiter->check( 'new' ) );
		$limiter->hit( 'last' );
		$this->assertSame( 'site_limit', $limiter->check( 'new' ) );
	}

	/**
	 * Both limits reached.
	 */
	public function test_reports_the_client_limit_first(): void {
		$limiter = new RateLimiter( $this->store, $this->clock, 1, 1 );
		$limiter->hit( 'a' );

		$this->assertSame( 'client_limit', $limiter->check( 'a' ) );
		$this->assertSame( 'site_limit', $limiter->check( 'b' ) );
	}

	/**
	 * Hour window.
	 */
	public function test_the_client_count_starts_again_with_the_next_clock_hour(): void {
		$limiter = new RateLimiter( $this->store, $this->clock, 1 );
		$limiter->hit( 'a' );

		$this->clock->set( '2027-06-15T10:59:59Z' );
		$this->assertSame( 'client_limit', $limiter->check( 'a' ) );
		$this->clock->set( '2027-06-15T11:00:00Z' );
		$this->assertSame( 'ok', $limiter->check( 'a' ) );
	}

	/**
	 * Day window.
	 */
	public function test_the_site_count_starts_again_at_utc_midnight_whatever_the_clocks_zone(): void {
		$limiter = new RateLimiter( $this->store, $this->clock, 5, 1 );
		$limiter->hit( 'a' );

		// Already the 16th locally, still the 15th in UTC.
		$this->clock->set( '2027-06-16T01:00:00+02:00' );
		$this->assertSame( 'site_limit', $limiter->check( 'b' ) );
		$this->clock->set( '2027-06-16T00:00:00Z' );
		$this->assertSame( 'ok', $limiter->check( 'b' ) );
	}

	/**
	 * Expiry handed to the store.
	 */
	public function test_counters_expire_with_their_window(): void {
		( new RateLimiter( $this->store, $this->clock ) )->hit( 'a' );

		$this->assertSame( array( 3600, 86400 ), array_values( $this->store->ttls ) );
	}

	/**
	 * Addresses are not stored.
	 */
	public function test_client_key_is_a_salted_hash_of_the_address(): void {
		$key = RateLimiter::client_key( '192.0.2.10', 'test-salt' );

		$this->assertMatchesRegularExpression( '/^[0-9a-f]{64}$/', $key );
		$this->assertSame( $key, RateLimiter::client_key( '192.0.2.10', 'test-salt' ) );
		$this->assertNotSame( $key, RateLimiter::client_key( '192.0.2.11', 'test-salt' ) );
		$this->assertNotSame( $key, RateLimiter::client_key( '192.0.2.10', 'other-salt' ) );
	}

	/**
	 * A salt is needed.
	 */
	public function test_client_key_refuses_an_empty_salt(): void {
		$this->expectException( InvalidArgumentException::class );

		RateLimiter::client_key( '192.0.2.10', '' );
	}
}
