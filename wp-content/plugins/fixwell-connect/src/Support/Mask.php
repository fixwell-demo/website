<?php
/**
 * Masking of personal values.
 *
 * @package Fixwell\Connect
 */

declare(strict_types=1);

namespace Fixwell\Connect\Support;

use Fixwell\Connect\Inquiry\Inquiry;

/**
 * Shortens values for runs and logs, which other people read: no free text a visitor wrote gets
 * through. An empty value stays empty; a value too short to be partly hidden becomes `***`.
 */
final class Mask {

	private const HIDDEN = '***';

	/** Longest `input` of a run, in characters (runs contract). */
	private const LINE_LENGTH = 500;

	/**
	 * First letter and `***`.
	 *
	 * @param string $value Name.
	 */
	public static function name( string $value ): string {
		return self::guard( $value, mb_strlen( $value, 'UTF-8' ) > 1 ? mb_substr( $value, 0, 1, 'UTF-8' ) . self::HIDDEN : self::HIDDEN );
	}

	/**
	 * First letter and `***@***`: the domain is the visitor's own text, so none of it is shown.
	 *
	 * @param string $value E-mail address.
	 */
	public static function email( string $value ): string {
		$at = strrpos( $value, '@' );
		if ( false === $at ) {
			return self::name( $value );
		}

		$local = substr( $value, 0, $at );
		$first = mb_strlen( $local, 'UTF-8' ) > 1 ? mb_substr( $local, 0, 1, 'UTF-8' ) : '';

		return self::guard( $value, $first . self::HIDDEN . '@' . self::HIDDEN );
	}

	/**
	 * `***` and the last two digits.
	 *
	 * @param string $value Phone number.
	 */
	public static function phone( string $value ): string {
		$digits = (string) preg_replace( '/[^0-9]/', '', $value );

		return self::guard( $value, strlen( $digits ) > 2 ? self::HIDDEN . substr( $digits, -2 ) : self::HIDDEN );
	}

	/**
	 * The length only. Runs are public, so no visitor-written text goes into them.
	 *
	 * @param string $value Message.
	 */
	public static function message( string $value ): string {
		if ( '' === $value ) {
			return '';
		}

		$length = mb_strlen( $value, 'UTF-8' );

		return 1 === $length ? '1 character' : $length . ' characters';
	}

	/**
	 * The first two characters and `***`.
	 *
	 * @param string $value Postcode.
	 */
	public static function postcode( string $value ): string {
		$keep = min( 2, mb_strlen( $value, 'UTF-8' ) - 1 );

		return self::guard( $value, ( $keep > 0 ? mb_substr( $value, 0, $keep, 'UTF-8' ) : '' ) . self::HIDDEN );
	}

	/**
	 * One masked line describing an inquiry, at most 500 characters.
	 *
	 * @param Inquiry $inquiry The inquiry.
	 */
	public static function inquiry_line( Inquiry $inquiry ): string {
		$parts = array(
			'name'           => self::name( $inquiry->name ),
			'email'          => self::email( $inquiry->email ),
			'phone'          => self::phone( $inquiry->phone ?? '' ),
			'service'        => $inquiry->service,
			'preferred_date' => $inquiry->preferred_date ?? '',
			'postcode'       => self::postcode( $inquiry->postcode ?? '' ),
			'message'        => '"' . self::message( $inquiry->message ) . '"',
		);

		$line = array();
		foreach ( array_filter( $parts, static fn( string $part ): bool => '' !== $part ) as $key => $part ) {
			$line[] = $key . '=' . $part;
		}
		$line = self::one_line( implode( ' ', $line ) );

		return mb_strlen( $line, 'UTF-8' ) > self::LINE_LENGTH ? mb_substr( $line, 0, self::LINE_LENGTH - 1, 'UTF-8' ) . '…' : $line;
	}

	/**
	 * Replaces every run of whitespace and control characters with one space.
	 *
	 * @param string $value Text.
	 */
	private static function one_line( string $value ): string {
		// Invalid UTF-8 makes preg_replace() return null: nothing of such a value is shown.
		return trim( preg_replace( '/[\s\p{Cc}\p{Zl}\p{Zp}]+/u', ' ', $value ) ?? self::HIDDEN );
	}

	/**
	 * Never lets a non-empty value through unchanged.
	 *
	 * @param string $value  Original.
	 * @param string $masked Masked.
	 */
	private static function guard( string $value, string $masked ): string {
		if ( '' === $value ) {
			return '';
		}

		return $masked === $value ? self::HIDDEN : $masked;
	}
}
