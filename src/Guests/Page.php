<?php
/**
 * A plain page of our own, for a guest.
 *
 * @package AshbiEvents
 */

declare( strict_types=1 );

namespace Ashbi\Events\Guests;

use Ashbi\Events\Display\Style;

defined( 'ABSPATH' ) || exit;

/**
 * Themes and page caches don't touch these pages, so they're the same on every site and nobody sees someone else's.
 */
final class Page {

	/**
	 * Send a page, or send people to another one, then stop.
	 *
	 * @param array $answer redirect; or title, html and status.
	 * @return never
	 */
	public static function send( array $answer ): void {
		if ( ! defined( 'DONOTCACHEPAGE' ) ) {
			define( 'DONOTCACHEPAGE', true ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- what caching plugins look for.
		}
		nocache_headers();
		header( 'Cache-Control: no-store, private' );
		header( 'Referrer-Policy: no-referrer' ); // The address is private. Links must not pass it on.
		header( 'X-Robots-Tag: noindex, nofollow' );
		if ( isset( $answer['redirect'] ) ) {
			wp_safe_redirect( $answer['redirect'], 303 );
			exit;
		}
		status_header( $answer['status'] ?? 200 );
		header( 'Content-Type: text/html; charset=utf-8' );
		header( 'X-Frame-Options: SAMEORIGIN' );
		echo self::html( $answer['title'], $answer['html'] ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped where it's built.
		exit;
	}

	/**
	 * A whole page.
	 *
	 * @param string $title Title.
	 * @param string $html  What's on it, escaped.
	 */
	private static function html( string $title, string $html ): string {
		Style::add_styles();
		ob_start();
		wp_print_styles( array( 'ashbev-style' ) );
		$styles = (string) ob_get_clean();
		$site   = wp_specialchars_decode( (string) get_option( 'blogname' ), ENT_QUOTES );
		return sprintf(
			'<!DOCTYPE html><html %1$s><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><meta name="robots" content="noindex, nofollow"><title>%2$s</title>%3$s</head><body class="ashbev-page"><header class="ashbev-page__top"><a href="%4$s">%5$s</a></header><main class="ashbev-page__main"><div %6$s>%7$s</div></main></body></html>',
			get_language_attributes(),
			esc_html( '' === $site ? $title : "$title – $site" ),
			$styles,
			esc_url( home_url( '/' ) ),
			esc_html( '' === $site ? __( 'Home', 'ashbi-events' ) : $site ),
			Style::wrapper( array( 'theme' => 'light' ) + Style::event_page(), 'ashbev-event' ),
			$html
		);
	}
}
