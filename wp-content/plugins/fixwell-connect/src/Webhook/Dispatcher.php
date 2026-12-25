<?php
/**
 * Webhook delivery.
 *
 * @package Fixwell\Connect
 */

declare(strict_types=1);

namespace Fixwell\Connect\Webhook;

use Closure;
use Fixwell\Connect\Config;
use Fixwell\Connect\Inquiry\Inquiry;
use Fixwell\Connect\Inquiry\InquiryRepository;
use Fixwell\Connect\Support\Clock;
use Fixwell\Connect\Support\Mask;
use WP_Error;

/**
 * Sends the event of an inquiry, signed, and tries again twice. Every attempt is a run. The next
 * attempt is scheduled before a request leaves, so that a process that dies during it loses nothing.
 */
final class Dispatcher {

	public const HOOK = 'fixwell_connect_retry';

	private const ATTEMPTS = 3;

	/** Seconds before attempt 2 and attempt 3. */
	private const DELAYS = array(
		1 => 60,
		2 => 300,
	);

	private const TIMEOUT = 3;

	/** Room kept in a run's input for what follows the masked inquiry. */
	private const LINE_LENGTH = 450;

	/**
	 * Takes its collaborators.
	 *
	 * @param Config            $config       Receiver and secret.
	 * @param InquiryRepository $repository   Inquiries.
	 * @param RunLog            $log          Runs.
	 * @param EventFactory      $events       Events.
	 * @param Clock             $clock        Time.
	 * @param Closure           $http         Like wp_remote_post().
	 * @param Closure           $uuid         Returns a new UUID.
	 */
	public function __construct(
		private readonly Config $config,
		private readonly InquiryRepository $repository,
		private readonly RunLog $log,
		private readonly EventFactory $events,
		private readonly Clock $clock,
		private readonly Closure $http,
		private readonly Closure $uuid
	) {}

	/**
	 * Builds and keeps the event, and makes the first attempt at once.
	 *
	 * @param int $inquiry_id Stored inquiry.
	 */
	public function dispatch( int $inquiry_id ): void {
		$inquiry = $this->repository->find( $inquiry_id );
		if ( null === $inquiry ) {
			return;
		}

		if ( null === $this->repository->event_body( $inquiry_id ) ) {
			$event = $this->events->create( $inquiry, $inquiry_id, ( $this->uuid )(), $this->clock->now() );
			$this->repository->store_event( $inquiry_id, $event['id'], $this->events->encode( $event ) );
		}

		$this->attempt( $inquiry_id, $inquiry, 1 );
	}

	/**
	 * A later attempt, run by cron. Does nothing when the inquiry is gone.
	 *
	 * @param int $inquiry_id Stored inquiry.
	 * @param int $attempt    2 or 3; 1 when the first one could not be made at once.
	 */
	public function retry( int $inquiry_id, int $attempt ): void {
		$inquiry = $this->repository->find( $inquiry_id );
		if ( null !== $inquiry && $attempt >= 1 && $attempt <= self::ATTEMPTS ) {
			$this->attempt( $inquiry_id, $inquiry, $attempt );
		}
	}

	/**
	 * One request and its run. Each attempt is made once, and none after a success.
	 *
	 * @param int     $inquiry_id Stored inquiry.
	 * @param Inquiry $inquiry    The inquiry.
	 * @param int     $attempt    1 to 3.
	 */
	private function attempt( int $inquiry_id, Inquiry $inquiry, int $attempt ): void {
		$claim = $this->repository->claim_attempt( $inquiry_id, $attempt );
		if ( InquiryRepository::SPENT === $claim ) {
			return;
		}

		$line  = mb_substr( Mask::inquiry_line( $inquiry ), 0, self::LINE_LENGTH, 'UTF-8' );
		$input = sprintf( '%s → inquiry.created, attempt %d/%d', $line, $attempt, self::ATTEMPTS );

		if ( InquiryRepository::BUSY === $claim ) {
			// The same attempt, not the next one: this one was not made.
			$this->schedule( $this->clock->now()->getTimestamp() + self::DELAYS[1], $inquiry_id, $attempt );
			$this->log->add( $input, 'skipped: busy', 0, false, $this->clock->now() );
			return;
		}

		$url    = $this->config->webhook_url();
		$signer = $this->config->signer();
		$body   = $this->repository->event_body( $inquiry_id );
		if ( null === $url || null === $signer || null === $body ) {
			$reason = match ( true ) {
				null === $url    => 'no receiver configured',
				null === $signer => 'no secret configured',
				default          => 'no stored event',
			};
			$this->log->add( $input, 'skipped: ' . $reason, 0, false, $this->clock->now() );
			return;
		}

		$timestamp = $this->clock->now()->getTimestamp();
		// Before the request: should this process die during it, this is what tries again.
		if ( isset( self::DELAYS[ $attempt ] ) ) {
			$this->schedule( $timestamp + self::DELAYS[ $attempt ], $inquiry_id, $attempt + 1 );
		}
		$started  = hrtime( true );
		$response = ( $this->http )(
			$url,
			array(
				'headers'     => array(
					'Content-Type'        => 'application/json',
					'X-Fixwell-Event'     => 'inquiry.created',
					'X-Fixwell-Delivery'  => ( $this->uuid )(),
					'X-Fixwell-Timestamp' => (string) $timestamp,
					'X-Fixwell-Signature' => $signer->sign( $timestamp, $body ),
				),
				'body'        => $body,
				'timeout'     => self::TIMEOUT,
				'redirection' => 0,
				'blocking'    => true,
				'sslverify'   => true,
				'user-agent'  => 'Fixwell-Connect/' . FIXWELL_CONNECT_VERSION,
			)
		);
		$duration = (int) round( ( hrtime( true ) - $started ) / 1e6 );

		$status = is_wp_error( $response ) ? 0 : (int) wp_remote_retrieve_response_code( $response );
		$ok     = $status >= 200 && $status < 300;
		// Only the status code is kept: the answer and its wording belong to the receiver.
		$output = is_wp_error( $response )
			? $this->transport_error( $response )
			: trim( $status . ' ' . get_status_header_desc( $status ) );

		if ( $ok ) {
			$this->repository->mark_delivered( $inquiry_id );
			wp_clear_scheduled_hook( self::HOOK, array( $inquiry_id, $attempt + 1 ) );
		}
		$this->log->add( $input, $output, $duration, $ok, $this->clock->now() );
	}

	/**
	 * Has cron make an attempt.
	 *
	 * @param int $at         Unix seconds.
	 * @param int $inquiry_id Stored inquiry.
	 * @param int $attempt    1 to 3.
	 */
	private function schedule( int $at, int $inquiry_id, int $attempt ): void {
		wp_schedule_single_event( $at, self::HOOK, array( $inquiry_id, $attempt ) );
	}

	/**
	 * The kind of a failed request. The message itself can contain the address and is not used.
	 *
	 * @param WP_Error $error Error.
	 */
	private function transport_error( WP_Error $error ): string {
		$code = preg_match( '/cURL error (\d+)/', $error->get_error_message(), $match ) ? (int) $match[1] : 0;

		return match ( $code ) {
			28         => 'timeout',
			6          => 'host not found',
			7          => 'connection failed',
			35, 51, 60 => 'TLS error',
			default    => 'transport error',
		};
	}
}
