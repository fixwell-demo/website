<?php
/**
 * Contact form validation.
 *
 * @package Fixwell\Connect
 */

declare(strict_types=1);

namespace Fixwell\Connect\Inquiry;

use DateTimeImmutable;

/**
 * Turns untrusted request data into an Inquiry, or into a map of field name to error code:
 * `required`, `too_long`, `invalid`, `invalid_email`, `invalid_date`, `date_in_past`,
 * `date_too_far`, `invalid_url`. Text is kept as plain text; markup is removed. Nothing is cut to
 * fit a limit.
 *
 * The data must not be slashed (WordPress slashes `$_POST`: unslash it first).
 */
final class InquiryValidator {

	public const SERVICES = array( 'plumbing', 'electrical', 'cleaning', 'appliance-repair', 'other' );

	/** Largest length in characters, after cleaning. */
	public const MAX_LENGTHS = array(
		'name'     => 120,
		'email'    => 254,
		'phone'    => 40,
		'message'  => 2000,
		'postcode' => 16,
		'page_url' => 300,
	);

	/** Raw values above this many bytes are refused unread; no accepted value comes near it. */
	private const MAX_RAW_BYTES = 20000;

	// The same rule the event schema's `email` format applies, so an accepted address can be sent.
	private const EMAIL = '/^[a-z0-9!#$%&\'*+\/=?^_`{|}~-]+(?:\.[a-z0-9!#$%&\'*+\/=?^_`{|}~-]+)*@(?:[a-z0-9](?:[a-z0-9-]*[a-z0-9])?\.)+[a-z0-9](?:[a-z0-9-]*[a-z0-9])?$/iD';

	// An http(s) address in URI characters only: no spaces, quotes, angle brackets or user name.
	private const URL = '~^https?://[a-z0-9](?:[a-z0-9.-]*[a-z0-9])?(?::\d{1,5})?(?:/(?:[a-z0-9._\~!$&\'()*+,;=:@/-]|%[0-9a-f]{2})*)?(?:\?(?:[a-z0-9._\~!$&\'()*+,;=:@/?-]|%[0-9a-f]{2})*)?(?:#(?:[a-z0-9._\~!$&\'()*+,;=:@/?-]|%[0-9a-f]{2})*)?$~iD';

	/**
	 * Takes the date the preferred day is compared with.
	 *
	 * @param DateTimeImmutable $today Today in the site's time zone.
	 */
	public function __construct( private readonly DateTimeImmutable $today ) {}

	/**
	 * Validates one submission. Unknown keys are ignored.
	 *
	 * @param array<mixed> $raw Request data: name, email, phone, service, message, preferred_date, postcode, consent, page_url.
	 */
	public function validate( array $raw ): ValidationResult {
		$errors = array();
		$values = array();

		foreach ( array( 'name', 'email', 'phone', 'service', 'message', 'preferred_date', 'postcode', 'consent', 'page_url' ) as $field ) {
			$value = $raw[ $field ] ?? '';

			if ( ! is_string( $value ) || 1 !== preg_match( '//u', $value ) ) {
				$errors[ $field ] = 'invalid';
				continue;
			}
			if ( strlen( $value ) > self::MAX_RAW_BYTES ) {
				$errors[ $field ] = 'too_long';
				continue;
			}

			// The checkbox value is compared as submitted.
			if ( 'consent' !== $field ) {
				$value = $this->clean( $value, $field );
			}

			$error = $this->check( $field, $value );
			if ( null !== $error ) {
				$errors[ $field ] = $error;
				continue;
			}

			$values[ $field ] = '' === $value ? null : $value;
		}

		if ( array() !== $errors ) {
			return ValidationResult::failure( $errors );
		}

		return ValidationResult::success(
			new Inquiry(
				$values['name'],
				$values['email'],
				$values['phone'],
				$values['service'],
				$values['message'],
				$values['preferred_date'],
				$values['postcode'],
				true,
				$values['page_url']
			)
		);
	}

	/**
	 * Normalises line endings and whitespace, and removes control characters and, from free text,
	 * markup.
	 *
	 * @param string $value Valid UTF-8.
	 * @param string $field Field name.
	 */
	private function clean( string $value, string $field ): string {
		$value = preg_replace( '/\r\n?|[\x{85}\x{2028}\x{2029}]/u', "\n", $value );
		$value = preg_replace( '/[\t\x0B\x0C\p{Zs}]/u', ' ', $value );
		// Other control characters, direction overrides and zero-width characters that could make
		// a value look empty or reorder the text around it. Joiners stay: emoji and scripts need them.
		$value = preg_replace( '/(?!\n)[\p{Cc}\x{200B}\x{200E}\x{200F}\x{202A}-\x{202E}\x{2060}\x{2066}-\x{2069}\x{FEFF}]/u', '', $value );

		if ( in_array( $field, array( 'name', 'phone', 'message', 'postcode' ), true ) ) {
			$value = $this->strip_markup( $value );
		}

		$value = preg_replace( '/ {2,}/', ' ', $value );
		if ( 'message' === $field ) {
			$value = preg_replace( array( '/ ?\n ?/', '/\n{3,}/' ), array( "\n", "\n\n" ), $value );
		} else {
			$value = preg_replace( '/[ \n]+/', ' ', $value );
		}

		return trim( $value, " \n" );
	}

	/**
	 * Removes tags, comments, and script and style elements with their content. A "<" that could
	 * still open a tag is dropped, its text kept. A "<" before a space or digit is ordinary text,
	 * which is why strip_tags() is not used: it would swallow the rest of such a message.
	 *
	 * @param string $value Valid UTF-8 without control characters other than "\n".
	 */
	private function strip_markup( string $value ): string {
		do {
			$before = $value;
			// Possessive and unrolled patterns: no backtracking limit can be hit on long input.
			$value = preg_replace(
				array(
					'~<(script|style)\b[^<>]*+>[^<]*+(?:<(?!/\1\b)[^<]*+)*+</\1\b[^<>]*+>~i',
					'~<!--[^-]*+(?:-(?!->)[^-]*+)*+-->~',
					'~<[a-z/!?][^<>]*+>~i',
				),
				'',
				$value
			);
		} while ( $value !== $before );

		return preg_replace( '~<++(?=[a-z/!?])~i', '', $value );
	}

	/**
	 * The error code of one cleaned value, or null.
	 *
	 * @param string $field Field name.
	 * @param string $value Cleaned value.
	 */
	private function check( string $field, string $value ): ?string {
		if ( '' === $value ) {
			return in_array( $field, array( 'name', 'email', 'service', 'message', 'consent' ), true ) ? 'required' : null;
		}

		if ( isset( self::MAX_LENGTHS[ $field ] ) && mb_strlen( $value, 'UTF-8' ) > self::MAX_LENGTHS[ $field ] ) {
			return 'too_long';
		}

		return match ( $field ) {
			'email'          => 1 === preg_match( self::EMAIL, $value ) ? null : 'invalid_email',
			'service'        => in_array( $value, self::SERVICES, true ) ? null : 'invalid',
			'preferred_date' => $this->check_date( $value ),
			'consent'        => 'yes' === $value ? null : 'invalid',
			'page_url'       => 1 === preg_match( self::URL, $value ) ? null : 'invalid_url',
			default          => null,
		};
	}

	/**
	 * A real calendar date from today to one year ahead.
	 *
	 * @param string $value Cleaned value.
	 */
	private function check_date( string $value ): ?string {
		if ( 1 !== preg_match( '/^(\d{4})-(\d{2})-(\d{2})$/D', $value, $parts )
			|| ! checkdate( (int) $parts[2], (int) $parts[3], (int) $parts[1] ) ) {
			return 'invalid_date';
		}

		// Same format on both sides, so the strings compare as dates.
		if ( $value < $this->today->format( 'Y-m-d' ) ) {
			return 'date_in_past';
		}

		return $value > $this->today->modify( '+1 year' )->format( 'Y-m-d' ) ? 'date_too_far' : null;
	}
}
