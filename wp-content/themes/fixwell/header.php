<?php
/**
 * Document head and site header.
 *
 * The parent's header.php without its link to an external XFN profile. Its filters
 * and template parts are kept.
 *
 * @package Fixwell
 */

defined( 'ABSPATH' ) || exit;

$fixwell_viewport  = apply_filters( 'hello_elementor_viewport_content', 'width=device-width, initial-scale=1' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound
$fixwell_skip_link = apply_filters( 'hello_elementor_enable_skip_link', true ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound
$fixwell_skip_url  = apply_filters( 'hello_elementor_skip_link_url', '#content' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound

?>
<!doctype html>
<html <?php language_attributes(); ?>>
<head>
	<meta charset="<?php bloginfo( 'charset' ); ?>">
	<meta name="viewport" content="<?php echo esc_attr( $fixwell_viewport ); ?>">
	<?php wp_head(); ?>
</head>
<body <?php body_class(); ?>>

<?php wp_body_open(); ?>

<?php if ( $fixwell_skip_link ) : ?>
	<a class="skip-link screen-reader-text" href="<?php echo esc_url( $fixwell_skip_url ); ?>"><?php esc_html_e( 'Skip to content', 'fixwell' ); ?></a>
<?php endif; ?>

<?php
if ( ! function_exists( 'elementor_theme_do_location' ) || ! elementor_theme_do_location( 'header' ) ) {
	if ( hello_elementor_display_header_footer() ) {
		if ( did_action( 'elementor/loaded' ) && hello_header_footer_experiment_active() ) {
			get_template_part( 'template-parts/dynamic-header' );
		} else {
			get_template_part( 'template-parts/header' );
		}
	}
}
