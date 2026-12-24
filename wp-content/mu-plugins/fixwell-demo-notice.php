<?php
/**
 * Plugin Name: Fixwell demo notice
 * Description: Shows the demo notice and asks search engines not to index, on every front-end page.
 * Author: Andrei Hurjui
 * License: MIT
 * Text Domain: fixwell
 *
 * @package Fixwell
 */

defined( 'ABSPATH' ) || exit;

/**
 * Prints the notice and its styles, at most once per request.
 */
function fixwell_print_demo_notice() {
	static $printed = false;

	if ( $printed || is_admin() ) {
		return;
	}
	$printed = true;
	?>
	<style>
		.fixwell-demo-notice {
			box-sizing: border-box;
			margin: 0;
			padding: 8px 16px;
			background: #1f2933;
			color: #fff;
			font-size: 14px;
			line-height: 1.5;
			text-align: center;
			overflow-wrap: break-word;
		}
	</style>
	<aside class="fixwell-demo-notice" role="note" aria-label="<?php echo esc_attr__( 'Demo notice', 'fixwell' ); ?>"><?php echo esc_html__( 'Fictional company, demo data', 'fixwell' ); ?></aside>
	<?php
}
add_action( 'wp_body_open', 'fixwell_print_demo_notice' );

/**
 * Prints the notice in the footer for templates that never call wp_body_open().
 */
function fixwell_print_demo_notice_fallback() {
	if ( ! did_action( 'wp_body_open' ) ) {
		fixwell_print_demo_notice();
	}
}
add_action( 'wp_footer', 'fixwell_print_demo_notice_fallback' );
// The embed template (/page/embed/) fires neither wp_body_open nor wp_footer.
add_action( 'embed_footer', 'fixwell_print_demo_notice' );

/**
 * Adds the no-index response header.
 *
 * @param string[] $headers Headers WordPress is about to send.
 * @return string[]
 */
function fixwell_add_robots_header( $headers ) {
	$headers['X-Robots-Tag'] = 'noindex, nofollow, noarchive';

	return $headers;
}
add_filter( 'wp_headers', 'fixwell_add_robots_header' );
