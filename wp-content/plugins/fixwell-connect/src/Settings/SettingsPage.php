<?php
/**
 * Settings page.
 *
 * @package Fixwell\Connect
 */

declare(strict_types=1);

namespace Fixwell\Connect\Settings;

use Fixwell\Connect\Config;
use Fixwell\Connect\Inquiry\InquiryRepository;
use Fixwell\Connect\Inquiry\InquiryValidator;
use Fixwell\Connect\Support\Clock;
use Fixwell\Connect\Webhook\Dispatcher;
use Fixwell\Connect\Webhook\RunLog;
use RuntimeException;

/**
 * Settings → Fixwell Connect: what is configured, the last runs, a test event and the one setting,
 * the notice under the form. The secret is never shown; the receiver only by its host.
 */
final class SettingsPage {

	public const OPTION      = 'fixwell_connect_settings';
	public const TEST_ACTION = 'fixwell_test_event';

	private const PAGE          = 'fixwell-connect';
	private const GROUP         = 'fixwell_connect';
	private const NOTICE_LENGTH = 200;

	/**
	 * Takes its collaborators and the limits in force.
	 *
	 * @param Config            $config     Configuration.
	 * @param RunLog            $log        Runs.
	 * @param InquiryRepository $repository Storage.
	 * @param Dispatcher        $dispatcher Delivery.
	 * @param Clock             $clock      Time.
	 * @param int               $per_client Submissions per client and hour.
	 * @param int               $per_site   Submissions per day.
	 */
	public function __construct(
		private readonly Config $config,
		private readonly RunLog $log,
		private readonly InquiryRepository $repository,
		private readonly Dispatcher $dispatcher,
		private readonly Clock $clock,
		private readonly int $per_client,
		private readonly int $per_site
	) {}

	/**
	 * The sentence under the form.
	 */
	public static function notice(): string {
		$settings = get_option( self::OPTION );
		$notice   = is_array( $settings ) ? (string) ( $settings['notice'] ?? '' ) : '';

		return '' === $notice ? self::default_notice() : $notice;
	}

	/**
	 * Adds the menu entry.
	 */
	public function add_page(): void {
		add_options_page( 'Fixwell Connect', 'Fixwell Connect', 'manage_options', self::PAGE, array( $this, 'render' ) );
	}

	/**
	 * Registers the setting.
	 */
	public function register_settings(): void {
		register_setting(
			self::GROUP,
			self::OPTION,
			array(
				'type'              => 'object',
				'sanitize_callback' => array( $this, 'sanitize' ),
				'default'           => array( 'notice' => self::default_notice() ),
				'show_in_rest'      => false,
			)
		);
	}

	/**
	 * One line of plain text, at most 200 characters; the default when empty.
	 *
	 * @param mixed $input Submitted value.
	 * @return array{notice: string}
	 */
	public function sanitize( $input ): array {
		$notice = is_array( $input ) && is_string( $input['notice'] ?? null ) ? sanitize_text_field( $input['notice'] ) : '';
		$notice = mb_substr( $notice, 0, self::NOTICE_LENGTH, 'UTF-8' );

		return array( 'notice' => '' === $notice ? self::default_notice() : $notice );
	}

	/**
	 * The admin-post action of the test button: sends and goes back.
	 */
	public function handle_test_event(): void {
		wp_safe_redirect( $this->send_test_event() );
		exit;
	}

	/**
	 * Sends a fictional inquiry through the real pipeline and returns where to go next.
	 */
	public function send_test_event(): string {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'fixwell-connect' ), 403 );
		}
		check_admin_referer( self::TEST_ACTION );

		$result = ( new InquiryValidator( $this->clock->now()->setTimezone( wp_timezone() ) ) )->validate(
			array(
				'name'    => 'Test Visitor',
				'email'   => 'test@example.com',
				'phone'   => '555-0100',
				'service' => 'other',
				'message' => 'A test event sent from the settings page. It is not a real request.',
				'consent' => 'yes',
			)
		);
		try {
			$this->dispatcher->dispatch( $this->repository->save( $result->inquiry() ) );
			$outcome = 'sent';
		} catch ( RuntimeException $exception ) {
			$outcome = 'failed';
		}

		return add_query_arg(
			array(
				'page'         => self::PAGE,
				'fixwell_test' => $outcome,
			),
			admin_url( 'options-general.php' )
		);
	}

	/**
	 * Prints the page.
	 */
	public function render(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You are not allowed to see this page.', 'fixwell-connect' ), 403 );
		}

		$url  = $this->config->webhook_url();
		$host = null === $url ? '' : (string) wp_parse_url( $url, PHP_URL_HOST );
		?>
		<div class="wrap">
			<h1>Fixwell Connect</h1>
			<?php
			// Only chooses which message is shown.
			$outcome = isset( $_GET['fixwell_test'] ) && is_string( $_GET['fixwell_test'] ) ? sanitize_key( $_GET['fixwell_test'] ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			if ( 'sent' === $outcome ) :
				?>
				<div class="notice notice-info"><p><?php esc_html_e( 'The test event was handed to delivery. Its result is in the runs below.', 'fixwell-connect' ); ?></p></div>
			<?php elseif ( 'failed' === $outcome ) : ?>
				<div class="notice notice-error"><p><?php esc_html_e( 'The test event could not be stored, so nothing was sent.', 'fixwell-connect' ); ?></p></div>
			<?php endif; ?>

			<h2><?php esc_html_e( 'Status', 'fixwell-connect' ); ?></h2>
			<table class="widefat striped">
				<tbody>
					<tr>
						<th scope="row"><?php esc_html_e( 'Receiver', 'fixwell-connect' ); ?></th>
						<td>
							<?php
							echo esc_html(
								null === $url
									? __( 'not configured', 'fixwell-connect' )
									: sprintf(
										/* translators: %s: host name of the receiver. */
										__( 'configured (%s)', 'fixwell-connect' ),
										$host
									)
							);
							?>
						</td>
					</tr>
					<tr>
						<th scope="row"><?php esc_html_e( 'Secret', 'fixwell-connect' ); ?></th>
						<td><?php echo esc_html( $this->config->has_secret() ? __( 'configured', 'fixwell-connect' ) : __( 'not configured', 'fixwell-connect' ) ); ?></td>
					</tr>
					<tr>
						<th scope="row"><?php esc_html_e( 'Submission limits', 'fixwell-connect' ); ?></th>
						<td>
							<?php
							/* translators: 1: submissions per visitor and hour, 2: submissions per day. */
							echo esc_html( sprintf( __( '%1$d per visitor and hour, %2$d per day for the whole site', 'fixwell-connect' ), $this->per_client, $this->per_site ) );
							?>
						</td>
					</tr>
					<tr>
						<th scope="row"><?php esc_html_e( 'Public runs address', 'fixwell-connect' ); ?></th>
						<td><code><?php echo esc_url( rest_url( 'fixwell/v1/runs' ) ); ?></code></td>
					</tr>
				</tbody>
			</table>

			<form method="post" action="options.php">
				<?php settings_fields( self::GROUP ); ?>
				<h2><label for="fixwell-connect-notice"><?php esc_html_e( 'Sentence under the form', 'fixwell-connect' ); ?></label></h2>
				<input type="text" class="large-text" id="fixwell-connect-notice" name="<?php echo esc_attr( self::OPTION ); ?>[notice]" value="<?php echo esc_attr( self::notice() ); ?>" maxlength="<?php echo (int) self::NOTICE_LENGTH; ?>">
				<?php submit_button(); ?>
			</form>

			<h2><?php esc_html_e( 'Test', 'fixwell-connect' ); ?></h2>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<input type="hidden" name="action" value="<?php echo esc_attr( self::TEST_ACTION ); ?>">
				<?php wp_nonce_field( self::TEST_ACTION ); ?>
				<?php submit_button( __( 'Send a test event', 'fixwell-connect' ), 'secondary' ); ?>
			</form>

			<h2><?php esc_html_e( 'Last runs', 'fixwell-connect' ); ?></h2>
			<?php $this->runs(); ?>
		</div>
		<?php
	}

	/**
	 * The last ten runs.
	 */
	private function runs(): void {
		$runs = array_slice( $this->log->all(), 0, 10 );
		if ( array() === $runs ) {
			echo '<p>' . esc_html__( 'No runs yet.', 'fixwell-connect' ) . '</p>';
			return;
		}
		?>
		<table class="widefat striped">
			<thead>
				<tr>
					<th scope="col"><?php esc_html_e( 'Time (UTC)', 'fixwell-connect' ); ?></th>
					<th scope="col"><?php esc_html_e( 'Sent', 'fixwell-connect' ); ?></th>
					<th scope="col"><?php esc_html_e( 'Answer', 'fixwell-connect' ); ?></th>
					<th scope="col"><?php esc_html_e( 'Milliseconds', 'fixwell-connect' ); ?></th>
					<th scope="col"><?php esc_html_e( 'Result', 'fixwell-connect' ); ?></th>
				</tr>
			</thead>
			<tbody>
				<?php foreach ( $runs as $run ) : ?>
					<tr>
						<td><?php echo esc_html( $run['at'] ); ?></td>
						<td><?php echo esc_html( $run['input'] ); ?></td>
						<td><?php echo esc_html( $run['output'] ); ?></td>
						<td><?php echo (int) $run['duration_ms']; ?></td>
						<td><?php echo esc_html( $run['result'] ); ?></td>
					</tr>
				<?php endforeach; ?>
			</tbody>
		</table>
		<?php
	}

	/**
	 * The sentence used until another one is saved.
	 */
	private static function default_notice(): string {
		return __( 'This is a demo site. Please do not enter real personal data.', 'fixwell-connect' );
	}
}
