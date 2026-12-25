<?php
/**
 * DemoReceiverController tests.
 *
 * @package Fixwell\Connect
 */

declare(strict_types=1);

namespace Fixwell\Connect\Tests\Integration;

use Fixwell\Connect\Webhook\Signer;
use WP_REST_Request;
use WP_REST_Response;

/**
 * The built-in receiver accepts only a signed, fresh, not-replayed event.
 */
final class DemoReceiverControllerTest extends IntegrationTestCase {

	private const ID = '11111111-2222-4333-8444-555555555555';

	/**
	 * Set up.
	 */
	public function set_up(): void {
		parent::set_up();

		// The routes under test run on the test's clock.
		$GLOBALS['wp_rest_server'] = null;
		remove_all_actions( 'rest_api_init' );
		add_action( 'rest_api_init', array( $this->plugin, 'register_routes' ) );
	}

	/**
	 * Tear down.
	 */
	public function tear_down(): void {
		$GLOBALS['wp_rest_server'] = null;
		parent::tear_down();
	}

	/**
	 * Headers of a delivery signed now.
	 *
	 * @param string $body Body.
	 * @param int    $offset Offset.
	 * @param string $delivery Delivery.
	 * @param string $secret Secret.
	 * @return array<string, string>
	 */
	private function headers( string $body, int $offset = 0, string $delivery = 'aaaaaaaa-bbbb-4ccc-8ddd-eeeeeeeeeeee', string $secret = self::SECRET ): array {
		$timestamp = $this->clock->now()->getTimestamp() + $offset;

		return array(
			'Content-Type'        => 'application/json',
			'X-Fixwell-Event'     => 'inquiry.created',
			'X-Fixwell-Delivery'  => $delivery,
			'X-Fixwell-Timestamp' => (string) $timestamp,
			'X-Fixwell-Signature' => ( new Signer( $secret ) )->sign( $timestamp, $body ),
		);
	}

	/**
	 * Posts to the receiver.
	 *
	 * @param string                $body    Raw body.
	 * @param array<string, string> $headers Headers.
	 */
	private function receive( string $body, array $headers ): WP_REST_Response {
		$request = new WP_REST_Request( 'POST', '/fixwell/v1/demo-receiver' );
		foreach ( $headers as $name => $value ) {
			$request->set_header( $name, $value );
		}
		$request->set_body( $body );

		return rest_get_server()->dispatch( $request );
	}

	/**
	 * Body.
	 *
	 * @param string $id Id.
	 */
	private function body( string $id = self::ID ): string {
		return '{"id":"' . $id . '","type":"inquiry.created","data":{"message":"Drip \\"drip\\""}}';
	}

	/**
	 * Accepts a signed event.
	 */
	public function test_accepts_a_signed_event(): void {
		$response = $this->receive( $this->body(), $this->headers( $this->body() ) );

		$this->assertSame( 202, $response->get_status() );
		$this->assertSame( array( 'accepted' => true ), $response->get_data() );
	}

	/**
	 * Accepts a timestamp within 300 seconds.
	 *
	 * @param int $offset Offset.
	 * @dataProvider fresh_offsets
	 */
	public function test_accepts_a_timestamp_within_300_seconds( int $offset ): void {
		$this->assertSame( 202, $this->receive( $this->body(), $this->headers( $this->body(), $offset ) )->get_status() );
	}

	/**
	 * Fresh offsets.
	 */
	public static function fresh_offsets(): array {
		return array( array( -300 ), array( 300 ) );
	}

	/**
	 * Refuses a stale timestamp.
	 *
	 * @param int $offset Offset.
	 * @dataProvider stale_offsets
	 */
	public function test_refuses_a_stale_timestamp( int $offset ): void {
		$this->assertSame( 401, $this->receive( $this->body(), $this->headers( $this->body(), $offset ) )->get_status() );
	}

	/**
	 * Stale offsets.
	 */
	public static function stale_offsets(): array {
		return array( array( -301 ), array( 301 ) );
	}

	/**
	 * Refuses a wrong signature and a changed body.
	 */
	public function test_refuses_a_wrong_signature_and_a_changed_body(): void {
		$wrong = $this->headers( $this->body(), 0, 'aaaaaaaa-bbbb-4ccc-8ddd-eeeeeeeeeeee', 'another-test-secret' );
		$this->assertSame( 401, $this->receive( $this->body(), $wrong )->get_status() );
		$this->assertSame( 401, $this->receive( $this->body() . ' ', $this->headers( $this->body() ) )->get_status() );
	}

	/**
	 * Refuses a missing header.
	 *
	 * @param string $header Header.
	 * @dataProvider required_headers
	 */
	public function test_refuses_a_missing_header( string $header ): void {
		$headers = $this->headers( $this->body() );
		unset( $headers[ $header ] );

		$this->assertSame( 401, $this->receive( $this->body(), $headers )->get_status() );
	}

	/**
	 * Required headers.
	 */
	public static function required_headers(): array {
		return array( array( 'X-Fixwell-Event' ), array( 'X-Fixwell-Delivery' ), array( 'X-Fixwell-Timestamp' ), array( 'X-Fixwell-Signature' ) );
	}

	/**
	 * Refuses another event name and a timestamp that is no integer.
	 */
	public function test_refuses_another_event_name_and_a_timestamp_that_is_no_integer(): void {
		$headers = array_merge( $this->headers( $this->body() ), array( 'X-Fixwell-Event' => 'order.created' ) );
		$this->assertSame( 401, $this->receive( $this->body(), $headers )->get_status() );

		$headers                        = $this->headers( $this->body() );
		$headers['X-Fixwell-Timestamp'] = $headers['X-Fixwell-Timestamp'] . '.0';
		$this->assertSame( 401, $this->receive( $this->body(), $headers )->get_status() );
	}

	/**
	 * Refuses everything without a secret.
	 */
	public function test_refuses_everything_without_a_secret(): void {
		$headers = $this->headers( $this->body() );
		$this->configure( self::URL, null );

		$response = $this->receive( $this->body(), $headers );

		$this->assertSame( 401, $response->get_status() );
		$this->assertStringNotContainsString( self::SECRET, wp_json_encode( $response->get_data() ) );
	}

	/**
	 * A replay is a conflict and a retry a duplicate.
	 */
	public function test_a_replay_is_a_conflict_and_a_retry_a_duplicate(): void {
		$this->assertSame( 202, $this->receive( $this->body(), $this->headers( $this->body() ) )->get_status() );
		$this->assertSame( 409, $this->receive( $this->body(), $this->headers( $this->body() ) )->get_status() );

		$retry = $this->receive( $this->body(), $this->headers( $this->body(), 1, 'bbbbbbbb-bbbb-4ccc-8ddd-eeeeeeeeeeee' ) );
		$this->assertSame( 200, $retry->get_status() );
		$this->assertSame(
			array(
				'accepted'  => true,
				'duplicate' => true,
			),
			$retry->get_data()
		);
	}

	/**
	 * The third attempt is due six minutes after the first, and cron can be later still.
	 */
	public function test_an_accepted_event_is_remembered_for_a_day(): void {
		global $wpdb;
		$this->assertSame( 202, $this->receive( $this->body(), $this->headers( $this->body() ) )->get_status() );

		// Fifteen minutes later, for the signature and for what the database remembers.
		$this->clock->advance( 900 );
		$wpdb->query( "UPDATE {$wpdb->options} SET option_value = option_value - 900 WHERE option_name LIKE '\\_transient\\_timeout\\_fixwell\\_replay\\_%'" );
		wp_cache_flush();

		$retry = $this->receive( $this->body(), $this->headers( $this->body(), 0, 'bbbbbbbb-bbbb-4ccc-8ddd-eeeeeeeeeeee' ) );
		$this->assertSame( 200, $retry->get_status() );
		$this->assertTrue( $retry->get_data()['duplicate'] );
		$left = (int) get_option( '_transient_timeout_fixwell_replay_e_' . md5( self::ID ) ) - time();
		$this->assertGreaterThan( DAY_IN_SECONDS - 60, $left );
	}

	/**
	 * Every option and transient row.
	 *
	 * @return array<int, array<string, string>>
	 */
	private function options_rows(): array {
		global $wpdb;

		return $wpdb->get_results( "SELECT option_name, option_value FROM {$wpdb->options} ORDER BY option_name", ARRAY_A );
	}

	/**
	 * WordPress answers this before the signature is looked at; it must give nothing away.
	 */
	public function test_an_unsigned_malformed_body_is_refused_and_writes_nothing(): void {
		global $wpdb;
		$headers = array( 'Content-Type' => 'application/json' );
		rest_get_server();
		$before = $this->options_rows();

		$with = $this->receive( '{"id":', $headers );
		$this->configure( self::URL, null );
		$without = $this->receive( '{"id":', $headers );

		$this->assertGreaterThanOrEqual( 400, $with->get_status() );
		$this->assertLessThan( 500, $with->get_status() );
		$this->assertSame( $with->get_status(), $without->get_status() );
		$this->assertSame( $with->get_data(), $without->get_data() );
		$this->assertSame( $before, $this->options_rows() );
	}

	/**
	 * Refuses a signed body without an event id.
	 *
	 * @param string $body Body.
	 * @dataProvider unusable_bodies
	 */
	public function test_refuses_a_signed_body_without_an_event_id( string $body ): void {
		$response = $this->receive( $body, $this->headers( $body ) );

		$this->assertSame( 400, $response->get_status() );
		$this->assertStringNotContainsString( '<script>', wp_json_encode( $response->get_data() ) );
	}

	/**
	 * Unusable bodies.
	 */
	public static function unusable_bodies(): array {
		return array( array( 'not json' ), array( '{}' ), array( '"text"' ), array( '{"id":"<script>"}' ), array( '{"id":["x"]}' ), array( '' ) );
	}

	/**
	 * Refuses more than 16 kib.
	 */
	public function test_refuses_more_than_16_kib(): void {
		$body = '{"id":"' . self::ID . '","x":"' . str_repeat( 'a', 16384 ) . '"}';

		$this->assertSame( 413, $this->receive( $body, $this->headers( $body ) )->get_status() );
	}

	/**
	 * It stores only the replay keys.
	 */
	public function test_it_stores_only_the_replay_keys(): void {
		$this->receive( $this->body(), $this->headers( $this->body() ) );

		$this->assertSame( array(), $this->stored() );
		$this->assertSame( array(), $this->plugin->run_log()->all() );
		$this->assertSame( array(), $this->requests );
	}

	/**
	 * Accepts what the dispatcher sends.
	 */
	public function test_accepts_what_the_dispatcher_sends(): void {
		$id = $this->plugin->repository()->save(
			new \Fixwell\Connect\Inquiry\Inquiry( 'Ines D.', 'ines@example.com', null, 'other', 'Hello <2 \\ there', null, null, true, null )
		);
		$this->plugin->dispatcher()->dispatch( $id );
		$sent = $this->requests[0]['args'];

		$this->assertSame( 202, $this->receive( $sent['body'], $sent['headers'] )->get_status() );
	}
}
