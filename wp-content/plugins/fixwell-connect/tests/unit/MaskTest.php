<?php
/**
 * Mask tests.
 *
 * @package Fixwell\Connect
 */

declare(strict_types=1);

namespace Fixwell\Connect\Tests\Unit;

use Fixwell\Connect\Inquiry\Inquiry;
use Fixwell\Connect\Support\Mask;
use PHPUnit\Framework\TestCase;

/**
 * What of a visitor's values may appear in runs and logs.
 */
final class MaskTest extends TestCase {

	/**
	 * One masking rule.
	 *
	 * @param string $method   Mask method.
	 * @param string $value    Value.
	 * @param string $expected Masked.
	 *
	 * @dataProvider cases
	 */
	public function test_masks( string $method, string $value, string $expected ): void {
		$this->assertSame( $expected, Mask::$method( $value ) );
	}

	/**
	 * Values and what is left of them.
	 *
	 * @return array<array{string, string, string}>
	 */
	public static function cases(): array {
		$long = str_repeat( 'é', 41 );

		return array(
			array( 'name', 'Jamie Rivers', 'J***' ),
			array( 'name', 'Åsa', 'Å***' ),
			array( 'name', '李雷', '李***' ),
			array( 'name', 'Al', 'A***' ),
			array( 'name', 'A', '***' ),
			array( 'name', 'A***', '***' ),
			array( 'name', '', '' ),
			array( 'email', 'jamie@example.com', 'j***@***' ),
			array( 'email', 'émile@localhost', 'é***@***' ),
			array( 'email', 'a@example.com', '***@***' ),
			array( 'email', 'a@b@example.com', 'a***@***' ),
			array( 'email', 'not-an-address', 'n***' ),
			array( 'email', '@example.com', '***@***' ),
			array( 'email', '', '' ),
			array( 'phone', '555-0134', '***34' ),
			array( 'phone', '+1 (555) 01-9 9 ext.', '***99' ),
			array( 'phone', '34', '***' ),
			array( 'phone', 'no digits', '***' ),
			array( 'phone', '', '' ),
			array( 'message', $long, '41 characters' ),
			array( 'message', "The tap\ndrips.", '14 characters' ),
			array( 'message', 'Help', '4 characters' ),
			array( 'message', 'x', '1 character' ),
			array( 'message', 'x…', '2 characters' ),
			array( 'message', '', '' ),
			array( 'postcode', 'NB1 2CD', 'NB***' ),
			array( 'postcode', 'NB', 'N***' ),
			array( 'postcode', 'N', '***' ),
			array( 'postcode', '', '' ),
		);
	}

	/**
	 * The line of a run.
	 */
	public function test_inquiry_line_is_one_masked_line(): void {
		$inquiry = new Inquiry( 'Jamie Rivers', 'jamie@example.com', '555-0134', 'plumbing', "The kitchen tap drips.\nPlease come on a weekday morning.", '2027-07-01', 'NB1 2CD', true, 'https://example.com/contact/' );

		$this->assertSame(
			'name=J*** email=j***@*** phone=***34 service=plumbing preferred_date=2027-07-01 postcode=NB*** message="56 characters"',
			Mask::inquiry_line( $inquiry )
		);
	}

	/**
	 * Absent optional values.
	 */
	public function test_inquiry_line_leaves_out_absent_values(): void {
		$inquiry = new Inquiry( 'Jo', 'jo@example.com', null, 'other', 'Hello there', null, null, true, null );

		$this->assertSame( 'name=J*** email=j***@*** service=other message="11 characters"', Mask::inquiry_line( $inquiry ) );
	}

	/**
	 * The run log is public: no word of the message and no domain may get into it.
	 */
	public function test_inquiry_line_carries_no_free_text(): void {
		$inquiry = new Inquiry( 'Jo', 'jo@' . str_repeat( 'ü', 600 ) . '.example', null, 'other', 'Call me on 555-0199 or write to jo@example.org ' . str_repeat( 'm', 1900 ), null, null, true, null );
		$line    = Mask::inquiry_line( $inquiry );

		$this->assertSame( 'name=J*** email=j***@*** service=other message="1947 characters"', $line );
		$this->assertLessThanOrEqual( 500, mb_strlen( $line, 'UTF-8' ) );
	}
}
