<?php
/**
 * Removes everything the plugin stored when it is deleted: options, inquiries with their delivery state, the
 * recurring event and transients.
 *
 * @package Fixwell\Connect
 */

declare(strict_types=1);

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

// Loaded by hand: the plugin must be removable when its autoloader is missing.
require_once __DIR__ . '/src/Support/Transients.php';

( static function (): void {
	delete_option( 'fixwell_connect_runs' );
	delete_option( 'fixwell_connect_settings' );
	wp_unschedule_hook( 'fixwell_connect_sweep' );

	$inquiries = get_posts(
		array(
			'post_type'   => 'fixwell_inquiry',
			// Named one by one: 'any' leaves out the trash.
			'post_status' => array( 'private', 'publish', 'draft', 'pending', 'future', 'trash' ),
			'numberposts' => -1,
			'fields'      => 'ids',
		)
	);
	foreach ( $inquiries as $id ) {
		wp_delete_post( $id, true );
	}

	Fixwell\Connect\Support\Transients::delete_all();
} )();
