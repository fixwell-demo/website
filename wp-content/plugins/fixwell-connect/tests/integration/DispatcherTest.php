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
	 * A stored inquiry and its first attempt, as the form makes it.
	 */
	private function deliver(): int {
		$id = $this->save();
		$this->plugin->dispatcher()->attempt( $id );

		return $id;
	}

	/**
	 * A sweep, some seconds later.
	 *
	 * @param int $seconds Seconds that pass first.
	 * @return int Attempts made.
	 */
	private function sweep( int $seconds = 0 ): int {
		$this->clock->advance( $seconds );

		return $this->plugin->dispatcher()->deliver_due();
	}

	/**
	 * What is kept about the delivery of an inquiry.
	 *
	 * @param int $id Id.
	 * @return array{attempts: int, delivered: bool, skipped: bool}
	 */
	private function state( int $id ): array {
		return array(
			'attempts'  => (int) get_post_meta( $id, '_fixwell_attempts', true ),
			'delivered' => '1' === get_post_meta( $id, '_fixwell_delivered', true ),
			'skipped'   => '1' === get_post_meta( $id, '_fixwell_skipped', true ),
		);
	}

	/**
	 * Seconds until the next attempt is due.
	 *
	 * @param int $id Id.
	 */
	private function due_in( int $id ): int {
		return (int) get_post_meta( $id, '_fixwell_next_at', true ) - $this->clock->now()->getTimestamp();
	}

	/**
	 * Sends the contract request.
	 */
	public function test_sends_the_contract_request(): void {
		$id      = $this->deliver();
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
		$id           = $this->deliver();

		$run = $this->plugin->run_log()->all()[0];
		$this->assertSame( array( 'at', 'input', 'output', 'duration_ms', 'result' ), array_keys( $run ) );
		$this->assertSame( $this->clock->now()->format( 'Y-m-d\TH:i:s\Z' ), $run['at'] );
		$this->assertSame( 'name=I*** email=i***@*** phone=***42 service=plumbing postcode=NB*** message="53 characters" → inquiry.created, attempt 1/3', $run['input'] );
		$this->assertSame( '200 OK', $run['output'] );
		$this->assertIsInt( $run['duration_ms'] );
		$this->assertGreaterThanOrEqual( 0, $run['duration_ms'] );
		$this->assertSame( 'ok', $run['result'] );
		$this->assertTrue( $this->state( $id )['delivered'] );
		$this->assertSame( 0, $this->sweep( 3600 ) );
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
		$id           = $this->deliver();

		$run = $this->plugin->run_log()->all()[0];
		$this->assertSame( $output, $run['output'] );
		$this->assertSame( 'error', $run['result'] );
		$this->assertSame( 60, $this->due_in( $id ) );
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
		$id           = $this->deliver();
		$this->assertSame( 60, $this->due_in( $id ) );
		$this->assertSame( 0, $this->sweep( 59 ) );

		$this->assertSame( 1, $this->sweep( 1 ) );
		$this->assertSame( 300, $this->due_in( $id ) );
		$this->assertSame( 0, $this->sweep( 299 ) );

		$this->assertSame( 1, $this->sweep( 1 ) );
		$this->assertSame( 0, $this->sweep( 3600 ) );
		$this->assertFalse( $this->plugin->dispatcher()->attempt( $id ) );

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
	 * The registered cron hook sends what is due.
	 */
	public function test_the_registered_cron_hook_sends_what_is_due(): void {
		// Never attempted: due whatever the clock of the loaded plugin says.
		$id = $this->save();

		do_action( 'fixwell_connect_sweep' );

		$this->assertCount( 1, $this->requests );
		$this->assertTrue( $this->state( $id )['delivered'] );
	}

	/**
	 * A deleted inquiry is not sent again.
	 */
	public function test_a_deleted_inquiry_is_not_sent_again(): void {
		$this->answer = 500;
		$id           = $this->deliver();
		wp_delete_post( $id, true );

		$this->assertSame( 0, $this->sweep( 60 ) );
		$this->assertFalse( $this->plugin->dispatcher()->attempt( $id ) );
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
		$id = $this->deliver();

		$this->assertSame( array(), $this->requests );
		$runs = $this->plugin->run_log()->all();
		$this->assertCount( 1, $runs );
		$this->assertSame( $output, $runs[0]['output'] );
		$this->assertSame( 'error', $runs[0]['result'] );
		$this->assertTrue( $this->state( $id )['skipped'] );

		// Configured later: the skipped one stays skipped, a new one is sent.
		$this->configure( self::URL, self::SECRET );
		$this->assertSame( 0, $this->sweep( 3600 ) );
		$this->assertFalse( $this->plugin->dispatcher()->attempt( $id ) );
		$this->assertSame( array(), $this->requests );
		$this->deliver();
		$this->assertCount( 1, $this->requests );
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
	 * The form and a sweep can reach the same inquiry.
	 */
	public function test_the_same_attempt_is_made_once(): void {
		$this->answer = 500;
		$id           = $this->deliver();

		$this->assertFalse( $this->plugin->dispatcher()->attempt( $id ) );
		$this->assertSame( 0, $this->sweep() );
		$this->assertSame( 1, $this->sweep( 60 ) );
		$this->assertFalse( $this->plugin->dispatcher()->attempt( $id ) );

		$this->assertCount( 2, $this->requests );
		$this->assertCount( 2, $this->plugin->run_log()->all() );
	}

	/**
	 * A delivered event is not sent again.
	 */
	public function test_nothing_is_sent_after_a_2xx(): void {
		$id = $this->deliver();

		$this->assertSame( 0, $this->sweep( 60 ) );
		$this->assertSame( 0, $this->sweep( 3600 ) );
		$this->assertFalse( $this->plugin->dispatcher()->attempt( $id ) );

		$this->assertCount( 1, $this->requests );
		$this->assertCount( 1, $this->plugin->run_log()->all() );
	}

	/**
	 * A later success ends it too.
	 */
	public function test_nothing_is_sent_after_a_successful_retry(): void {
		$this->answer = 500;
		$this->deliver();
		$this->answer = 202;
		$this->sweep( 60 );
		$this->sweep( 300 );

		$this->assertCount( 2, $this->requests );
	}

	/**
	 * The run says what is really missing.
	 */
	public function test_a_missing_event_is_not_blamed_on_the_secret(): void {
		$this->answer = 500;
		$id           = $this->deliver();
		delete_post_meta( $id, '_fixwell_event_body' );

		$this->sweep( 60 );

		$this->assertCount( 1, $this->requests );
		$this->assertSame( 'skipped: no stored event', $this->plugin->run_log()->all()[0]['output'] );
		$this->assertSame( 0, $this->sweep( 3600 ) );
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
	 * A process that dies at some point of an attempt.
	 *
	 * @param string   $hook Filter at which it dies.
	 * @param string   $meta For the meta filter: the field about to be written.
	 * @param callable $work Makes the attempt.
	 */
	private function die_at( string $hook, string $meta, callable $work ): void {
		$die = static function ( $value, $id = null, $key = '' ) use ( $meta ) {
			if ( '' === $meta || $key === $meta ) {
				throw new RuntimeException( 'process died' );
			}

			return $value;
		};
		add_filter( $hook, $die, 20, 3 );
		try {
			$work();
			$this->fail( 'The process did not die.' );
		} catch ( RuntimeException $died ) {
			$this->assertSame( 'process died', $died->getMessage() );
		} finally {
			remove_filter( $hook, $die, 20 );
		}
	}

	/**
	 * Every write of the list of scheduled events, the one row all processes share.
	 */
	private function count_schedule_writes(): object {
		$writes = (object) array( 'count' => 0 );
		add_filter(
			'pre_update_option_cron',
			static function ( $value ) use ( $writes ) {
				++$writes->count;

				return $value;
			}
		);

		return $writes;
	}

	/**
	 * Two deliveries overlap: what one of them writes must not undo the other's retry.
	 */
	public function test_overlapping_deliveries_keep_the_failed_one(): void {
		$a     = $this->save();
		$b     = $this->save();
		$stale = wp_load_alloptions();

		$writes       = $this->count_schedule_writes();
		$this->answer = 500;
		$this->plugin->dispatcher()->attempt( $a );
		// B's process booted before A wrote, and holds the options as they were then.
		wp_cache_set( 'alloptions', $stale, 'options' );
		$this->answer = 202;
		$this->plugin->dispatcher()->attempt( $b );
		wp_cache_delete( 'alloptions', 'options' );

		$this->assertSame( 1, $this->sweep( 60 ) );
		$this->assertTrue( $this->state( $a )['delivered'] );
		$this->assertTrue( $this->state( $b )['delivered'] );
		$this->assertSame( 0, $writes->count, 'no delivery writes the schedule' );
	}

	/**
	 * Wherever the first attempt is cut off, a later sweep delivers.
	 *
	 * @param string $hook     Filter at which the process dies.
	 * @param string $meta     Field about to be written.
	 * @param int    $sent     Requests made before the death.
	 * @param int    $attempts Attempts recorded at the death.
	 * @dataProvider interruptions
	 */
	public function test_an_interrupted_attempt_ends_in_a_delivery( string $hook, string $meta, int $sent, int $attempts ): void {
		$id = $this->save();
		if ( '' !== $hook ) {
			$this->die_at( $hook, $meta, fn() => $this->plugin->dispatcher()->attempt( $id ) );
		}
		$this->assertCount( $sent, $this->requests );
		$this->assertSame( $attempts, $this->state( $id )['attempts'] );

		$this->assertSame( 1, $this->sweep( 60 ) );

		$this->assertTrue( $this->state( $id )['delivered'] );
		// A 2xx that was not recorded is sent again: at least once, with the same event.
		$this->assertCount( $sent + 1, $this->requests );
		$this->assertCount( 1, array_unique( array_column( array_column( $this->requests, 'args' ), 'body' ) ) );
	}

	/**
	 * Where a process can die.
	 */
	public static function interruptions(): array {
		return array(
			'before the claim'                => array( '', '', 0, 0 ),
			'before the event is stored'      => array( 'update_post_metadata', '_fixwell_event_body', 0, 0 ),
			'before the next time is stored'  => array( 'update_post_metadata', '_fixwell_next_at', 0, 0 ),
			'between the next time and claim' => array( 'update_post_metadata', '_fixwell_attempts', 0, 0 ),
			'during sending'                  => array( 'pre_http_request', '', 1, 1 ),
			'after a 2xx, before the flag'    => array( 'update_post_metadata', '_fixwell_delivered', 1, 1 ),
		);
	}

	/**
	 * Deaths during later attempts move on to the next number; the third is the last.
	 */
	public function test_an_attempt_that_dies_while_sending_is_counted(): void {
		$id = $this->save();
		$this->die_at( 'pre_http_request', '', fn() => $this->plugin->dispatcher()->attempt( $id ) );
		$this->die_at( 'pre_http_request', '', fn() => $this->sweep( 60 ) );
		$this->assertSame( 300, $this->due_in( $id ) );

		$this->assertSame( 1, $this->sweep( 300 ) );

		$this->assertCount( 3, $this->requests );
		$this->assertCount( 1, array_unique( array_column( array_column( $this->requests, 'args' ), 'body' ) ) );
		$run = $this->plugin->run_log()->all()[0];
		$this->assertStringEndsWith( 'attempt 3/3', $run['input'] );
		$this->assertSame( 'ok', $run['result'] );
	}

	/**
	 * The next due time is stored before a request leaves.
	 */
	public function test_the_next_due_time_is_stored_before_the_request(): void {
		$id     = $this->save();
		$during = array();
		add_filter(
			'pre_http_request',
			function ( $pre ) use ( $id, &$during ) {
				$during[] = array( $this->state( $id )['attempts'], $this->due_in( $id ) );

				return $pre;
			},
			20
		);

		$this->answer = 500;
		$this->plugin->dispatcher()->attempt( $id );
		$this->sweep( 60 );

		$this->assertSame( array( array( 1, 60 ), array( 2, 300 ) ), $during );
	}

	/**
	 * A burst: ten stored and none attempted.
	 */
	public function test_one_sweep_attempts_a_burst_of_ten(): void {
		$ids = array();
		for ( $i = 0; $i < 10; $i++ ) {
			$ids[] = $this->save();
		}

		$this->assertSame( 10, $this->plugin->dispatcher()->deliver_due( 20 ) );
		foreach ( $ids as $id ) {
			$this->assertTrue( $this->state( $id )['delivered'] );
		}
	}

	/**
	 * One inquiry whose event cannot be built does not keep a sweep from the ones behind it.
	 */
	public function test_an_inquiry_whose_event_cannot_be_built_is_skipped_and_the_rest_delivered(): void {
		$broken = $this->save();
		$sound  = $this->save();
		// The same site with a source of ids that the event rejects.
		$faulty = new \Fixwell\Connect\Plugin( clock: $this->clock, uuid: static fn(): string => 'not-a-uuid' );

		$this->assertTrue( $faulty->dispatcher()->attempt( $broken ) );

		$this->assertTrue( $this->state( $broken )['skipped'] );
		$this->assertContains( 'skipped: no event could be built', array_column( $this->plugin->run_log()->all(), 'output' ) );
		$this->assertSame( 1, $this->sweep(), 'the sweep goes on to the next inquiry' );
		$this->assertTrue( $this->state( $sound )['delivered'] );
		$this->assertFalse( $this->state( $broken )['delivered'] );
		$this->assertSame( 0, $this->sweep( 600 ), 'the skipped inquiry is not tried again' );
	}

	/**
	 * A sweep is bounded and takes the oldest first.
	 */
	public function test_a_sweep_takes_the_oldest_first_up_to_its_limit(): void {
		$ids = array( $this->save(), $this->save(), $this->save() );

		$this->assertSame( 2, $this->plugin->dispatcher()->deliver_due( 2 ) );

		$this->assertSame( array( true, true, false ), array_map( fn( int $id ): bool => $this->state( $id )['delivered'], $ids ) );
	}

	/**
	 * Skipped, delivered and three times attempted inquiries are left alone.
	 */
	public function test_a_sweep_leaves_finished_inquiries_alone(): void {
		foreach ( array( '_fixwell_skipped', '_fixwell_delivered' ) as $meta ) {
			update_post_meta( $this->save(), $meta, '1' );
		}
		update_post_meta( $this->save(), '_fixwell_attempts', 3 );

		$this->assertSame( 0, $this->sweep( 3600 ) );
		$this->assertSame( array(), $this->requests );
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
	 * An attempt that cannot be claimed in time changes nothing and is made by a later sweep.
	 *
	 * @param int $attempt 1 to 3.
	 * @dataProvider attempts
	 */
	public function test_an_attempt_that_cannot_get_the_lock_is_recorded_and_made_later( int $attempt ): void {
		$this->answer = 500;
		$id           = $this->save();
		if ( $attempt > 1 ) {
			$this->plugin->dispatcher()->attempt( $id );
		}
		if ( $attempt > 2 ) {
			$this->sweep( 60 );
		}
		$this->clock->advance( 300 );
		$sent   = count( $this->requests );
		$before = array( $this->state( $id ), get_post_meta( $id, '_fixwell_next_at', true ) );

		$this->while_locked( $id, fn() => $this->assertFalse( $this->plugin->dispatcher()->attempt( $id ) ) );

		$this->assertCount( $sent, $this->requests );
		$this->assertSame( $before, array( $this->state( $id ), get_post_meta( $id, '_fixwell_next_at', true ) ) );
		$run = $this->plugin->run_log()->all()[0];
		$this->assertSame( 'skipped: busy', $run['output'] );
		$this->assertSame( 'error', $run['result'] );
		$this->assertStringEndsWith( "attempt $attempt/3", $run['input'] );

		$this->answer = 202;
		$this->assertSame( 1, $this->sweep() );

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

	/**
	 * The command of the scheduler on the server.
	 */
	public function test_the_deliver_command_says_how_many_it_attempted(): void {
		require_once __DIR__ . '/WpCliStub.php';
		\WP_CLI::$messages = array();
		$this->save();
		$this->save();

		$this->plugin->deliver_command()();
		$this->plugin->deliver_command()();

		$this->assertSame( array( 'Success: Attempted 2 deliveries.', 'Success: Attempted 0 deliveries.' ), \WP_CLI::$messages );
		$this->assertCount( 2, $this->requests );
	}

	/**
	 * Activation schedules the one sweep, a later request restores it, deactivation removes it.
	 */
	public function test_one_recurring_event_exists_while_the_plugin_is_active(): void {
		$plugin = plugin_basename( FIXWELL_CONNECT_FILE );
		$this->plugin->register();

		wp_unschedule_hook( 'fixwell_connect_sweep' );
		do_action( "activate_$plugin" );
		$this->assertNotFalse( wp_next_scheduled( 'fixwell_connect_sweep' ) );
		$this->assertSame( 60, wp_get_schedules()[ wp_get_schedule( 'fixwell_connect_sweep' ) ]['interval'] );

		wp_unschedule_hook( 'fixwell_connect_sweep' );
		$this->assertNotFalse( has_action( 'init', array( $this->plugin, 'ensure_sweep' ) ) );
		$this->plugin->ensure_sweep();
		$this->plugin->ensure_sweep();
		$events = array_filter( array_column( _get_cron_array(), 'fixwell_connect_sweep' ) );
		$this->assertCount( 1, $events );

		do_action( "deactivate_$plugin" );
		$this->assertFalse( wp_next_scheduled( 'fixwell_connect_sweep' ) );
	}
}
