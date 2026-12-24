<?php
/**
 * Search results.
 *
 * @package Fixwell
 */

defined( 'ABSPATH' ) || exit;

?>
<main id="content" class="site-main">
	<header class="page-header">
		<h1 class="entry-title">
			<?php
			/* translators: %s: the search term. */
			echo esc_html( sprintf( __( 'Search results for: %s', 'fixwell' ), get_search_query( false ) ) );
			?>
		</h1>
		<p>
			<?php
			if ( have_posts() ) {
				esc_html_e( 'These pages and articles match your search.', 'fixwell' );
			} else {
				esc_html_e( 'Nothing matches your search.', 'fixwell' );
			}
			?>
		</p>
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
	<?php endif; ?>

	<p><a class="fx-button" href="<?php echo esc_url( home_url( '/' ) ); ?>"><?php esc_html_e( 'Go to the home page', 'fixwell' ); ?></a></p>
</main>
