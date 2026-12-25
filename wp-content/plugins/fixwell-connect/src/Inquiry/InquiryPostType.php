<?php
/**
 * Inquiry post type.
 *
 * @package Fixwell\Connect
 */

declare(strict_types=1);

namespace Fixwell\Connect\Inquiry;

use WP_Post;

/**
 * Private storage of inquiries: visible to administrators in wp-admin as a read-only list, and
 * nowhere else.
 */
final class InquiryPostType {

	public const NAME = 'fixwell_inquiry';

	/** Prefix of the meta keys; the underscore keeps them out of the custom fields box. */
	public const META_PREFIX = '_fixwell_';

	/** Meta fields of one inquiry and their largest length in characters. */
	public const FIELDS = array(
		'name'           => 120,
		'email'          => 254,
		'phone'          => 40,
		'service'        => 32,
		'message'        => 2000,
		'preferred_date' => 10,
		'postcode'       => 16,
		'consent'        => 1,
		'page_url'       => 300,
		'event_id'       => 36,
		// JSON of the event: the message can take several bytes and escapes per character.
		'event_body'     => 20000,
	);

	/**
	 * Registers the post type and its meta.
	 */
	public function register(): void {
		register_post_type(
			self::NAME,
			array(
				'labels'              => array(
					'name'          => __( 'Inquiries', 'fixwell-connect' ),
					'singular_name' => __( 'Inquiry', 'fixwell-connect' ),
					'not_found'     => __( 'No inquiries yet.', 'fixwell-connect' ),
				),
				'public'              => false,
				'publicly_queryable'  => false,
				'exclude_from_search' => true,
				'show_ui'             => true,
				'show_in_menu'        => true,
				'show_in_admin_bar'   => false,
				'show_in_nav_menus'   => false,
				'show_in_rest'        => false,
				'has_archive'         => false,
				'rewrite'             => false,
				'query_var'           => false,
				'can_export'          => false,
				'delete_with_user'    => false,
				'menu_icon'           => 'dashicons-email',
				'supports'            => array( 'title' ),
				// Everything is for administrators; nobody creates or edits one by hand.
				'map_meta_cap'        => false,
				'capabilities'        => array(
					'create_posts'           => 'do_not_allow',
					'edit_post'              => 'do_not_allow',
					'publish_posts'          => 'do_not_allow',
					'read_post'              => 'manage_options',
					'delete_post'            => 'manage_options',
					'edit_posts'             => 'manage_options',
					'edit_others_posts'      => 'manage_options',
					'edit_private_posts'     => 'manage_options',
					'edit_published_posts'   => 'manage_options',
					'read_private_posts'     => 'manage_options',
					'delete_posts'           => 'manage_options',
					'delete_others_posts'    => 'manage_options',
					'delete_private_posts'   => 'manage_options',
					'delete_published_posts' => 'manage_options',
					'read'                   => 'manage_options',
				),
			)
		);

		foreach ( self::FIELDS as $field => $length ) {
			register_post_meta(
				self::NAME,
				self::META_PREFIX . $field,
				array(
					'type'              => 'string',
					'single'            => true,
					'show_in_rest'      => false,
					'sanitize_callback' => static fn( $value ): string => self::sanitize( $value, $length ),
					'auth_callback'     => '__return_false',
				)
			);
		}
	}

	/**
	 * Keeps a meta value a plain string within its length. It changes nothing in a validated value,
	 * so the stored inquiry is the one that was accepted.
	 *
	 * @param mixed $value  Value.
	 * @param int   $length Largest length in characters.
	 */
	public static function sanitize( $value, int $length ): string {
		if ( ! is_scalar( $value ) ) {
			return '';
		}

		$value = wp_check_invalid_utf8( (string) $value );
		$value = (string) preg_replace( '/(?!\n)\p{Cc}/u', '', $value );

		return mb_substr( $value, 0, $length, 'UTF-8' );
	}

	/**
	 * Columns of the admin list: the full record, as the entries cannot be opened.
	 *
	 * @param array<string, string> $columns Columns.
	 * @return array<string, string>
	 */
	public function columns( array $columns ): array {
		$own = array(
			'name'           => __( 'Name', 'fixwell-connect' ),
			'email'          => __( 'E-mail', 'fixwell-connect' ),
			'phone'          => __( 'Phone', 'fixwell-connect' ),
			'service'        => __( 'Service', 'fixwell-connect' ),
			'preferred_date' => __( 'Preferred date', 'fixwell-connect' ),
			'postcode'       => __( 'Postcode', 'fixwell-connect' ),
			'message'        => __( 'Message', 'fixwell-connect' ),
		);
		$all = array();
		foreach ( $own as $field => $label ) {
			$all[ 'fixwell_' . $field ] = $label;
		}

		return array_slice( $columns, 0, 2, true ) + $all + $columns;
	}

	/**
	 * Prints one cell.
	 *
	 * @param string $column  Column.
	 * @param int    $post_id Inquiry.
	 */
	public function column( string $column, int $post_id ): void {
		$field = str_starts_with( $column, 'fixwell_' ) ? substr( $column, 8 ) : '';
		if ( isset( self::FIELDS[ $field ] ) ) {
			echo nl2br( esc_html( (string) get_post_meta( $post_id, self::META_PREFIX . $field, true ) ) );
		}
	}

	/**
	 * Removes the actions that would edit an entry.
	 *
	 * @param array<string, string> $actions Row actions.
	 * @param WP_Post               $post    Row.
	 * @return array<string, string>
	 */
	public function row_actions( array $actions, WP_Post $post ): array {
		if ( self::NAME === $post->post_type ) {
			unset( $actions['inline hide-if-no-js'], $actions['edit'] );
		}

		return $actions;
	}
}
