<?php
/**
 * ContactForm tests.
 *
 * @package Fixwell\Connect
 */

declare(strict_types=1);

namespace Fixwell\Connect\Tests\Integration;

use DOMDocument;
use DOMXPath;

/**
 * The markup of the shortcode.
 */
final class ContactFormTest extends IntegrationTestCase {

	private const EVIL = '"><script>alert(1)</script>[fixwell_contact_form]';

	/**
	 * Shortcodes before the test.
	 *
	 * @var array<string, callable>
	 */
	private array $shortcodes = array();

	/**
	 * Set up.
	 */
	public function set_up(): void {
		parent::set_up();
		$_GET = array();
		wp_dequeue_style( 'fixwell-connect-contact-form' );
		// The shortcode of the instance with the test's clock.
		$this->shortcodes = $GLOBALS['shortcode_tags'];
		$this->plugin->register_content();
	}

	/**
	 * Gives the plugin its own shortcode back.
	 */
	public function tear_down(): void {
		$GLOBALS['shortcode_tags'] = $this->shortcodes; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
		parent::tear_down();
	}

	/**
	 * Render.
	 */
	private function render(): string {
		return do_shortcode( '[fixwell_contact_form]' );
	}

	/**
	 * Xpath.
	 *
	 * @param string $html Html.
	 */
	private function xpath( string $html ): DOMXPath {
		$document = new DOMDocument();
		libxml_use_internal_errors( true );
		$document->loadHTML( '<?xml encoding="utf-8"?>' . $html );
		libxml_clear_errors();

		return new DOMXPath( $document );
	}

	/**
	 * Every control has a label and says whether it is required.
	 */
	public function test_every_control_has_a_label_and_says_whether_it_is_required(): void {
		$xpath    = $this->xpath( $this->render() );
		$controls = $xpath->query( '//form//*[self::input or self::select or self::textarea][not(@type="hidden")]' );

		$this->assertSame( 9, $controls->length );
		foreach ( $controls as $control ) {
			$id = $control->getAttribute( 'id' );
			$this->assertSame( 1, $xpath->query( "//label[@for='$id']" )->length, $id );
			if ( 'fixwell-website' === $id ) {
				continue;
			}
			$required = in_array( $control->getAttribute( 'name' ), array( 'name', 'email', 'service', 'message', 'consent' ), true );
			$this->assertSame( $required, $control->hasAttribute( 'required' ), $id );
			$this->assertStringContainsString( $required ? '(required)' : '(optional)', $xpath->query( "//label[@for='$id']" )->item( 0 )->textContent, $id );
		}
	}

	/**
	 * Fields types and hints.
	 */
	public function test_fields_types_and_hints(): void {
		$xpath = $this->xpath( $this->render() );
		$of    = fn( string $name, string $attribute ): string => $xpath->query( "//*[@name='$name']" )->item( 0 )->getAttribute( $attribute );

		$this->assertSame( 'email', $of( 'email', 'type' ) );
		$this->assertSame( 'tel', $of( 'phone', 'type' ) );
		$this->assertSame( 'date', $of( 'preferred_date', 'type' ) );
		$this->assertSame( $this->clock->now()->format( 'Y-m-d' ), $of( 'preferred_date', 'min' ) );
		$this->assertSame( $this->clock->now()->modify( '+1 year' )->format( 'Y-m-d' ), $of( 'preferred_date', 'max' ) );
		$this->assertSame( '2000', $of( 'message', 'maxlength' ) );
		$this->assertSame( 'yes', $of( 'consent', 'value' ) );
		foreach ( array(
			'name'     => 'name',
			'email'    => 'email',
			'phone'    => 'tel',
			'postcode' => 'postal-code',
		) as $name => $hint ) {
			$this->assertSame( $hint, $of( $name, 'autocomplete' ) );
		}

		$options = array();
		foreach ( $xpath->query( '//select[@name="service"]/option' ) as $option ) {
			$options[] = $option->getAttribute( 'value' );
		}
		$this->assertSame( array( '', 'plumbing', 'electrical', 'cleaning', 'appliance-repair', 'other' ), $options );
	}

	/**
	 * The form posts to admin post with nonce token and page.
	 */
	public function test_the_form_posts_to_admin_post_with_nonce_token_and_page(): void {
		$page = self::factory()->post->create(
			array(
				'post_type'    => 'page',
				'post_content' => '[fixwell_contact_form]',
			)
		);
		$this->go_to( get_permalink( $page ) );
		$xpath = $this->xpath( $this->render() );
		$value = fn( string $name ): string => $xpath->query( "//input[@name='$name']" )->item( 0 )->getAttribute( 'value' );

		$form = $xpath->query( '//form' )->item( 0 );
		$this->assertSame( 'post', $form->getAttribute( 'method' ) );
		$this->assertSame( admin_url( 'admin-post.php' ), $form->getAttribute( 'action' ) );
		$this->assertSame( 'fx-form', $form->getAttribute( 'class' ) );
		$this->assertSame( 'fixwell_inquiry', $value( 'action' ) );
		$this->assertNotFalse( wp_verify_nonce( $value( 'fixwell_nonce' ), 'fixwell_inquiry' ) );
		$this->assertSame( 0, $this->plugin->contact_form()->token_age( $value( 'fixwell_rendered' ) ) );
		$this->assertSame( get_permalink( $page ), $value( 'page_url' ) );
		$this->assertStringContainsString( 'This is a demo site. Please do not enter real personal data.', $form->textContent );
		$this->assertTrue( wp_style_is( 'fixwell-connect-contact-form' ) );
		$this->assertSame( FIXWELL_CONNECT_VERSION, wp_styles()->registered['fixwell-connect-contact-form']->ver );
	}

	/**
	 * The honeypot is hidden from people and assistive technology.
	 */
	public function test_the_honeypot_is_hidden_from_people_and_assistive_technology(): void {
		$xpath = $this->xpath( $this->render() );
		$field = $xpath->query( '//input[@name="fixwell_website"]' )->item( 0 );

		$this->assertSame( 'text', $field->getAttribute( 'type' ) );
		$this->assertSame( '-1', $field->getAttribute( 'tabindex' ) );
		$this->assertSame( 'off', $field->getAttribute( 'autocomplete' ) );
		$this->assertSame( 'true', $field->parentNode->getAttribute( 'aria-hidden' ) );
		$this->assertSame( 'fx-form__trap', $field->parentNode->getAttribute( 'class' ) );
		$css = file_get_contents( FIXWELL_CONNECT_DIR . '/assets/css/contact-form.css' );
		$this->assertMatchesRegularExpression( '/\.fx-form__trap \{[^}]*left: -10000px/', $css );
	}

	/**
	 * What was typed comes back escaped with errors at the fields.
	 */
	public function test_what_was_typed_comes_back_escaped_with_errors_at_the_fields(): void {
		$url = $this->submit(
			$this->post(
				array(
					'name'           => self::EVIL,
					'email'          => self::EVIL,
					'phone'          => self::EVIL . str_repeat( 'x', 50 ),
					'service'        => self::EVIL,
					'preferred_date' => self::EVIL,
					'postcode'       => self::EVIL,
					'message'        => '</textarea>' . self::EVIL . str_repeat( 'x', 2000 ),
					'consent'        => self::EVIL,
					'page_url'       => self::EVIL,
				)
			)
		);
		parse_str( (string) wp_parse_url( $url, PHP_URL_QUERY ), $_GET );

		$html = $this->render();

		$this->assertStringNotContainsString( '<script', $html );
		$this->assertStringContainsString( '&quot;&gt;&lt;script&gt;', $html );
		$this->assertStringContainsString( '&lt;/textarea&gt;', $html );
		$this->assertStringNotContainsString( '[fixwell_contact_form]', $html );

		$xpath = $this->xpath( $html );
		$this->assertSame( 1, $xpath->query( '//form' )->length );
		// The value reaches the input whole, as one attribute value.
		$this->assertSame( self::EVIL, $xpath->query( '//input[@name="email"]' )->item( 0 )->getAttribute( 'value' ) );
		$this->assertSame( 1, $xpath->query( '//*[@role="alert"]' )->length );
		foreach ( array( 'email', 'phone', 'service', 'preferred_date', 'message', 'consent' ) as $field ) {
			$control = $xpath->query( "//*[@name='$field']" )->item( 0 );
			$this->assertSame( 'true', $control->getAttribute( 'aria-invalid' ), $field );
			$this->assertSame( "fixwell-$field-error", $control->getAttribute( 'aria-describedby' ), $field );
			$this->assertSame( 1, $xpath->query( "//*[@id='fixwell-$field-error']" )->length, $field );
			$this->assertSame( 1, $xpath->query( "//*[@role='alert']//a[@href='#fixwell-$field']" )->length, $field );
		}
	}

	/**
	 * Typed values are shown again.
	 */
	public function test_typed_values_are_shown_again(): void {
		$url = $this->submit( $this->post( array( 'email' => 'nope' ) ) );
		parse_str( (string) wp_parse_url( $url, PHP_URL_QUERY ), $_GET );
		$xpath = $this->xpath( $this->render() );

		$this->assertSame( 'Ines Demarest', $xpath->query( '//input[@name="name"]' )->item( 0 )->getAttribute( 'value' ) );
		$this->assertSame( 'The "kitchen" tap drips \\ all night.', $xpath->query( '//textarea' )->item( 0 )->textContent );
		$this->assertSame( 'plumbing', $xpath->query( '//option[@selected]' )->item( 0 )->getAttribute( 'value' ) );
		$this->assertSame( 1, $xpath->query( '//input[@name="consent"][@checked]' )->length );
	}

	/**
	 * Success is a status with an empty form.
	 */
	public function test_success_is_a_status_with_an_empty_form(): void {
		$_GET  = array( 'fixwell_inquiry' => 'sent' );
		$xpath = $this->xpath( $this->render() );

		$this->assertStringContainsString( 'received', $xpath->query( '//*[@role="status"]' )->item( 0 )->textContent );
		$this->assertSame( '', $xpath->query( '//input[@name="name"]' )->item( 0 )->getAttribute( 'value' ) );
	}

	/**
	 * The redirect's fragment lands on the message, which can take focus.
	 *
	 * @param string $result Result.
	 * @param string $role   Role of the message.
	 * @dataProvider results
	 */
	public function test_the_message_is_the_focusable_target_of_the_redirect( string $result, string $role ): void {
		$_GET    = array( 'fixwell_inquiry' => $result );
		$xpath   = $this->xpath( $this->render() );
		$message = $xpath->query( '//*[@id="fixwell-result"]' );

		$this->assertSame( 1, $message->length );
		$this->assertSame( '-1', $message->item( 0 )->getAttribute( 'tabindex' ) );
		$this->assertSame( $role, $message->item( 0 )->getAttribute( 'role' ) );
	}

	/**
	 * Results and their roles.
	 */
	public static function results(): array {
		return array(
			array( 'sent', 'status' ),
			array( 'invalid', 'alert' ),
			array( 'error', 'alert' ),
			array( 'client_limit', 'alert' ),
			array( 'site_limit', 'alert' ),
		);
	}

	/**
	 * The summary names each field as its label does.
	 */
	public function test_the_error_summary_uses_the_field_labels(): void {
		$url = $this->submit(
			$this->post(
				array(
					'name'    => '',
					'message' => '',
					'consent' => '',
				)
			)
		);
		parse_str( (string) wp_parse_url( $url, PHP_URL_QUERY ), $_GET );
		$xpath = $this->xpath( $this->render() );
		$lines = array();
		foreach ( $xpath->query( '//*[@role="alert"]//a' ) as $link ) {
			$lines[] = $link->textContent;
		}

		$this->assertSame(
			array(
				'Name: this field is required.',
				'How can we help?: this field is required.',
				'I agree that my request is stored and sent to the company\'s systems: this field is required.',
			),
			$lines
		);
	}

	/**
	 * Limits are announced.
	 *
	 * @param string $result Result.
	 * @dataProvider limits
	 */
	public function test_limits_are_announced( string $result ): void {
		$_GET = array( 'fixwell_inquiry' => $result );

		$this->assertStringContainsString( 'demo limit', $this->xpath( $this->render() )->query( '//*[@role="alert"]' )->item( 0 )->textContent );
	}

	/**
	 * Limits.
	 */
	public static function limits(): array {
		return array( array( 'client_limit' ), array( 'site_limit' ) );
	}

	/**
	 * An unknown result or token shows nothing of it.
	 */
	public function test_an_unknown_result_or_token_shows_nothing_of_it(): void {
		$_GET = array( 'fixwell_inquiry' => '<b>x</b>' );
		$this->assertSame( 0, $this->xpath( $this->render() )->query( '//*[@role="alert" or @role="status"]' )->length );

		$_GET = array(
			'fixwell_inquiry' => array( 'x' ),
			'fixwell_form'    => '1-' . str_repeat( 'a', 32 ),
		);
		$this->assertStringContainsString( 'name="name"', $this->render() );
	}

	/**
	 * Refused submissions take a bounded number of rows.
	 */
	public function test_refused_submissions_take_a_bounded_number_of_rows(): void {
		global $wpdb;
		for ( $i = 0; $i < 300; $i++ ) {
			$this->plugin->contact_form()->remember( array( 'name' => "n$i" ), array( 'email' => 'required' ) );
		}

		$rows = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->options} WHERE option_name LIKE '\\_transient\\_fixwell\\_form\\_%'" );
		$this->assertLessThanOrEqual( 100, $rows );
	}

	/**
	 * A page that shows a visitor what they typed must not be kept by anyone.
	 *
	 * @param array<string, string> $query Query of the request.
	 * @dataProvider feedback_queries
	 */
	public function test_a_page_with_feedback_is_not_cached( array $query ): void {
		$_GET = $query;

		$headers = apply_filters( 'wp_headers', array( 'Content-Type' => 'text/html' ), $GLOBALS['wp'] );

		$this->assertStringContainsString( 'no-store', $headers['Cache-Control'] ?? '' );
		$this->assertSame( 'text/html', $headers['Content-Type'] );
	}

	/**
	 * Addresses a submission redirects to.
	 */
	public static function feedback_queries(): array {
		return array(
			'result'           => array( array( 'fixwell_inquiry' => 'sent' ) ),
			'token'            => array( array( 'fixwell_form' => '1-' . str_repeat( 'a', 32 ) ) ),
			'result and token' => array(
				array(
					'fixwell_inquiry' => 'invalid',
					'fixwell_form'    => '1-' . str_repeat( 'a', 32 ),
				),
			),
		);
	}

	/**
	 * An ordinary view keeps its headers.
	 */
	public function test_an_ordinary_view_keeps_its_headers(): void {
		$_GET = array( 'page_id' => '7' );

		$headers = apply_filters( 'wp_headers', array( 'Content-Type' => 'text/html' ), $GLOBALS['wp'] );

		// Other code adds headers of its own here; none of them is about caching.
		foreach ( array( 'Cache-Control', 'Expires', 'Last-Modified' ) as $name ) {
			$this->assertArrayNotHasKey( $name, $headers );
		}
	}
}
