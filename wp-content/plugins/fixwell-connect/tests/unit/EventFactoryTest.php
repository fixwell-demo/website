<?php
/**
 * EventFactory tests.
 *
 * @package Fixwell\Connect
 */

declare(strict_types=1);

namespace Fixwell\Connect\Tests\Unit;

use DateTimeImmutable;
use Fixwell\Connect\Inquiry\Inquiry;
use Fixwell\Connect\Webhook\EventFactory;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The `inquiry.created` envelope.
 */
final class EventFactoryTest extends TestCase {

	private const EVENT_ID = '0b9f3c1e-7a4d-4e0a-9c57-2f1d6b8a4e33';

	/**
	 * An inquiry with unicode, a slash and no optional values.
	 */
	private static function inquiry(): Inquiry {
		return new Inquiry( 'Zoë Ångström', 'zoe@example.com', null, 'other', "Line one/two\nLine two", null, null, true, null );
	}

	/**
	 * Contract shape.
	 */
	public function test_builds_the_contract_envelope_with_utc_time(): void {
		$event = ( new EventFactory() )->create( self::inquiry(), 42, self::EVENT_ID, new DateTimeImmutable( '2027-01-01 00:30:05.9+02:00' ) );

		$this->assertSame(
			array(
				'id'          => self::EVENT_ID,
				'type'        => 'inquiry.created',
				'version'     => 1,
				'occurred_at' => '2026-12-31T22:30:05Z',
				'source'      => 'website',
				'data'        => array(
					'inquiry_id'     => 42,
					'name'           => 'Zoë Ångström',
					'email'          => 'zoe@example.com',
					'phone'          => null,
					'service'        => 'other',
					'message'        => "Line one/two\nLine two",
					'preferred_date' => null,
					'postcode'       => null,
					'consent'        => true,
					'page_url'       => null,
				),
			),
			$event
		);
	}

	/**
	 * The bytes that are signed.
	 */
	public function test_encodes_compact_json_with_unescaped_slashes_and_unicode(): void {
		$factory = new EventFactory();
		$event   = $factory->create( self::inquiry(), 1, self::EVENT_ID, new DateTimeImmutable( '2027-01-01T00:00:00Z' ) );
		$body    = $factory->encode( $event );

		$this->assertStringStartsWith( '{"id":"' . self::EVENT_ID . '","type":"inquiry.created","version":1,', $body );
		$this->assertStringContainsString( '"name":"Zoë Ångström"', $body );
		$this->assertStringContainsString( '"message":"Line one/two\nLine two"', $body );
		$this->assertStringNotContainsString( "\n", $body );
		$this->assertSame( $event, json_decode( $body, true ) );
	}

	/**
	 * An id the store did not assign.
	 */
	public function test_refuses_an_inquiry_id_below_one(): void {
		$this->expectException( InvalidArgumentException::class );

		( new EventFactory() )->create( self::inquiry(), 0, self::EVENT_ID, new DateTimeImmutable() );
	}

	/**
	 * Bad event id.
	 *
	 * @param string $event_id Id.
	 */
	#[DataProvider( 'bad_ids' )]
	public function test_refuses_an_event_id_that_is_not_a_uuid( string $event_id ): void {
		$this->expectException( InvalidArgumentException::class );

		( new EventFactory() )->create( self::inquiry(), 1, $event_id, new DateTimeImmutable() );
	}

	/**
	 * Ids the schema would refuse.
	 *
	 * @return array<array{string}>
	 */
	public static function bad_ids(): array {
		return array( array( '' ), array( '42' ), array( self::EVENT_ID . "\n" ) );
	}
}
