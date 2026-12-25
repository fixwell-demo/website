<?php
/**
 * Config tests.
 *
 * @package Fixwell\Connect
 */

declare(strict_types=1);

namespace Fixwell\Connect\Tests\Unit;

use Fixwell\Connect\Config;
use PHPUnit\Framework\TestCase;

/**
 * The submission limits that the environment may raise.
 */
final class ConfigTest extends TestCase {

	private const NAMES = array( 'FIXWELL_LIMIT_PER_CLIENT_PER_HOUR', 'FIXWELL_LIMIT_PER_SITE_PER_DAY', 'FIXWELL_LIMIT_REFUSED_PER_CLIENT_PER_HOUR' );

	/**
	 * Tear down.
	 */
	protected function tearDown(): void {
		foreach ( self::NAMES as $name ) {
			putenv( $name );
		}
	}

	/**
	 * Absent means no override.
	 */
	public function test_absent_limits_are_null(): void {
		$this->tearDown();

		$this->assertNull( ( new Config() )->limit_per_client() );
		$this->assertNull( ( new Config() )->limit_per_site() );
	}

	/**
	 * Valid values are read.
	 *
	 * @param string $value    Value.
	 * @param int    $expected Limit.
	 * @dataProvider valid_limits
	 */
	public function test_valid_limits_are_read( string $value, int $expected ): void {
		putenv( 'FIXWELL_LIMIT_PER_CLIENT_PER_HOUR=' . $value );
		putenv( 'FIXWELL_LIMIT_PER_SITE_PER_DAY=' . $value );

		$this->assertSame( $expected, ( new Config() )->limit_per_client() );
		$this->assertSame( $expected, ( new Config() )->limit_per_site() );
	}

	/**
	 * Valid values.
	 */
	public static function valid_limits(): array {
		return array( array( '1', 1 ), array( '10000', 10000 ), array( '100000', 100000 ) );
	}

	/**
	 * Anything else is ignored.
	 *
	 * @param string $value Value.
	 * @dataProvider invalid_limits
	 */
	public function test_invalid_limits_are_ignored( string $value ): void {
		putenv( 'FIXWELL_LIMIT_PER_CLIENT_PER_HOUR=' . $value );
		putenv( 'FIXWELL_LIMIT_PER_SITE_PER_DAY=' . $value );

		$this->assertNull( ( new Config() )->limit_per_client() );
		$this->assertNull( ( new Config() )->limit_per_site() );
	}

	/**
	 * Invalid values.
	 */
	public static function invalid_limits(): array {
		return array(
			array( '' ),
			array( '0' ),
			array( '-5' ),
			array( '100001' ),
			array( '1.5' ),
			array( '1e3' ),
			array( ' 10' ),
			array( '10 ' ),
			array( "10\n" ),
			array( '010' ),
			array( 'ten' ),
		);
	}

	/**
	 * The limit of refused submissions is read like the others.
	 */
	public function test_the_limit_of_refused_submissions_is_read(): void {
		$this->assertNull( ( new Config() )->limit_refused_per_client() );

		putenv( 'FIXWELL_LIMIT_REFUSED_PER_CLIENT_PER_HOUR=12' );
		$this->assertSame( 12, ( new Config() )->limit_refused_per_client() );

		putenv( 'FIXWELL_LIMIT_REFUSED_PER_CLIENT_PER_HOUR=0' );
		$this->assertNull( ( new Config() )->limit_refused_per_client() );
	}
}
