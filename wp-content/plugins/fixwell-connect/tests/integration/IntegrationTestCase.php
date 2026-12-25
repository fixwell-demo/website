<?php
/**
 * Shared setup of the integration tests.
 *
 * @package Fixwell\Connect
 */

declare(strict_types=1);

namespace Fixwell\Connect\Tests\Integration;

use Fixwell\Connect\Inquiry\InquiryPostType;
use Fixwell\Connect\Plugin;
use Fixwell\Connect\Tests\Unit\FakeClock;
use WP_Error;
use WP_UnitTestCase;

/**
 * A configured receiver, a clock that stands still and no real HTTP.
 */
abstract class IntegrationTestCase extends WP_UnitTestCase {

	protected const URL    = 'https://receiver.example.com/hooks/inquiry';
	protected const SECRET = 'test-secret-not-a-real-one';

	/**
	 * Requests that would have been sent: url and arguments.
	 *
	 * @var array<int, array{url: string, args: array<string, mixed>}>
	 */
	protected array $requests = array();

	/**
	 * What the receiver answers: a status code or a WP_Error.
	 *
	 * @var int|WP_Error
	 */
	protected $answer = 202;

	/**
	 * Time that only the test moves.
	 *
	 * @var FakeClock
	 */
	protected FakeClock $clock;

	/**
	 * The plugin on that clock.
	 *
	 * @var Plugin
	 */
	protected Plugin $plugin;

	/**
	 * Set up.
	 */
	public function set_up(): void {
		parent::set_up();

		// The test case unregisters post types between tests.
		( new InquiryPostType() )->register();

		$this->requests = array();
		$this->answer   = 202;
		$this->clock    = new FakeClock( gmdate( 'Y-m-d\TH:30:00\Z' ) );
		$this->plugin   = new Plugin( clock: $this->clock );

		$this->configure( self::URL, self::SECRET );
		add_filter( 'pre_http_request', array( $this, 'intercept' ), 10, 3 );
	}

	/**
	 * Tear down.
	 */
	public function tear_down(): void {
		$this->configure( null, null );
		putenv( 'FIXWELL_LIMIT_PER_CLIENT_PER_HOUR' );
		putenv( 'FIXWELL_LIMIT_PER_SITE_PER_DAY' );
		putenv( 'FIXWELL_LIMIT_REFUSED_PER_CLIENT_PER_HOUR' );
		parent::tear_down();
	}

	/**
	 * Sets the two environment variables the plugin reads.
	 *
	 * @param string|null $url Url.
	 * @param string|null $secret Secret.
	 */
	protected function configure( ?string $url, ?string $secret ): void {
		putenv( null === $url ? 'FIXWELL_WEBHOOK_URL' : 'FIXWELL_WEBHOOK_URL=' . $url );
		putenv( null === $secret ? 'FIXWELL_WEBHOOK_SECRET' : 'FIXWELL_WEBHOOK_SECRET=' . $secret );
	}

	/**
	 * Stands in for the network.
	 *
	 * @param mixed                $pre  Filtered value.
	 * @param array<string, mixed> $args Request arguments.
	 * @param string               $url  Address.
	 * @return array<string, mixed>|WP_Error
	 */
	public function intercept( $pre, $args, $url ) {
		$this->requests[] = array(
			'url'  => $url,
			'args' => $args,
		);

		if ( $this->answer instanceof WP_Error ) {
			return $this->answer;
		}

		return array(
			'headers'  => array(),
			'body'     => 'receiver says: internal detail',
			'response' => array(
				'code'    => $this->answer,
				'message' => 'whatever the receiver wrote',
			),
			'cookies'  => array(),
			'filename' => null,
		);
	}

	/**
	 * A valid submission as PHP receives it (slashed like $_POST).
	 *
	 * @param array<string, mixed> $overrides Fields to change.
	 * @param int                  $age       Seconds since the form was rendered.
	 * @return array<string, mixed>
	 */
	protected function post( array $overrides = array(), int $age = 10 ): array {
		$post = array(
			'action'           => 'fixwell_inquiry',
			'fixwell_nonce'    => wp_create_nonce( 'fixwell_inquiry' ),
			'fixwell_rendered' => $this->plugin->contact_form()->render_token( $this->clock->now()->getTimestamp() - $age ),
			'fixwell_website'  => '',
			'page_url'         => home_url( '/?page_id=7' ),
			'name'             => 'Ines Demarest',
			'email'            => 'ines.d@example.com',
			'phone'            => '555-0142',
			'service'          => 'plumbing',
			'preferred_date'   => '',
			'postcode'         => 'NB1 4QF',
			'message'          => 'The "kitchen" tap drips \\ all night.',
			'consent'          => 'yes',
		);

		return wp_slash( array_merge( $post, $overrides ) );
	}

	/**
	 * Submits and returns the redirect address.
	 *
	 * @param array<string, mixed> $post From post().
	 * @param string               $method Method.
	 * @param string               $address Address.
	 */
	protected function submit( array $post, string $method = 'POST', string $address = '192.0.2.10' ): string {
		return $this->plugin->submission_handler()->handle( $method, $post, $address );
	}

	/**
	 * The `fixwell_inquiry` result of a redirect address.
	 *
	 * @param string $url Url.
	 */
	protected function result_of( string $url ): string {
		parse_str( (string) wp_parse_url( $url, PHP_URL_QUERY ), $query );

		return (string) ( $query['fixwell_inquiry'] ?? '' );
	}

	/**
	 * Ids of all stored inquiries.
	 *
	 * @return int[]
	 */
	protected function stored(): array {
		return array_map(
			'intval',
			get_posts(
				array(
					'post_type'   => 'fixwell_inquiry',
					'post_status' => 'any',
					'numberposts' => -1,
					'fields'      => 'ids',
				)
			)
		);
	}
}
