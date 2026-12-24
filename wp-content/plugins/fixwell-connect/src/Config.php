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
}
