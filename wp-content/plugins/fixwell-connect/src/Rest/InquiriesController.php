<?php
/**
 * Administrators' inquiry list.
 *
 * @package Fixwell\Connect
 */

declare(strict_types=1);

namespace Fixwell\Connect\Rest;

use Fixwell\Connect\Inquiry\InquiryRepository;
use Fixwell\Connect\Support\Mask;
use WP_Error;
use WP_REST_Response;
use WP_REST_Server;

/**
 * `GET fixwell/v1/inquiries`: the latest inquiries, masked. The full record is in wp-admin.
 */
final class InquiriesController {

	public const ROUTE = '/inquiries';

	private const LIMIT = 20;

	/**
	 * Takes the storage.
	 *
	 * @param InquiryRepository $repository Inquiries.
	 */
	public function __construct( private readonly InquiryRepository $repository ) {}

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
					'callback'            => array( $this, 'inquiries' ),
					'permission_callback' => array( $this, 'allowed' ),
					'args'                => array(),
				),
				'schema' => array( $this, 'schema' ),
			)
		);
	}

	/**
	 * Administrators only.
	 *
	 * @return true|WP_Error
	 */
	public function allowed() {
		return current_user_can( 'manage_options' ) ? true : new WP_Error(
			'fixwell_forbidden',
			__( 'Only administrators may read inquiries.', 'fixwell-connect' ),
			array( 'status' => rest_authorization_required_code() )
		);
	}

	/**
	 * The latest inquiries, newest first.
	 */
	public function inquiries(): WP_REST_Response {
		$list = array();
		foreach ( $this->repository->latest( self::LIMIT ) as $id => $inquiry ) {
			$list[] = array(
				'id'             => $id,
				'created_at'     => (string) get_post_time( 'Y-m-d\TH:i:s\Z', true, $id ),
				'name'           => Mask::name( $inquiry->name ),
				'email'          => Mask::email( $inquiry->email ),
				'phone'          => Mask::phone( $inquiry->phone ?? '' ),
				'service'        => $inquiry->service,
				'preferred_date' => $inquiry->preferred_date,
				'postcode'       => Mask::postcode( $inquiry->postcode ?? '' ),
				'message'        => Mask::message( $inquiry->message ),
			);
		}

		$response = new WP_REST_Response( $list );
		$response->header( 'Cache-Control', 'no-store' );

		return $response;
	}

	/**
	 * Schema of one entry.
	 *
	 * @return array<string, mixed>
	 */
	public function schema(): array {
		$properties = array( 'id' => array( 'type' => 'integer' ) );
		foreach ( array( 'created_at', 'name', 'email', 'phone', 'service', 'preferred_date', 'postcode', 'message' ) as $name ) {
			$properties[ $name ] = array( 'type' => array( 'string', 'null' ) );
		}

		return array(
			'$schema'    => 'http://json-schema.org/draft-04/schema#',
			'title'      => 'fixwell-inquiry',
			'type'       => 'object',
			'properties' => $properties,
		);
	}
}
