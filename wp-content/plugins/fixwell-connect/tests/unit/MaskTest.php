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
use PHPUnit\Framework\Attributes\DataProvider;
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
	 */
	#[DataProvider( 'cases' )]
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
			array( 'email', 'jamie@example.com', 'j***@example.com' ),
			array( 'email', 'émile@localhost', 'é***@localhost' ),
			array( 'email', 'a@example.com', '***@example.com' ),
			array( 'email', 'a@b@example.com', 'a***@example.com' ),
			array( 'email', 'not-an-address', 'n***' ),
			array( 'email', '@example.com', '***@example.com' ),
			array( 'email', '', '' ),
			array( 'phone', '555-0134', '***34' ),
			array( 'phone', '+1 (555) 01-9 9 ext.', '***99' ),
			array( 'phone', '34', '***' ),
			array( 'phone', 'no digits', '***' ),
			array( 'phone', '', '' ),
			array( 'message', $long, str_repeat( 'é', 40 ) . '…' ),
			array( 'message', "The tap\ndrips.", 'The tap drips…' ),
			array( 'message', 'Help', 'Hel…' ),
			array( 'message', 'x', '***' ),
			array( 'message', 'x…', '***' ),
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
			'name=J*** email=j***@example.com phone=***34 service=plumbing preferred_date=2027-07-01 postcode=NB*** message="The kitchen tap drips. Please come on a …"',
			Mask::inquiry_line( $inquiry )
		);
	}

	/**
	 * Absent optional values.
	 */
	public function test_inquiry_line_leaves_out_absent_values(): void {
		$inquiry = new Inquiry( 'Jo', 'jo@example.com', null, 'other', 'Hello there', null, null, true, null );

		$this->assertSame( 'name=J*** email=j***@example.com service=other message="Hello ther…"', Mask::inquiry_line( $inquiry ) );
	}

	/**
	 * The contract limit of a run's input.
	 */
	public function test_inquiry_line_is_at_most_500_characters(): void {
		$inquiry = new Inquiry( 'Jo', 'jo@' . str_repeat( 'ü', 600 ), null, 'other', str_repeat( 'm', 2000 ), null, null, true, null );
		$line    = Mask::inquiry_line( $inquiry );

		$this->assertSame( 500, mb_strlen( $line, 'UTF-8' ) );
		$this->assertStringEndsWith( '…', $line );
	}
}
