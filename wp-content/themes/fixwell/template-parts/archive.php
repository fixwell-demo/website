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
