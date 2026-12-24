<?php
/**
 * Removes the plugin's options when it is deleted.
 *
 * @package Fixwell\Connect
 */

declare(strict_types=1);

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

delete_option( 'fixwell_connect_runs' );
delete_option( 'fixwell_connect_settings' );
