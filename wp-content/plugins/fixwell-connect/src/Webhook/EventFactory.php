<?php
/**
 * Webhook events.
 *
 * @package Fixwell\Connect
 */

declare(strict_types=1);

namespace Fixwell\Connect\Webhook;

use DateTimeImmutable;
use DateTimeZone;
use Fixwell\Connect\Inquiry\Inquiry;
use InvalidArgumentException;

/**
 * Builds the `inquiry.created` event of contracts/inquiry.created.json.
 */
final class EventFactory {

	private const UUID = '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/iD';

	/**
	 * The event envelope.
	 *
	 * @param Inquiry           $inquiry     Validated inquiry.
	 * @param int               $inquiry_id  Id it was stored under.
	 * @param string            $event_id    UUID, the same for every retry of this event.
	 * @param DateTimeImmutable $occurred_at Time of submission, any time zone.
	 * @return array{id: string, type: string, version: int, occurred_at: string, source: string, data: array<string, mixed>}
	 * @throws InvalidArgumentException When an id cannot be valid.
	 */
	public function create( Inquiry $inquiry, int $inquiry_id, string $event_id, DateTimeImmutable $occurred_at ): array {
		if ( $inquiry_id < 1 ) {
			throw new InvalidArgumentException( 'The inquiry id must be 1 or more.' );
		}
		if ( 1 !== preg_match( self::UUID, $event_id ) ) {
			throw new InvalidArgumentException( 'The event id must be a UUID.' );
		}

		return array(
			'id'          => $event_id,
			'type'        => 'inquiry.created',
			'version'     => 1,
			'occurred_at' => $occurred_at->setTimezone( new DateTimeZone( 'UTC' ) )->format( 'Y-m-d\TH:i:s\Z' ),
			'source'      => 'website',
			'data'        => array(
				'inquiry_id'     => $inquiry_id,
				'name'           => $inquiry->name,
				'email'          => $inquiry->email,
				'phone'          => $inquiry->phone,
				'service'        => $inquiry->service,
				'message'        => $inquiry->message,
				'preferred_date' => $inquiry->preferred_date,
				'postcode'       => $inquiry->postcode,
				'consent'        => $inquiry->consent,
				'page_url'       => $inquiry->page_url,
			),
		);
	}

	/**
	 * The request body: these bytes are signed and sent.
	 *
	 * @param array<string, mixed> $event Event from create().
	 * @throws \JsonException When a value is not valid UTF-8.
	 */
	public function encode( array $event ): string {
		// Plain PHP on purpose (no WordPress here), and an error rather than wp_json_encode()'s repair.
		return json_encode( $event, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR ); // phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode
	}
}
