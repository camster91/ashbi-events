<?php
/**
 * Calendar files people can download or subscribe to.
 *
 * @package AshbiEvents
 */

declare( strict_types=1 );

namespace Ashbi\Events\Calendar;

use Ashbi\Events\Dates\Store;
use Ashbi\Events\Dates\Sync;
use Ashbi\Events\Display\Details;
use Ashbi\Events\Event\Type;

defined( 'ABSPATH' ) || exit;

/**
 * Answers ?ashbev_ics=12 (one date) and ?ashbev_ics=feed (them all).
 */
final class Feed {

	private const KEY = 'ashbev_ics';

	/**
	 * Hook in.
	 */
	public static function register(): void {
		add_action( 'template_redirect', array( self::class, 'send' ), 0 );
	}

	/**
	 * The address of one date's file.
	 *
	 * @param int $date_id Date.
	 */
	public static function date_url( int $date_id ): string {
		return add_query_arg( self::KEY, $date_id, home_url( '/' ) );
	}

	/**
	 * The address to subscribe to.
	 */
	public static function feed_url(): string {
		return add_query_arg( self::KEY, 'feed', home_url( '/' ) );
	}

	/**
	 * The same, opening straight in a calendar app.
	 */
	public static function subscribe_url(): string {
		return (string) preg_replace( '/^https?:/', 'webcal:', self::feed_url() );
	}

	/**
	 * Add one date to Google Calendar, on Google's site.
	 *
	 * @param object $row Date.
	 */
	public static function google_url( object $row ): string {
		$item = self::item( $row );
		$time = static fn( string $utc, string $more = '' ): string => gmdate( $row->all_day ? 'Ymd' : 'Ymd\THis\Z', (int) strtotime( $utc . $more . ' UTC' ) );
		return add_query_arg(
			array_map(
				'rawurlencode',
				array(
					'action'   => 'TEMPLATE',
					'text'     => $item['name'],
					'dates'    => $time( $item['start'] ) . '/' . $time( $item['end'], $row->all_day ? ' +1 day' : '' ),
					'location' => $item['place'],
					'details'  => $item['url'],
				)
			),
			'https://calendar.google.com/calendar/render'
		);
	}

	/**
	 * Send a file, if that's what was asked for.
	 */
	public static function send(): void {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- public files.
		if ( ! isset( $_GET[ self::KEY ] ) || ! is_string( $_GET[ self::KEY ] ) ) {
			return;
		}
		$asked = sanitize_key( $_GET[ self::KEY ] );
		// phpcs:enable
		$ics = self::answer( $asked );
		if ( null === $ics ) {
			status_header( 404 );
			nocache_headers();
			wp_die( esc_html__( 'We couldn\'t find that event. It may have been removed.', 'ashbi-events' ), '', array( 'response' => 404 ) );
		}
		header( 'Content-Type: text/calendar; charset=utf-8' );
		header( 'X-Content-Type-Options: nosniff' );
		header( 'X-Robots-Tag: noindex' );
		header( 'Content-Disposition: ' . ( 'feed' === $asked ? 'inline; filename="events.ics"' : 'attachment; filename="event.ics"' ) );
		// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- a calendar file, not HTML; IcsWriter escapes it.
		echo $ics;
		exit;
	}

	/**
	 * What to send.
	 *
	 * @param string $asked 'feed' or a date's number.
	 * @return string|null Null when there's no such thing, or it's not public.
	 */
	public static function answer( string $asked ): ?string {
		$name = wp_specialchars_decode( (string) get_option( 'blogname' ), ENT_QUOTES );
		if ( 'feed' === $asked ) {
			$rows = Store::find(
				array(
					'from'  => gmdate( 'Y-m-d H:i:s', Sync::now() - 30 * DAY_IN_SECONDS ),
					'limit' => 1000,
				)
			);
			return IcsWriter::calendar( array_map( array( self::class, 'item' ), $rows ), '' === $name ? __( 'Events', 'ashbi-events' ) : $name );
		}
		$row = Store::get( absint( $asked ) );
		if ( ! $row || ! self::is_public( $row->event_id ) ) {
			return null;
		}
		return IcsWriter::calendar( array( self::item( $row ) ), '' );
	}

	/**
	 * Can anyone see this event?
	 *
	 * @param int $event_id Event.
	 */
	public static function is_public( int $event_id ): bool {
		$post = get_post( $event_id );
		return $post && Type::POST === $post->post_type && 'publish' === $post->post_status && '' === $post->post_password;
	}

	/**
	 * One date, the way the writer wants it. Emails use it too, so their files update the same event.
	 *
	 * @param object $row Date.
	 */
	public static function item( object $row ): array {
		$d    = Details::for_date( $row );
		$post = get_post( $row->event_id );
		return array(
			'uid'         => 'ashbev-' . $row->id . '@' . wp_parse_url( home_url(), PHP_URL_HOST ),
			'start'       => $row->all_day ? substr( $row->start_local, 0, 10 ) : $row->start_utc,
			'end'         => $row->all_day ? substr( $row->end_local, 0, 10 ) : $row->end_utc,
			'all_day'     => $row->all_day,
			'updated'     => max( $row->updated_utc, $post ? $post->post_modified_gmt : '' ),
			'name'        => $d['name'],
			'description' => $d['summary'],
			'place'       => $d['place'],
			'url'         => $d['link'],
			'cancelled'   => 'cancelled' === $row->status,
		);
	}
}
