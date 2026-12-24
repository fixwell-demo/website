<?php
/**
 * Signer tests.
 *
 * @package Fixwell\Connect
 */

declare(strict_types=1);

namespace Fixwell\Connect\Tests\Unit;

use Fixwell\Connect\Webhook\Signer;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Behaviour of the webhook signature.
 */
final class SignerTest extends TestCase {

	private const SECRET = 'test-secret-not-a-real-one';
	private const TIME   = 1766664000;
	private const BODY   = '{"type":"inquiry.created","note":"Zoë /ok"}';

	/*
	 * Computed outside PHP:
	 * printf '%s' '1766664000.{"type":"inquiry.created","note":"Zoë /ok"}' \
	 *   | openssl dgst -sha256 -hmac 'test-secret-not-a-real-one'
	 */
	private const SIGNATURE = 'sha256=21598d0f603674b516d876cd15944927edd8c1d5389f0aa1091128e218db72ff';

	/**
	 * Known vector.
	 */
	public function test_signs_timestamp_dot_body_with_hmac_sha256(): void {
		$this->assertSame( self::SIGNATURE, ( new Signer( self::SECRET ) )->sign( self::TIME, self::BODY ) );
	}

	/**
	 * Empty secret.
	 *
	 * @param string $secret Secret that must be refused.
	 */
	#[DataProvider( 'empty_secrets' )]
	public function test_refuses_an_empty_secret( string $secret ): void {
		$this->expectException( InvalidArgumentException::class );

		new Signer( $secret );
	}

	/**
	 * Secrets that hold nothing.
	 *
	 * @return array<string, array{string}>
	 */
	public static function empty_secrets(): array {
		return array(
			'empty'      => array( '' ),
			'whitespace' => array( " \n\t" ),
		);
	}

	/**
	 * Accepts inside the window, both edges included.
	 *
	 * @param int $offset Receiver clock minus the signed timestamp.
	 */
	#[DataProvider( 'fresh_offsets' )]
	public function test_accepts_a_correct_signature_up_to_300_seconds_off( int $offset ): void {
		$this->assertTrue( ( new Signer( self::SECRET ) )->verify( self::SIGNATURE, self::TIME, self::BODY, self::TIME + $offset ) );
	}

	/**
	 * Offsets inside the tolerance.
	 *
	 * @return array<array{int}>
	 */
	public static function fresh_offsets(): array {
		return array( array( 0 ), array( 300 ), array( -300 ) );
	}

	/**
	 * Refuses outside the window.
	 *
	 * @param int $offset Receiver clock minus the signed timestamp.
	 */
	#[DataProvider( 'stale_offsets' )]
	public function test_rejects_a_stale_or_future_timestamp( int $offset ): void {
		$this->assertFalse( ( new Signer( self::SECRET ) )->verify( self::SIGNATURE, self::TIME, self::BODY, self::TIME + $offset ) );
	}

	/**
	 * Offsets outside the tolerance.
	 *
	 * @return array<array{int}>
	 */
	public static function stale_offsets(): array {
		return array( array( 301 ), array( -301 ), array( 86400 ), array( -86400 ) );
	}

	/**
	 * Caller's tolerance.
	 */
	public function test_tolerance_can_be_narrowed(): void {
		$signer = new Signer( self::SECRET );

		$this->assertFalse( $signer->verify( self::SIGNATURE, self::TIME, self::BODY, self::TIME + 11, 10 ) );
		$this->assertTrue( $signer->verify( self::SIGNATURE, self::TIME, self::BODY, self::TIME + 10, 10 ) );
	}

	/**
	 * Changed body.
	 */
	public function test_rejects_a_tampered_body(): void {
		$this->assertFalse( ( new Signer( self::SECRET ) )->verify( self::SIGNATURE, self::TIME, self::BODY . ' ', self::TIME ) );
	}

	/**
	 * The timestamp is part of what is signed.
	 */
	public function test_rejects_a_replaced_timestamp(): void {
		$this->assertFalse( ( new Signer( self::SECRET ) )->verify( self::SIGNATURE, self::TIME + 1, self::BODY, self::TIME ) );
	}

	/**
	 * Other secret.
	 */
	public function test_rejects_a_signature_made_with_another_secret(): void {
		$this->assertFalse( ( new Signer( 'another-fake-secret' ) )->verify( self::SIGNATURE, self::TIME, self::BODY, self::TIME ) );
	}

	/**
	 * Malformed header.
	 *
	 * @param string $header Header value.
	 */
	#[DataProvider( 'malformed_headers' )]
	public function test_rejects_a_malformed_header( string $header ): void {
		$this->assertFalse( ( new Signer( self::SECRET ) )->verify( $header, self::TIME, self::BODY, self::TIME ) );
	}

	/**
	 * Headers that are not `sha256=<64 lowercase hex>`.
	 *
	 * @return array<string, array{string}>
	 */
	public static function malformed_headers(): array {
		$hex = substr( self::SIGNATURE, 7 );

		return array(
			'empty'            => array( '' ),
			'no prefix'        => array( $hex ),
			'other algorithm'  => array( 'sha1=' . $hex ),
			'uppercase hex'    => array( 'sha256=' . strtoupper( $hex ) ),
			'truncated'        => array( substr( self::SIGNATURE, 0, -1 ) ),
			'trailing newline' => array( self::SIGNATURE . "\n" ),
			'two signatures'   => array( self::SIGNATURE . ',' . self::SIGNATURE ),
		);
	}

	/**
	 * Dumps of the object.
	 */
	public function test_does_not_show_the_secret_in_a_dump(): void {
		$this->assertStringNotContainsString( self::SECRET, print_r( new Signer( self::SECRET ), true ) ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_print_r
	}
}
