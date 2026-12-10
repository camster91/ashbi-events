<?php
/**
 * Reads the letters in older files.
 *
 * @package AshbiEvents
 */

declare( strict_types=1 );

namespace Ashbi\Events\Import;

defined( 'ABSPATH' ) || exit;

/**
 * Older Excel and Outlook write accents their own way.
 */
final class Text {

	/**
	 * A file's text, as everything else expects it: UTF-8, with no mark at the start.
	 *
	 * @param string $text File.
	 */
	public static function utf8( string $text ): string {
		$text = (string) preg_replace( '/^\xEF\xBB\xBF/', '', $text );
		if ( preg_match( '//u', $text ) ) {
			return $text;
		}
		return function_exists( 'mb_convert_encoding' ) ? mb_convert_encoding( $text, 'UTF-8', 'Windows-1252' ) : (string) iconv( 'Windows-1252', 'UTF-8//IGNORE', $text );
	}
}
