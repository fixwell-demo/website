<?php
/**
 * Helpers used by the template parts.
 *
 * @package Fixwell
 */

namespace Fixwell\Theme;

defined( 'ABSPATH' ) || exit;

/**
 * Contact details shown in the header and the footer. Fictional.
 *
 * @return array{phone: string, phone_uri: string, email: string, address: string, hours: string[]}
 */
function contact_details() {
	return array(
		'phone'     => '555-0100',
		'phone_uri' => 'tel:+15555550100',
		'email'     => 'hello@example.com',
		'address'   => '14 Lantern Quay, Northbay',
		'hours'     => array(
			__( 'Monday to Friday, 8:00 to 18:00', 'fixwell' ),
			__( 'Saturday, 9:00 to 14:00', 'fixwell' ),
			__( 'Closed on Sunday', 'fixwell' ),
		),
	);
}

/**
 * Prints the logo: a link to the home page named after the site.
 */
function the_logo() {
	?>
	<a class="fx-logo" href="<?php echo esc_url( home_url( '/' ) ); ?>" rel="home" aria-label="<?php echo esc_attr( get_bloginfo( 'name' ) ); ?>">
		<svg class="fx-logo__mark" viewBox="0 0 40 40" width="40" height="40" aria-hidden="true" focusable="false">
			<rect width="40" height="40" rx="8" fill="#0b6e6e"/>
			<path d="M9 20 20 11l11 9" fill="none" stroke="#fff" stroke-width="3" stroke-linecap="round" stroke-linejoin="round"/>
			<path d="m14 24 4.500 4.500L27 20" fill="none" stroke="#f2a541" stroke-width="3" stroke-linecap="round" stroke-linejoin="round"/>
		</svg>
		<span class="fx-logo__text">
			<span class="fx-logo__name"><?php esc_html_e( 'Fixwell', 'fixwell' ); ?></span>
			<span class="fx-logo__tagline"><?php esc_html_e( 'Home Services', 'fixwell' ); ?></span>
		</span>
	</a>
	<?php
}

/**
 * Prints the menu of a location, or nothing: never a list of all pages.
 *
 * @param string $location Menu location.
 */
function the_menu( $location ) {
	wp_nav_menu(
		array(
			'theme_location' => $location,
			'container'      => false,
			'menu_class'     => 'fx-menu',
			'fallback_cb'    => false,
			'depth'          => 1,
		)
	);
}
