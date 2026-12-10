<?php
/**
 * PSR-4 autoloader for the Ashbi\Events namespace.
 *
 * @package AshbiEvents
 */

declare( strict_types=1 );

namespace Ashbi\Events;

defined( 'ABSPATH' ) || exit;

/**
 * Loads classes from src/ by namespace.
 */
final class Autoloader {

	private const PREFIX = 'Ashbi\\Events\\';

	/**
	 * Register the loader.
	 *
	 * @param string $src_dir Absolute path to src/.
	 */
	public static function register( string $src_dir ): void {
		$src_dir = rtrim( $src_dir, '/\\' );
		spl_autoload_register(
			static function ( string $class_name ) use ( $src_dir ): void {
				if ( 0 !== strncmp( $class_name, self::PREFIX, strlen( self::PREFIX ) ) ) {
					return;
				}
				$relative = substr( $class_name, strlen( self::PREFIX ) );
				// Only plain namespace segments: letters, digits, underscore.
				if ( ! preg_match( '/^[A-Za-z_][A-Za-z0-9_]*(\\\\[A-Za-z_][A-Za-z0-9_]*)*$/', $relative ) ) {
					return;
				}
				$file = $src_dir . '/' . str_replace( '\\', '/', $relative ) . '.php';
				if ( is_file( $file ) ) {
					require_once $file;
				}
			}
		);
	}
}
