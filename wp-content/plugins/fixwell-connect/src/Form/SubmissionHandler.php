<?php
/**
 * Contact form submissions.
 *
 * @package Fixwell\Connect
 */

declare(strict_types=1);

namespace Fixwell\Connect\Form;

use Fixwell\Connect\Inquiry\InquiryRepository;
use Fixwell\Connect\Inquiry\InquiryValidator;
use Fixwell\Connect\Security\RateLimiter;
use Fixwell\Connect\Support\Clock;
use Fixwell\Connect\Webhook\Dispatcher;
use RuntimeException;

/**
 * Takes a submission of the contact form and says where the browser goes next. The order of the
 * checks matters: nothing is counted, stored or sent before everything before it has passed.
 */
final class SubmissionHandler {

	/** Seconds after which a rendered form has expired. */
	private const MAX_AGE = 7200;

	/** Seconds to wait for another submission to be counted. */
	private const LOCK_WAIT = 2;

	/**
	 * Takes its collaborators.
	 *
	 * @param ContactForm       $form       The form.
	 * @param RateLimiter       $limiter    Limits.
	 * @param RateLimiter       $refusals   Limit of refused submissions.
	 * @param InquiryRepository $repository Storage.
	 * @param Dispatcher        $dispatcher Delivery.
	 * @param Clock             $clock      Time.
	 */
	public function __construct(
		private readonly ContactForm $form,
		private readonly RateLimiter $limiter,
		private readonly RateLimiter $refusals,
		private readonly InquiryRepository $repository,
		private readonly Dispatcher $dispatcher,
		private readonly Clock $clock
	) {}

	/**
	 * Name of the database lock held while a submission is counted; lock names are shared by the
	 * whole database server.
	 */
	public static function lock_name(): string {
		global $wpdb;

		return 'fixwell_submit_' . md5( DB_NAME . $wpdb->prefix );
	}

	/**
	 * Handles one request and returns the address to redirect to.
	 *
	 * @param string       $method         Request method.
	 * @param array<mixed> $post           Request fields, slashed as WordPress provides them.
	 * @param string       $remote_address Address of the client.
	 */
	public function handle( string $method, array $post, string $remote_address ): string {
		$page = $this->page_of_this_site( $post['page_url'] ?? null );
		$back = $page ?? $this->contact_page();

		if ( 'POST' !== $method ) {
			return $this->back( $back, 'error' );
		}

		if ( ! wp_verify_nonce( $this->field( $post, ContactForm::NONCE_FIELD ), ContactForm::ACTION ) ) {
			return $this->back( $back, 'error' );
		}

		// A bot is told the same as a person who succeeded, and nothing happens.
		$age = $this->form->token_age( $this->field( $post, ContactForm::TOKEN_FIELD ) );
		if ( '' !== ( $post[ ContactForm::HONEYPOT_FIELD ] ?? '' ) || null === $age || $age < ContactForm::MIN_AGE ) {
			return $this->back( $back, 'sent' );
		}
		$client = RateLimiter::client_key( $remote_address, wp_salt( 'nonce' ) );
		// A person with an old tab must learn that nothing was sent, and keep what they wrote.
		if ( $age > self::MAX_AGE ) {
			$raw             = wp_unslash( $post );
			$raw['page_url'] = $page ?? '';

			return $this->refuse( $back, $client, 'error', $raw, array( ContactForm::EXPIRED => 'expired' ) );
		}

		$allowed = $this->limiter->check( $client );
		if ( RateLimiter::OK !== $allowed ) {
			return $this->back( $back, $allowed );
		}

		$raw             = wp_unslash( $post );
		$raw['page_url'] = $page ?? '';
		$validator       = new InquiryValidator( $this->clock->now()->setTimezone( wp_timezone() ) );
		$result          = $validator->validate( $raw );
		if ( isset( $result->errors()['page_url'] ) ) {
			// The visitor cannot correct a hidden field: the inquiry goes without it.
			$raw['page_url'] = '';
			$result          = $validator->validate( $raw );
		}
		if ( ! $result->is_valid() ) {
			return $this->refuse( $back, $client, 'invalid', $raw, $result->errors() );
		}

		$counted = $this->count( $this->limiter, $client );
		if ( RateLimiter::OK !== $counted ) {
			return $this->back( $back, $counted );
		}
		try {
			$id = $this->repository->save( $result->inquiry() );
		} catch ( RuntimeException $exception ) {
			return $this->back( $back, 'error' );
		}
		$this->dispatcher->dispatch( $id );

		return $this->back( $back, 'sent' );
	}

	/**
	 * Keeps what a refused submission held, so that the visitor can correct it. The places for that
	 * are few and shared, so refusals are counted and a client over its limit gets none.
	 *
	 * @param string                $back   Page to go back to.
	 * @param string                $client Client key.
	 * @param string                $result Result to show.
	 * @param array<mixed>          $raw    Submitted fields, unslashed.
	 * @param array<string, string> $errors Field to error code.
	 */
	private function refuse( string $back, string $client, string $result, array $raw, array $errors ): string {
		$counted = $this->count( $this->refusals, $client );
		if ( RateLimiter::OK !== $counted ) {
			return $this->back( $back, $counted );
		}

		return $this->back( $back, $result, array( 'fixwell_form' => $this->form->remember( $raw, $errors ) ) );
	}

	/**
	 * Checks the limits again and counts the submission as one step, so that posts arriving at the
	 * same moment cannot all pass. Without the lock nothing is accepted.
	 *
	 * @param RateLimiter $limiter What is counted.
	 * @param string      $client  Client key.
	 * @return string RateLimiter::OK when counted, otherwise the result to show.
	 */
	private function count( RateLimiter $limiter, string $client ): string {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		if ( '1' !== (string) $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, %d)', self::lock_name(), self::LOCK_WAIT ) ) ) {
			return 'error';
		}
		try {
			$allowed = $limiter->check( $client );
			if ( RateLimiter::OK === $allowed ) {
				$limiter->hit( $client );
			}

			return $allowed;
		} finally {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', self::lock_name() ) );
		}
	}

	/**
	 * A text field of the request, unslashed; empty when absent or not a string.
	 *
	 * @param array<mixed> $post Request fields.
	 * @param string       $name Field.
	 */
	private function field( array $post, string $name ): string {
		$value = $post[ $name ] ?? '';

		return is_string( $value ) ? wp_unslash( $value ) : '';
	}

	/**
	 * The submitted page address when it is one of this site, or null.
	 *
	 * @param mixed $value Submitted value, slashed.
	 */
	private function page_of_this_site( $value ): ?string {
		if ( ! is_string( $value ) ) {
			return null;
		}

		$url = wp_unslash( $value );
		// Spaces, control characters and backslashes are read differently by browsers and parsers.
		if ( preg_match( '/[\x00-\x20\x7f\\\\]/', $url ) ) {
			return null;
		}

		$page = wp_parse_url( $url );
		$home = wp_parse_url( home_url() );
		$same = is_array( $page )
			&& in_array( $page['scheme'] ?? '', array( 'http', 'https' ), true )
			&& ! isset( $page['user'] ) && ! isset( $page['pass'] )
			&& 0 === strcasecmp( $page['host'] ?? '', (string) ( $home['host'] ?? '' ) )
			&& ( $page['port'] ?? null ) === ( $home['port'] ?? null );

		return $same ? remove_query_arg( array( 'fixwell_inquiry', 'fixwell_form' ), $url ) : null;
	}

	/**
	 * Where to go when the submitted page cannot be trusted.
	 */
	private function contact_page(): string {
		$contact = get_page_by_path( 'contact' );

		return $contact && 'publish' === $contact->post_status ? (string) get_permalink( $contact ) : home_url( '/' );
	}

	/**
	 * The redirect address: this site's origin, the page's path and the result. Of the page's query
	 * only `page_id` is kept, which plain permalinks need.
	 *
	 * @param string                $page   Page of this site.
	 * @param string                $result Result code.
	 * @param array<string, string> $args   Further query arguments.
	 */
	private function back( string $page, string $result, array $args = array() ): string {
		$home = wp_parse_url( home_url() );
		$url  = $home['scheme'] . '://' . $home['host'] . ( isset( $home['port'] ) ? ':' . $home['port'] : '' )
			. ( wp_parse_url( $page, PHP_URL_PATH ) ?? '/' );

		parse_str( (string) wp_parse_url( $page, PHP_URL_QUERY ), $query );
		if ( isset( $query['page_id'] ) && is_string( $query['page_id'] ) && ctype_digit( $query['page_id'] ) ) {
			$url = add_query_arg( 'page_id', $query['page_id'], $url );
		}

		return add_query_arg( array( 'fixwell_inquiry' => $result ) + $args, $url ) . '#fixwell-result';
	}
}
