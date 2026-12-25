<?php
/**
 * Inquiry storage.
 *
 * @package Fixwell\Connect
 */

declare(strict_types=1);

namespace Fixwell\Connect\Inquiry;

use Fixwell\Connect\Support\Mask;
use RuntimeException;

/**
 * Saves and reads inquiries as posts of InquiryPostType.
 */
final class InquiryRepository {

	/** What claim_attempt() answers: go on; never make this attempt; try again later. */
	public const CLAIMED = 'claimed';
	public const SPENT   = 'spent';
	public const BUSY    = 'busy';

	private const STATUSES = array( 'private', 'publish', 'draft', 'pending', 'future', 'trash' );

	/**
	 * Stores a validated inquiry and returns its id.
	 *
	 * @param Inquiry $inquiry The inquiry.
	 * @throws RuntimeException When WordPress does not store it.
	 */
	public function save( Inquiry $inquiry ): int {
		$meta = array();
		foreach (
			array(
				'name'           => $inquiry->name,
				'email'          => $inquiry->email,
				'phone'          => $inquiry->phone,
				'service'        => $inquiry->service,
				'message'        => $inquiry->message,
				'preferred_date' => $inquiry->preferred_date,
				'postcode'       => $inquiry->postcode,
				'consent'        => $inquiry->consent ? '1' : '',
				'page_url'       => $inquiry->page_url,
			) as $field => $value
		) {
			$meta[ InquiryPostType::META_PREFIX . $field ] = (string) $value;
		}

		$id = wp_insert_post(
			// WordPress unslashes what it is given.
			wp_slash(
				array(
					'post_type'   => InquiryPostType::NAME,
					'post_status' => 'private',
					'post_title'  => Mask::name( $inquiry->name ) . ' — ' . $inquiry->service,
					'meta_input'  => $meta,
				)
			),
			true
		);

		if ( is_wp_error( $id ) || $id < 1 ) {
			throw new RuntimeException( 'The inquiry could not be stored.' );
		}

		return $id;
	}

	/**
	 * The inquiry with this id, or null.
	 *
	 * @param int $id Id.
	 */
	public function find( int $id ): ?Inquiry {
		if ( InquiryPostType::NAME !== get_post_type( $id ) ) {
			return null;
		}

		$value = fn( string $field ): string => $this->meta( $id, $field );
		$or    = static fn( string $text ): ?string => '' === $text ? null : $text;

		return new Inquiry(
			$value( 'name' ),
			$value( 'email' ),
			$or( $value( 'phone' ) ),
			$value( 'service' ),
			$value( 'message' ),
			$or( $value( 'preferred_date' ) ),
			$or( $value( 'postcode' ) ),
			'1' === $value( 'consent' ),
			$or( $value( 'page_url' ) )
		);
	}

	/**
	 * The newest inquiries, newest first, keyed by id.
	 *
	 * @param int $limit How many.
	 * @return array<int, Inquiry>
	 */
	public function latest( int $limit ): array {
		$inquiries = array();
		foreach ( $this->ids( max( 1, $limit ), array( 'private' ) ) as $id ) {
			$inquiry = $this->find( $id );
			if ( null !== $inquiry ) {
				$inquiries[ $id ] = $inquiry;
			}
		}

		return $inquiries;
	}

	/**
	 * How many inquiries are stored.
	 */
	public function count(): int {
		return count( $this->ids( -1, self::STATUSES ) );
	}

	/**
	 * Removes every inquiry and returns how many there were.
	 */
	public function delete_all(): int {
		$ids = $this->ids( -1, self::STATUSES );
		foreach ( $ids as $id ) {
			wp_delete_post( $id, true );
		}

		return count( $ids );
	}

	/**
	 * The event of an inquiry as it is sent, or null before the first delivery.
	 *
	 * @param int $id Inquiry.
	 */
	public function event_body( int $id ): ?string {
		$body = $this->meta( $id, 'event_body' );

		return '' === $body ? null : $body;
	}

	/**
	 * Keeps the event, so that every retry sends the same bytes and id.
	 *
	 * @param int    $id       Inquiry.
	 * @param string $event_id Event id.
	 * @param string $body     Encoded event.
	 */
	public function store_event( int $id, string $event_id, string $body ): void {
		update_post_meta( $id, InquiryPostType::META_PREFIX . 'event_id', wp_slash( $event_id ) );
		update_post_meta( $id, InquiryPostType::META_PREFIX . 'event_body', wp_slash( $body ) );
	}

	/**
	 * Records that a delivery attempt is being made. SPENT when that attempt, or a later one, was
	 * made already, or the event was delivered: cron can fire the same event twice, also at once.
	 * BUSY when another process held the lock too long to tell.
	 *
	 * @param int $id      Inquiry.
	 * @param int $attempt Attempt, from 1.
	 * @return string self::CLAIMED, self::SPENT or self::BUSY.
	 */
	public function claim_attempt( int $id, int $attempt ): string {
		global $wpdb;

		// Lock names are shared by the whole database server.
		$lock = 'fixwell_delivery_' . md5( DB_NAME . $wpdb->prefix . $id );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		if ( '1' !== (string) $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, %d)', $lock, 2 ) ) ) {
			return self::BUSY;
		}
		try {
			// Another process may have written since this one read the meta.
			wp_cache_delete( $id, 'post_meta' );
			if ( '' !== $this->meta( $id, 'delivered' ) || (int) $this->meta( $id, 'attempts' ) >= $attempt ) {
				return self::SPENT;
			}
			update_post_meta( $id, InquiryPostType::META_PREFIX . 'attempts', $attempt );

			return self::CLAIMED;
		} finally {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $lock ) );
		}
	}

	/**
	 * Records that the receiver accepted the event.
	 *
	 * @param int $id Inquiry.
	 */
	public function mark_delivered( int $id ): void {
		update_post_meta( $id, InquiryPostType::META_PREFIX . 'delivered', '1' );
	}

	/**
	 * One stored field.
	 *
	 * @param int    $id    Inquiry.
	 * @param string $field Field.
	 */
	private function meta( int $id, string $field ): string {
		return (string) get_post_meta( $id, InquiryPostType::META_PREFIX . $field, true );
	}

	/**
	 * Ids, newest first.
	 *
	 * @param int      $limit    How many, -1 for all.
	 * @param string[] $statuses Post statuses.
	 * @return int[]
	 */
	private function ids( int $limit, array $statuses ): array {
		return array_map(
			'intval',
			get_posts(
				array(
					'post_type'   => InquiryPostType::NAME,
					'post_status' => $statuses,
					'numberposts' => $limit,
					'orderby'     => array(
						'date' => 'DESC',
						'ID'   => 'DESC',
					),
					'fields'      => 'ids',
				)
			)
		);
	}
}
