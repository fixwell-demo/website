<?php
/**
 * Submission limits.
 *
 * @package Fixwell\Connect
 */

declare(strict_types=1);

namespace Fixwell\Connect\Security;

use DateTimeZone;
use Fixwell\Connect\Support\Clock;
use InvalidArgumentException;
use SensitiveParameter;

/**
 * Limits submissions per client and clock hour, and for the whole site per UTC day.
 */
final class RateLimiter {

	public const OK           = 'ok';
	public const CLIENT_LIMIT = 'client_limit';
	public const SITE_LIMIT   = 'site_limit';

	public const PER_CLIENT_PER_HOUR = 5;
	public const PER_SITE_PER_DAY    = 200;

	/** Submissions one client may have refused in an hour; looser than what it may get accepted. */
	public const REFUSED_PER_CLIENT_PER_HOUR = 30;

	private const HOUR = 3600;
	private const DAY  = 86400;

	/**
	 * Takes the storage, the time and the limits.
	 *
	 * @param CounterStore $store               Counters.
	 * @param Clock        $clock               Time.
	 * @param int          $per_client_per_hour Submissions one client may make in an hour.
	 * @param int          $per_site_per_day    Submissions the site accepts in a day.
	 * @param string       $prefix              Start of the counter keys; limiters that count different things differ in it.
	 */
	public function __construct(
		private readonly CounterStore $store,
		private readonly Clock $clock,
		private readonly int $per_client_per_hour = self::PER_CLIENT_PER_HOUR,
		private readonly int $per_site_per_day = self::PER_SITE_PER_DAY,
		private readonly string $prefix = 'fixwell_rl_'
	) {}

	/**
	 * A stable key for a client that does not reveal its address. An IPv6 client is its /64.
	 *
	 * @param string $remote_address Client address.
	 * @param string $salt           Secret of the installation.
	 * @throws InvalidArgumentException When the salt is empty.
	 */
	public static function client_key(
		string $remote_address,
		#[SensitiveParameter]
		string $salt
	): string {
		if ( '' === $salt ) {
			throw new InvalidArgumentException( 'The salt is empty.' );
		}

		return hash_hmac( 'sha256', self::network( $remote_address ), $salt );
	}

	/**
	 * What counts as one client. A subscriber holds a whole IPv6 /64 and can change the rest at
	 * will, so only the prefix is used. An IPv4 address written as IPv6 is that IPv4 address.
	 * Anything else is taken as it is.
	 *
	 * @param string $address Client address.
	 */
	private static function network( string $address ): string {
		if ( false === filter_var( $address, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6 ) ) {
			return $address;
		}

		$bytes = (string) inet_pton( $address );
		if ( str_starts_with( $bytes, str_repeat( "\0", 10 ) . "\xff\xff" ) ) {
			return (string) inet_ntop( substr( $bytes, 12 ) );
		}

		return inet_ntop( substr( $bytes, 0, 8 ) . str_repeat( "\0", 8 ) ) . '/64';
	}

	/**
	 * Whether one more submission is allowed. Counts nothing.
	 *
	 * @param string $client_key Key from client_key().
	 * @return string self::OK, self::CLIENT_LIMIT or self::SITE_LIMIT.
	 */
	public function check( string $client_key ): string {
		if ( $this->store->get( $this->client_counter( $client_key ) ) >= $this->per_client_per_hour ) {
			return self::CLIENT_LIMIT;
		}

		return $this->store->get( $this->site_counter() ) >= $this->per_site_per_day ? self::SITE_LIMIT : self::OK;
	}

	/**
	 * Counts one submission.
	 *
	 * @param string $client_key Key from client_key().
	 */
	public function hit( string $client_key ): void {
		$this->store->increment( $this->client_counter( $client_key ), self::HOUR );
		$this->store->increment( $this->site_counter(), self::DAY );
	}

	/**
	 * Counter of one client in the current hour.
	 *
	 * @param string $client_key Client.
	 */
	private function client_counter( string $client_key ): string {
		return $this->prefix . 'c_' . $client_key . '_' . $this->window( 'YmdH' );
	}

	/**
	 * Counter of the site on the current day.
	 */
	private function site_counter(): string {
		return $this->prefix . 's_' . $this->window( 'Ymd' );
	}

	/**
	 * The current window, always read in UTC.
	 *
	 * @param string $format Date format.
	 */
	private function window( string $format ): string {
		return $this->clock->now()->setTimezone( new DateTimeZone( 'UTC' ) )->format( $format );
	}
}
