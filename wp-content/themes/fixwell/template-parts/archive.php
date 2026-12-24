<?php
/**
 * The posts page and post archives.
 *
 * @package Fixwell
 */

defined( 'ABSPATH' ) || exit;

?>
<main id="content" class="site-main">
	<header class="page-header">
		<?php if ( is_home() ) : ?>
			<h1 class="entry-title"><?php single_post_title(); ?></h1>
			<?php
			// The posts page on the posts index; null when no page is set as such.
			$fixwell_page = get_queried_object();
			if ( $fixwell_page instanceof WP_Post && '' !== trim( $fixwell_page->post_content ) ) :
				// Filters on the_content, Elementor's among them, act on the current post.
				global $post;
				$post = $fixwell_page; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
				setup_postdata( $post );
				?>
				<div class="page-intro">
					<?php echo wp_kses_post( apply_filters( 'the_content', $fixwell_page->post_content ) ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound ?>
				</div>
				<?php
				wp_reset_postdata();
			endif;
			?>
		<?php else : ?>
			<?php the_archive_title( '<h1 class="entry-title">', '</h1>' ); ?>
			<?php the_archive_description( '<div class="archive-description">', '</div>' ); ?>
		<?php endif; ?>
	</header>

	<?php if ( have_posts() ) : ?>
		<div class="fx-card-grid">
			<?php
			while ( have_posts() ) {
				the_post();
				get_template_part( 'template-parts/content-card' );
			}
			?>
		</div>
		<?php the_posts_pagination(); ?>
	<?php else : ?>
		<p><?php esc_html_e( 'There are no articles yet.', 'fixwell' ); ?></p>
	<?php endif; ?>
</main>
