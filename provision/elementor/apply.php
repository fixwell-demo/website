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
 * Stops at the first element the page could not show: an element or widget type that is not
 * registered, which save() drops, or the placeholder that advertises a Pro one, which is stored
 * but renders nothing on the free version.
 *
 * @param array  $elements Elements of a template.
 * @param string $file     Template file, for the message.
 */
function fixwell_check_elements( array $elements, $file ) {
	foreach ( $elements as $element ) {
		$type = is_array( $element ) ? ( $element['elType'] ?? '' ) : '';
		if ( 'widget' === $type ) {
			$name   = $element['widgetType'] ?? '';
			$widget = $name ? Plugin::$instance->widgets_manager->get_widget_types( $name ) : null;
			if ( ! $widget ) {
				WP_CLI::error( "$file uses the widget type '$name', which is not registered" );
			}
			if ( $widget instanceof \Elementor\Modules\Promotions\Widgets\Pro_Widget_Promotion ) {
				WP_CLI::error( "$file uses the widget type '$name', which needs Elementor Pro" );
			}
		} else {
			$element_type = $type ? Plugin::$instance->elements_manager->get_element_types( $type ) : null;
			if ( ! $element_type ) {
				WP_CLI::error( "$file uses the element type '$type', which is not registered" );
			}
			// The atomic elements mark their placeholders with a meta item instead of a class.
			if ( method_exists( $element_type, 'get_meta_item' ) && $element_type->get_meta_item( 'is_pro_promotion' ) ) {
				WP_CLI::error( "$file uses the element type '$type', which needs Elementor Pro" );
			}
		}
		fixwell_check_elements( (array) ( $element['elements'] ?? array() ), $file );
	}
}

/**
 * The first difference between a template's elements and the stored ones. Elementor adds or
 * drops isInner by element kind, so only type, settings, children and optionally ids count.
 *
 * @param array  $wanted   Elements of the template.
 * @param array  $stored   Elements read back from the database.
 * @param bool   $with_ids Whether element ids must match too.
 * @param string $path     Position, for the message.
 * @return string Empty when they are the same.
 */
function fixwell_difference( array $wanted, array $stored, $with_ids, $path = 'content' ) {
	foreach ( array_values( $wanted ) as $index => $element ) {
		$at    = "{$path}[$index]";
		$type  = $element['widgetType'] ?? $element['elType'] ?? 'unknown';
		$other = $stored[ $index ] ?? null;
		if ( ! $other || ( $other['widgetType'] ?? $other['elType'] ?? '' ) !== $type ) {
			return "the '$type' element at $at was not stored";
		}
		if ( $with_ids && ( $element['id'] ?? '' ) !== ( $other['id'] ?? '' ) ) {
			return "the id of the '$type' element at $at differs";
		}
		$want = (array) ( $element['settings'] ?? array() );
		$have = (array) ( $other['settings'] ?? array() );
		foreach ( array_keys( $want + $have ) as $key ) {
			if ( fixwell_canonical( $want[ $key ] ?? null ) !== fixwell_canonical( $have[ $key ] ?? null ) ) {
				return "the setting '$key' of the '$type' element at $at differs";
			}
		}
		$inner = fixwell_difference( $element['elements'] ?? array(), $other['elements'] ?? array(), $with_ids, $at );
		if ( $inner ) {
			return $inner;
		}
	}

	return count( $stored ) > count( $wanted ) ? "$path has more elements than the template" : '';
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
 * What saving a template changes in a page: the post's own columns and Elementor's meta.
 *
 * @param int $id Page id.
 * @return array{post: array, meta: array}
 */
function fixwell_snapshot_page( $id ) {
	$post = get_post( $id, ARRAY_A );
	$meta = array();
	foreach ( array( '_elementor_data', '_elementor_data_last_editor', '_elementor_page_settings', '_elementor_edit_mode', '_elementor_template_type', '_elementor_version', '_wp_page_template' ) as $key ) {
		// Null marks a key that did not exist.
		$meta[ $key ] = metadata_exists( 'post', $id, $key ) ? get_post_meta( $id, $key, true ) : null;
	}
	$columns = array( 'post_title', 'post_content', 'post_excerpt', 'post_status', 'post_modified', 'post_modified_gmt' );

	return array(
		'post' => array_intersect_key( $post, array_flip( $columns ) ),
		'meta' => $meta,
	);
}

/**
 * Puts a page back to a snapshot and drops what Elementor derived from the discarded content.
 *
 * @param int   $id       Page id.
 * @param array $snapshot From fixwell_snapshot_page().
 */
function fixwell_restore_page( $id, array $snapshot ) {
	global $wpdb;

	foreach ( $snapshot['meta'] as $key => $value ) {
		if ( null === $value ) {
			delete_post_meta( $id, $key );
		} else {
			// update_post_meta() unslashes what it is given.
			update_post_meta( $id, $key, wp_slash( $value ) );
		}
	}
	// Not wp_update_post(), which would set post_modified to now and filter the content.
	if ( false === $wpdb->update( $wpdb->posts, $snapshot['post'], array( 'ID' => $id ) ) ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- The cache is cleared below.
		WP_CLI::warning( "the page $id could not be restored completely" );
	}
	clean_post_cache( $id );
	delete_post_meta( $id, '_elementor_element_cache' );
	Plugin::$instance->files_manager->clear_cache();
}

/**
 * Saves a template into its page. save() reports success even when it drops settings or filters
 * markup, so what was stored is read back before the hash is recorded. A page whose save fails,
 * throws or reads back differently is restored to what it held before.
 *
 * A page whose recorded hash is that of its template file is not looked at, so that a change made
 * in the editor survives until it is exported.
 *
 * @param array $template Decoded template with 'slug', 'file', 'hash' and 'page'.
 * @return string 'saved', 'recorded' when only the hash changed, or empty.
 */
function fixwell_apply_page( array $template ) {
	$id       = $template['page']->ID;
	$recorded = get_post_meta( $id, FIXWELL_HASH_META, true );
	if ( $recorded === $template['hash'] ) {
		return '';
	}
	$document = Plugin::$instance->documents->get( $id, false );
	if ( ! $document ) {
		WP_CLI::error( "Elementor cannot open the page '{$template['slug']}'" );
	}
	// An export of an editor change has a new hash for what the page already holds. Without a
	// recorded hash the page is always saved.
	if ( $recorded && $document->is_built_with_elementor()
		&& '' === fixwell_difference( $template['content'], $document->get_elements_data(), true )
		&& fixwell_canonical( (array) $document->get_data( 'settings' ) ) === fixwell_canonical( $template['settings'] )
	) {
		update_post_meta( $id, FIXWELL_HASH_META, $template['hash'] );
		WP_CLI::log( "elementor: page '{$template['slug']}' already matches its template, hash recorded" );
		return 'recorded';
	}
	// So that a failed save is repeated by the next run.
	delete_post_meta( $id, FIXWELL_HASH_META );
	$snapshot = fixwell_snapshot_page( $id );
	update_post_meta( $id, '_wp_page_template', 'elementor_header_footer' );
	$document->set_is_built_with_elementor( true );
	try {
		$saved = $document->save(
			array(
				'elements' => $template['content'],
				'settings' => $template['settings'],
			)
		);
	} catch ( \Throwable $e ) {
		// Some of the save may already be written.
		fixwell_restore_page( $id, $snapshot );
		WP_CLI::error( "saving {$template['file']} into the page failed: " . $e->getMessage() );
	}
	if ( true !== $saved ) {
		fixwell_restore_page( $id, $snapshot );
		WP_CLI::error( "saving the page '{$template['slug']}' failed; run as an administrator (--user)" );
	}
	$difference = fixwell_difference( $template['content'], $document->get_elements_data(), true );
	if ( $difference ) {
		fixwell_restore_page( $id, $snapshot );
		WP_CLI::error( "{$template['file']} was not stored completely in the page: $difference" );
	}
	update_post_meta( $id, FIXWELL_HASH_META, $template['hash'] );
	WP_CLI::log( "elementor: page '{$template['slug']}' updated" );

	return 'saved';
}

/**
 * Leaves at most one library template for a page: the oldest, published, even if it was trashed.
 * Later copies are deleted for good.
 *
 * @param string $slug Page slug.
 * @return array{0: int, 1: int} Its id, or 0, and the number of changes.
 */
function fixwell_single_library_template( $slug ) {
	$ids     = get_posts(
		array(
			'post_type'   => 'elementor_library',
			// 'any' leaves out the trash.
			'post_status' => array_keys( get_post_stati() ),
			'numberposts' => -1,
			'orderby'     => 'ID',
			'order'       => 'ASC',
			'fields'      => 'ids',
			'meta_key'    => FIXWELL_SLUG_META, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- A handful of posts.
			'meta_value'  => $slug, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value
		)
	);
	$id      = $ids ? array_shift( $ids ) : 0;
	$changes = 0;
	foreach ( $ids as $extra ) {
		if ( ! wp_delete_post( $extra, true ) ) {
			WP_CLI::error( "cannot delete the duplicate library template $extra of '$slug'" );
		}
		WP_CLI::log( "elementor: duplicate library template '$slug' deleted" );
		++$changes;
	}
	if ( $id && 'publish' !== get_post_status( $id ) ) {
		wp_untrash_post( $id );
		wp_publish_post( $id );
		if ( 'publish' !== get_post_status( $id ) ) {
			WP_CLI::error( "cannot restore the library template $id of '$slug'" );
		}
		WP_CLI::log( "elementor: library template '$slug' restored" );
		++$changes;
	}

	return array( $id, $changes );
}

/**
 * Keeps one template per page in Elementor's library.
 *
 * @param array $template Decoded template with 'slug', 'file' and 'hash'.
 * @return int Number of changes.
 */
function fixwell_apply_library( array $template ) {
	list( $id, $changes ) = fixwell_single_library_template( $template['slug'] );

	if ( $id && get_post_meta( $id, FIXWELL_HASH_META, true ) === $template['hash'] ) {
		return $changes;
	}
	$title   = 'Fixwell – ' . $template['title'];
	$created = ! $id;
	if ( $created ) {
		// save_item() ignores the result of its own save(); the read-back below covers it.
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
		$document = Plugin::$instance->documents->get( $id, false );
	} else {
		delete_post_meta( $id, FIXWELL_HASH_META );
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
	}
	// save_item() assigns new element ids.
	$difference = $document ? fixwell_difference( $template['content'], $document->get_elements_data(), false ) : 'it cannot be opened';
	if ( $difference ) {
		if ( $created ) {
			wp_delete_post( $id, true );
		}
		WP_CLI::error( "{$template['file']} was not stored completely in the library: $difference" );
	}
	update_post_meta( $id, FIXWELL_HASH_META, $template['hash'] );
	WP_CLI::log( "elementor: library template '{$template['slug']}' saved" );

	return $changes + 1;
}

/**
 * Applies the options, the kit, then each page and its library template.
 *
 * Before anything changes, every file must be readable JSON of the expected shape, every template
 * must have a page, and every element must be of a registered type (no Pro placeholders). A save
 * that then fails or reads back differently stops the run: that page is restored and its hash is not
 * recorded, so the next run tries again; what the run had already applied stays.
 *
 * A template is applied to its page only when the file changed since it was last applied. A page
 * edited in the Elementor editor is left as it is until it is exported or the site is reset.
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
		fixwell_check_elements( $data['content'], $file );
		$templates[] = array(
			'slug'     => $slug,
			'file'     => $file,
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
		$page = fixwell_apply_page( $template );
		// A recorded hash is a change, but nothing to rebuild CSS for.
		$changes += 'recorded' === $page ? 1 : 0;
		$styled  += 'saved' === $page ? 1 : 0;
		$styled  += fixwell_apply_library( $template );
	}
	if ( $styled ) {
		// What `wp elementor flush_css` does.
		Plugin::$instance->files_manager->clear_cache();
	}
	WP_CLI::log( 'elementor: ' . ( $changes + $styled ) . ' changes' );
}

fixwell_apply_elementor();
