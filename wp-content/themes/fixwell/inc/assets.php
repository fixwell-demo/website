<?php
/**
 * Styles and scripts.
 *
 * @package Fixwell
 */

namespace Fixwell\Theme;

defined( 'ABSPATH' ) || exit;

// The parent's theme.css sets its own content widths; theme.css here replaces it.
// The parent's reset.css (handle hello-elementor) stays.
add_filter( 'hello_elementor_enqueue_theme_style', '__return_false' );

/**
 * The child theme's version, used for every enqueue.
 *
 * @return string
 */
function version() {
	static $version = null;

	$version ??= (string) wp_get_theme()->get( 'Version' );

	return $version;
}

/**
 * Enqueues the theme's assets and removes the parent's header and footer ones.
 *
 * The parent offers no filter for those two: hello_elementor_header_footer would
 * also remove the header and footer templates.
 */
function enqueue_assets() {
	wp_dequeue_style( 'hello-elementor-header-footer' );
	wp_dequeue_script( 'hello-theme-frontend' );

	wp_enqueue_style(
		'fixwell-theme',
		get_stylesheet_directory_uri() . '/assets/css/theme.css',
		array( 'hello-elementor' ),
		version()
	);
	wp_enqueue_script(
		'fixwell-navigation',
		get_stylesheet_directory_uri() . '/assets/js/navigation.js',
		array(),
		version(),
		array(
			'in_footer' => true,
			'strategy'  => 'defer',
		)
	);
}
// After the parent, which enqueues at the default priority.
add_action( 'wp_enqueue_scripts', __NAMESPACE__ . '\enqueue_assets', 20 );
