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
use InvalidArgumentException;
use JsonException;
use WP_Error;

/**
 * Sends the event of an inquiry, signed, and tries again twice. Every attempt is a run.
 *
 * What is still to be sent is kept with each inquiry, and deliver_due() sends it. Nothing is
 * scheduled per inquiry: WordPress keeps all scheduled events in one option, so requests that run
 * at once would erase each other's.
 */
final class Dispatcher {

	/** The one recurring event that calls deliver_due(). */
	public const SWEEP_HOOK = 'fixwell_connect_sweep';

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
	 * Makes the next attempt of an inquiry, if one is due. The form calls this for the first.
	 *
	 * @param int $inquiry_id Stored inquiry.
	 * @return bool Whether an attempt was made or recorded as skipped for good.
	 */
	public function attempt( int $inquiry_id ): bool {
		$inquiry = $this->repository->find( $inquiry_id );
		if ( null === $inquiry ) {
			return false;
		}

		try {
			$attempt = $this->repository->claim_attempt(
				$inquiry_id,
				$this->clock->now()->getTimestamp(),
				self::DELAYS,
				fn() => $this->store_event( $inquiry_id, $inquiry )
			);
		} catch ( InvalidArgumentException | JsonException $error ) {
			// An inquiry whose event cannot be built is finished here: left due, it would fail the
			// same way on every sweep and keep the ones behind it waiting. Only the two errors of
			// building are caught: a failed write is not a reason to give an inquiry up.
			$this->repository->mark_skipped( $inquiry_id );
			$line = mb_substr( Mask::inquiry_line( $inquiry ), 0, self::LINE_LENGTH, 'UTF-8' );
			$this->log->add( $line . ' → inquiry.created', 'skipped: no event could be built', 0, false, $this->clock->now() );
			return true;
		}
		if ( InquiryRepository::NOT_DUE === $attempt ) {
			return false;
		}

		$busy = InquiryRepository::BUSY === $attempt;
		if ( $busy ) {
			$attempt = min( self::ATTEMPTS, $this->repository->attempts_made( $inquiry_id ) + 1 );
		}
		$line  = mb_substr( Mask::inquiry_line( $inquiry ), 0, self::LINE_LENGTH, 'UTF-8' );
		$input = sprintf( '%s → inquiry.created, attempt %d/%d', $line, $attempt, self::ATTEMPTS );
		if ( $busy ) {
			// Nothing was taken, so the next sweep finds it as it is.
			$this->log->add( $input, 'skipped: busy', 0, false, $this->clock->now() );
			return false;
		}

		$this->send( $inquiry_id, $input );

		return true;
	}

	/**
	 * Makes every attempt that is due. Safe to run at once with itself and with the form: the claim
	 * decides who sends.
	 *
	 * @param int $limit Inquiries looked at.
	 * @return int Attempts made.
	 */
	public function deliver_due( int $limit = 20 ): int {
		$made = 0;
		foreach ( $this->repository->due_ids( $this->clock->now()->getTimestamp(), self::ATTEMPTS, $limit ) as $inquiry_id ) {
			$made += (int) $this->attempt( $inquiry_id );
		}

		return $made;
	}

	/**
	 * Builds the event and keeps it, so that every attempt sends the same bytes.
	 *
	 * @param int     $inquiry_id Stored inquiry.
	 * @param Inquiry $inquiry    The inquiry.
	 */
	private function store_event( int $inquiry_id, Inquiry $inquiry ): void {
		$event = $this->events->create( $inquiry, $inquiry_id, ( $this->uuid )(), $this->clock->now() );
		$this->repository->store_event( $inquiry_id, $event['id'], $this->events->encode( $event ) );
	}

	/**
	 * One request of a claimed attempt, and its run.
	 *
	 * @param int    $inquiry_id Stored inquiry.
	 * @param string $input      The run's input.
	 */
	private function send( int $inquiry_id, string $input ): void {
		$url    = $this->config->webhook_url();
		$signer = $this->config->signer();
		$body   = $this->repository->event_body( $inquiry_id );
		if ( null === $url || null === $signer || null === $body ) {
			$reason = match ( true ) {
				null === $url    => 'no receiver configured',
				null === $signer => 'no secret configured',
				default          => 'no stored event',
			};
			$this->repository->mark_skipped( $inquiry_id );
			$this->log->add( $input, 'skipped: ' . $reason, 0, false, $this->clock->now() );
			return;
		}

		$timestamp = $this->clock->now()->getTimestamp();
		$started   = hrtime( true );
		$response  = ( $this->http )(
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
		$duration  = (int) round( ( hrtime( true ) - $started ) / 1e6 );

		$status = is_wp_error( $response ) ? 0 : (int) wp_remote_retrieve_response_code( $response );
		$ok     = $status >= 200 && $status < 300;
		// Only the status code is kept: the answer and its wording belong to the receiver.
		$output = is_wp_error( $response )
			? $this->transport_error( $response )
			: trim( $status . ' ' . get_status_header_desc( $status ) );

		if ( $ok ) {
			$this->repository->mark_delivered( $inquiry_id );
		}
		$this->log->add( $input, $output, $duration, $ok, $this->clock->now() );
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
