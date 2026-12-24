<?php
/**
 * Applies the Elementor options, the kit and the page templates kept next to this file.
 * Only what differs is written. Run with: wp eval-file apply.php --user=<administrator>
 *
 * FIXWELL_ELEMENTOR_DIR replaces the directory that kit.json and templates/ are read from.
 *
 * @package Fixwell
 */

use Elementor\Plugin;

defined( 'ABSPATH' ) || exit;

const FIXWELL_HASH_META = '_fixwell_template_hash';
const FIXWELL_SLUG_META = '_fixwell_template_slug';

/**
 * Reads a JSON file that must hold an object.
 *
 * @param string $file Path.
 * @param string $key  Key that must hold a non-empty array.
 * @return array
 */
function fixwell_read_json( $file, $key ) {
	$json = is_readable( $file ) ? file_get_contents( $file ) : false; // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- A local file.
	if ( false === $json ) {
		WP_CLI::error( "cannot read $file" );
	}
	$data = json_decode( $json, true );
	if ( ! is_array( $data ) ) {
		WP_CLI::error( "invalid JSON in $file: " . json_last_error_msg() );
	}
	if ( empty( $data[ $key ] ) || ! is_array( $data[ $key ] ) ) {
		WP_CLI::error( "$file has no '$key'" );
	}

	return $data;
}

/**
 * The same value with the keys of every object sorted, for comparison.
 *
 * @param mixed $value Value.
 * @return string
 */
function fixwell_canonical( $value ) {
	if ( is_array( $value ) ) {
		ksort( $value );
		return wp_json_encode( array_map( 'fixwell_canonical', $value ) );
	}

	return wp_json_encode( $value );
}

/**
 * Turns Google Fonts off and drops the pending first-login redirect to Elementor's onboarding.
 *
 * @return int Number of changes.
 */
function fixwell_apply_options() {
	$changes = 0;
	if ( '0' !== get_option( 'elementor_google_font' ) ) {
		update_option( 'elementor_google_font', '0' );
		\Elementor\Fonts::reset_local_cache();
		WP_CLI::log( 'elementor: Google Fonts turned off' );
		++$changes;
	}
	if ( get_option( 'elementor_onboarding_pending' ) ) {
		delete_option( 'elementor_onboarding_pending' );
		WP_CLI::log( 'elementor: onboarding redirect cleared' );
		++$changes;
	}

	return $changes;
}

/**
 * Merges kit.json into the active kit.
 *
 * @param array $wanted Kit settings.
 * @return int Number of changes.
 */
function fixwell_apply_kit( array $wanted ) {
	$kit = Plugin::$instance->kits_manager->get_active_kit();
	if ( ! $kit->get_main_id() ) {
		WP_CLI::error( 'Elementor has no active kit' );
	}
	$saved     = $kit->get_meta( '_elementor_page_settings' );
	$saved     = is_array( $saved ) ? $saved : array();
	$different = array_filter(
		array_keys( $wanted ),
		static function ( $key ) use ( $saved, $wanted ) {
			return ! isset( $saved[ $key ] ) || fixwell_canonical( $saved[ $key ] ) !== fixwell_canonical( $wanted[ $key ] );
		}
	);
	if ( ! $different ) {
		return 0;
	}
	if ( true !== $kit->save( array( 'settings' => array_merge( $saved, $wanted ) ) ) ) {
		WP_CLI::error( 'saving the Elementor kit failed; run as an administrator (--user)' );
	}
	WP_CLI::log( 'elementor: kit updated (' . implode( ', ', $different ) . ')' );

	return 1;
}

/**
 * Saves a template into its page.
 *
 * @param array $template Decoded template with 'slug', 'hash' and 'page'.
 * @return int Number of changes.
 */
function fixwell_apply_page( array $template ) {
	$id = $template['page']->ID;
	if ( get_post_meta( $id, FIXWELL_HASH_META, true ) === $template['hash'] ) {
		return 0;
	}
	update_post_meta( $id, '_wp_page_template', 'elementor_header_footer' );
	$document = Plugin::$instance->documents->get( $id, false );
	if ( ! $document ) {
		WP_CLI::error( "Elementor cannot open the page '{$template['slug']}'" );
	}
	$document->set_is_built_with_elementor( true );
	$saved = $document->save(
		array(
			'elements' => $template['content'],
			'settings' => $template['settings'],
		)
	);
	if ( true !== $saved ) {
		WP_CLI::error( "saving the page '{$template['slug']}' failed; run as an administrator (--user)" );
	}
	update_post_meta( $id, FIXWELL_HASH_META, $template['hash'] );
	WP_CLI::log( "elementor: page '{$template['slug']}' updated" );

	return 1;
}

/**
 * Keeps one template per page in Elementor's library.
 *
 * @param array $template Decoded template with 'slug' and 'hash'.
 * @return int Number of changes.
 */
function fixwell_apply_library( array $template ) {
	$existing = get_posts(
		array(
			'post_type'   => 'elementor_library',
			'post_status' => 'any',
			'numberposts' => 1,
			'fields'      => 'ids',
			'meta_key'    => FIXWELL_SLUG_META, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- A handful of posts.
			'meta_value'  => $template['slug'], // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value
		)
	);
	$title    = 'Fixwell – ' . $template['title'];

	if ( $existing ) {
		$id = $existing[0];
		if ( get_post_meta( $id, FIXWELL_HASH_META, true ) === $template['hash'] ) {
			return 0;
		}
		$document = Plugin::$instance->documents->get( $id, false );
		$saved    = $document && true === $document->save(
			array(
				'elements' => $template['content'],
				'settings' => array_merge( $template['settings'], array( 'post_title' => $title ) ),
			)
		);
		if ( ! $saved ) {
			WP_CLI::error( "saving the library template '{$template['slug']}' failed" );
		}
	} else {
		$id = Plugin::$instance->templates_manager->get_source( 'local' )->save_item(
			array(
				'title'         => $title,
				'type'          => 'page',
				'content'       => $template['content'],
				'page_settings' => $template['settings'],
			)
		);
		if ( is_wp_error( $id ) ) {
			WP_CLI::error( "creating the library template '{$template['slug']}' failed: " . $id->get_error_message() );
		}
		update_post_meta( $id, FIXWELL_SLUG_META, $template['slug'] );
	}
	update_post_meta( $id, FIXWELL_HASH_META, $template['hash'] );
	WP_CLI::log( "elementor: library template '{$template['slug']}' saved" );

	return 1;
}

/**
 * Validates every file before changing anything, then applies them.
 */
function fixwell_apply_elementor() {
	if ( ! class_exists( Plugin::class ) ) {
		WP_CLI::error( 'Elementor is not active' );
	}
	$dir   = getenv( 'FIXWELL_ELEMENTOR_DIR' );
	$dir   = $dir ? $dir : __DIR__;
	$kit   = fixwell_read_json( "$dir/kit.json", 'system_colors' );
	$files = glob( "$dir/templates/*.json" );
	if ( ! $files ) {
		WP_CLI::error( "no templates in $dir/templates" );
	}
	$templates = array();
	foreach ( $files as $file ) {
		$data = fixwell_read_json( $file, 'content' );
		$slug = basename( $file, '.json' );
		$page = get_page_by_path( $slug );
		if ( ! $page ) {
			WP_CLI::error( "there is no page with the slug '$slug' for $file" );
		}
		$templates[] = array(
			'slug'     => $slug,
			'page'     => $page,
			'hash'     => hash_file( 'sha256', $file ),
			'title'    => $data['title'] ?? $page->post_title,
			'content'  => $data['content'],
			'settings' => (array) ( $data['page_settings'] ?? array() ),
		);
	}

	$changes = fixwell_apply_options();
	$styled  = fixwell_apply_kit( $kit );
	foreach ( $templates as $template ) {
		$styled += fixwell_apply_page( $template );
		$styled += fixwell_apply_library( $template );
	}
	if ( $styled ) {
		// What `wp elementor flush_css` does.
		Plugin::$instance->files_manager->clear_cache();
	}
	WP_CLI::log( 'elementor: ' . ( $changes + $styled ) . ' changes' );
}

fixwell_apply_elementor();
