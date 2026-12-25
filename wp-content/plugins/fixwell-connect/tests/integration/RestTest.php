<?php
/**
 * Runs and inquiries route tests.
 *
 * @package Fixwell\Connect
 */

declare(strict_types=1);

namespace Fixwell\Connect\Tests\Integration;

use Fixwell\Connect\Inquiry\Inquiry;
use WP_REST_Request;
use Spy_REST_Server;
use WP_REST_Response;

/**
 * `GET /runs` and `GET /inquiries`.
 */
final class RestTest extends IntegrationTestCase {

	/** Values that must not leave the site. */
	private const SECRETS = array( 'Zebulon', 'Quarrington', 'zeb.quarry', 'example.net', '555-0188', '0188', 'NB7 3XY', '3XY', 'hovercraft', 'eels', self::SECRET );

	/**
	 * Set up.
	 */
	public function set_up(): void {
		parent::set_up();
		$GLOBALS['wp_rest_server'] = null;

		$id = $this->plugin->repository()->save(
			new Inquiry( 'Zebulon Quarrington', 'zeb.quarry@mail.example.net', '555-0188', 'cleaning', 'My hovercraft is full of eels', null, 'NB7 3XY', true, null )
		);
		// Refused, so that a later attempt still has something to send.
		$this->answer = 500;
		$this->plugin->dispatcher()->attempt( $id );
	}

	/**
	 * Tear down.
	 */
	public function tear_down(): void {
		$GLOBALS['wp_rest_server'] = null;
		parent::tear_down();
	}

	/**
	 * Get.
	 *
	 * @param string $route Route.
	 */
	private function get( string $route ): WP_REST_Response {
		return rest_get_server()->dispatch( new WP_REST_Request( 'GET', $route ) );
	}

	/**
	 * Assert nothing personal.
	 *
	 * @param mixed $data Data.
	 */
	private function assert_nothing_personal( $data ): void {
		$json = wp_json_encode( $data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );
		foreach ( self::SECRETS as $value ) {
			$this->assertStringNotContainsStringIgnoringCase( $value, $json );
		}
	}

	/**
	 * Runs are public masked and shaped like the contract.
	 */
	public function test_runs_are_public_masked_and_shaped_like_the_contract(): void {
		for ( $i = 0; $i < 60; $i++ ) {
			$this->plugin->run_log()->add( "run $i", 'x', $i, true, $this->clock->now() );
		}
		$this->clock->advance( 60 );
		$this->plugin->dispatcher()->attempt( $this->stored()[0] );
		wp_set_current_user( 0 );

		$response = $this->get( '/fixwell/v1/runs' );
		$data     = json_decode( wp_json_encode( $response->get_data() ), true );
		// The hub's schema, which `make test-php` hands over from contracts/runs.schema.json.
		$schema = json_decode( (string) getenv( 'FIXWELL_RUNS_SCHEMA' ), true );
		$this->assertIsArray( $schema, 'run through make test-php' );
		$list = $schema['properties']['runs'];
		$item = $list['items'];

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( 'no-store', $response->get_headers()['Cache-Control'] );
		foreach ( $schema['required'] as $key ) {
			$this->assertArrayHasKey( $key, $data );
		}
		$this->assertSame( array( 'skill', 'runs' ), array_keys( $data ) );
		$this->assertSame( 'wordpress-external-integration', $data['skill'] );
		$this->assertMatchesRegularExpression( '/' . $schema['properties']['skill']['pattern'] . '/', $data['skill'] );
		$this->assertLessThanOrEqual( $schema['properties']['skill']['maxLength'], strlen( $data['skill'] ) );
		$this->assertSame( 50, $list['maxItems'] );
		$this->assertCount( $list['maxItems'], $data['runs'] );
		foreach ( $data['runs'] as $run ) {
			$this->assertSame( $item['required'], array_keys( $run ) );
			$this->assertMatchesRegularExpression( '/' . $item['properties']['at']['pattern'] . '/', $run['at'] );
			$this->assertLessThanOrEqual( $item['properties']['input']['maxLength'], mb_strlen( $run['input'] ) );
			$this->assertLessThanOrEqual( $item['properties']['output']['maxLength'], mb_strlen( $run['output'] ) );
			$this->assertIsInt( $run['duration_ms'] );
			$this->assertGreaterThanOrEqual( $item['properties']['duration_ms']['minimum'], $run['duration_ms'] );
			$this->assertContains( $run['result'], $item['properties']['result']['enum'] );
		}
		$this->assertStringContainsString( 'attempt 2/3', $data['runs'][0]['input'] );
		$this->assert_nothing_personal( $data );
	}

	/**
	 * Runs headers allow the hub only and no credentials.
	 */
	public function test_runs_headers_allow_the_hub_only_and_no_credentials(): void {
		$sent       = array();
		$removed    = array();
		$controller = $this->plugin->runs_controller(
			static function ( string $line ) use ( &$sent ): void {
				$sent[] = $line;
			},
			static function ( string $name ) use ( &$removed ): void {
				$removed[] = $name;
			}
		);

		$this->assertFalse( $controller->cors( false, null, new WP_REST_Request( 'GET', '/fixwell/v1/runs' ) ) );
		$this->assertSame( array( 'Access-Control-Allow-Origin: https://fixwelldemo.com', 'Vary: Origin', 'Cache-Control: no-store' ), $sent );
		$this->assertSame( array( 'Access-Control-Allow-Credentials' ), $removed );

		$sent = array();
		$controller->cors( false, null, new WP_REST_Request( 'GET', '/wp/v2/posts' ) );
		$this->assertSame( array(), $sent );
	}

	/**
	 * What WordPress sends for the runs route, however it is spelled, to a hostile origin: core's
	 * own CORS headers and the plugin's replacement, through the server's real filter chain.
	 *
	 * @param string $route Route as requested.
	 * @dataProvider spellings
	 */
	public function test_every_spelling_of_the_runs_route_is_served_to_the_hub_only( string $route ): void {
		$server                    = new Spy_REST_Server();
		$GLOBALS['wp_rest_server'] = $server;
		// PHP's header() does nothing under PHPUnit: the controller writes where core writes.
		$controller = $this->plugin->runs_controller(
			static function ( string $line ) use ( $server ): void {
				$server->send_header( ...explode( ': ', $line, 2 ) );
			},
			static function ( string $name ) use ( $server ): void {
				$server->remove_header( $name );
			}
		);
		remove_all_actions( 'rest_api_init' );
		remove_all_filters( 'rest_pre_serve_request' );
		add_action( 'rest_api_init', 'rest_api_default_filters' );
		add_action( 'rest_api_init', array( $controller, 'register' ) );
		do_action( 'rest_api_init', $server );
		$_SERVER['REQUEST_METHOD'] = 'GET';
		$_SERVER['HTTP_ORIGIN']    = 'https://evil.example';

		try {
			$server->serve_request( $route );
		} finally {
			unset( $_SERVER['HTTP_ORIGIN'] );
		}

		$this->assertSame( 200, $server->status );
		$this->assertStringContainsString( '"skill":"wordpress-external-integration"', $server->sent_body );
		$this->assertSame( 'https://fixwelldemo.com', $server->sent_headers['Access-Control-Allow-Origin'] ?? null );
		$this->assertSame( 'Origin', $server->sent_headers['Vary'] ?? null );
		$this->assertSame( 'no-store', $server->sent_headers['Cache-Control'] ?? null );
		$this->assertArrayNotHasKey( 'Access-Control-Allow-Credentials', $server->sent_headers );
	}

	/**
	 * Spellings core routes to the same controller.
	 */
	public static function spellings(): array {
		return array( array( '/fixwell/v1/runs' ), array( '/fixwell/v1/RUNS' ), array( '/Fixwell/V1/Runs' ) );
	}

	/**
	 * Runs take no input into the response.
	 */
	public function test_runs_take_no_input_into_the_response(): void {
		$request = new WP_REST_Request( 'GET', '/fixwell/v1/runs' );
		$request->set_param( 'x', '<script>' );

		$this->assertStringNotContainsString( '<script>', wp_json_encode( rest_get_server()->dispatch( $request )->get_data() ) );
	}

	/**
	 * Visitors cannot list inquiries.
	 */
	public function test_visitors_cannot_list_inquiries(): void {
		wp_set_current_user( 0 );

		$response = $this->get( '/fixwell/v1/inquiries' );

		$this->assertSame( 401, $response->get_status() );
		$this->assert_nothing_personal( $response->get_data() );
	}

	/**
	 * A subscriber cannot list inquiries.
	 */
	public function test_a_subscriber_cannot_list_inquiries(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'subscriber' ) ) );

		$this->assertSame( 403, $this->get( '/fixwell/v1/inquiries' )->get_status() );
	}

	/**
	 * An administrator gets the latest 20 masked.
	 */
	public function test_an_administrator_gets_the_latest_20_masked(): void {
		for ( $i = 0; $i < 22; $i++ ) {
			$this->plugin->repository()->save( new Inquiry( 'Jo', 'jo@example.com', null, 'other', 'Hello', null, null, true, null ) );
		}
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );

		$response = $this->get( '/fixwell/v1/inquiries' );

		$this->assertSame( 200, $response->get_status() );
		$this->assertCount( 20, $response->get_data() );
		$this->assertSame( 'J***', $response->get_data()[0]['name'] );
		$this->assertSame( 'j***@***', $response->get_data()[0]['email'] );
		$this->assertSame( '5 characters', $response->get_data()[0]['message'] );
		$this->assert_nothing_personal( $response->get_data() );
	}

	/**
	 * Inquiries are not in the core rest api.
	 */
	public function test_inquiries_are_not_in_the_core_rest_api(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );

		$this->assertSame( 404, $this->get( '/wp/v2/fixwell_inquiry' )->get_status() );
		$this->assert_nothing_personal( $this->get( '/wp/v2/types' )->get_data() );
	}
}
