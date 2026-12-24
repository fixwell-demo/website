<?php
/**
 * Prints example events, one encoded body per line, made by the plugin's own classes. Read by
 * tests/contracts.test.mjs, which checks them against the event schema.
 *
 * @package Fixwell\Connect
 */

declare(strict_types=1);

use Fixwell\Connect\Inquiry\InquiryValidator;
use Fixwell\Connect\Webhook\EventFactory;

if ( 'cli' !== PHP_SAPI ) {
	exit;
}

require dirname( __DIR__, 2 ) . '/vendor/autoload.php';

$fixwell_minimal = array(
	'name'    => 'Zoë Ångström',
	'email'   => 'zoe@example.com',
	'service' => 'other',
	'message' => "Line one/two\nLine two",
	'consent' => 'yes',
);
$fixwell_full    = array(
	'name'           => str_repeat( 'é', 120 ),
	'email'          => 'jamie.rivers+tap@example.com',
	'phone'          => '555-0134',
	'service'        => 'appliance-repair',
	'message'        => str_repeat( '€', 2000 ),
	'preferred_date' => '2028-02-29',
	'postcode'       => 'NB1 2CD',
	'consent'        => 'yes',
	'page_url'       => 'https://site.fixwelldemo.com/contact/?from=home%20page#form',
);

$fixwell_validator = new InquiryValidator( new DateTimeImmutable( '2027-06-15' ) );
$fixwell_factory   = new EventFactory();

foreach ( array( $fixwell_minimal, $fixwell_full ) as $fixwell_raw ) {
	$fixwell_event = $fixwell_factory->create(
		$fixwell_validator->validate( $fixwell_raw )->inquiry(),
		1,
		'0b9f3c1e-7a4d-4e0a-9c57-2f1d6b8a4e33',
		new DateTimeImmutable( '2027-06-15T10:30:00+03:00' )
	);
	// A JSON body for a test, not a page.
	echo $fixwell_factory->encode( $fixwell_event ), "\n"; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
}
