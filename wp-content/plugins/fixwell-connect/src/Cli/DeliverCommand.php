<?php
/**
 * The delivery command.
 *
 * @package Fixwell\Connect
 */

declare(strict_types=1);

namespace Fixwell\Connect\Cli;

use Fixwell\Connect\Webhook\Dispatcher;
use WP_CLI;

/**
 * `wp fixwell deliver`: the server's scheduler runs it every minute.
 */
final class DeliverCommand {

	/**
	 * Takes the delivery.
	 *
	 * @param Dispatcher $dispatcher Delivery.
	 */
	public function __construct( private readonly Dispatcher $dispatcher ) {}

	/**
	 * Makes the attempts that are due and says how many.
	 */
	public function __invoke(): void {
		$made = $this->dispatcher->deliver_due();

		WP_CLI::success( sprintf( 'Attempted %d %s.', $made, 1 === $made ? 'delivery' : 'deliveries' ) );
	}
}
