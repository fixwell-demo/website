<?php
/**
 * Post type and settings page tests.
 *
 * @package Fixwell\Connect
 */

declare(strict_types=1);

namespace Fixwell\Connect\Tests\Integration;

use Fixwell\Connect\Inquiry\Inquiry;
use Fixwell\Connect\Settings\SettingsPage;
use WP_REST_Request;
use WPDieException;

/**
 * What an administrator sees and others do not.
 */
final class AdminTest extends IntegrationTestCase {

	/**
	 * Tear down.
	 */
	public function tear_down(): void {
		$_REQUEST = array();
		parent::tear_down();
	}

	/**
	 * Become.
	 *
	 * @param string $role Role.
	 */
	private function become( string $role ): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => $role ) ) );
	}

	/**
	 * Page.
	 */
	private function page(): string {
		ob_start();
		try {
			$this->plugin->settings_page()->render();
		} finally {
			$html = (string) ob_get_clean();
		}

		return $html;
	}

	/**
	 * The post type is private.
	 */
	public function test_the_post_type_is_private(): void {
		$type = get_post_type_object( 'fixwell_inquiry' );

		$this->assertFalse( $type->public );
		$this->assertFalse( $type->publicly_queryable );
		$this->assertTrue( $type->exclude_from_search );
		$this->assertFalse( $type->show_in_rest );
		$this->assertFalse( $type->rewrite );
		$this->assertFalse( $type->query_var );
		$this->assertTrue( $type->show_ui );
		$this->assertFalse( $type->can_export );
		$this->assertTrue( post_type_supports( 'fixwell_inquiry', 'title' ) );
		$this->assertFalse( post_type_supports( 'fixwell_inquiry', 'editor' ) );
		$this->assertFalse( get_registered_meta_keys( 'post', 'fixwell_inquiry' )['_fixwell_email']['show_in_rest'] );
	}

	/**
	 * Only administrators see inquiries and nobody edits them.
	 */
	public function test_only_administrators_see_inquiries_and_nobody_edits_them(): void {
		$id   = $this->plugin->repository()->save( new Inquiry( 'Ines Demarest', 'ines@example.com', null, 'other', 'Hello', null, null, true, null ) );
		$type = get_post_type_object( 'fixwell_inquiry' );

		$this->assertSame( 'I*** — other', get_post( $id )->post_title );
		$this->assertSame( 'private', get_post_status( $id ) );
		foreach ( array( 'subscriber', 'editor' ) as $role ) {
			$this->become( $role );
			$this->assertFalse( current_user_can( $type->cap->edit_posts ), $role );
			$this->assertFalse( current_user_can( 'read_post', $id ), $role );
			$this->assertFalse( current_user_can( 'delete_post', $id ), $role );
		}
		$this->become( 'administrator' );
		$this->assertTrue( current_user_can( $type->cap->edit_posts ) );
		$this->assertTrue( current_user_can( 'delete_post', $id ) );
		$this->assertFalse( current_user_can( 'edit_post', $id ) );
		$this->assertFalse( current_user_can( $type->cap->create_posts ) );
	}

	/**
	 * The admin list shows the record escaped.
	 */
	public function test_the_admin_list_shows_the_record_escaped(): void {
		$id = $this->plugin->repository()->save( new Inquiry( 'A <b> & B', 'ines@example.com', null, 'other', "one\ntwo <i>", null, null, true, null ) );

		$columns = apply_filters( 'manage_fixwell_inquiry_posts_columns', array( 'cb' => '', 'title' => 'Title', 'date' => 'Date' ) ); // phpcs:ignore
		$this->assertArrayHasKey( 'fixwell_message', $columns );
		$this->assertSame( 'date', array_key_last( $columns ) );

		ob_start();
		do_action( 'manage_fixwell_inquiry_posts_custom_column', 'fixwell_message', $id );
		do_action( 'manage_fixwell_inquiry_posts_custom_column', 'fixwell_name', $id );
		$cells = ob_get_clean();
		$this->assertSame( "one<br />\ntwo &lt;i&gt;A &lt;b&gt; &amp; B", $cells );
		$this->assertArrayNotHasKey( 'edit', apply_filters( 'bulk_actions-edit-fixwell_inquiry', array( 'edit' => 'Edit', 'trash' => 'Trash' ) ) ); // phpcs:ignore
		$this->assertSame( array( 'trash' => 't' ), apply_filters( 'post_row_actions', array( 'edit' => 'e', 'inline hide-if-no-js' => 'q', 'trash' => 't' ), get_post( $id ) ) ); // phpcs:ignore
	}

	/**
	 * Others cannot open the settings page.
	 */
	public function test_others_cannot_open_the_settings_page(): void {
		$this->become( 'editor' );

		$this->expectException( WPDieException::class );
		$this->page();
	}

	/**
	 * The page shows the state but never the secret.
	 */
	public function test_the_page_shows_the_state_but_never_the_secret(): void {
		require_once ABSPATH . 'wp-admin/includes/template.php';
		$this->configure( 'https://user:password-not-real@receiver.example.com/hook?token=abc', 'test-secret-recognisable-4711' );
		$this->plugin->run_log()->add( 'name=I*** <x>', '202 Accepted', 12, true, $this->clock->now() );
		$this->become( 'administrator' );

		$html = $this->page();

		$this->assertStringContainsString( 'configured (receiver.example.com)', $html );
		$this->assertStringContainsString( 'name=I*** &lt;x&gt;', $html );
		$this->assertStringContainsString( '5 per visitor and hour, 200 per day', $html );
		$this->assertStringContainsString( 'fixwell/v1/runs', $html );
		$this->assertStringContainsString( 'value="fixwell_test_event"', $html );
		foreach ( array( 'test-secret-recognisable', 'password-not-real', 'token=abc', (string) strlen( 'test-secret-recognisable-4711' ) . ' char' ) as $hidden ) {
			$this->assertStringNotContainsString( $hidden, $html );
		}
	}

	/**
	 * The page shows the limits in force.
	 */
	public function test_the_page_shows_limits_set_by_the_environment(): void {
		require_once ABSPATH . 'wp-admin/includes/template.php';
		putenv( 'FIXWELL_LIMIT_PER_CLIENT_PER_HOUR=10000' );
		putenv( 'FIXWELL_LIMIT_PER_SITE_PER_DAY=nonsense' );
		$this->become( 'administrator' );

		$this->assertStringContainsString( '10000 per visitor and hour, 200 per day', $this->page() );
	}

	/**
	 * The page says when nothing is configured.
	 */
	public function test_the_page_says_when_nothing_is_configured(): void {
		require_once ABSPATH . 'wp-admin/includes/template.php';
		$this->configure( null, null );
		$this->become( 'administrator' );

		$this->assertSame( 2, preg_match_all( '~<td>\s*not configured\s*</td>~', $this->page() ) );
	}

	/**
	 * Saving needs manage options and the notice is cleaned and capped.
	 */
	public function test_saving_needs_manage_options_and_the_notice_is_cleaned_and_capped(): void {
		$this->plugin->settings_page()->register_settings();
		$this->assertArrayHasKey( SettingsPage::OPTION, get_registered_settings() );
		$this->assertStringContainsString( 'real personal data', SettingsPage::notice() );

		update_option( SettingsPage::OPTION, array( 'notice' => " <b>Bold</b>\nnotice " . str_repeat( 'é', 300 ), 'other' => 'x' ) ); // phpcs:ignore
		$saved = get_option( SettingsPage::OPTION );
		$this->assertSame( array( 'notice' ), array_keys( $saved ) );
		$this->assertStringStartsWith( 'Bold notice é', $saved['notice'] );
		$this->assertSame( 200, mb_strlen( $saved['notice'] ) );
		$this->assertStringContainsString( 'Bold notice é', do_shortcode( '[fixwell_contact_form]' ) );

		update_option( SettingsPage::OPTION, array( 'notice' => '   ' ) );
		$this->assertStringContainsString( 'real personal data', SettingsPage::notice() );
	}

	/**
	 * The options screen (options.php) saves a group only for a user with the group's capability, which is
	 * `manage_options` unless filtered; the REST settings route does not know this setting.
	 *
	 * @param string $role    Role.
	 * @param bool   $allowed Whether it may save.
	 * @dataProvider savers
	 */
	public function test_who_may_save_the_setting( string $role, bool $allowed ): void {
		global $new_allowed_options, $submenu;
		require_once ABSPATH . 'wp-admin/includes/plugin.php';
		$this->plugin->settings_page()->register_settings();
		$this->become( $role );
		// The two steps options.php takes before it writes anything.
		$this->assertContains( SettingsPage::OPTION, $new_allowed_options['fixwell_connect'] );
		$capability = apply_filters( 'option_page_capability_fixwell_connect', 'manage_options' ); // phpcs:ignore
		$this->assertSame( $allowed, current_user_can( $capability ) );

		// The page that holds the form is in the menu only for the same users.
		$submenu = array(); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
		$this->plugin->settings_page()->add_page();
		$this->assertSame( $allowed, in_array( 'fixwell-connect', array_column( $submenu['options-general.php'] ?? array(), 2 ), true ) );

		$GLOBALS['wp_rest_server'] = null;
		$request                   = new WP_REST_Request( 'POST', '/wp/v2/settings' );
		$request->set_param( SettingsPage::OPTION, array( 'notice' => 'Changed over REST' ) );
		rest_get_server()->dispatch( $request );
		$GLOBALS['wp_rest_server'] = null;
		$this->assertStringNotContainsString( 'Changed over REST', SettingsPage::notice() );
	}

	/**
	 * Roles.
	 */
	public static function savers(): array {
		return array(
			'subscriber'    => array( 'subscriber', false ),
			'editor'        => array( 'editor', false ),
			'administrator' => array( 'administrator', true ),
		);
	}

	/**
	 * A test event that cannot be stored is a notice, not a crash.
	 */
	public function test_a_test_event_that_cannot_be_stored_is_reported(): void {
		require_once ABSPATH . 'wp-admin/includes/template.php';
		add_filter( 'wp_insert_post_empty_content', '__return_true' );
		$this->become( 'administrator' );
		$_REQUEST['_wpnonce'] = wp_create_nonce( 'fixwell_test_event' );

		$target = $this->plugin->settings_page()->send_test_event();

		$this->assertSame( admin_url( 'options-general.php?page=fixwell-connect&fixwell_test=failed' ), $target );
		$this->assertSame( array(), $this->requests );

		$_GET = array( 'fixwell_test' => 'failed' );
		$html = $this->page();
		$_GET = array();
		$this->assertStringContainsString( 'notice-error', $html );
		$this->assertStringContainsString( 'The test event could not be stored, so nothing was sent.', $html );
		$this->assertStringNotContainsString( 'RuntimeException', $html );
		$this->assertStringNotContainsString( 'handed to delivery', $html );
	}

	/**
	 * The test event needs the capability.
	 */
	public function test_the_test_event_needs_the_capability(): void {
		$this->become( 'editor' );
		$_REQUEST['_wpnonce'] = wp_create_nonce( 'fixwell_test_event' );

		try {
			$this->plugin->settings_page()->send_test_event();
			$this->fail( 'Sent.' );
		} catch ( WPDieException $exception ) {
			$this->assertSame( 403, $exception->getCode() );
		}
		$this->assertSame( array(), $this->stored() );
		$this->assertSame( array(), $this->requests );
	}

	/**
	 * The test event needs the nonce.
	 */
	public function test_the_test_event_needs_the_nonce(): void {
		$this->become( 'administrator' );
		$_REQUEST['_wpnonce'] = 'wrong';

		try {
			$this->plugin->settings_page()->send_test_event();
			$this->fail( 'Sent.' );
		} catch ( WPDieException $exception ) {
			$this->assertSame( array(), $this->requests );
		}
		$this->assertSame( array(), $this->stored() );
	}

	/**
	 * The test event goes through the real pipeline.
	 */
	public function test_the_test_event_goes_through_the_real_pipeline(): void {
		$this->become( 'administrator' );
		$_REQUEST['_wpnonce'] = wp_create_nonce( 'fixwell_test_event' );

		$target = $this->plugin->settings_page()->send_test_event();

		$this->assertSame( admin_url( 'options-general.php?page=fixwell-connect&fixwell_test=sent' ), $target );
		$this->assertCount( 1, $this->stored() );
		$this->assertStringContainsString( '"email":"test@example.com"', $this->requests[0]['args']['body'] );
		$this->assertSame( 'ok', $this->plugin->run_log()->all()[0]['result'] );
		$this->assertNotFalse( has_action( 'admin_post_fixwell_test_event' ) );
		$this->assertFalse( has_action( 'admin_post_nopriv_fixwell_test_event' ) );
	}
}
