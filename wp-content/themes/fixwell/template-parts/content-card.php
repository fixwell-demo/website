<?php
/**
 * A post as a card, inside the loop.
 *
 * @package Fixwell
 */

defined( 'ABSPATH' ) || exit;

?>
<article <?php post_class( 'fx-card fx-post-card' ); ?>>
	<h2 class="fx-post-card__title"><a href="<?php the_permalink(); ?>"><?php the_title(); ?></a></h2>
	<?php if ( 'post' === get_post_type() ) : // Search results also hold pages. ?>
		<p class="fx-post-date"><time datetime="<?php echo esc_attr( get_the_date( DATE_W3C ) ); ?>"><?php echo esc_html( get_the_date() ); ?></time></p>
	<?php endif; ?>
	<?php
	// Elementor stores a page's text run together, so a page shows only a summary written for it.
	if ( 'page' !== get_post_type() || has_excerpt() ) {
		the_excerpt();
	}
	?>
</article>
