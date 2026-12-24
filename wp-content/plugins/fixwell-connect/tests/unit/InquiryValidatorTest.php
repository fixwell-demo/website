<?php
/**
 * InquiryValidator tests.
 *
 * @package Fixwell\Connect
 */

declare(strict_types=1);

namespace Fixwell\Connect\Tests\Unit;

use DateTimeImmutable;
use Fixwell\Connect\Inquiry\InquiryValidator;
use Fixwell\Connect\Inquiry\ValidationResult;
use LogicException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * What the validator accepts, cleans and refuses.
 */
final class InquiryValidatorTest extends TestCase {

	private const TODAY = '2027-06-15';

	private const TEXT_FIELDS = array( 'name', 'phone', 'message', 'postcode' );

	/**
	 * A valid submission.
	 *
	 * @return array<string, string>
	 */
	private static function raw(): array {
		return array(
			'name'           => 'Jamie Rivers',
			'email'          => 'jamie@example.com',
			'phone'          => '555-0134',
			'service'        => 'plumbing',
			'message'        => 'The kitchen tap drips.',
			'preferred_date' => '2027-07-01',
			'postcode'       => 'NB1 2CD',
			'consent'        => 'yes',
			'page_url'       => 'https://site.fixwelldemo.com/contact/',
		);
	}

	/**
	 * Runs the validator with a fixed today.
	 *
	 * @param array<mixed> $raw   Request data.
	 * @param string       $today Date.
	 */
	private static function validate( array $raw, string $today = self::TODAY ): ValidationResult {
		return ( new InquiryValidator( new DateTimeImmutable( $today ) ) )->validate( $raw );
	}

	/**
	 * Whole submission.
	 */
	public function test_accepts_a_complete_submission(): void {
		$result = self::validate( self::raw() );

		$this->assertTrue( $result->is_valid() );
		$this->assertSame( array(), $result->errors() );
		$this->assertSame( self::raw()['name'], $result->inquiry()->name );
		$this->assertSame( 'jamie@example.com', $result->inquiry()->email );
		$this->assertSame( '555-0134', $result->inquiry()->phone );
		$this->assertSame( 'plumbing', $result->inquiry()->service );
		$this->assertSame( 'The kitchen tap drips.', $result->inquiry()->message );
		$this->assertSame( '2027-07-01', $result->inquiry()->preferred_date );
		$this->assertSame( 'NB1 2CD', $result->inquiry()->postcode );
		$this->assertTrue( $result->inquiry()->consent );
		$this->assertSame( 'https://site.fixwelldemo.com/contact/', $result->inquiry()->page_url );
	}

	/**
	 * Optional fields.
	 */
	public function test_empty_or_absent_optional_fields_become_null(): void {
		$raw = array_merge(
			self::raw(),
			array(
				'phone'          => '   ',
				'preferred_date' => '',
				'postcode'       => '<b></b>',
			)
		);
		unset( $raw['page_url'] );

		$inquiry = self::validate( $raw )->inquiry();

		$this->assertNull( $inquiry->phone );
		$this->assertNull( $inquiry->preferred_date );
		$this->assertNull( $inquiry->postcode );
		$this->assertNull( $inquiry->page_url );
	}

	/**
	 * Nothing submitted.
	 */
	public function test_reports_every_missing_required_field(): void {
		$result = self::validate( array() );

		$this->assertFalse( $result->is_valid() );
		$this->assertSame(
			array(
				'name'    => 'required',
				'email'   => 'required',
				'service' => 'required',
				'message' => 'required',
				'consent' => 'required',
			),
			$result->errors()
		);
	}

	/**
	 * No inquiry out of a refused submission.
	 */
	public function test_an_invalid_result_has_no_inquiry(): void {
		$this->expectException( LogicException::class );

		self::validate( array() )->inquiry();
	}

	/**
	 * Arrays and other types.
	 *
	 * @param string $field Field.
	 */
	#[DataProvider( 'all_fields' )]
	public function test_a_non_string_value_is_an_error( string $field ): void {
		foreach ( array( array( 'yes' ), 7, true, new \stdClass() ) as $value ) {
			$result = self::validate( array_merge( self::raw(), array( $field => $value ) ) );

			$this->assertSame( array( $field => 'invalid' ), $result->errors() );
		}
	}

	/**
	 * Every field of the form.
	 *
	 * @return array<string, array{string}>
	 */
	public static function all_fields(): array {
		$fields = array();
		foreach ( array_keys( self::raw() ) as $field ) {
			$fields[ $field ] = array( $field );
		}

		return $fields;
	}

	/**
	 * Broken encoding.
	 *
	 * @param string $field Field.
	 */
	#[DataProvider( 'all_fields' )]
	public function test_invalid_utf8_is_an_error( string $field ): void {
		$result = self::validate( array_merge( self::raw(), array( $field => "a\xC3\x28" ) ) );

		$this->assertSame( array( $field => 'invalid' ), $result->errors() );
	}

	/**
	 * Limits, counted in characters.
	 *
	 * @param string $field Field.
	 * @param int    $limit Characters.
	 */
	#[DataProvider( 'length_limits' )]
	public function test_length_limit_counts_characters_and_never_cuts( string $field, int $limit ): void {
		$at_limit = str_repeat( 'é', $limit );

		$accepted = self::validate( array_merge( self::raw(), array( $field => $at_limit ) ) );
		$refused  = self::validate( array_merge( self::raw(), array( $field => $at_limit . 'é' ) ) );

		$this->assertSame( $at_limit, $accepted->inquiry()->$field );
		$this->assertSame( array( $field => 'too_long' ), $refused->errors() );
	}

	/**
	 * Contract limits of the free text fields.
	 *
	 * @return array<string, array{string, int}>
	 */
	public static function length_limits(): array {
		return array(
			'name'     => array( 'name', 120 ),
			'phone'    => array( 'phone', 40 ),
			'message'  => array( 'message', 2000 ),
			'postcode' => array( 'postcode', 16 ),
		);
	}

	/**
	 * E-mail and URL limits.
	 */
	public function test_email_and_page_url_limits(): void {
		$email = str_repeat( 'a', 254 - strlen( '@example.com' ) ) . '@example.com';
		$url   = 'https://example.com/' . str_repeat( 'a', 300 - 20 );

		$this->assertTrue(
			self::validate(
				array_merge(
					self::raw(),
					array(
						'email'    => $email,
						'page_url' => $url,
					)
				)
			)->is_valid()
		);
		$this->assertSame(
			array(
				'email'    => 'too_long',
				'page_url' => 'too_long',
			),
			self::validate(
				array_merge(
					self::raw(),
					array(
						'email'    => 'a' . $email,
						'page_url' => $url . 'a',
					)
				)
			)->errors()
		);
	}

	/**
	 * A huge value is refused before any processing.
	 */
	public function test_a_huge_value_is_too_long_even_if_it_would_clean_to_nothing(): void {
		$result = self::validate( array_merge( self::raw(), array( 'message' => str_repeat( '<b>', 100000 ) ) ) );

		$this->assertSame( array( 'message' => 'too_long' ), $result->errors() );
	}

	/**
	 * Whitespace.
	 */
	public function test_trims_and_normalises_whitespace_and_line_endings(): void {
		$inquiry = self::validate(
			array_merge(
				self::raw(),
				array(
					'name'    => "\u{00A0} Jamie \t\r\n  Rivers ",
					'email'   => "  jamie@example.com\n",
					'service' => ' plumbing ',
					'message' => "  First   line \r\nsecond\tline\r\r\r\r\rthird\u{2028}fourth  ",
				)
			)
		)->inquiry();

		$this->assertSame( 'Jamie Rivers', $inquiry->name );
		$this->assertSame( 'jamie@example.com', $inquiry->email );
		$this->assertSame( 'plumbing', $inquiry->service );
		$this->assertSame( "First line\nsecond line\n\nthird\nfourth", $inquiry->message );
	}

	/**
	 * Control and invisible characters.
	 *
	 * @param string $field Field.
	 */
	#[DataProvider( 'text_fields' )]
	public function test_strips_control_and_direction_characters( string $field ): void {
		$result = self::validate( array_merge( self::raw(), array( $field => "ab\x00\x07\x1B\x7F\u{202E}\u{200B}\u{FEFF}cd" ) ) );

		$this->assertSame( 'abcd', $result->inquiry()->$field );
	}

	/**
	 * Fields that hold free text.
	 *
	 * @return array<array{string}>
	 */
	public static function text_fields(): array {
		return array_map( static fn( string $field ): array => array( $field ), self::TEXT_FIELDS );
	}

	/**
	 * Markup is removed from free text.
	 *
	 * @param string $field Field.
	 */
	#[DataProvider( 'text_fields' )]
	public function test_removes_markup_and_script_from_free_text( string $field ): void {
		$inputs = array(
			'<b>ok</b>'                       => 'ok',
			'ok<script>alert(1)</script>'     => 'ok',
			'<STYLE>p{}</style >ok'           => 'ok',
			'ok<!-- hidden -->'               => 'ok',
			"<scr\x00ipt>alert(1)</script>ok" => 'ok',
			'<<b>i>ok'                        => 'ok',
			'ok <img src=x'                   => 'ok img src=x',
			'a <<<em'                         => 'a em',
		);

		foreach ( $inputs as $input => $expected ) {
			$result = self::validate( array_merge( self::raw(), array( $field => $input ) ) );

			$this->assertSame( $expected, $result->inquiry()->$field, $input );
		}
	}

	/**
	 * A less-than sign that opens no tag is text.
	 */
	public function test_keeps_a_less_than_sign_that_is_not_markup(): void {
		$inquiry = self::validate( array_merge( self::raw(), array( 'message' => 'Pressure is <2 bar & "low" < usual' ) ) )->inquiry();

		$this->assertSame( 'Pressure is <2 bar & "low" < usual', $inquiry->message );
	}

	/**
	 * A required field that is only markup is missing.
	 */
	public function test_a_required_field_that_is_only_script_is_required(): void {
		$result = self::validate(
			array_merge(
				self::raw(),
				array(
					'name'    => '<script>alert(1)</script>',
					'message' => '<p> </p>',
				)
			)
		);

		$this->assertSame(
			array(
				'name'    => 'required',
				'message' => 'required',
			),
			$result->errors()
		);
	}

	/**
	 * E-mail syntax.
	 *
	 * @param string $email Address.
	 */
	#[DataProvider( 'bad_emails' )]
	public function test_refuses_an_invalid_email( string $email ): void {
		$result = self::validate( array_merge( self::raw(), array( 'email' => $email ) ) );

		$this->assertSame( array( 'email' => 'invalid_email' ), $result->errors() );
	}

	/**
	 * Addresses the event schema would refuse.
	 *
	 * @return array<array{string}>
	 */
	public static function bad_emails(): array {
		return array(
			array( 'jamie' ),
			array( 'jamie@localhost' ),
			array( 'jamie@@example.com' ),
			array( '.jamie@example.com' ),
			array( 'ja..mie@example.com' ),
			array( 'jamie@-example.com' ),
			array( 'jamie @example.com' ),
			array( 'jamie@exämple.com' ),
			array( '<jamie@example.com>' ),
			array( '<script>alert(1)</script>@example.com' ),
		);
	}

	/**
	 * Tagged and dotted addresses.
	 */
	public function test_accepts_an_email_with_dots_and_a_tag(): void {
		$result = self::validate( array_merge( self::raw(), array( 'email' => 'J.Rivers+tap@mail.example.com' ) ) );

		$this->assertSame( 'J.Rivers+tap@mail.example.com', $result->inquiry()->email );
	}

	/**
	 * Service list.
	 */
	public function test_accepts_each_service_and_nothing_else(): void {
		foreach ( array( 'plumbing', 'electrical', 'cleaning', 'appliance-repair', 'other' ) as $service ) {
			$this->assertTrue( self::validate( array_merge( self::raw(), array( 'service' => $service ) ) )->is_valid() );
		}

		foreach ( array( 'Plumbing', 'roofing', '<b>other</b>', "other'--" ) as $service ) {
			$result = self::validate( array_merge( self::raw(), array( 'service' => $service ) ) );

			$this->assertSame( array( 'service' => 'invalid' ), $result->errors(), $service );
		}
	}

	/**
	 * Accepted days.
	 *
	 * @param string $today Today.
	 * @param string $date  Preferred date.
	 */
	#[DataProvider( 'good_dates' )]
	public function test_accepts_a_real_date_from_today_to_a_year_ahead( string $today, string $date ): void {
		$result = self::validate( array_merge( self::raw(), array( 'preferred_date' => $date ) ), $today );

		$this->assertSame( $date, $result->inquiry()->preferred_date );
	}

	/**
	 * Edges of the window, leap days included.
	 *
	 * @return array<array{string, string}>
	 */
	public static function good_dates(): array {
		return array(
			array( self::TODAY, self::TODAY ),
			array( self::TODAY, '2028-06-15' ),
			array( '2028-02-01', '2028-02-29' ),
			array( '2028-02-29', '2029-02-28' ),
		);
	}

	/**
	 * Refused days.
	 *
	 * @param string $date  Preferred date.
	 * @param string $error Code.
	 */
	#[DataProvider( 'bad_dates' )]
	public function test_refuses_a_date_that_is_unreal_past_or_too_far( string $date, string $error ): void {
		$result = self::validate( array_merge( self::raw(), array( 'preferred_date' => $date ) ) );

		$this->assertSame( array( 'preferred_date' => $error ), $result->errors() );
	}

	/**
	 * Bad dates and their codes.
	 *
	 * @return array<array{string, string}>
	 */
	public static function bad_dates(): array {
		return array(
			array( '2027-06-14', 'date_in_past' ),
			array( '2028-06-16', 'date_too_far' ),
			array( '2027-02-29', 'invalid_date' ),
			array( '2027-06-31', 'invalid_date' ),
			array( '2027-13-01', 'invalid_date' ),
			array( '01/07/2027', 'invalid_date' ),
			array( '2027-7-1', 'invalid_date' ),
			array( 'tomorrow', 'invalid_date' ),
			array( '2027-07-01T10:00', 'invalid_date' ),
		);
	}

	/**
	 * Consent is the exact value the checkbox submits.
	 */
	public function test_consent_must_be_exactly_yes(): void {
		foreach ( array( 'Yes', 'on', '1', ' yes', 'yes ', 'no' ) as $value ) {
			$result = self::validate( array_merge( self::raw(), array( 'consent' => $value ) ) );

			$this->assertSame( array( 'consent' => 'invalid' ), $result->errors(), $value );
		}

		$this->assertSame( array( 'consent' => 'required' ), self::validate( array_merge( self::raw(), array( 'consent' => '' ) ) )->errors() );
	}

	/**
	 * Page address.
	 */
	public function test_page_url_must_be_a_plain_http_address(): void {
		foreach ( array( 'http://localhost:8080/contact/?a=1&b=%20#form', 'https://example.com' ) as $url ) {
			$this->assertSame( $url, self::validate( array_merge( self::raw(), array( 'page_url' => $url ) ) )->inquiry()->page_url );
		}

		$bad = array(
			'javascript:alert(1)',
			'data:text/html,x',
			'/contact/',
			'https://',
			'https://user@example.com/',
			'https://example.com/a b',
			'https://example.com/<script>',
			'https://example.com/"x',
			'https://example.com/%zz',
			'https://example.com/#a#b',
			'https://example.com/é',
		);
		foreach ( $bad as $url ) {
			$result = self::validate( array_merge( self::raw(), array( 'page_url' => $url ) ) );

			$this->assertSame( array( 'page_url' => 'invalid_url' ), $result->errors(), $url );
		}
	}

	/**
	 * Keys the form does not have.
	 */
	public function test_ignores_unknown_keys(): void {
		$this->assertTrue( self::validate( array_merge( self::raw(), array( 'inquiry_id' => '9' ) ) )->is_valid() );
	}
}
