<?php
/**
 * Configuration.
 *
 * @package Fixwell\Connect
 */

declare(strict_types=1);

namespace Fixwell\Connect;

use Fixwell\Connect\Webhook\Signer;

/**
 * The only place that reads the environment. The secret leaves this class as a Signer only, so
 * nothing that renders or logs can get hold of it.
 */
final class Config {

	private const MAX_LIMIT = 100000;

	/**
	 * Submissions one visitor may make in an hour, when the environment says so. For tests.
	 */
	public function limit_per_client(): ?int {
		return $this->limit( 'FIXWELL_LIMIT_PER_CLIENT_PER_HOUR' );
	}

	/**
	 * Submissions the site accepts in a day, when the environment says so. For tests.
	 */
	public function limit_per_site(): ?int {
		return $this->limit( 'FIXWELL_LIMIT_PER_SITE_PER_DAY' );
	}

	/**
	 * Refused submissions one visitor may make in an hour, when the environment says so. For tests.
	 */
	public function limit_refused_per_client(): ?int {
		return $this->limit( 'FIXWELL_LIMIT_REFUSED_PER_CLIENT_PER_HOUR' );
	}

	/**
	 * Receiver address, or null when there is none that is http or https.
	 */
	public function webhook_url(): ?string {
		$url = trim( (string) getenv( 'FIXWELL_WEBHOOK_URL' ) );

		return 1 === preg_match( '~^https?://[^\s/]~i', $url ) ? $url : null;
	}

	/**
	 * Whether a usable secret is set.
	 */
	public function has_secret(): bool {
		return null !== $this->signer();
	}

	/**
	 * Signs and verifies with the shared secret, or null without one.
	 */
	public function signer(): ?Signer {
		$secret = (string) getenv( 'FIXWELL_WEBHOOK_SECRET' );

		return '' === trim( $secret ) ? null : new Signer( $secret );
	}

	/**
	 * A whole number from 1 to 100000, written plainly; anything else is ignored.
	 *
	 * @param string $name Variable.
	 */
	private function limit( string $name ): ?int {
		$value = (string) getenv( $name );

		return 1 === preg_match( '/^[1-9][0-9]{0,5}$/D', $value ) && (int) $value <= self::MAX_LIMIT ? (int) $value : null;
	}
}
