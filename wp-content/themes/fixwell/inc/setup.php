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
	// The embed view (/post/embed/) has hooks of its own.
	remove_action( 'embed_head', 'print_emoji_detection_script' );
	remove_action( 'enqueue_embed_scripts', 'wp_enqueue_emoji_styles' );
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
 * Keeps the posts page highlighted only inside the blog. WordPress gives its menu item
 * current_page_parent on every view that is not a page, the 404 and search included.
 * Other items keep the class, which marks the parent of the page being viewed.
 *
 * @param string[] $classes Classes of the menu item.
 * @param \WP_Post $item    The menu item.
 * @return string[]
 */
function menu_item_classes( $classes, $item ) {
	if ( (int) get_option( 'page_for_posts' ) !== (int) $item->object_id
		|| is_singular( 'post' ) || is_category() || is_tag() || is_date() || is_author()
	) {
		return $classes;
	}

	return array_diff( $classes, array( 'current_page_parent' ) );
}
add_filter( 'nav_menu_css_class', __NAMESPACE__ . '\menu_item_classes', 10, 2 );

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
