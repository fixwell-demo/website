<?php
/**
 * Inquiry storage.
 *
 * @package Fixwell\Connect
 */

declare(strict_types=1);

namespace Fixwell\Connect\Inquiry;

use Closure;
use Fixwell\Connect\Support\Mask;
use RuntimeException;

/**
 * Saves and reads inquiries as posts of InquiryPostType.
 */
final class InquiryRepository {

	/** What claim_attempt() answers besides the number of an attempt. */
	public const NOT_DUE = 0;
	public const BUSY    = -1;

	private const STATUSES = array( 'private', 'publish', 'draft', 'pending', 'future', 'trash' );

	/**
	 * Stores a validated inquiry and returns its id.
	 *
	 * @param Inquiry $inquiry The inquiry.
	 * @throws RuntimeException When WordPress does not store it.
	 */
	public function save( Inquiry $inquiry ): int {
		// Due from the start: whatever happens to this process, a sweep finds the inquiry.
		$meta = array( InquiryPostType::META_PREFIX . 'next_at' => '0' );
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
	 * Takes the next delivery attempt, so that nobody else makes it. It is there to take while the
	 * inquiry is neither delivered nor skipped, attempts are left and its time has come.
	 *
	 * Taking it also stores when the one after it is due, before anything is sent. That time is
	 * written before the count: a process that dies in between leaves this attempt to be made
	 * again, not lost.
	 *
	 * @param int     $id      Inquiry.
	 * @param int     $now     Unix seconds.
	 * @param int[]   $delays  Seconds from attempt 1 to 2, from 2 to 3, and so on, keyed from 1.
	 * @param Closure $prepare Builds and stores the event; run before the first attempt.
	 * @return int The number of the attempt taken, self::NOT_DUE, or self::BUSY when another
	 *             process held the lock too long to tell.
	 */
	public function claim_attempt( int $id, int $now, array $delays, Closure $prepare ): int {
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
			$attempt = $this->attempts_made( $id ) + 1;
			if ( '' !== $this->meta( $id, 'delivered' ) || '' !== $this->meta( $id, 'skipped' )
				|| $attempt > count( $delays ) + 1 || (int) $this->meta( $id, 'next_at' ) > $now ) {
				return self::NOT_DUE;
			}
			if ( 1 === $attempt && null === $this->event_body( $id ) ) {
				$prepare();
			}
			if ( isset( $delays[ $attempt ] ) ) {
				update_post_meta( $id, InquiryPostType::META_PREFIX . 'next_at', $now + $delays[ $attempt ] );
			}
			update_post_meta( $id, InquiryPostType::META_PREFIX . 'attempts', $attempt );

			return $attempt;
		} finally {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $lock ) );
		}
	}

	/**
	 * How many attempts were taken.
	 *
	 * @param int $id Inquiry.
	 */
	public function attempts_made( int $id ): int {
		return (int) $this->meta( $id, 'attempts' );
	}

	/**
	 * Inquiries with an attempt to make, oldest first.
	 *
	 * @param int $now      Unix seconds.
	 * @param int $attempts Attempts an inquiry may have.
	 * @param int $limit    How many.
	 * @return int[]
	 */
	public function due_ids( int $now, int $attempts, int $limit ): array {
		$prefix = InquiryPostType::META_PREFIX;

		return array_map(
			'intval',
			get_posts(
				array(
					'post_type'   => InquiryPostType::NAME,
					'post_status' => 'private',
					'numberposts' => max( 1, $limit ),
					'orderby'     => array(
						'date' => 'ASC',
						'ID'   => 'ASC',
					),
					'fields'      => 'ids',
					// A demo's few hundred inquiries at most, emptied every night.
					'meta_query'  => array( // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query
						array(
							'key'     => $prefix . 'next_at',
							'value'   => $now,
							'compare' => '<=',
							'type'    => 'NUMERIC',
						),
						array(
							'key'     => $prefix . 'delivered',
							'compare' => 'NOT EXISTS',
						),
						array(
							'key'     => $prefix . 'skipped',
							'compare' => 'NOT EXISTS',
						),
						array(
							'relation' => 'OR',
							array(
								'key'     => $prefix . 'attempts',
								'compare' => 'NOT EXISTS',
							),
							array(
								'key'     => $prefix . 'attempts',
								'value'   => $attempts,
								'compare' => '<',
								'type'    => 'NUMERIC',
							),
						),
					),
				)
			)
		);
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
	 * Records that the inquiry will never be sent.
	 *
	 * @param int $id Inquiry.
	 */
	public function mark_skipped( int $id ): void {
		update_post_meta( $id, InquiryPostType::META_PREFIX . 'skipped', '1' );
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
