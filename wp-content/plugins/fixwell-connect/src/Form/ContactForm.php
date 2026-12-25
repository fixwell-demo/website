<?php
/**
 * Contact form.
 *
 * @package Fixwell\Connect
 */

declare(strict_types=1);

namespace Fixwell\Connect\Form;

use Fixwell\Connect\Inquiry\InquiryValidator;
use Fixwell\Connect\Settings\SettingsPage;
use Fixwell\Connect\Support\Clock;

/**
 * The `[fixwell_contact_form]` shortcode: a plain HTML form that works without JavaScript, the
 * token that says when it was rendered, and what a refused submission gets back.
 */
final class ContactForm {

	public const SHORTCODE = 'fixwell_contact_form';

	/** Name of the admin-post action and of the nonce action. */
	public const ACTION = 'fixwell_inquiry';

	public const NONCE_FIELD = 'fixwell_nonce';
	public const TOKEN_FIELD = 'fixwell_rendered';

	/** A field no person sees; a bot that fills every field fills it. */
	public const HONEYPOT_FIELD = 'fixwell_website';

	/** A person needs at least this long to fill the form; a quicker first submission is a bot's. */
	public const MIN_AGE = 3;

	/** Marks, among the errors of a refused submission, a form that was sent too late. */
	public const EXPIRED = 'form';

	private const FIELDS = array( 'name', 'email', 'phone', 'service', 'preferred_date', 'postcode', 'message', 'consent' );

	/** Feedback kept at once. A fixed number of slots, so refused submissions cannot fill the database. */
	private const SLOTS = 100;

	private const FEEDBACK_TTL = 300;

	/** Longest value given back to the form. */
	private const FEEDBACK_LENGTH = 2500;

	/**
	 * Takes the time.
	 *
	 * @param Clock $clock Time.
	 */
	public function __construct( private readonly Clock $clock ) {}

	/**
	 * A token that holds the render time, signed so that it cannot be made up.
	 *
	 * @param int $time Unix seconds.
	 */
	public function render_token( int $time ): string {
		return $time . '.' . hash_hmac( 'sha256', 'fixwell_rendered|' . $time, wp_salt( 'nonce' ) );
	}

	/**
	 * Seconds since the form of this token was rendered, or null for a token that is not ours.
	 *
	 * @param string $token Token.
	 */
	public function token_age( string $token ): ?int {
		$time = (int) strtok( $token, '.' );

		return $time > 0 && hash_equals( $this->render_token( $time ), $token )
			? $this->clock->now()->getTimestamp() - $time
			: null;
	}

	/**
	 * Keeps what was submitted for a few minutes and returns the token that fetches it.
	 *
	 * @param array<mixed>          $raw    Submitted fields, unslashed.
	 * @param array<string, string> $errors Field to error code.
	 */
	public function remember( array $raw, array $errors ): string {
		$values = array();
		foreach ( self::FIELDS as $field ) {
			$value            = $raw[ $field ] ?? '';
			$values[ $field ] = is_string( $value ) ? mb_substr( wp_check_invalid_utf8( $value ), 0, self::FEEDBACK_LENGTH, 'UTF-8' ) : '';
		}

		$slot   = random_int( 0, self::SLOTS - 1 );
		$secret = bin2hex( random_bytes( 16 ) );
		set_transient(
			'fixwell_form_' . $slot,
			array(
				'secret' => $secret,
				'values' => $values,
				'errors' => $errors,
			),
			self::FEEDBACK_TTL
		);

		return $slot . '-' . $secret;
	}

	/**
	 * The feedback of a token, or null when it is unknown or gone.
	 *
	 * @param string $token Token from remember().
	 * @return array{values: array<string, string>, errors: array<string, string>}|null
	 */
	public function recall( string $token ): ?array {
		if ( 1 !== preg_match( '/^(\d{1,3})-([0-9a-f]{32})$/D', $token, $match ) ) {
			return null;
		}

		$feedback = get_transient( 'fixwell_form_' . (int) $match[1] );
		if ( ! is_array( $feedback ) || ! hash_equals( (string) $feedback['secret'], $match[2] ) ) {
			return null;
		}

		return array(
			'values' => $feedback['values'],
			'errors' => $feedback['errors'],
		);
	}

	/**
	 * A page asked for with a result or a feedback token can show what the visitor typed, so no
	 * browser or cache may keep it. Every other page keeps its headers.
	 *
	 * @param array<string, string|false> $headers Response headers, as the `wp_headers` filter has them.
	 * @return array<string, string|false>
	 */
	public function headers( array $headers ): array {
		// Only the presence of the parameters matters; nothing is read from them.
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		return isset( $_GET['fixwell_inquiry'] ) || isset( $_GET['fixwell_form'] )
			? array_merge( $headers, wp_get_nocache_headers() )
			: $headers;
	}

	/**
	 * The shortcode.
	 */
	public function render(): string {
		wp_enqueue_style(
			'fixwell-connect-contact-form',
			plugins_url( 'assets/css/contact-form.css', FIXWELL_CONNECT_FILE ),
			array(),
			FIXWELL_CONNECT_VERSION
		);

		// Both only choose which message is shown; neither changes anything.
		// phpcs:disable WordPress.Security.NonceVerification.Recommended
		$result = isset( $_GET['fixwell_inquiry'] ) && is_string( $_GET['fixwell_inquiry'] ) ? sanitize_key( $_GET['fixwell_inquiry'] ) : '';
		$token  = isset( $_GET['fixwell_form'] ) && is_string( $_GET['fixwell_form'] ) ? sanitize_key( $_GET['fixwell_form'] ) : '';
		// phpcs:enable WordPress.Security.NonceVerification.Recommended

		$feedback = 'invalid' === $result || 'error' === $result ? $this->recall( $token ) : null;
		$values   = $feedback['values'] ?? array();
		$errors   = $feedback['errors'] ?? array();
		// Feedback exists only for a submission that was old enough, so its sender may answer at
		// once; otherwise a quick correction would be taken for a bot and dropped.
		$rendered = $this->clock->now()->getTimestamp() - ( null === $feedback ? 0 : self::MIN_AGE );

		ob_start();
		?>
		<div class="fx-form-wrap" id="fixwell-form">
			<?php $this->status( $result, $errors ); ?>
			<form class="fx-form" method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<input type="hidden" name="action" value="<?php echo esc_attr( self::ACTION ); ?>">
				<?php wp_nonce_field( self::ACTION, self::NONCE_FIELD, false ); ?>
				<input type="hidden" name="<?php echo esc_attr( self::TOKEN_FIELD ); ?>" value="<?php echo esc_attr( $this->render_token( $rendered ) ); ?>">
				<input type="hidden" name="page_url" value="<?php echo esc_url( $this->current_page() ); ?>">
				<div class="fx-form__trap" aria-hidden="true">
					<label for="fixwell-website"><?php esc_html_e( 'Leave this field empty', 'fixwell-connect' ); ?></label>
					<input type="text" id="fixwell-website" name="<?php echo esc_attr( self::HONEYPOT_FIELD ); ?>" value="" tabindex="-1" autocomplete="off">
				</div>
				<?php
				$labels = $this->labels();
				$this->input( 'name', $labels['name'], 'text', true, $values, $errors, array( 'autocomplete' => 'name' ) );
				$this->input( 'email', $labels['email'], 'email', true, $values, $errors, array( 'autocomplete' => 'email' ) );
				$this->input( 'phone', $labels['phone'], 'tel', false, $values, $errors, array( 'autocomplete' => 'tel' ) );
				$this->service( $values, $errors );
				$today = $this->clock->now()->setTimezone( wp_timezone() );
				$this->input(
					'preferred_date',
					$labels['preferred_date'],
					'date',
					false,
					$values,
					$errors,
					array(
						'min' => $today->format( 'Y-m-d' ),
						'max' => $today->modify( '+1 year' )->format( 'Y-m-d' ),
					)
				);
				$this->input( 'postcode', $labels['postcode'], 'text', false, $values, $errors, array( 'autocomplete' => 'postal-code' ) );
				$this->message( $values, $errors );
				$this->consent( $values, $errors );
				?>
				<button type="submit" class="fx-button fx-form__submit"><?php esc_html_e( 'Send request', 'fixwell-connect' ); ?></button>
				<p class="fx-form__notice"><?php echo $this->text( SettingsPage::notice() ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?></p>
			</form>
		</div>
		<?php

		return (string) ob_get_clean();
	}

	/**
	 * The message about the last submission.
	 *
	 * @param string                $result Result code from the address.
	 * @param array<string, string> $errors Field to error code.
	 */
	private function status( string $result, array $errors ): void {
		$messages = array(
			'sent'         => __( 'Thank you. Your request has been received.', 'fixwell-connect' ),
			'invalid'      => __( 'Your request was not sent. Please check the form and try again.', 'fixwell-connect' ),
			'client_limit' => __( 'The demo limit for your connection is reached. Please try again in an hour.', 'fixwell-connect' ),
			'site_limit'   => __( 'The demo limit for today is reached. Please try again tomorrow.', 'fixwell-connect' ),
			'error'        => __( 'Your request could not be sent. Please reload the page and try again.', 'fixwell-connect' ),
		);
		if ( ! isset( $messages[ $result ] ) ) {
			return;
		}

		$ok      = 'sent' === $result;
		$message = isset( $errors[ self::EXPIRED ] )
			? __( 'Your form expired before it was sent. Please check it and send it again.', 'fixwell-connect' )
			: $messages[ $result ];
		// Only the errors of fields are listed.
		$errors = array_intersect_key( $errors, array_flip( self::FIELDS ) );
		?>
		<div class="fx-form__status fx-form__status--<?php echo $ok ? 'ok' : 'error'; ?>" role="<?php echo $ok ? 'status' : 'alert'; ?>" id="fixwell-result" tabindex="-1">
			<p><?php echo esc_html( $message ); ?></p>
			<?php if ( array() !== $errors ) : ?>
				<ul>
					<?php foreach ( $errors as $field => $code ) : ?>
						<li><a href="#fixwell-<?php echo esc_attr( $field ); ?>"><?php echo esc_html( $this->error_text( $field, $code ) ); ?></a></li>
					<?php endforeach; ?>
				</ul>
			<?php endif; ?>
		</div>
		<?php
	}

	/**
	 * One input with its label and error.
	 *
	 * @param string                $field      Field.
	 * @param string                $label      Label.
	 * @param string                $type       Input type.
	 * @param bool                  $required   Whether it must be filled.
	 * @param array<string, string> $values     Submitted values.
	 * @param array<string, string> $errors     Field to error code.
	 * @param array<string, string> $attributes Further attributes.
	 */
	private function input( string $field, string $label, string $type, bool $required, array $values, array $errors, array $attributes ): void {
		$this->open( $field, $label, $required );
		if ( isset( InquiryValidator::MAX_LENGTHS[ $field ] ) ) {
			$attributes['maxlength'] = (string) InquiryValidator::MAX_LENGTHS[ $field ];
		}
		?>
		<input type="<?php echo esc_attr( $type ); ?>" value="<?php echo $this->text( $values[ $field ] ?? '' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>"
			<?php $this->common( $field, $required, $errors, $attributes ); ?>>
		<?php
		$this->close( $field, $errors );
	}

	/**
	 * The service list.
	 *
	 * @param array<string, string> $values Submitted values.
	 * @param array<string, string> $errors Field to error code.
	 */
	private function service( array $values, array $errors ): void {
		$labels = array(
			'plumbing'         => __( 'Plumbing', 'fixwell-connect' ),
			'electrical'       => __( 'Electrical', 'fixwell-connect' ),
			'cleaning'         => __( 'Cleaning', 'fixwell-connect' ),
			'appliance-repair' => __( 'Appliance repair', 'fixwell-connect' ),
			'other'            => __( 'Something else', 'fixwell-connect' ),
		);

		$this->open( 'service', $this->labels()['service'], true );
		?>
		<select <?php $this->common( 'service', true, $errors, array() ); ?>>
			<option value=""><?php esc_html_e( 'Choose a service', 'fixwell-connect' ); ?></option>
			<?php foreach ( InquiryValidator::SERVICES as $service ) : ?>
				<option value="<?php echo esc_attr( $service ); ?>"<?php selected( $values['service'] ?? '', $service ); ?>><?php echo esc_html( $labels[ $service ] ); ?></option>
			<?php endforeach; ?>
		</select>
		<?php
		$this->close( 'service', $errors );
	}

	/**
	 * The message box.
	 *
	 * @param array<string, string> $values Submitted values.
	 * @param array<string, string> $errors Field to error code.
	 */
	private function message( array $values, array $errors ): void {
		$this->open( 'message', $this->labels()['message'], true );
		?>
		<textarea rows="5" <?php $this->common( 'message', true, $errors, array( 'maxlength' => (string) InquiryValidator::MAX_LENGTHS['message'] ) ); ?>><?php echo $this->text( $values['message'] ?? '' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?></textarea>
		<?php
		$this->close( 'message', $errors );
	}

	/**
	 * The consent box.
	 *
	 * @param array<string, string> $values Submitted values.
	 * @param array<string, string> $errors Field to error code.
	 */
	private function consent( array $values, array $errors ): void {
		?>
		<div class="fx-form__field fx-form__field--check">
			<input type="checkbox" value="yes"<?php checked( $values['consent'] ?? '', 'yes' ); ?> <?php $this->common( 'consent', true, $errors, array() ); ?>>
			<label for="fixwell-consent">
				<?php echo esc_html( $this->labels()['consent'] ); ?>
				<span class="fx-form__required"><?php esc_html_e( '(required)', 'fixwell-connect' ); ?></span>
			</label>
			<?php $this->error( 'consent', $errors ); ?>
		</div>
		<?php
	}

	/**
	 * Attributes every control has.
	 *
	 * @param string                $field      Field.
	 * @param bool                  $required   Whether it must be filled.
	 * @param array<string, string> $errors     Field to error code.
	 * @param array<string, string> $attributes Further attributes.
	 */
	private function common( string $field, bool $required, array $errors, array $attributes ): void {
		$attributes = array(
			'id'   => 'fixwell-' . $field,
			'name' => $field,
		) + $attributes;
		if ( isset( $errors[ $field ] ) ) {
			$attributes['aria-invalid']     = 'true';
			$attributes['aria-describedby'] = 'fixwell-' . $field . '-error';
		}
		foreach ( $attributes as $name => $value ) {
			printf( ' %s="%s"', esc_attr( $name ), esc_attr( $value ) );
		}
		if ( $required ) {
			echo ' required';
		}
	}

	/**
	 * Start of a field: wrapper and label.
	 *
	 * @param string $field    Field.
	 * @param string $label    Label.
	 * @param bool   $required Whether it must be filled.
	 */
	private function open( string $field, string $label, bool $required ): void {
		?>
		<div class="fx-form__field">
			<label for="fixwell-<?php echo esc_attr( $field ); ?>">
				<?php echo esc_html( $label ); ?>
				<span class="fx-form__required"><?php echo esc_html( $required ? __( '(required)', 'fixwell-connect' ) : __( '(optional)', 'fixwell-connect' ) ); ?></span>
			</label>
		<?php
	}

	/**
	 * End of a field: its error and the wrapper.
	 *
	 * @param string                $field  Field.
	 * @param array<string, string> $errors Field to error code.
	 */
	private function close( string $field, array $errors ): void {
		$this->error( $field, $errors );
		echo '</div>';
	}

	/**
	 * The error next to its field.
	 *
	 * @param string                $field  Field.
	 * @param array<string, string> $errors Field to error code.
	 */
	private function error( string $field, array $errors ): void {
		if ( isset( $errors[ $field ] ) ) {
			printf( '<p class="fx-form__error" id="fixwell-%s-error">%s</p>', esc_attr( $field ), esc_html( $this->error_text( $field, $errors[ $field ] ) ) );
		}
	}

	/**
	 * What to tell about an error.
	 *
	 * @param string $field Field.
	 * @param string $code  Error code of InquiryValidator.
	 */
	private function error_text( string $field, string $code ): string {
		$texts = array(
			'required'      => __( 'this field is required.', 'fixwell-connect' ),
			'too_long'      => __( 'this is too long.', 'fixwell-connect' ),
			'invalid'       => __( 'this value is not accepted.', 'fixwell-connect' ),
			'invalid_email' => __( 'enter an e-mail address like name@example.com.', 'fixwell-connect' ),
			'invalid_date'  => __( 'enter a valid date.', 'fixwell-connect' ),
			'date_in_past'  => __( 'choose today or a later day.', 'fixwell-connect' ),
			'date_too_far'  => __( 'choose a day within a year from today.', 'fixwell-connect' ),
		);

		return sprintf(
			/* translators: 1: label of the form field, 2: what is wrong with it. */
			__( '%1$s: %2$s', 'fixwell-connect' ),
			// The consent label is a sentence; its full stop would stand before the colon.
			rtrim( $this->labels()[ $field ] ?? $field, '.' ),
			$texts[ $code ] ?? $texts['invalid']
		);
	}

	/**
	 * The visible label of every field.
	 *
	 * @return array<string, string>
	 */
	private function labels(): array {
		return array(
			'name'           => __( 'Name', 'fixwell-connect' ),
			'email'          => __( 'E-mail', 'fixwell-connect' ),
			'phone'          => __( 'Phone', 'fixwell-connect' ),
			'service'        => __( 'Service', 'fixwell-connect' ),
			'preferred_date' => __( 'Preferred date', 'fixwell-connect' ),
			'postcode'       => __( 'Postcode', 'fixwell-connect' ),
			'message'        => __( 'How can we help?', 'fixwell-connect' ),
			'consent'        => __( 'I agree that my request is stored and sent to the company\'s systems.', 'fixwell-connect' ),
		);
	}

	/**
	 * Escapes visitor text for an attribute or a text box. The brackets are encoded too: page
	 * content is run through shortcodes again, and a value must not become one. In hex, because
	 * do_shortcode() turns the decimal forms back into brackets.
	 *
	 * @param string $value Text.
	 */
	private function text( string $value ): string {
		return str_replace( array( '[', ']' ), array( '&#x5B;', '&#x5D;' ), htmlspecialchars( $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8' ) );
	}

	/**
	 * Address of the page that shows the form.
	 */
	private function current_page(): string {
		$url = is_singular() ? get_permalink( get_queried_object_id() ) : false;

		return false === $url ? home_url( '/' ) : $url;
	}
}
