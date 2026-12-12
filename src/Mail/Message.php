<?php
/**
 * What each email says.
 *
 * @package AshbiEvents
 */

declare( strict_types=1 );

namespace Ashbi\Events\Mail;

use Ashbi\Events\Calendar\Feed;
use Ashbi\Events\Calendar\IcsWriter;
use Ashbi\Events\Dates\Store as Dates;
use Ashbi\Events\Display\Details;
use Ashbi\Events\Display\Style;
use Ashbi\Events\Event\Fields;
use Ashbi\Events\Guests\BookingPage;
use Ashbi\Events\Guests\Places;
use Ashbi\Events\Tickets\Shop;

defined( 'ABSPATH' ) || exit;

/**
 * Builds one email. The owner may write their own subject and words for each kind; the event's details and the button
 * to the booking are always added, so nobody can lose them.
 */
final class Message {

	public const KINDS = array( 'booked', 'waiting', 'place', 'reminder', 'changed', 'off' );

	public const OPTION = 'ashbev_emails';

	/**
	 * What the owner's words may use.
	 */
	public const TAGS = array( '{name}', '{event}', '{when}', '{place}', '{people}', '{link}', '{site}' );

	/**
	 * Each kind, as the settings screen names it.
	 *
	 * @return array<string,string>
	 */
	public static function labels(): array {
		return array(
			'booked'   => __( 'Booked', 'ashbi-events' ),
			'waiting'  => __( 'On the waiting list', 'ashbi-events' ),
			'place'    => __( 'Got a place from the waiting list', 'ashbi-events' ),
			'reminder' => __( 'Reminder, the day before', 'ashbi-events' ),
			'changed'  => __( 'Details changed', 'ashbi-events' ),
			'off'      => __( 'Date cancelled', 'ashbi-events' ),
		);
	}

	/**
	 * Our own wording.
	 *
	 * @return array<string,array{subject:string,message:string}>
	 */
	public static function defaults(): array {
		$hi = __( 'Hi {name},', 'ashbi-events' ) . "\n\n";
		return array(
			'booked'   => array(
				'subject' => __( 'You\'re in: {event}', 'ashbi-events' ),
				'message' => $hi . __( 'You\'re booked for {event}. Your booking has your code for the door. You can also cancel there if your plans change.', 'ashbi-events' ),
			),
			'waiting'  => array(
				'subject' => __( 'You\'re on the waiting list: {event}', 'ashbi-events' ),
				'message' => $hi . __( '{event} is full right now, so you\'re on the waiting list. We\'ll email you if a place opens up.', 'ashbi-events' ),
			),
			'place'    => array(
				'subject' => __( 'A place opened up: {event}', 'ashbi-events' ),
				'message' => $hi . __( 'Good news: a place opened up, and it\'s yours. You\'re booked for {event}.', 'ashbi-events' ),
			),
			'reminder' => array(
				'subject' => __( 'Tomorrow: {event}', 'ashbi-events' ),
				'message' => $hi . __( 'A quick reminder: {event} is coming up. See you there!', 'ashbi-events' ),
			),
			'changed'  => array(
				'subject' => __( 'Change to {event}', 'ashbi-events' ),
				'message' => $hi . __( 'Something about {event} has changed. Here are the latest details.', 'ashbi-events' ),
			),
			'off'      => array(
				'subject' => __( 'Cancelled: {event}', 'ashbi-events' ),
				'message' => $hi . __( 'Sorry, {event} on {when} is cancelled.', 'ashbi-events' ),
			),
		);
	}

	/**
	 * The subject and words for a kind: the owner's, or ours where they left it blank.
	 *
	 * @param string $kind Kind.
	 * @return array{subject:string,message:string}
	 */
	public static function wording( string $kind ): array {
		$own  = (array) get_option( self::OPTION, array() );
		$own  = isset( $own[ $kind ] ) && is_array( $own[ $kind ] ) ? $own[ $kind ] : array();
		$ours = self::defaults()[ $kind ];
		$out  = array();
		foreach ( $ours as $key => $text ) {
			$mine        = is_string( $own[ $key ] ?? null ) ? trim( $own[ $key ] ) : '';
			$out[ $key ] = '' === $mine ? $text : $mine;
		}
		return $out;
	}

	/**
	 * Where replies go, or '' for WordPress's own.
	 */
	public static function reply_to(): string {
		$own   = (array) get_option( self::OPTION, array() );
		$email = sanitize_email( is_string( $own['reply_to'] ?? null ) ? $own['reply_to'] : '' );
		return is_email( $email ) ? $email : '';
	}

	/**
	 * One email.
	 *
	 * @param object $guest Booking.
	 * @param string $kind  One of KINDS.
	 * @return array{to:string,subject:string,html:string,ics:string}|null Null when it's no longer true, such as a
	 *                                                                  reminder for a booking that's been cancelled.
	 */
	public static function make( object $guest, string $kind ): ?array {
		$row = in_array( $kind, self::KINDS, true ) && 'cancelled' !== $guest->status ? Dates::get( (int) $guest->date_id ) : null;
		if ( ! $row ) {
			return null;
		}
		$seated = 'booked' === $guest->status;
		$on     = 'on' === $row->status;
		$true   = match ( $kind ) {
			'booked', 'place' => $seated && $on,
			'waiting'         => 'waiting' === $guest->status && $on,
			'reminder'        => $seated && $on && 'publish' === get_post_status( $row->event_id ) && ! Places::started( $row ),
			'changed'         => $on,
			'off'             => ! $on,
		};
		if ( ! $true ) {
			return null;
		}

		$event  = Fields::get( $row->event_id );
		$link   = BookingPage::url( $guest );
		$place  = Details::place( $row, $event );
		$seats  = (int) $guest->seats;
		$order  = (int) ( $guest->order_id ?? 0 );
		$values = array(
			'{name}'   => $guest->name,
			'{event}'  => $event['name'],
			'{when}'   => Details::when( $row ),
			'{place}'  => $place,
			'{people}' => 'order' === ( $guest->source ?? '' ) || $order
				/* translators: %d: how many tickets. */
				? sprintf( _n( '%d ticket', '%d tickets', $seats, 'ashbi-events' ), $seats )
				/* translators: %d: how many people. */
				: sprintf( _n( '%d person', '%d people', $seats, 'ashbi-events' ), $seats ),
			'{link}'   => $link,
			'{site}'   => wp_specialchars_decode( (string) get_option( 'blogname' ), ENT_QUOTES ),
		);
		$words  = self::wording( $kind );
		$text   = strtr( str_replace( "\r", '', $words['message'] ), $values ); // One pass, so a name can't fill in more.

		$facts = array(
			__( 'Event', 'ashbi-events' )      => esc_html( $event['name'] ),
			__( 'When', 'ashbi-events' )       => esc_html( $values['{when}'] ),
			__( 'Where', 'ashbi-events' )      => esc_html( $place ),
			__( 'Booked for', 'ashbi-events' ) => esc_html( $guest->name . ' · ' . $values['{people}'] ),
		);
		if ( '' === $place ) {
			unset( $facts[ __( 'Where', 'ashbi-events' ) ] );
		}
		if ( $order ) {
			$facts[ __( 'Order', 'ashbi-events' ) ] = esc_html( Shop::number( $order ) );
		}
		if ( $event['online'] && $seated && $on && '' !== $event['online_url'] ) {
			$facts[ __( 'Join online', 'ashbi-events' ) ] = sprintf( '<a href="%1$s">%2$s</a>', esc_url( $event['online_url'] ), esc_html( $event['online_url'] ) );
		}

		return array(
			'to'      => trim( (string) preg_replace( '/[\x00-\x20\x7F]+/', '', $guest->email ) ),
			'subject' => self::line( strtr( $words['subject'], $values ) ),
			'html'    => self::html( $event['name'], $text, $facts, $link ),
			'ics'     => $seated ? IcsWriter::calendar( array( Feed::item( $row ) ), '' ) : '',
		);
	}

	/**
	 * Text that goes in a header: one line.
	 *
	 * @param string $text Text.
	 */
	private static function line( string $text ): string {
		return trim( (string) preg_replace( '/[\x00-\x1F\x7F]+/', ' ', $text ) );
	}

	/**
	 * The email itself: simple HTML that email programs show well, in the site's accent colour.
	 *
	 * @param string               $title Heading.
	 * @param string               $text  The words, as plain text.
	 * @param array<string,string> $facts Details, as HTML, by label.
	 * @param string               $link  The booking's address.
	 */
	private static function html( string $title, string $text, array $facts, string $link ): string {
		$style  = Style::event_page();
		$accent = sanitize_hex_color( is_string( $style['accent'] ?? null ) ? $style['accent'] : '' );
		$accent = $accent ? $accent : '#2457ff';
		$ink    = Style::ink( $accent );
		$font   = 'font-family:-apple-system,BlinkMacSystemFont,\'Segoe UI\',Roboto,Helvetica,Arial,sans-serif;';

		$words = '';
		foreach ( preg_split( '/\n\s*\n/', trim( $text ) ) as $part ) {
			$words .= '<p style="margin:0 0 16px;">' . nl2br( esc_html( trim( $part ) ), false ) . '</p>';
		}
		$rows = '';
		foreach ( $facts as $label => $value ) {
			$rows .= sprintf( '<tr><th style="text-align:left;vertical-align:top;padding:6px 16px 6px 0;color:#555;font-weight:600;">%s</th><td style="padding:6px 0;">%s</td></tr>', esc_html( $label ), $value );
		}
		$site = wp_specialchars_decode( (string) get_option( 'blogname' ), ENT_QUOTES );

		return '<!DOCTYPE html><html><head><meta charset="utf-8"><meta name="viewport" content="width=device-width"></head>'
			. '<body style="margin:0;padding:24px 12px;background:#f3f4f6;color:#1f2937;' . $font . 'font-size:16px;line-height:1.5;">'
			. '<div style="max-width:560px;margin:0 auto;background:#ffffff;border-radius:8px;border-top:6px solid ' . esc_attr( $accent ) . ';padding:24px;">'
			. '<h1 style="margin:0 0 16px;font-size:22px;line-height:1.3;">' . esc_html( $title ) . '</h1>'
			. $words
			. '<table role="presentation" style="border-collapse:collapse;margin:8px 0 24px;' . $font . 'font-size:16px;">' . $rows . '</table>'
			. sprintf(
				'<p style="margin:0 0 8px;"><a href="%1$s" style="display:inline-block;background:%2$s;color:%3$s;text-decoration:none;font-weight:600;padding:12px 20px;border-radius:6px;">%4$s</a></p>',
				esc_url( $link ),
				esc_attr( $accent ),
				esc_attr( $ink ),
				esc_html__( 'See your booking', 'ashbi-events' )
			)
			. '</div>'
			. '<p style="max-width:560px;margin:12px auto 0;text-align:center;color:#6b7280;font-size:13px;">' . esc_html( $site ) . '</p>'
			. '</body></html>';
	}
}
