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
			$fixwell_intro = (string) get_post_field( 'post_content', (int) get_option( 'page_for_posts' ) );
			if ( '' !== trim( $fixwell_intro ) ) :
				?>
				<div class="page-intro">
					<?php echo wp_kses_post( apply_filters( 'the_content', $fixwell_intro ) ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound ?>
				</div>
			<?php endif; ?>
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
