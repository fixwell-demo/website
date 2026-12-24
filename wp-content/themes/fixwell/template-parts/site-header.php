<?php
/**
 * Site header.
 *
 * @package Fixwell
 */

defined( 'ABSPATH' ) || exit;

$fixwell_contact = \Fixwell\Theme\contact_details();
?>
<header class="fx-header">
	<div class="fx-header__inner">
		<?php \Fixwell\Theme\the_logo(); ?>

		<?php // The stylesheet shows it only when scripts run; without them the menu stays open. ?>
		<button type="button" class="fx-nav-toggle" aria-expanded="false" aria-controls="fx-primary-nav">
			<span class="fx-nav-toggle__icon" aria-hidden="true"></span>
			<?php esc_html_e( 'Menu', 'fixwell' ); ?>
		</button>

		<nav class="fx-header__nav" id="fx-primary-nav" aria-label="<?php esc_attr_e( 'Main menu', 'fixwell' ); ?>">
			<?php \Fixwell\Theme\the_menu( 'menu-1' ); ?>
		</nav>

		<a class="fx-phone" href="<?php echo esc_url( $fixwell_contact['phone_uri'] ); ?>"><?php echo esc_html( $fixwell_contact['phone'] ); ?></a>
	</div>
</header>
