<?php
/**
 * Wiring.
 *
 * @package Fixwell\Connect
 */

declare(strict_types=1);

namespace Fixwell\Connect;

use Closure;
use Fixwell\Connect\Cli\DeliverCommand;
use Fixwell\Connect\Cli\DemoCommand;
use Fixwell\Connect\Form\ContactForm;
use Fixwell\Connect\Form\SubmissionHandler;
use Fixwell\Connect\Inquiry\InquiryPostType;
use Fixwell\Connect\Inquiry\InquiryRepository;
use Fixwell\Connect\Rest\DemoReceiverController;
use Fixwell\Connect\Rest\InquiriesController;
use Fixwell\Connect\Rest\RunsController;
use Fixwell\Connect\Security\RateLimiter;
use Fixwell\Connect\Security\TransientCounterStore;
use Fixwell\Connect\Settings\SettingsPage;
use Fixwell\Connect\Support\Clock;
use Fixwell\Connect\Support\SystemClock;
use Fixwell\Connect\Webhook\Dispatcher;
use Fixwell\Connect\Webhook\EventFactory;
use Fixwell\Connect\Webhook\RunLog;
use WP_CLI;

/**
 * Builds the services and attaches them to WordPress. Services hold no state, so each is built when
 * it is needed.
 */
final class Plugin {

	/**
	 * Configuration.
	 *
	 * @var Config
	 */
	private readonly Config $config;

	/**
	 * Time.
	 *
	 * @var Clock
	 */
	private readonly Clock $clock;

	/**
	 * Sends a request.
	 *
	 * @var Closure
	 */
	private readonly Closure $http;

	/**
	 * Makes a UUID.
	 *
	 * @var Closure
	 */
	private readonly Closure $uuid;

	/**
	 * Takes what tests replace.
	 *
	 * @param Config|null  $config Configuration.
	 * @param Clock|null   $clock  Time.
	 * @param Closure|null $http   Like wp_remote_post().
	 * @param Closure|null $uuid   Returns a new UUID.
	 */
	public function __construct( ?Config $config = null, ?Clock $clock = null, ?Closure $http = null, ?Closure $uuid = null ) {
		$this->config = $config ?? new Config();
		$this->clock  = $clock ?? new SystemClock();
		$this->http   = $http ?? static fn( string $url, array $args ) => wp_remote_post( $url, $args );
		$this->uuid   = $uuid ?? static fn(): string => wp_generate_uuid4();
	}

	/**
	 * Attaches every hook.
	 */
	public function register(): void {
		add_action( 'init', array( $this, 'register_content' ) );
		add_action( 'rest_api_init', array( $this, 'register_routes' ) );
		add_action( 'admin_menu', fn() => $this->settings_page()->add_page() );
		add_action( 'admin_init', fn() => $this->settings_page()->register_settings() );

		// Sent before the template is rendered, unlike anything the shortcode could send.
		add_filter( 'wp_headers', fn( array $headers ): array => $this->contact_form()->headers( $headers ) );

		add_action( 'admin_post_nopriv_' . ContactForm::ACTION, array( $this, 'submit' ) );
		add_action( 'admin_post_' . ContactForm::ACTION, array( $this, 'submit' ) );
		add_action( 'admin_post_' . SettingsPage::TEST_ACTION, fn() => $this->settings_page()->handle_test_event() );
		// Every minute on purpose: a retry is due a minute after the first attempt.
		add_filter( 'cron_schedules', array( $this, 'schedules' ) ); // phpcs:ignore WordPress.WP.CronInterval.CronSchedulesInterval
		add_action( 'init', array( $this, 'ensure_sweep' ) );
		add_action( Dispatcher::SWEEP_HOOK, fn() => $this->dispatcher()->deliver_due() );

		$post_type = new InquiryPostType();
		add_filter( 'manage_' . InquiryPostType::NAME . '_posts_columns', array( $post_type, 'columns' ) );
		add_action( 'manage_' . InquiryPostType::NAME . '_posts_custom_column', array( $post_type, 'column' ), 10, 2 );
		add_filter( 'post_row_actions', array( $post_type, 'row_actions' ), 10, 2 );
		add_filter(
			'bulk_actions-edit-' . InquiryPostType::NAME,
			static fn( array $actions ): array => array_diff_key( $actions, array( 'edit' => true ) )
		);

		register_activation_hook( FIXWELL_CONNECT_FILE, array( $this, 'ensure_sweep' ) );
		register_deactivation_hook( FIXWELL_CONNECT_FILE, static fn() => wp_unschedule_hook( Dispatcher::SWEEP_HOOK ) );

		if ( defined( 'WP_CLI' ) && WP_CLI ) {
			$this->register_commands();
		}
	}

	/**
	 * Adds the interval of the sweep.
	 *
	 * @param array<string, array{interval: int, display: string}> $schedules Intervals of cron.
	 * @return array<string, array{interval: int, display: string}>
	 */
	public function schedules( array $schedules ): array {
		$schedules['fixwell_every_minute'] = array(
			'interval' => 60,
			'display'  => __( 'Every minute', 'fixwell-connect' ),
		);

		return $schedules;
	}

	/**
	 * Keeps the sweep scheduled: one recurring event, whatever the number of inquiries.
	 */
	public function ensure_sweep(): void {
		if ( ! wp_next_scheduled( Dispatcher::SWEEP_HOOK ) ) {
			wp_schedule_event( time(), 'fixwell_every_minute', Dispatcher::SWEEP_HOOK );
		}
	}

	/**
	 * The post type and the shortcode.
	 */
	public function register_content(): void {
		( new InquiryPostType() )->register();
		add_shortcode( ContactForm::SHORTCODE, fn(): string => $this->contact_form()->render() );
	}

	/**
	 * The REST routes.
	 */
	public function register_routes(): void {
		$this->runs_controller()->register();
		( new DemoReceiverController( $this->config, $this->clock ) )->register();
		( new InquiriesController( $this->repository() ) )->register();
	}

	/**
	 * The admin-post action of the contact form.
	 */
	public function submit(): void {
		// Unslashed, validated and, for the nonce, verified by the handler.
		// phpcs:disable WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput
		$method = isset( $_SERVER['REQUEST_METHOD'] ) ? $_SERVER['REQUEST_METHOD'] : '';
		// Only the address of the connection: forwarding headers can be made up by anyone. Behind a
		// proxy, the server configuration decides what REMOTE_ADDR is.
		$address = isset( $_SERVER['REMOTE_ADDR'] ) ? $_SERVER['REMOTE_ADDR'] : '';
		$target  = $this->submission_handler()->handle( (string) $method, $_POST, (string) $address );
		// phpcs:enable

		wp_safe_redirect( $target, 303 );
		exit;
	}

	/**
	 * `wp fixwell deliver` and `wp fixwell demo …`.
	 */
	private function register_commands(): void {
		WP_CLI::add_command(
			'fixwell deliver',
			fn() => $this->deliver_command()(),
			array( 'shortdesc' => 'Makes the delivery attempts that are due.' )
		);
		WP_CLI::add_command(
			'fixwell demo seed',
			fn( array $args, array $assoc_args ) => $this->demo_command()->seed( $args, $assoc_args ),
			array(
				'shortdesc' => 'Stores and delivers three fictional inquiries, unless some exist.',
				'synopsis'  => array(
					array(
						'type'     => 'flag',
						'name'     => 'force',
						'optional' => true,
					),
				),
			)
		);
		WP_CLI::add_command(
			'fixwell demo reset',
			fn( array $args, array $assoc_args ) => $this->demo_command()->reset( $args, $assoc_args ),
			array(
				'shortdesc' => 'Deletes all inquiries, the run log and the submission limits.',
				'synopsis'  => array(
					array(
						'type'     => 'flag',
						'name'     => 'yes',
						'optional' => true,
					),
				),
			)
		);
	}

	/**
	 * Inquiry storage.
	 */
	public function repository(): InquiryRepository {
		return new InquiryRepository();
	}

	/**
	 * Delivery log.
	 */
	public function run_log(): RunLog {
		return new RunLog();
	}

	/**
	 * Delivery.
	 */
	public function dispatcher(): Dispatcher {
		return new Dispatcher( $this->config, $this->repository(), $this->run_log(), new EventFactory(), $this->clock, $this->http, $this->uuid );
	}

	/**
	 * The form.
	 */
	public function contact_form(): ContactForm {
		return new ContactForm( $this->clock );
	}

	/**
	 * Submissions.
	 */
	public function submission_handler(): SubmissionHandler {
		$store   = new TransientCounterStore();
		$limiter = new RateLimiter( $store, $this->clock, $this->limit_per_client(), $this->limit_per_site() );
		// No limit for the site: refusals must not use up what other visitors may send.
		$refusals = new RateLimiter( $store, $this->clock, $this->limit_refused_per_client(), PHP_INT_MAX, 'fixwell_rl_bad_' );

		return new SubmissionHandler( $this->contact_form(), $limiter, $refusals, $this->repository(), $this->dispatcher(), $this->clock );
	}

	/**
	 * The public runs route.
	 *
	 * @param Closure|null $send_header   Like header().
	 * @param Closure|null $remove_header Like header_remove().
	 */
	public function runs_controller( ?Closure $send_header = null, ?Closure $remove_header = null ): RunsController {
		return new RunsController(
			$this->run_log(),
			$send_header ?? static fn( string $line ) => header( $line ),
			$remove_header ?? static fn( string $name ) => header_remove( $name )
		);
	}

	/**
	 * The settings page.
	 */
	public function settings_page(): SettingsPage {
		return new SettingsPage(
			$this->config,
			$this->run_log(),
			$this->repository(),
			$this->dispatcher(),
			$this->clock,
			$this->limit_per_client(),
			$this->limit_per_site()
		);
	}

	/**
	 * `wp fixwell deliver`.
	 */
	public function deliver_command(): DeliverCommand {
		return new DeliverCommand( $this->dispatcher() );
	}

	/**
	 * The WP-CLI command.
	 *
	 * @param int $lock_wait Seconds a seed waits for another one.
	 */
	public function demo_command( int $lock_wait = 60 ): DemoCommand {
		return new DemoCommand( $this->repository(), $this->dispatcher(), $this->run_log(), $this->config, $this->clock, $lock_wait );
	}

	/**
	 * Submissions one visitor may make in an hour.
	 */
	private function limit_per_client(): int {
		return (int) apply_filters( 'fixwell_connect_limit_per_client', $this->config->limit_per_client() ?? RateLimiter::PER_CLIENT_PER_HOUR );
	}

	/**
	 * Refused submissions one visitor may make in an hour.
	 */
	private function limit_refused_per_client(): int {
		return (int) apply_filters( 'fixwell_connect_limit_refused_per_client', $this->config->limit_refused_per_client() ?? RateLimiter::REFUSED_PER_CLIENT_PER_HOUR );
	}

	/**
	 * Submissions the site accepts in a day.
	 */
	private function limit_per_site(): int {
		return (int) apply_filters( 'fixwell_connect_limit_per_site', $this->config->limit_per_site() ?? RateLimiter::PER_SITE_PER_DAY );
	}
}
