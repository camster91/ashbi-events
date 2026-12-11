<?php
/**
 * QR codes, made on the site.
 *
 * @package AshbiEvents
 */

declare( strict_types=1 );

namespace Ashbi\Events;

defined( 'ABSPATH' ) || exit;

/**
 * Text to a picture a phone can read.
 */
final class Qr {

	/**
	 * A code as an SVG: always black on white, whatever the page's colours.
	 *
	 * @param string $text What it says.
	 */
	public static function svg( string $text ): string {
		require_once __DIR__ . '/Vendor/QRCode.php'; // One file with several classes.
		$code = new Vendor\QRCode();
		$code->setErrorCorrectLevel( Vendor\QR_ERROR_CORRECT_LEVEL_M );
		$code->addData( $text, Vendor\QR_MODE_8BIT_BYTE );
		// The smallest that holds it: 4 bits to say what it is, then its length, then itself.
		for ( $type = 1; $type < 40; $type++ ) {
			$room = 0;
			foreach ( Vendor\QRRSBlock::getRSBlocks( $type, Vendor\QR_ERROR_CORRECT_LEVEL_M ) as $block ) {
				$room += 8 * $block->getDataCount();
			}
			if ( $room >= 4 + ( $type < 10 ? 8 : 16 ) + 8 * strlen( $text ) ) {
				break;
			}
		}
		$code->setTypeNumber( $type );
		$code->make();

		$count = $code->getModuleCount();
		$path  = '';
		for ( $y = 0; $y < $count; $y++ ) {
			for ( $x = 0; $x < $count; $x++ ) {
				if ( $code->isDark( $y, $x ) ) {
					$path .= 'M' . ( $x + 4 ) . ' ' . ( $y + 4 ) . 'h1v1h-1z';
				}
			}
		}
		return sprintf(
			'<svg xmlns="http://www.w3.org/2000/svg" role="img" aria-label="%1$s" viewBox="0 0 %2$d %2$d" shape-rendering="crispEdges"><path fill="#fff" d="M0 0h%2$dv%2$dH0z"/><path fill="#000" d="%3$s"/></svg>',
			esc_attr( __( 'QR code for checking in', 'ashbi-events' ) ),
			$count + 8,
			$path
		);
	}
}
