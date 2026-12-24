<?php
/**
 * Site footer.
 *
 * @package Fixwell
 */

defined( 'ABSPATH' ) || exit;

$fixwell_contact = \Fixwell\Theme\contact_details();
?>
<footer class="fx-footer">
	<div class="fx-footer__inner">
		<div>
			<p class="fx-footer__brand"><?php bloginfo( 'name' ); ?></p>
			<p><?php esc_html_e( 'Plumbing, electrical work, cleaning and appliance repair for homes in Northbay.', 'fixwell' ); ?></p>
		</div>

		<div>
			<h2 class="fx-footer__heading"><?php esc_html_e( 'Contact us', 'fixwell' ); ?></h2>
			<address class="fx-footer__address">
				<a href="<?php echo esc_url( $fixwell_contact['phone_uri'] ); ?>"><?php echo esc_html( $fixwell_contact['phone'] ); ?></a>
				<a href="<?php echo esc_url( 'mailto:' . $fixwell_contact['email'] ); ?>"><?php echo esc_html( $fixwell_contact['email'] ); ?></a>
				<span><?php echo esc_html( $fixwell_contact['address'] ); ?></span>
			</address>
		</div>

		<div>
			<h2 class="fx-footer__heading"><?php esc_html_e( 'Opening hours', 'fixwell' ); ?></h2>
			<ul class="fx-footer__hours">
				<?php foreach ( $fixwell_contact['hours'] as $fixwell_line ) : ?>
					<li><?php echo esc_html( $fixwell_line ); ?></li>
				<?php endforeach; ?>
			</ul>
		</div>

		<nav class="fx-footer__nav" aria-label="<?php esc_attr_e( 'Footer menu', 'fixwell' ); ?>">
			<?php \Fixwell\Theme\the_menu( 'menu-2' ); ?>
		</nav>

		<p class="fx-footer__legal"><?php esc_html_e( 'Fixwell is a fictional company. This is a working demo lab by Andrei Hurjui; all data is made up.', 'fixwell' ); ?></p>
	</div>
</footer>
