<?php
/**
 * Public runs endpoint.
 *
 * @package Fixwell\Connect
 */

declare(strict_types=1);

namespace Fixwell\Connect\Rest;

use Closure;
use Fixwell\Connect\Webhook\RunLog;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;

/**
 * `GET fixwell/v1/runs`, in the shape of contracts/runs.schema.json, readable from the hub.
 */
final class RunsController {

	public const ROUTE = '/runs';

	private const SKILL  = 'wordpress-external-integration';
	private const ORIGIN = 'https://fixwelldemo.com';

	/**
	 * Takes the log and the way headers are sent.
	 *
	 * @param RunLog  $log           Runs.
	 * @param Closure $send_header   Like header().
	 * @param Closure $remove_header Like header_remove().
	 */
	public function __construct(
		private readonly RunLog $log,
		private readonly Closure $send_header,
		private readonly Closure $remove_header
	) {}

	/**
	 * Registers the route.
	 */
	public function register(): void {
		register_rest_route(
			'fixwell/v1',
			self::ROUTE,
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( $this, 'runs' ),
					// Public on purpose: the hub reads it from the visitor's browser, without a
					// login, and everything in it is masked before it is stored.
					'permission_callback' => '__return_true',
					'args'                => array(),
				),
				'schema' => array( $this, 'schema' ),
			)
		);
		// After WordPress's own CORS headers, which would allow any origin with credentials.
		add_filter( 'rest_pre_serve_request', array( $this, 'cors' ), 20, 3 );
	}

	/**
	 * The runs, newest first.
	 */
	public function runs(): WP_REST_Response {
		$response = new WP_REST_Response(
			array(
				'skill' => self::SKILL,
				'runs'  => $this->log->all(),
			)
		);
		$response->header( 'Cache-Control', 'no-store' );

		return $response;
	}

	/**
	 * Replaces the CORS headers of this route.
	 *
	 * @param bool            $served  Whether the request is already served.
	 * @param mixed           $result  Response.
	 * @param WP_REST_Request $request Request.
	 */
	public function cors( $served, $result, $request ) {
		// The pattern core routes with (case-insensitive, and `$` also before a final newline), so
		// that no spelling reaches the runs without these headers.
		if ( 1 === preg_match( '@^/fixwell/v1' . self::ROUTE . '$@i', $request->get_route() ) ) {
			( $this->remove_header )( 'Access-Control-Allow-Credentials' );
			( $this->send_header )( 'Access-Control-Allow-Origin: ' . self::ORIGIN );
			( $this->send_header )( 'Vary: Origin' );
			( $this->send_header )( 'Cache-Control: no-store' );
		}

		return $served;
	}

	/**
	 * Schema of the response.
	 *
	 * @return array<string, mixed>
	 */
	public function schema(): array {
		$text = array(
			'type'      => 'string',
			'maxLength' => 500,
		);

		return array(
			'$schema'    => 'http://json-schema.org/draft-04/schema#',
			'title'      => 'fixwell-runs',
			'type'       => 'object',
			'properties' => array(
				'skill' => array( 'type' => 'string' ),
				'runs'  => array(
					'type'     => 'array',
					'maxItems' => 50,
					'items'    => array(
						'type'       => 'object',
						'properties' => array(
							'at'          => array(
								'type'   => 'string',
								'format' => 'date-time',
							),
							'input'       => $text,
							'output'      => $text,
							'duration_ms' => array(
								'type'    => 'integer',
								'minimum' => 0,
							),
							'result'      => array(
								'type' => 'string',
								'enum' => array( 'ok', 'error' ),
							),
						),
					),
				),
			),
		);
	}
}
