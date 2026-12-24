<?php
/**
 * Prints one page as an Elementor template export. Run with: wp eval-file export.php <slug>
 *
 * @package Fixwell
 */

use Elementor\Plugin;

defined( 'ABSPATH' ) || exit;

/**
 * Puts the stored element ids back: Elementor's export draws new random ones on every run,
 * which would change every file each time.
 *
 * @param array $exported Elements from the export.
 * @param array $stored   The same elements as saved.
 * @return array
 */
function fixwell_restore_ids( array $exported, array $stored ) {
	// The export drops elements of unavailable widgets, which would shift the ids.
	if ( in_array( null, $exported, true ) || count( $exported ) !== count( $stored ) ) {
		WP_CLI::error( 'the page uses a widget that is not available' );
	}
	foreach ( $exported as $index => $element ) {
		$exported[ $index ]['id']       = $stored[ $index ]['id'];
		$exported[ $index ]['elements'] = fixwell_restore_ids( $element['elements'] ?? array(), $stored[ $index ]['elements'] ?? array() );
	}

	return $exported;
}

/**
 * Prints the export of the page with this slug.
 *
 * @param string $slug Page slug.
 */
function fixwell_export_page( $slug ) {
	$page     = get_page_by_path( $slug );
	$document = $page ? Plugin::$instance->documents->get( $page->ID, false ) : false;
	if ( ! $document || ! $document->is_built_with_elementor() ) {
		WP_CLI::error( "there is no Elementor page with the slug '$slug'" );
	}
	$data = $document->get_export_data();
	if ( empty( $data['content'] ) ) {
		WP_CLI::error( "the page '$slug' is empty" );
	}

	$json = wp_json_encode(
		array(
			'content'       => fixwell_restore_ids( $data['content'], $document->get_elements_data() ),
			'page_settings' => $data['settings'],
			'version'       => \Elementor\DB::DB_VERSION,
			'title'         => $page->post_title,
			// The library type, not the page's own, so that wp-admin can import the file.
			'type'          => 'page',
		),
		JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE
	);
	if ( false === $json ) {
		WP_CLI::error( "cannot encode the page '$slug'" );
	}

	echo $json, "\n"; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- A JSON file on stdout.
}

fixwell_export_page( $args[0] ?? '' );
