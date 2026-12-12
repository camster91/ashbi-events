<?php
/**
 * The settings screen.
 *
 * @package AshbiEvents
 */

declare( strict_types=1 );

namespace Ashbi\Events\Admin;

use Ashbi\Events\Guests\Privacy;
use Ashbi\Events\Mail\Message;
use Ashbi\Events\Mail\Reminders;
use Ashbi\Events\Tickets\Shop;

defined( 'ABSPATH' ) || exit;

/**
 * Emails to guests, how long guests are kept, and what happens to your events if you delete the plugin. Only people who can manage the site's
 * options can save them: WordPress checks that on options.php.
 */
final class Settings {

	public const PAGE = 'ashbev-settings';

	/**
	 * Read by uninstall.php.
	 */
	private const OPTION = 'ashbev_delete_data';

	/**
	 * Hook in.
	 */
	public static function register(): void {
		add_action( 'admin_init', array( self::class, 'add' ) );
	}

	/**
	 * Tell WordPress about the settings.
	 */
	public static function add(): void {
		register_setting(
			'ashbev_settings',
			self::OPTION,
			array(
				'type'              => 'string',
				'sanitize_callback' => array( self::class, 'clean' ),
			)
		);
		register_setting(
			'ashbev_settings',
			Message::OPTION,
			array(
				'type'              => 'array',
				'default'           => array(),
				'sanitize_callback' => array( self::class, 'clean_emails' ),
			)
		);
		register_setting(
			'ashbev_settings',
			Reminders::OPTION,
			array(
				'type'              => 'string',
				'default'           => 'yes',
				'sanitize_callback' => array( self::class, 'clean_remind' ),
			)
		);
		register_setting(
			'ashbev_settings',
			Privacy::OPTION,
			array(
				'type'              => 'string',
				'default'           => Privacy::START,
				'sanitize_callback' => array( self::class, 'clean_keep' ),
			)
		);
	}

	/**
	 * Tidy how long guests are kept.
	 *
	 * @param mixed $value What was sent.
	 */
	public static function clean_keep( mixed $value ): string {
		return is_string( $value ) && in_array( $value, Privacy::CHOICES, true ) ? $value : Privacy::START;
	}

	/**
	 * Tidy the box.
	 *
	 * @param mixed $value What was sent.
	 */
	public static function clean( mixed $value ): string {
		return in_array( $value, array( '1', 'yes' ), true ) ? 'yes' : '';
	}

	/**
	 * Tidy the email wording.
	 *
	 * @param mixed $value What was sent.
	 * @return array{reply_to:string}|array<string,array{subject:string,message:string}>
	 */
	public static function clean_emails( mixed $value ): array {
		$value = is_array( $value ) ? $value : array();
		$text  = static fn( mixed $text ): string => is_string( $text ) ? (string) wp_check_invalid_utf8( $text ) : '';
		$email = trim( $text( $value['reply_to'] ?? '' ) );
		$out   = array( 'reply_to' => is_email( $email ) && sanitize_email( $email ) === $email ? $email : '' );
		if ( '' !== $email && '' === $out['reply_to'] && function_exists( 'add_settings_error' ) ) {
			add_settings_error( Message::OPTION, 'reply_to', __( 'The "Replies go to" email doesn\'t look right, so replies go to the usual place.', 'ashbi-events' ) );
		}
		foreach ( Message::KINDS as $kind ) {
			$one          = isset( $value[ $kind ] ) && is_array( $value[ $kind ] ) ? $value[ $kind ] : array();
			$out[ $kind ] = array(
				'subject' => mb_substr( trim( (string) preg_replace( '/[\x00-\x1F\x7F]+/', ' ', $text( $one['subject'] ?? '' ) ) ), 0, 200 ),
				'message' => mb_substr( trim( (string) preg_replace( '/[\x00-\x08\x0B-\x1F\x7F]/', '', str_replace( "\r\n", "\n", $text( $one['message'] ?? '' ) ) ) ), 0, 5000 ),
			);
		}
		return $out;
	}

	/**
	 * Tidy the reminders box.
	 *
	 * @param mixed $value What was sent.
	 */
	public static function clean_remind( mixed $value ): string {
		return in_array( $value, array( '1', 'yes' ), true ) ? 'yes' : 'no';
	}

	/**
	 * The screen.
	 */
	public static function screen(): void {
		echo '<div class="wrap ashbev-studio ashbev-admin"><div class="ashbev-studio__header"><div class="ashbev-studio__brand"><h1>' . esc_html__( 'Events settings', 'ashbi-events' ) . '</h1></div></div>';
		settings_errors();
		echo '<form method="post" action="' . esc_url( admin_url( 'options.php' ) ) . '" class="ashbev-panel">';
		settings_fields( 'ashbev_settings' );
		echo self::emails(), self::keep(), self::html(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped where it's built.
		echo '<button class="button button-primary">' . esc_html__( 'Save', 'ashbi-events' ) . '</button></form></div>';
	}

	/**
	 * The box.
	 */
	public static function html(): string {
		return sprintf(
			'<h2>%s</h2><p><label><input type="checkbox" name="%s" value="1"%s> %s</label></p><p>%s</p>',
			esc_html__( 'If you delete this plugin', 'ashbi-events' ),
			esc_attr( self::OPTION ),
			checked( get_option( self::OPTION ), 'yes', false ),
			esc_html__( 'Delete all events, guests and settings too', 'ashbi-events' ),
			esc_html__( 'Leave this off and your events and guests will be here if you come back. Your pages and photos are always kept.', 'ashbi-events' )
			. ( Shop::ready() ? ' ' . esc_html__( 'WooCommerce keeps its orders. Ticket products are kept but made private, so no one can buy a ticket without its date.', 'ashbi-events' ) : '' )
		);
	}

	/**
	 * How long guests are kept.
	 */
	public static function keep(): string {
		$now     = Privacy::months();
		$options = '';
		foreach ( Privacy::CHOICES as $choice ) {
			$label    = 'keep' === $choice
				? __( 'Keep them', 'ashbi-events' )
				/* translators: %d: how many months. */
				: sprintf( _n( '%d month after the date ends', '%d months after the date ends', (int) $choice, 'ashbi-events' ), (int) $choice );
			$options .= sprintf( '<option value="%s"%s>%s</option>', esc_attr( $choice ), selected( $now, $choice, false ), esc_html( $label ) );
		}
		return sprintf(
			'<h2>%s</h2><p><label for="ashbev-keep">%s</label><br><select id="ashbev-keep" name="%s">%s</select></p><p class="description">%s</p>',
			esc_html__( 'Guest details', 'ashbi-events' ),
			esc_html__( 'Delete guests\' names, emails and answers', 'ashbi-events' ),
			esc_attr( Privacy::OPTION ),
			$options,
			esc_html__( 'Old guest details are deleted once a day. To give someone a copy of their bookings, or erase them, go to Tools, then Export Personal Data or Erase Personal Data.', 'ashbi-events' )
			. ( Shop::ready() ? ' ' . esc_html__( 'Ticket buyers\' tickets go with their details. WooCommerce keeps their orders.', 'ashbi-events' ) : '' )
		);
	}

	/**
	 * The emails part.
	 */
	public static function emails(): string {
		$own     = (array) get_option( Message::OPTION, array() );
		$ours    = Message::defaults();
		$mine    = static fn( string $kind, string $key ): string => is_string( $own[ $kind ][ $key ] ?? null ) ? $own[ $kind ][ $key ] : '';
		$html    = '<h2>' . esc_html__( 'Emails to guests', 'ashbi-events' ) . '</h2>';
		$html   .= sprintf(
			'<p><label for="ashbev-reply-to">%s</label><br><input type="email" class="regular-text" id="ashbev-reply-to" name="%s[reply_to]" value="%s" placeholder="%s"></p><p class="description">%s</p>',
			esc_html__( 'Replies go to', 'ashbi-events' ),
			esc_attr( Message::OPTION ),
			esc_attr( is_string( $own['reply_to'] ?? null ) ? $own['reply_to'] : '' ),
			esc_attr( (string) get_option( 'admin_email' ) ),
			esc_html__( 'When a guest answers an email, it goes here. Leave it blank for your site\'s usual address.', 'ashbi-events' )
		);
		$html   .= sprintf(
			'<p><input type="hidden" name="%1$s" value="no"><label><input type="checkbox" name="%1$s" value="1"%2$s> %3$s</label></p>',
			esc_attr( Reminders::OPTION ),
			checked( Reminders::on(), true, false ),
			esc_html__( 'Send everyone with a place a reminder the day before', 'ashbi-events' )
		);
		$html   .= '<p>' . esc_html__( 'Booked, waiting list, got-a-place and reminder emails send themselves. You\'re always asked before guests are emailed about a change.', 'ashbi-events' ) . '</p>';
		$html   .= '<p>' . esc_html__( 'Write your own words for any email, or leave the boxes blank to use ours. The event\'s details and a button to the booking are always added. You can use:', 'ashbi-events' ) . ' <code>' . esc_html( implode( ' ', Message::TAGS ) ) . '</code></p>';
		foreach ( Message::labels() as $kind => $label ) {
			$id    = 'ashbev-email-' . $kind;
			$name  = Message::OPTION . '[' . $kind . ']';
			$html .= sprintf(
				'<fieldset class="ashbev-email"><legend><strong>%1$s</strong></legend><p><label for="%2$s-subject">%3$s</label><br><input type="text" class="large-text" id="%2$s-subject" name="%4$s[subject]" value="%5$s" placeholder="%6$s" maxlength="200"></p><p><label for="%2$s-message">%7$s</label><br><textarea class="large-text" rows="4" id="%2$s-message" name="%4$s[message]" placeholder="%8$s">%9$s</textarea></p></fieldset>',
				esc_html( $label ),
				esc_attr( $id ),
				esc_html__( 'Subject', 'ashbi-events' ),
				esc_attr( $name ),
				esc_attr( $mine( $kind, 'subject' ) ),
				esc_attr( $ours[ $kind ]['subject'] ),
				esc_html__( 'Message', 'ashbi-events' ),
				esc_attr( $ours[ $kind ]['message'] ),
				esc_textarea( $mine( $kind, 'message' ) )
			);
		}
		return $html;
	}
}
