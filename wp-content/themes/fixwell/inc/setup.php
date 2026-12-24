<?php
/**
 * Theme setup.
 *
 * @package Fixwell
 */

namespace Fixwell\Theme;

defined( 'ABSPATH' ) || exit;

/**
 * Loads translations and drops the emoji script, which fetches images from s.w.org.
 * The menu locations (menu-1, menu-2) and the other supports come from the parent.
 */
function setup() {
	load_child_theme_textdomain( 'fixwell', get_stylesheet_directory() . '/languages' );

	remove_action( 'wp_head', 'print_emoji_detection_script', 7 );
	remove_action( 'wp_print_styles', 'print_emoji_styles' );
	remove_action( 'wp_enqueue_scripts', 'wp_enqueue_emoji_styles' );
}
add_action( 'after_setup_theme', __NAMESPACE__ . '\setup' );

/**
 * Ends trimmed excerpts with an ellipsis instead of "[...]".
 *
 * @return string
 */
function excerpt_more() {
	return '&hellip;';
}
add_filter( 'excerpt_more', __NAMESPACE__ . '\excerpt_more' );

/**
 * Opens the main landmark, which Elementor's Full Width template does not print.
 * The id is the target of the skip link.
 */
function open_elementor_main() {
	echo '<main id="content" class="site-main site-main--elementor">';
}
add_action( 'elementor/page_templates/header-footer/before_content', __NAMESPACE__ . '\open_elementor_main' );

/**
 * Closes the main landmark.
 */
function close_elementor_main() {
	echo '</main>';
}
add_action( 'elementor/page_templates/header-footer/after_content', __NAMESPACE__ . '\close_elementor_main' );

// No page may request anything from another host, so Elementor must not load Google Fonts.
add_filter( 'elementor/frontend/print_google_fonts', '__return_false' );
