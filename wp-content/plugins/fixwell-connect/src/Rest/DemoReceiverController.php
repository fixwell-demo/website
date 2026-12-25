<?php
/**
 * Built-in webhook receiver.
 *
 * @package Fixwell\Connect
 */

declare(strict_types=1);

namespace Fixwell\Connect\Rest;

use Fixwell\Connect\Config;
use Fixwell\Connect\Support\Clock;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;

/**
 * `POST fixwell/v1/demo-receiver`: verifies an event the way a real receiver would and keeps only
 * what is needed to recognise it again. The signature is the authentication.
 */
final class DemoReceiverController {

	public const ROUTE = '/demo-receiver';

	private const MAX_BYTES = 16384;
	private const TOLERANCE = 300;

	/** A delivery: longer than the window in which its signature is accepted, either side of now. */
	private const DELIVERY_MEMORY = 600;

	/** An event: its retries are due within minutes, but cron can run them much later. */
	private const EVENT_MEMORY = DAY_IN_SECONDS;

	private const UUID = '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/iD';

	/**
	 * Takes the secret and the time.
	 *
	 * @param Config $config Configuration.
	 * @param Clock  $clock  Time.
	 */
	public function __construct(
		private readonly Config $config,
		private readonly Clock $clock
	) {}

	/**
	 * Registers the route. No `args`: WordPress would check them before the signature.
	 */
	public function register(): void {
		register_rest_route(
			'fixwell/v1',
			self::ROUTE,
			array(
				array(
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'receive' ),
					'permission_callback' => array( $this, 'verify' ),
				),
				'schema' => array( $this, 'schema' ),
			)
		);
	}

	/**
	 * Whether the request is signed with the shared secret and fresh. It changes nothing: WordPress
	 * may call it more than once for a request.
	 *
	 * Core does some work before this runs: a body sent as `application/json` that is not JSON is
	 * answered 400 without reaching it, and an oversized body is parsed before the 413 here. Neither
	 * depends on the secret or writes anything.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return true|WP_Error
	 */
	public function verify( WP_REST_Request $request ) {
		$body = (string) $request->get_body();
		if ( strlen( $body ) > self::MAX_BYTES ) {
			return new WP_Error( 'fixwell_too_large', __( 'The body is too large.', 'fixwell-connect' ), array( 'status' => 413 ) );
		}

		$signer    = $this->config->signer();
		$timestamp = (string) $request->get_header( 'X-Fixwell-Timestamp' );
		$valid     = null !== $signer
			&& 'inquiry.created' === $request->get_header( 'X-Fixwell-Event' )
			&& 1 === preg_match( self::UUID, (string) $request->get_header( 'X-Fixwell-Delivery' ) )
			&& 1 === preg_match( '/^\d{1,12}$/D', $timestamp )
			&& $signer->verify(
				(string) $request->get_header( 'X-Fixwell-Signature' ),
				(int) $timestamp,
				$body,
				$this->clock->now()->getTimestamp(),
				self::TOLERANCE
			);

		return $valid ? true : new WP_Error( 'fixwell_unauthorized', __( 'The request is not signed correctly.', 'fixwell-connect' ), array( 'status' => 401 ) );
	}

	/**
	 * Accepts a verified event once. A second delivery of the same event is a retry; the very same
	 * delivery again is a replay.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function receive( WP_REST_Request $request ) {
		$event = json_decode( (string) $request->get_body(), true );
		$id    = is_array( $event ) ? ( $event['id'] ?? null ) : null;
		if ( ! is_string( $id ) || 1 !== preg_match( self::UUID, $id ) ) {
			return new WP_Error( 'fixwell_bad_event', __( 'The body is not an event.', 'fixwell-connect' ), array( 'status' => 400 ) );
		}

		$seen_event    = 'fixwell_replay_e_' . md5( strtolower( $id ) );
		$seen_delivery = 'fixwell_replay_d_' . md5( strtolower( $id . '|' . $request->get_header( 'X-Fixwell-Delivery' ) ) );
		if ( false !== get_transient( $seen_delivery ) ) {
			return new WP_Error( 'fixwell_replay', __( 'This delivery was already received.', 'fixwell-connect' ), array( 'status' => 409 ) );
		}

		$duplicate = false !== get_transient( $seen_event );
		set_transient( $seen_delivery, 1, self::DELIVERY_MEMORY );
		set_transient( $seen_event, 1, self::EVENT_MEMORY );

		return $duplicate
			? new WP_REST_Response(
				array(
					'accepted'  => true,
					'duplicate' => true,
				),
				200
			)
			: new WP_REST_Response( array( 'accepted' => true ), 202 );
	}

	/**
	 * Schema of the event, as far as this receiver reads it.
	 *
	 * @return array<string, mixed>
	 */
	public function schema(): array {
		return array(
			'$schema'    => 'http://json-schema.org/draft-04/schema#',
			'title'      => 'fixwell-event',
			'type'       => 'object',
			'properties' => array(
				'id' => array(
					'type'   => 'string',
					'format' => 'uuid',
				),
			),
		);
	}
}
