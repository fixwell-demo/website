<?php
/**
 * A single post or page. The parent's index.php sends both here.
 *
 * @package Fixwell
 */

defined( 'ABSPATH' ) || exit;

while ( have_posts() ) :
	the_post();
	$fixwell_posts_page = (int) get_option( 'page_for_posts' );
	?>
	<main id="content" <?php post_class( 'site-main' ); ?>>
		<?php // The filter lets Elementor's "hide title" page setting work. ?>
		<?php if ( apply_filters( 'hello_elementor_page_title', true ) ) : // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound ?>
			<header class="page-header">
				<?php the_title( '<h1 class="entry-title">', '</h1>' ); ?>
				<?php if ( is_singular( 'post' ) ) : ?>
					<p class="fx-post-date"><time datetime="<?php echo esc_attr( get_the_date( DATE_W3C ) ); ?>"><?php echo esc_html( get_the_date() ); ?></time></p>
				<?php endif; ?>
			</header>
		<?php endif; ?>

		<div class="page-content">
			<?php the_content(); ?>
			<?php wp_link_pages(); ?>
		</div>

		<?php if ( is_singular( 'post' ) && $fixwell_posts_page ) : ?>
			<p class="fx-back">
				<a href="<?php echo esc_url( get_permalink( $fixwell_posts_page ) ); ?>">
					<span aria-hidden="true">&larr;</span>
					<?php
					/* translators: %s: title of the posts page. */
					echo esc_html( sprintf( __( 'Back to %s', 'fixwell' ), get_the_title( $fixwell_posts_page ) ) );
					?>
				</a>
			</p>
		<?php endif; ?>
	</main>
	<?php
endwhile;
