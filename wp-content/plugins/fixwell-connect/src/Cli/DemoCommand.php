<?php
/**
 * Demo data commands.
 *
 * @package Fixwell\Connect
 */

declare(strict_types=1);

namespace Fixwell\Connect\Cli;

use Fixwell\Connect\Config;
use Fixwell\Connect\Inquiry\InquiryRepository;
use Fixwell\Connect\Inquiry\InquiryValidator;
use Fixwell\Connect\Support\Clock;
use Fixwell\Connect\Support\Transients;
use Fixwell\Connect\Webhook\Dispatcher;
use Fixwell\Connect\Webhook\RunLog;
use WP_CLI;

/**
 * `wp fixwell demo seed` and `wp fixwell demo reset`.
 */
final class DemoCommand {

	/**
	 * Takes its collaborators.
	 *
	 * @param InquiryRepository $repository Storage.
	 * @param Dispatcher        $dispatcher Delivery.
	 * @param RunLog            $log        Runs.
	 * @param Config            $config     Configuration.
	 * @param Clock             $clock      Time.
	 * @param int               $lock_wait  Seconds a seed waits for another one to finish.
	 */
	public function __construct(
		private readonly InquiryRepository $repository,
		private readonly Dispatcher $dispatcher,
		private readonly RunLog $log,
		private readonly Config $config,
		private readonly Clock $clock,
		private readonly int $lock_wait = 60
	) {}

	/**
	 * Name of the database lock a seed holds; lock names are shared by the whole database server.
	 */
	public static function lock_name(): string {
		global $wpdb;

		return 'fixwell_seed_' . md5( DB_NAME . $wpdb->prefix );
	}

	/**
	 * Stores and delivers three fictional inquiries, unless there are inquiries already.
	 *
	 * @param string[]             $args       Unused.
	 * @param array<string, mixed> $assoc_args `force` to add them anyway.
	 */
	public function seed( array $args, array $assoc_args ): void {
		global $wpdb;

		// The start of the site and the nightly reset may seed at the same moment.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		if ( '1' !== (string) $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, %d)', self::lock_name(), $this->lock_wait ) ) ) {
			WP_CLI::error( 'Another seed is still running.' );
		}
		try {
			$this->seed_when_alone( $assoc_args );
		} finally {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', self::lock_name() ) );
		}
	}

	/**
	 * The work of seed(), while no other seed runs.
	 *
	 * @param array<string, mixed> $assoc_args `force` to add them anyway.
	 */
	private function seed_when_alone( array $assoc_args ): void {
		if ( empty( $assoc_args['force'] ) && $this->repository->count() > 0 ) {
			WP_CLI::success( 'Inquiries exist already: nothing to do (--force adds three more).' );
			return;
		}

		$today     = $this->clock->now()->setTimezone( wp_timezone() );
		$validator = new InquiryValidator( $today );
		foreach ( $this->fixtures( $today->modify( '+7 days' )->format( 'Y-m-d' ) ) as $raw ) {
			$this->dispatcher->attempt( $this->repository->save( $validator->validate( $raw )->inquiry() ) );
		}

		$configured = null !== $this->config->webhook_url() && $this->config->has_secret();
		WP_CLI::success(
			$configured
				? 'Three inquiries stored and handed to delivery; the results are in the run log.'
				: 'Three inquiries stored. Nothing was sent: the receiver or the secret is not configured.'
		);
	}

	/**
	 * Removes the inquiries, the run log, the sweep's event and the plugin's transients.
	 *
	 * @param string[]             $args       Unused.
	 * @param array<string, mixed> $assoc_args `yes` is required.
	 */
	public function reset( array $args, array $assoc_args ): void {
		if ( empty( $assoc_args['yes'] ) ) {
			WP_CLI::error( 'This deletes all inquiries and runs. Run it again with --yes.' );
		}

		wp_unschedule_hook( Dispatcher::SWEEP_HOOK );
		$deleted = $this->repository->delete_all();
		$this->log->clear();
		Transients::delete_all();

		WP_CLI::success( sprintf( 'Demo data removed: %d inquiries, the run log and the limits.', $deleted ) );
	}

	/**
	 * Three made-up requests.
	 *
	 * @param string $date A preferred day.
	 * @return array<int, array<string, string>>
	 */
	private function fixtures( string $date ): array {
		return array(
			array(
				'name'           => 'Ines D.',
				'email'          => 'ines@example.com',
				'phone'          => '555-0142',
				'service'        => 'plumbing',
				'message'        => 'The kitchen tap has been dripping since Monday.',
				'preferred_date' => $date,
				'postcode'       => 'NB1 4QF',
				'consent'        => 'yes',
			),
			array(
				'name'    => 'Marlon T.',
				'email'   => 'marlon@example.com',
				'service' => 'electrical',
				'message' => 'Two sockets in the hallway stopped working.',
				'consent' => 'yes',
			),
			array(
				'name'     => 'Petra V.',
				'email'    => 'petra@example.com',
				'phone'    => '555-0177',
				'service'  => 'appliance-repair',
				'message'  => 'The washing machine does not drain.',
				'postcode' => 'NB3 9LD',
				'consent'  => 'yes',
			),
		);
	}
}
