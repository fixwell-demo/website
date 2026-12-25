<?php
/**
 * Webhook signature.
 *
 * @package Fixwell\Connect
 */

declare(strict_types=1);

namespace Fixwell\Connect\Webhook;

use InvalidArgumentException;
use SensitiveParameter;

/**
 * Signs and verifies a webhook body with a shared secret: HMAC-SHA256 over "<timestamp>.<raw body>".
 */
final class Signer {

	/**
	 * Takes the shared secret.
	 *
	 * @param string $secret Shared secret of the sender and receiver pair.
	 * @throws InvalidArgumentException When the secret is empty or only whitespace.
	 */
	public function __construct(
		#[SensitiveParameter]
		private readonly string $secret
	) {
		if ( '' === trim( $secret ) ) {
			throw new InvalidArgumentException( 'The webhook secret is empty.' );
		}
	}

	/**
	 * The value of the X-Fixwell-Signature header.
	 *
	 * @param int    $timestamp Unix seconds, also sent as X-Fixwell-Timestamp.
	 * @param string $body      Raw request body, exactly as sent.
	 * @return string `sha256=` followed by lowercase hex.
	 */
	public function sign( int $timestamp, string $body ): string {
		return 'sha256=' . hash_hmac( 'sha256', $timestamp . '.' . $body, $this->secret );
	}

	/**
	 * Checks a received signature and the age of its timestamp, comparing in constant time.
	 *
	 * @param string $signature_header Received X-Fixwell-Signature value.
	 * @param int    $timestamp        Received X-Fixwell-Timestamp value.
	 * @param string $body             Raw request body.
	 * @param int    $now              Receiver's clock, Unix seconds.
	 * @param int    $tolerance        Largest accepted difference in seconds, either direction.
	 */
	public function verify( string $signature_header, int $timestamp, string $body, int $now, int $tolerance = 300 ): bool {
		// A malformed header needs no check of its own: it cannot equal the expected value.
		return hash_equals( $this->sign( $timestamp, $body ), $signature_header ) && abs( $now - $timestamp ) <= $tolerance;
	}

	/**
	 * Keeps the secret out of dumps.
	 *
	 * @return array<string, string>
	 */
	public function __debugInfo(): array {
		return array( 'secret' => '(hidden)' );
	}
}
