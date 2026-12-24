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

// No page may request anything from another host, so Elementor must not load Google Fonts.
add_filter( 'elementor/frontend/print_google_fonts', '__return_false' );
