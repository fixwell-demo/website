<?php
/**
 * Dispatcher tests.
 *
 * @package Fixwell\Connect
 */

declare(strict_types=1);

namespace Fixwell\Connect\Tests\Integration;

use Fixwell\Connect\Inquiry\Inquiry;
use Fixwell\Connect\Webhook\Signer;
use RuntimeException;
use WP_Error;
use wpdb;

/**
 * The request that leaves the site, its retries and its runs.
 */
final class DispatcherTest extends IntegrationTestCase {

	private const UUID = '/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/';

	/**
	 * Save.
	 */
	private function save(): int {
		return $this->plugin->repository()->save(
			new Inquiry( 'Ines Demarest', 'ines.d@example.com', '555-0142', 'plumbing', "A \"leak\" \\ under the sink.\nPlease call: héllo <2 bar.", null, 'NB1 4QF', true, null )
		);
	}

	/**
	 * Dispatch.
	 */
	private function dispatch(): int {
		$id = $this->save();
		$this->plugin->dispatcher()->dispatch( $id );

		return $id;
	}

	/**
	 * Delay of the retry that is waiting, or null.
	 *
	 * @param int $id Id.
	 * @param int $attempt Attempt.
	 */
	private function scheduled( int $id, int $attempt ): ?int {
		$at = wp_next_scheduled( 'fixwell_connect_retry', array( $id, $attempt ) );

		return false === $at ? null : $at - $this->clock->now()->getTimestamp();
	}

	/**
	 * Sends the contract request.
	 */
	public function test_sends_the_contract_request(): void {
		$id      = $this->dispatch();
		$request = $this->requests[0];
		$args    = $request['args'];
		$headers = $args['headers'];

		$this->assertSame( self::URL, $request['url'] );
		$this->assertSame( 'POST', $args['method'] );
		$this->assertEquals( 3, $args['timeout'] );
		$this->assertSame( 0, $args['redirection'] );
		$this->assertTrue( $args['blocking'] );
		$this->assertTrue( $args['sslverify'] );
		$this->assertSame( 'Fixwell-Connect/' . FIXWELL_CONNECT_VERSION, $args['user-agent'] );

		$this->assertSame( array( 'Content-Type', 'X-Fixwell-Event', 'X-Fixwell-Delivery', 'X-Fixwell-Timestamp', 'X-Fixwell-Signature' ), array_keys( $headers ) );
		$this->assertSame( 'application/json', $headers['Content-Type'] );
		$this->assertSame( 'inquiry.created', $headers['X-Fixwell-Event'] );
		$this->assertMatchesRegularExpression( self::UUID, $headers['X-Fixwell-Delivery'] );
		$this->assertSame( (string) $this->clock->now()->getTimestamp(), $headers['X-Fixwell-Timestamp'] );
		$this->assertTrue(
			( new Signer( self::SECRET ) )->verify( $headers['X-Fixwell-Signature'], (int) $headers['X-Fixwell-Timestamp'], $args['body'], $this->clock->now()->getTimestamp() )
		);

		$event = json_decode( $args['body'], true );
		$this->assertMatchesRegularExpression( self::UUID, $event['id'] );
		$this->assertSame(
			'{"id":"' . $event['id'] . '","type":"inquiry.created","version":1,"occurred_at":"' . $this->clock->now()->format( 'Y-m-d\TH:i:s\Z' )
				. '","source":"website","data":{"inquiry_id":' . $id . ',"name":"Ines Demarest","email":"ines.d@example.com","phone":"555-0142","service":"plumbing",'
				. '"message":"A \"leak\" \\\\ under the sink.\nPlease call: héllo <2 bar.","preferred_date":null,"postcode":"NB1 4QF","consent":true,"page_url":null}}',
			$args['body']
		);
	}

	/**
	 * A 2xx answer is delivered.
	 */
	public function test_a_2xx_answer_is_delivered(): void {
		$this->answer = 200;
		$id           = $this->dispatch();

		$run = $this->plugin->run_log()->all()[0];
		$this->assertSame( array( 'at', 'input', 'output', 'duration_ms', 'result' ), array_keys( $run ) );
		$this->assertSame( $this->clock->now()->format( 'Y-m-d\TH:i:s\Z' ), $run['at'] );
		$this->assertSame( 'name=I*** email=i***@*** phone=***42 service=plumbing postcode=NB*** message="53 characters" → inquiry.created, attempt 1/3', $run['input'] );
		$this->assertSame( '200 OK', $run['output'] );
		$this->assertIsInt( $run['duration_ms'] );
		$this->assertGreaterThanOrEqual( 0, $run['duration_ms'] );
		$this->assertSame( 'ok', $run['result'] );
		$this->assertNull( $this->scheduled( $id, 2 ) );
	}

	/**
	 * A failure is described without anything of the receiver.
	 *
	 * @param mixed  $answer Answer.
	 * @param string $output Output.
	 * @dataProvider failures
	 */
	public function test_a_failure_is_described_without_anything_of_the_receiver( $answer, string $output ): void {
		$this->answer = $answer;
		$id           = $this->dispatch();

		$run = $this->plugin->run_log()->all()[0];
		$this->assertSame( $output, $run['output'] );
		$this->assertSame( 'error', $run['result'] );
		$this->assertSame( 60, $this->scheduled( $id, 2 ) );
	}

	/**
	 * Failures.
	 */
	public static function failures(): array {
		return array(
			array( 500, '500 Internal Server Error' ),
			array( 302, '302 Found' ),
			array( 599, '599' ),
			array( new WP_Error( 'http_request_failed', 'cURL error 28: Operation timed out for https://receiver.example.com/?token=abc' ), 'timeout' ),
			array( new WP_Error( 'http_request_failed', 'cURL error 7: Failed to connect' ), 'connection failed' ),
			array( new WP_Error( 'http_request_failed', 'cURL error 6: Could not resolve host' ), 'host not found' ),
			array( new WP_Error( 'http_request_failed', 'cURL error 60: certificate' ), 'TLS error' ),
			array( new WP_Error( 'something', 'https://receiver.example.com/?token=abc' ), 'transport error' ),
		);
	}

	/**
	 * Retries after 60 and 300 seconds with the same event and never a fourth time.
	 */
	public function test_retries_after_60_and_300_seconds_with_the_same_event_and_never_a_fourth_time(): void {
		$this->answer = 500;
		$id           = $this->dispatch();
		$this->assertSame( 60, $this->scheduled( $id, 2 ) );

		$this->clock->set( $this->clock->now()->modify( '+60 seconds' )->format( 'c' ) );
		$this->plugin->dispatcher()->retry( $id, 2 );
		$this->assertSame( 300, $this->scheduled( $id, 3 ) );

		$this->clock->set( $this->clock->now()->modify( '+300 seconds' )->format( 'c' ) );
		$this->plugin->dispatcher()->retry( $id, 3 );
		$this->assertNull( $this->scheduled( $id, 4 ) );
		$this->plugin->dispatcher()->retry( $id, 4 );

		$this->assertCount( 3, $this->requests );
		$bodies     = array_column( array_column( $this->requests, 'args' ), 'body' );
		$headers    = array_column( array_column( $this->requests, 'args' ), 'headers' );
		$deliveries = array_column( $headers, 'X-Fixwell-Delivery' );
		$this->assertCount( 1, array_unique( $bodies ) );
		$this->assertCount( 3, array_unique( $deliveries ) );
		$this->assertCount( 3, array_unique( array_column( $headers, 'X-Fixwell-Timestamp' ) ) );
		foreach ( $this->requests as $request ) {
			$this->assertTrue(
				( new Signer( self::SECRET ) )->verify(
					$request['args']['headers']['X-Fixwell-Signature'],
					(int) $request['args']['headers']['X-Fixwell-Timestamp'],
					$request['args']['body'],
					(int) $request['args']['headers']['X-Fixwell-Timestamp']
				)
			);
		}

		$inputs = array_column( $this->plugin->run_log()->all(), 'input' );
		$this->assertCount( 3, $inputs );
		$this->assertStringEndsWith( 'attempt 3/3', $inputs[0] );
		$this->assertStringEndsWith( 'attempt 1/3', $inputs[2] );
	}

	/**
	 * The registered cron hook sends the retry.
	 */
	public function test_the_registered_cron_hook_sends_the_retry(): void {
		$this->answer = 500;
		$id           = $this->dispatch();

		do_action( 'fixwell_connect_retry', $id, 2 );

		$this->assertCount( 2, $this->requests );
		$this->assertSame( $this->requests[0]['args']['body'], $this->requests[1]['args']['body'] );
	}

	/**
	 * A retry of a deleted inquiry does nothing.
	 */
	public function test_a_retry_of_a_deleted_inquiry_does_nothing(): void {
		$this->answer = 500;
		$id           = $this->dispatch();
		wp_delete_post( $id, true );

		$this->plugin->dispatcher()->retry( $id, 2 );

		$this->assertCount( 1, $this->requests );
	}

	/**
	 * Without a receiver or a secret nothing is sent.
	 *
	 * @param string|null $url Url.
	 * @param string|null $secret Secret.
	 * @param string      $output Output.
	 * @dataProvider missing_configuration
	 */
	public function test_without_a_receiver_or_a_secret_nothing_is_sent( ?string $url, ?string $secret, string $output ): void {
		$this->configure( $url, $secret );
		$id = $this->dispatch();

		$this->assertSame( array(), $this->requests );
		$runs = $this->plugin->run_log()->all();
		$this->assertCount( 1, $runs );
		$this->assertSame( $output, $runs[0]['output'] );
		$this->assertSame( 'error', $runs[0]['result'] );
		$this->assertNull( $this->scheduled( $id, 2 ) );
	}

	/**
	 * Missing configuration.
	 */
	public static function missing_configuration(): array {
		return array(
			array( null, 'test-secret-not-a-real-one', 'skipped: no receiver configured' ),
			array( 'ftp://receiver.example.com/', 'test-secret-not-a-real-one', 'skipped: no receiver configured' ),
			array( 'https://receiver.example.com/', null, 'skipped: no secret configured' ),
			array( 'https://receiver.example.com/', '   ', 'skipped: no secret configured' ),
		);
	}

	/**
	 * Cron can fire one event twice.
	 */
	public function test_the_same_attempt_is_made_once(): void {
		$this->answer = 500;
		$id           = $this->dispatch();

		do_action( 'fixwell_connect_retry', $id, 2 );
		do_action( 'fixwell_connect_retry', $id, 2 );
		$this->plugin->dispatcher()->dispatch( $id );

		$this->assertCount( 2, $this->requests );
		$this->assertCount( 2, $this->plugin->run_log()->all() );
	}

	/**
	 * A delivered event is not sent again.
	 */
	public function test_nothing_is_sent_after_a_2xx(): void {
		$id = $this->dispatch();

		$this->plugin->dispatcher()->retry( $id, 2 );
		$this->plugin->dispatcher()->retry( $id, 3 );

		$this->assertCount( 1, $this->requests );
		$this->assertCount( 1, $this->plugin->run_log()->all() );
	}

	/**
	 * A later success ends it too.
	 */
	public function test_nothing_is_sent_after_a_successful_retry(): void {
		$this->answer = 500;
		$id           = $this->dispatch();
		$this->answer = 202;
		$this->plugin->dispatcher()->retry( $id, 2 );
		$this->plugin->dispatcher()->retry( $id, 3 );

		$this->assertCount( 2, $this->requests );
	}

	/**
	 * The run says what is really missing.
	 */
	public function test_a_missing_event_is_not_blamed_on_the_secret(): void {
		$this->answer = 500;
		$id           = $this->dispatch();
		delete_post_meta( $id, '_fixwell_event_body' );

		$this->plugin->dispatcher()->retry( $id, 2 );

		$this->assertCount( 1, $this->requests );
		$this->assertSame( 'skipped: no stored event', $this->plugin->run_log()->all()[0]['output'] );
	}

	/**
	 * The log keeps the 50 newest runs.
	 */
	public function test_the_log_keeps_the_50_newest_runs(): void {
		$log = $this->plugin->run_log();
		for ( $i = 1; $i <= 53; $i++ ) {
			$log->add( "run $i", 'x', 1, true, $this->clock->now() );
		}

		$runs = $log->all();
		$this->assertCount( 50, $runs );
		$this->assertSame( 'run 53', $runs[0]['input'] );
		$this->assertSame( 'run 4', $runs[49]['input'] );
		$this->assertNotContains( 'fixwell_connect_runs', array_keys( wp_load_alloptions( true ) ) );
	}

	/**
	 * Long lines are cut to 500 characters.
	 */
	public function test_long_lines_are_cut_to_500_characters(): void {
		$this->plugin->run_log()->add( str_repeat( 'é', 600 ), str_repeat( 'x', 600 ), 1, true, $this->clock->now() );

		$run = $this->plugin->run_log()->all()[0];
		$this->assertSame( 500, mb_strlen( $run['input'] ) );
		$this->assertSame( 500, mb_strlen( $run['output'] ) );
	}

	/**
	 * A request during which the PHP process dies.
	 *
	 * @param callable $send Makes the attempt.
	 */
	private function die_during( callable $send ): void {
		$die = static function (): void {
			throw new RuntimeException( 'process died' );
		};
		add_filter( 'pre_http_request', $die, 20 );
		try {
			$send();
			$this->fail( 'No request was made.' );
		} catch ( RuntimeException $died ) {
			$this->assertSame( 'process died', $died->getMessage() );
		} finally {
			remove_filter( 'pre_http_request', $die, 20 );
		}
	}

	/**
	 * What cron does: the event is removed, then the retry it stands for runs.
	 *
	 * @param int $id      Id.
	 * @param int $attempt Attempt.
	 */
	private function cron_runs( int $id, int $attempt ): void {
		$at = wp_next_scheduled( 'fixwell_connect_retry', array( $id, $attempt ) );
		$this->assertNotFalse( $at, "attempt $attempt is scheduled" );
		wp_unschedule_event( $at, 'fixwell_connect_retry', array( $id, $attempt ) );
		$this->clock->set( gmdate( 'c', $at ) );
		// Not the hook: the loaded plugin answers it with the real clock.
		$this->plugin->dispatcher()->retry( $id, $attempt );
	}

	/**
	 * A process that dies during a request leaves the next attempt behind.
	 */
	public function test_an_interrupted_attempt_is_followed_by_the_next_one(): void {
		$id = $this->save();
		$this->die_during( fn() => $this->plugin->dispatcher()->dispatch( $id ) );
		$this->assertSame( 60, $this->scheduled( $id, 2 ) );

		$this->die_during( fn() => $this->cron_runs( $id, 2 ) );
		$this->assertSame( 300, $this->scheduled( $id, 3 ) );

		$this->cron_runs( $id, 3 );

		$this->assertCount( 3, $this->requests );
		$this->assertCount( 1, array_unique( array_column( array_column( $this->requests, 'args' ), 'body' ) ) );
		$run = $this->plugin->run_log()->all()[0];
		$this->assertStringEndsWith( 'attempt 3/3', $run['input'] );
		$this->assertSame( 'ok', $run['result'] );
	}

	/**
	 * The next attempt exists before the request leaves, and a success removes it.
	 */
	public function test_the_next_attempt_is_scheduled_before_the_request_and_removed_by_a_success(): void {
		$id     = $this->save();
		$during = array();
		$watch  = function ( $pre ) use ( $id, &$during ) {
			$during[] = array( $this->scheduled( $id, 2 ), $this->scheduled( $id, 3 ) );

			return $pre;
		};
		add_filter( 'pre_http_request', $watch, 20 );

		$this->answer = 500;
		$this->plugin->dispatcher()->dispatch( $id );
		$this->answer = 202;
		$this->cron_runs( $id, 2 );

		$this->assertSame( array( array( 60, null ), array( null, 300 ) ), $during );
		$this->assertNull( $this->scheduled( $id, 2 ) );
		$this->assertNull( $this->scheduled( $id, 3 ) );

		$first = $this->save();
		$this->plugin->dispatcher()->dispatch( $first );
		$this->assertNull( $this->scheduled( $first, 2 ) );
	}

	/**
	 * Attempt 3 has no successor.
	 */
	public function test_the_third_attempt_schedules_nothing(): void {
		$this->answer = 500;
		$id           = $this->dispatch();
		$this->cron_runs( $id, 2 );
		$this->cron_runs( $id, 3 );

		foreach ( array( 1, 2, 3, 4 ) as $attempt ) {
			$this->assertNull( $this->scheduled( $id, $attempt ) );
		}
		$this->assertCount( 3, $this->requests );
	}

	/**
	 * Holds the delivery lock of an inquiry in another connection while something runs.
	 *
	 * @param int      $id   Inquiry.
	 * @param callable $work Runs meanwhile.
	 */
	private function while_locked( int $id, callable $work ): void {
		global $wpdb;
		$other = new wpdb( DB_USER, DB_PASSWORD, DB_NAME, DB_HOST );
		$lock  = 'fixwell_delivery_' . md5( DB_NAME . $wpdb->prefix . $id );
		$this->assertSame( '1', $other->get_var( $other->prepare( 'SELECT GET_LOCK(%s, 0)', $lock ) ) );
		try {
			$work();
		} finally {
			$other->get_var( $other->prepare( 'SELECT RELEASE_LOCK(%s)', $lock ) );
		}
	}

	/**
	 * An attempt that cannot be claimed in time is made later, under its own number.
	 *
	 * @param int $attempt 1 to 3.
	 * @dataProvider attempts
	 */
	public function test_an_attempt_that_cannot_get_the_lock_is_recorded_and_made_later( int $attempt ): void {
		$this->answer = 500;
		$id           = $this->save();
		if ( $attempt > 1 ) {
			$this->plugin->dispatcher()->dispatch( $id );
		}
		if ( $attempt > 2 ) {
			$this->cron_runs( $id, 2 );
		}
		$sent = count( $this->requests );

		$this->while_locked(
			$id,
			fn() => 1 === $attempt ? $this->plugin->dispatcher()->dispatch( $id ) : $this->cron_runs( $id, $attempt )
		);

		$this->assertCount( $sent, $this->requests );
		$run = $this->plugin->run_log()->all()[0];
		$this->assertSame( 'skipped: busy', $run['output'] );
		$this->assertSame( 'error', $run['result'] );
		$this->assertStringEndsWith( "attempt $attempt/3", $run['input'] );
		$this->assertSame( 60, $this->scheduled( $id, $attempt ) );

		$this->answer = 202;
		$this->cron_runs( $id, $attempt );

		$this->assertCount( $sent + 1, $this->requests );
		$this->assertSame( 'ok', $this->plugin->run_log()->all()[0]['result'] );
		$this->assertStringEndsWith( "attempt $attempt/3", $this->plugin->run_log()->all()[0]['input'] );
	}

	/**
	 * Every attempt.
	 */
	public static function attempts(): array {
		return array( array( 1 ), array( 2 ), array( 3 ) );
	}
}
