<?php
/**
 * Stands in for WP-CLI, which is not loaded in the tests.
 *
 * @package Fixwell\Connect
 */

// phpcs:disable Generic.Files.OneObjectStructurePerFile, Universal.Files.SeparateFunctionsFromOO, WordPress.NamingConventions.PrefixAllGlobals, WordPress.Files.FileName, Squiz.Commenting

/**
 * Records what a command says; error() stops the command as the real one does.
 */
final class WP_CLI {

	public static array $messages = array();

	public static function success( string $message ): void {
		self::$messages[] = 'Success: ' . $message;
	}

	public static function error( string $message ): void {
		throw new RuntimeException( $message );
	}
}
