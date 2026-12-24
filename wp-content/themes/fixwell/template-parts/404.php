<?php
/**
 * Page not found.
 *
 * @package Fixwell
 */

defined( 'ABSPATH' ) || exit;

?>
<main id="content" class="site-main">
	<header class="page-header">
		<h1 class="entry-title"><?php esc_html_e( 'Page not found', 'fixwell' ); ?></h1>
	</header>
	<p><?php esc_html_e( 'There is nothing at this address. It may have moved, or the link may be wrong.', 'fixwell' ); ?></p>
	<p><a class="fx-button" href="<?php echo esc_url( home_url( '/' ) ); ?>"><?php esc_html_e( 'Go to the home page', 'fixwell' ); ?></a></p>
</main>
