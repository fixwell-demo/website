<?php
/**
 * SubmissionHandler tests.
 *
 * @package Fixwell\Connect
 */

declare(strict_types=1);

namespace Fixwell\Connect\Tests\Integration;

use Fixwell\Connect\Form\SubmissionHandler;
use Fixwell\Connect\Security\TransientCounterStore;
use RuntimeException;
use wpdb;

/**
 * What a submission does, step by step.
 */
final class SubmissionHandlerTest extends IntegrationTestCase {

	/**
	 * Assert nothing happened.
	 */
	private function assert_nothing_happened(): void {
		$this->assertSame( array(), $this->stored(), 'nothing stored' );
		$this->assertSame( array(), $this->requests, 'nothing sent' );
		$this->assertSame( array(), $this->plugin->run_log()->all(), 'no run' );
	}

	/**
	 * Success stores sends and redirects to the page.
	 */
	public function test_success_stores_sends_and_redirects_to_the_page(): void {
		$url = $this->submit( $this->post() );

		$this->assertSame( home_url( '/?page_id=7&fixwell_inquiry=sent' ) . '#fixwell-result', $url );
		$this->assertCount( 1, $this->stored() );
		$this->assertCount( 1, $this->requests );
		$this->assertCount( 1, $this->plugin->run_log()->all() );

		$inquiry = $this->plugin->repository()->find( $this->stored()[0] );
		$this->assertSame( 'Ines Demarest', $inquiry->name );
		$this->assertSame( 'The "kitchen" tap drips \\ all night.', $inquiry->message );
		$this->assertSame( home_url( '/?page_id=7' ), $inquiry->page_url );
	}

	/**
	 * The visitor is told sent when the receiver fails.
	 */
	public function test_the_visitor_is_told_sent_when_the_receiver_fails(): void {
		$this->answer = 500;

		$this->assertSame( 'sent', $this->result_of( $this->submit( $this->post() ) ) );
		$this->assertCount( 1, $this->stored() );
	}

	/**
	 * Only post is accepted.
	 */
	public function test_only_post_is_accepted(): void {
		$this->assertSame( 'error', $this->result_of( $this->submit( $this->post(), 'GET' ) ) );
		$this->assert_nothing_happened();
	}

	/**
	 * A bad nonce is an error.
	 */
	public function test_a_bad_nonce_is_an_error(): void {
		foreach ( array( 'nope', '', array( 'x' ) ) as $nonce ) {
			$this->assertSame( 'error', $this->result_of( $this->submit( $this->post( array( 'fixwell_nonce' => $nonce ) ) ) ) );
		}
		$this->assert_nothing_happened();
	}

	/**
	 * A filled honeypot looks like success.
	 */
	public function test_a_filled_honeypot_looks_like_success(): void {
		$url = $this->submit( $this->post( array( 'fixwell_website' => 'http://spam.example' ) ) );

		$this->assertSame( 'sent', $this->result_of( $url ) );
		$this->assert_nothing_happened();
	}

	/**
	 * A token too fresh looks like success.
	 *
	 * @param int $age Age.
	 * @dataProvider bad_ages
	 */
	public function test_a_token_too_fresh_looks_like_success( int $age ): void {
		$this->assertSame( 'sent', $this->result_of( $this->submit( $this->post( array(), $age ) ) ) );
		$this->assert_nothing_happened();
	}

	/**
	 * Bad ages.
	 */
	public static function bad_ages(): array {
		return array( array( 0 ), array( 2 ), array( -60 ) );
	}

	/**
	 * A real visitor with an old tab is asked to send again and keeps what they wrote.
	 */
	public function test_an_expired_form_is_an_error_that_keeps_the_values(): void {
		$url = $this->submit( $this->post( array(), 7201 ) );

		$this->assertSame( 'error', $this->result_of( $url ) );
		$this->assert_nothing_happened();
		$this->assertStringNotContainsString( 'ines', $url );

		$html = $this->rendered_after( $url );
		$this->assertStringContainsString( 'Your form expired before it was sent.', $html );
		$this->assertStringContainsString( 'value="ines.d@example.com"', $html );
		$this->assertStringContainsString( 'value="Ines Demarest"', $html );
		$this->assertStringNotContainsString( '<ul>', $html );
		$this->assertSame( 3, $this->plugin->contact_form()->token_age( $this->token_in( $html ) ) );
	}

	/**
	 * A corrected form can be sent again at once, whichever way it was refused.
	 *
	 * @param array<string, string> $overrides What is wrong.
	 * @param int                   $age       Age of the refused form.
	 * @dataProvider refusals
	 */
	public function test_a_refused_form_can_be_sent_again_at_once( array $overrides, int $age ): void {
		$token = $this->token_in( $this->rendered_after( $this->submit( $this->post( $overrides, $age ) ) ) );
		$this->clock->advance( 1 );

		$url = $this->submit( $this->post( array( 'fixwell_rendered' => $token ) ) );

		$this->assertSame( 'sent', $this->result_of( $url ) );
		$this->assertCount( 1, $this->stored() );
		$this->assertCount( 1, $this->requests );
	}

	/**
	 * Ways to be refused.
	 */
	public static function refusals(): array {
		return array(
			'invalid' => array( array( 'email' => 'x' ), 10 ),
			'expired' => array( array(), 7201 ),
		);
	}

	/**
	 * A bot gets no old token by trying again.
	 */
	public function test_a_bot_that_posts_twice_quickly_is_still_dropped(): void {
		$post = $this->post( array(), 0 );
		$this->assertSame( home_url( '/?page_id=7&fixwell_inquiry=sent' ) . '#fixwell-result', $this->submit( $post ) );
		$this->clock->advance( 1 );
		$this->assertSame( home_url( '/?page_id=7&fixwell_inquiry=sent' ) . '#fixwell-result', $this->submit( $post ) );
		$this->assert_nothing_happened();
	}

	/**
	 * Without feedback a result in the address gives no old token.
	 */
	public function test_a_made_up_address_gets_a_first_render_token(): void {
		foreach ( array( 'invalid', 'error' ) as $result ) {
			$html = $this->rendered_after( home_url( "/?fixwell_inquiry=$result&fixwell_form=1-" . str_repeat( 'a', 32 ) ) );

			$this->assertSame( 0, $this->plugin->contact_form()->token_age( $this->token_in( $html ) ) );
		}
	}

	/**
	 * The form as the browser gets it after a redirect.
	 *
	 * @param string $url Redirect address.
	 */
	private function rendered_after( string $url ): string {
		parse_str( (string) wp_parse_url( $url, PHP_URL_QUERY ), $_GET );
		$html = $this->plugin->contact_form()->render();
		$_GET = array();

		return $html;
	}

	/**
	 * The render token of a form.
	 *
	 * @param string $html Form.
	 */
	private function token_in( string $html ): string {
		$this->assertSame( 1, preg_match( '/name="fixwell_rendered" value="([^"]+)"/', $html, $match ) );

		return $match[1];
	}

	/**
	 * A bot that fills the trap learns nothing, however old its form is.
	 */
	public function test_a_filled_honeypot_wins_over_an_expired_form(): void {
		$url = $this->submit( $this->post( array( 'fixwell_website' => 'x' ), 7201 ) );

		$this->assertSame( 'sent', $this->result_of( $url ) );
		$this->assert_nothing_happened();
	}

	/**
	 * The environment raises the limit of a client.
	 */
	public function test_the_environment_sets_the_limits(): void {
		putenv( 'FIXWELL_LIMIT_PER_CLIENT_PER_HOUR=6' );
		for ( $i = 0; $i < 6; $i++ ) {
			$this->assertSame( 'sent', $this->result_of( $this->submit( $this->post() ) ) );
		}
		$this->assertSame( 'client_limit', $this->result_of( $this->submit( $this->post() ) ) );

		putenv( 'FIXWELL_LIMIT_PER_SITE_PER_DAY=6' );
		$this->assertSame( 'site_limit', $this->result_of( $this->submit( $this->post(), 'POST', '192.0.2.11' ) ) );
	}

	/**
	 * The token limits are inclusive.
	 *
	 * @param int $age Age.
	 * @dataProvider good_ages
	 */
	public function test_the_token_limits_are_inclusive( int $age ): void {
		$this->submit( $this->post( array(), $age ) );

		$this->assertCount( 1, $this->stored() );
	}

	/**
	 * Good ages.
	 */
	public static function good_ages(): array {
		return array( array( 3 ), array( 7200 ) );
	}

	/**
	 * A forged token looks like success.
	 */
	public function test_a_forged_token_looks_like_success(): void {
		$forged = ( $this->clock->now()->getTimestamp() - 10 ) . '.' . str_repeat( 'a', 64 );

		foreach ( array( $forged, '', 'x', array( 'x' ) ) as $token ) {
			$this->assertSame( 'sent', $this->result_of( $this->submit( $this->post( array( 'fixwell_rendered' => $token ) ) ) ) );
		}
		$this->assert_nothing_happened();
	}

	/**
	 * The sixth submission of an hour is refused.
	 */
	public function test_the_sixth_submission_of_an_hour_is_refused(): void {
		for ( $i = 0; $i < 5; $i++ ) {
			$this->assertSame( 'sent', $this->result_of( $this->submit( $this->post() ) ) );
		}

		$this->assertSame( 'client_limit', $this->result_of( $this->submit( $this->post() ) ) );
		$this->assertCount( 5, $this->stored() );
		$this->assertCount( 5, $this->requests );
		$this->assertSame( 'sent', $this->result_of( $this->submit( $this->post(), 'POST', '192.0.2.11' ) ) );
	}

	/**
	 * The site limit refuses everyone.
	 */
	public function test_the_site_limit_refuses_everyone(): void {
		add_filter( 'fixwell_connect_limit_per_site', static fn(): int => 1 );
		$this->submit( $this->post() );

		$this->assertSame( 'site_limit', $this->result_of( $this->submit( $this->post(), 'POST', '192.0.2.11' ) ) );
		$this->assertCount( 1, $this->stored() );
	}

	/**
	 * Parallel posts cannot all pass the check before any is counted.
	 */
	public function test_checking_and_counting_happen_under_a_lock(): void {
		global $wpdb;
		$lock  = SubmissionHandler::lock_name();
		$log   = array();
		$watch = static function ( string $query ) use ( &$log ): string {
			if ( preg_match( '/(GET_LOCK|RELEASE_LOCK)\(.*fixwell_submit_/', $query, $match ) ) {
				$log[] = $match[1];
			} elseif ( preg_match( '/(SELECT|INSERT|UPDATE).*_transient_fixwell_rl_/s', $query, $match ) ) {
				$log[] = $match[1];
			}

			return $query;
		};
		add_filter( 'query', $watch );
		$this->assertSame( 'sent', $this->result_of( $this->submit( $this->post() ) ) );
		remove_filter( 'query', $watch );

		$taken    = array_search( 'GET_LOCK', $log, true );
		$released = array_search( 'RELEASE_LOCK', $log, true );
		$this->assertNotFalse( $taken );
		$this->assertNotFalse( $released );
		$inside = array_slice( $log, $taken + 1, $released - $taken - 1 );
		// Read again under the lock, not taken from the request's cache, and then written.
		$this->assertContains( 'SELECT', $inside );
		$this->assertContains( 'INSERT', $inside );
		$this->assertNotContains( 'INSERT', array_slice( $log, $released ) );
		$this->assertSame( '1', $wpdb->get_var( $wpdb->prepare( 'SELECT IS_FREE_LOCK(%s)', $lock ) ), 'released' );
	}

	/**
	 * Without the lock nothing is accepted, because it could not be counted.
	 */
	public function test_a_held_lock_is_an_error_that_stores_nothing(): void {
		$other = new wpdb( DB_USER, DB_PASSWORD, DB_NAME, DB_HOST );
		$lock  = SubmissionHandler::lock_name();
		$this->assertSame( '1', $other->get_var( $other->prepare( 'SELECT GET_LOCK(%s, 0)', $lock ) ) );

		try {
			$url = $this->submit( $this->post() );
		} finally {
			$other->get_var( $other->prepare( 'SELECT RELEASE_LOCK(%s)', $lock ) );
		}

		$this->assertSame( 'error', $this->result_of( $url ) );
		$this->assert_nothing_happened();
	}

	/**
	 * A count written by another request is seen, although this one read the counter before.
	 */
	public function test_the_counter_is_not_read_from_the_requests_cache(): void {
		global $wpdb;
		$store = new TransientCounterStore();
		$this->assertSame( 1, $store->increment( 'fixwell_rl_s_test', 60 ) );
		$this->assertSame( 1, $store->get( 'fixwell_rl_s_test' ) );

		// Behind the back of the cache, as another process does.
		$wpdb->update( $wpdb->options, array( 'option_value' => '7' ), array( 'option_name' => '_transient_fixwell_rl_s_test' ) );

		$this->assertSame( 7, $store->get( 'fixwell_rl_s_test' ) );
	}

	/**
	 * Invalid input comes back with values and errors and counts nothing.
	 */
	public function test_invalid_input_comes_back_with_values_and_errors_and_counts_nothing(): void {
		add_filter( 'fixwell_connect_limit_per_client', static fn(): int => 1 );
		$url = $this->submit(
			$this->post(
				array(
					'email'   => 'not-an-address',
					'service' => '',
					'name'    => array( 'x' ),
				)
			)
		);

		$this->assertSame( 'invalid', $this->result_of( $url ) );
		$this->assert_nothing_happened();
		$this->assertStringNotContainsString( 'not-an-address', $url );

		parse_str( (string) wp_parse_url( $url, PHP_URL_QUERY ), $query );
		$feedback = $this->plugin->contact_form()->recall( $query['fixwell_form'] );
		$this->assertSame( 'not-an-address', $feedback['values']['email'] );
		$this->assertSame( 'The "kitchen" tap drips \\ all night.', $feedback['values']['message'] );
		$this->assertSame(
			array(
				'name'    => 'invalid',
				'email'   => 'invalid_email',
				'service' => 'required',
			),
			$feedback['errors']
		);
		// An invalid attempt does not use up the limit.
		$this->assertSame( 'sent', $this->result_of( $this->submit( $this->post() ) ) );
	}

	/**
	 * Never redirects off the site nor stores a foreign page.
	 *
	 * @param mixed $page_url Page url.
	 * @dataProvider foreign_addresses
	 */
	public function test_never_redirects_off_the_site_nor_stores_a_foreign_page( $page_url ): void {
		$url = $this->submit( $this->post( array( 'page_url' => $page_url ) ) );

		$this->assertSame( home_url( '/?fixwell_inquiry=sent' ) . '#fixwell-result', $url );
		$this->assertNull( $this->plugin->repository()->find( $this->stored()[0] )->page_url );
	}

	/**
	 * Foreign addresses.
	 */
	public static function foreign_addresses(): array {
		return array(
			array( 'https://evil.example/contact/' ),
			array( '//evil.example/' ),
			array( 'http://example.org.evil.example/' ),
			array( 'http://example.org@evil.example/' ),
			array( 'http://example.org:8444/' ),
			array( 'javascript:alert(1)' ),
			array( "http://example.org/\r\nLocation: https://evil.example" ),
			array( array( 'x' ) ),
			array( '' ),
		);
	}

	/**
	 * The contact page is the fallback.
	 */
	public function test_the_contact_page_is_the_fallback(): void {
		$contact = self::factory()->post->create(
			array(
				'post_type' => 'page',
				'post_name' => 'contact',
			)
		);

		$url = $this->submit( $this->post( array( 'page_url' => 'https://evil.example/' ) ) );

		$this->assertStringStartsWith( get_permalink( $contact ), $url );
	}

	/**
	 * Only the path of the page is kept on redirect.
	 */
	public function test_only_the_path_of_the_page_is_kept_on_redirect(): void {
		$url = $this->submit( $this->post( array( 'page_url' => home_url( '/contact/?next=//evil.example&fixwell_inquiry=x#y' ) ) ) );

		$this->assertSame( home_url( '/contact/?fixwell_inquiry=sent' ) . '#fixwell-result', $url );
	}

	/**
	 * The admin post hooks redirect the browser.
	 */
	public function test_the_admin_post_hooks_redirect_the_browser(): void {
		add_filter(
			'wp_redirect',
			static function ( $location ): void {
				throw new RuntimeException( $location ); // phpcs:ignore
			}
		);
		$_SERVER['REQUEST_METHOD'] = 'POST';

		foreach ( array( 'admin_post_nopriv_fixwell_inquiry', 'admin_post_fixwell_inquiry' ) as $hook ) {
			$this->assertNotFalse( has_action( $hook ) );
		}
		$_POST = array();
		try {
			do_action( 'admin_post_nopriv_fixwell_inquiry' );
			$this->fail( 'No redirect.' );
		} catch ( RuntimeException $redirect ) {
			$this->assertSame( 'error', $this->result_of( $redirect->getMessage() ) );
		}
	}

	/**
	 * How often the feedback of a refused submission was written from now on.
	 */
	private function count_feedback_writes(): object {
		$writes = (object) array( 'count' => 0 );
		add_action(
			'set_transient',
			static function ( string $name ) use ( $writes ): void {
				if ( str_starts_with( $name, 'fixwell_form_' ) ) {
					++$writes->count;
				}
			}
		);

		return $writes;
	}

	/**
	 * A submission that is refused for its fields.
	 *
	 * @param string $address Address.
	 */
	private function submit_invalid( string $address = '192.0.2.10' ): string {
		return $this->submit( $this->post( array( 'email' => 'x' ) ), 'POST', $address );
	}

	/**
	 * Empty posts in a loop must not push out what other visitors are correcting.
	 */
	public function test_the_31st_refused_submission_of_an_hour_is_not_remembered(): void {
		$writes = $this->count_feedback_writes();
		for ( $i = 0; $i < 30; $i++ ) {
			$this->assertSame( 'invalid', $this->result_of( $this->submit_invalid() ) );
		}
		$this->assertSame( 30, $writes->count );

		foreach ( array( $this->submit_invalid(), $this->submit( $this->post( array(), 7201 ) ) ) as $url ) {
			$this->assertSame( 'client_limit', $this->result_of( $url ) );
			$this->assertStringNotContainsString( 'fixwell_form', $url );
		}
		$this->assertSame( 30, $writes->count );
		$this->assert_nothing_happened();

		$this->assertSame( 'invalid', $this->result_of( $this->submit_invalid( '192.0.2.11' ) ) );
		$this->assertSame( 31, $writes->count );
	}

	/**
	 * Expired forms are refused submissions too.
	 */
	public function test_expired_forms_count_as_refused(): void {
		putenv( 'FIXWELL_LIMIT_REFUSED_PER_CLIENT_PER_HOUR=2' );
		$this->assertSame( 'error', $this->result_of( $this->submit( $this->post( array(), 7201 ) ) ) );
		$this->assertSame( 'invalid', $this->result_of( $this->submit_invalid() ) );
		$this->assertSame( 'client_limit', $this->result_of( $this->submit( $this->post( array(), 7201 ) ) ) );
	}

	/**
	 * The two limits do not use each other up.
	 */
	public function test_refused_and_accepted_submissions_are_counted_apart(): void {
		putenv( 'FIXWELL_LIMIT_PER_CLIENT_PER_HOUR=2' );
		putenv( 'FIXWELL_LIMIT_REFUSED_PER_CLIENT_PER_HOUR=2' );

		$this->submit_invalid();
		$this->submit_invalid();
		$this->assertSame( 'client_limit', $this->result_of( $this->submit_invalid() ) );
		$this->assertSame( 'sent', $this->result_of( $this->submit( $this->post() ) ) );
		$this->assertSame( 'sent', $this->result_of( $this->submit( $this->post() ) ) );
		$this->assertCount( 2, $this->stored() );

		$other = '192.0.2.11';
		$this->assertSame( 'sent', $this->result_of( $this->submit( $this->post(), 'POST', $other ) ) );
		$this->assertSame( 'sent', $this->result_of( $this->submit( $this->post(), 'POST', $other ) ) );
		// Both accepted submissions used; a refused one is still remembered.
		$this->assertSame( 'error', $this->result_of( $this->submit( $this->post( array(), 7201 ), 'POST', $other ) ) );
	}

	/**
	 * Without the lock a refused submission is not counted, so it is not remembered either.
	 */
	public function test_a_refused_submission_that_cannot_be_counted_is_not_remembered(): void {
		$writes = $this->count_feedback_writes();
		$other  = new wpdb( DB_USER, DB_PASSWORD, DB_NAME, DB_HOST );
		$lock   = SubmissionHandler::lock_name();
		$this->assertSame( '1', $other->get_var( $other->prepare( 'SELECT GET_LOCK(%s, 0)', $lock ) ) );

		try {
			$url = $this->submit_invalid();
		} finally {
			$other->get_var( $other->prepare( 'SELECT RELEASE_LOCK(%s)', $lock ) );
		}

		$this->assertSame( 'error', $this->result_of( $url ) );
		$this->assertSame( 0, $writes->count );
	}
}
