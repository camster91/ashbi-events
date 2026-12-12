<?php
/**
 * The guest list.
 *
 * @package AshbiEvents
 */

declare( strict_types=1 );

namespace Ashbi\Events\Admin;

use Ashbi\Events\Dates\Store as Dates;
use Ashbi\Events\Display\Details;
use Ashbi\Events\Event\Access;
use Ashbi\Events\Event\Fields;
use Ashbi\Events\Guests\Booking;
use Ashbi\Events\Guests\Places;
use Ashbi\Events\Guests\Store;
use Ashbi\Events\Mail\Queue;
use Ashbi\Events\Tickets\Needs;
use Ashbi\Events\Tickets\Shop;
use Ashbi\Events\Tickets\Store as Tickets;
use Ashbi\Events\Tickets\TicketPage;
use Ashbi\Events\Tickets\Types;

defined( 'ABSPATH' ) || exit;

/**
 * Who's coming to a date: find someone, check them in, add or remove people, resend an email, download the list.
 * Every button is a form that posts back to this screen with a nonce; opening a link changes nothing. Removing someone
 * is about that guest only, so nobody else is asked about or emailed, except whoever gets their place.
 *
 * Ticket buyers are guests too, one booking per order. Each of their seats checks in on its own, and they're refunded
 * in WooCommerce, not removed here: removing would leave their tickets valid and their money paid.
 */
final class GuestList {

	public const PAGE = 'ashbev-guests';

	private const NONCE = 'ashbev_guests';

	private const PER_PAGE = 20;

	/**
	 * Someone added by hand who couldn't be, yet: what was typed and why.
	 *
	 * @var array{who?:array,error?:\WP_Error}
	 */
	private static array $tried = array();

	/**
	 * Before the screen shows: do what was asked.
	 */
	public static function load(): void {
		if ( ! isset( $_SERVER['REQUEST_METHOD'] ) || 'POST' !== $_SERVER['REQUEST_METHOD'] ) {
			return;
		}
		check_admin_referer( self::NONCE );
		if ( ! current_user_can( Access::CAP ) ) {
			wp_die( esc_html__( 'You can\'t see guests. Ask whoever runs this site.', 'ashbi-events' ), 403 );
		}
		$date = self::date_id();
		$does = isset( $_POST['do'] ) && is_string( $_POST['do'] ) ? sanitize_key( wp_unslash( $_POST['do'] ) ) : '';
		if ( 'csv' === $does ) {
			self::download( $date );
		}
		if ( 'again_all' === $does ) {
			self::back( self::resend_all( $date ) ? 'resent_all' : 'failed' );
		}
		if ( 'add' === $does ) {
			$who = isset( $_POST['ashbev'] ) && is_array( $_POST['ashbev'] ) ? wp_unslash( $_POST['ashbev'] ) : array(); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Booking::add() checks each field.
			$send = '0' !== ( $who['send'] ?? '1' ); // The box is ticked to start with.
			$got  = self::add( $date, $who, ! empty( $_POST['over'] ), $send );
			if ( is_wp_error( $got ) ) {
				self::$tried = array(
					'who'   => $who,
					'error' => $got,
				);
				return;
			}
			if ( ! $send ) {
				self::back( 'added_quiet' );
			}
			self::back( Queue::failed( array( $got->id ) ) ? 'added_unsent' : 'added' );
		}
		$seat   = in_array( $does, array( 'in_ticket', 'out_ticket' ), true );
		$key    = $seat ? 'ticket' : 'guest';
		$id     = isset( $_POST[ $key ] ) && is_scalar( $_POST[ $key ] ) ? absint( $_POST[ $key ] ) : 0;
		$guest  = $seat ? null : Store::get( $id );
		$line   = $guest ? count( Store::line( $guest->date_id ) ) : 0;
		$got    = self::act( $does, $id );
		$said   = is_wp_error( $got ) ? $got->get_error_code() : $does;
		$moved  = 'remove' === $does && ! is_wp_error( $got ) && 'booked' === $guest->status && count( Store::line( $guest->date_id ) ) < $line;
		$saying = array(
			'remove'     => $moved ? 'removed_next' : 'removed',
			'again'      => 'resent',
			'in_ticket'  => 'in',
			'out_ticket' => 'out',
		);
		$said = $saying[ $said ] ?? $said;
		self::back( in_array( $said, array( 'removed', 'removed_next', 'in', 'out', 'resent', 'not_sent', 'not_needed' ), true ) ? $said : 'failed', in_array( $does, array( 'in', 'out' ), true ) ? $id : 0, $seat ? $id : 0 );
	}

	/**
	 * Do what a button says to a guest, or to one seat of a ticket buyer's, if this person may.
	 *
	 * @param string $does remove, in (check in), out (undo that), again (resend the email that didn't send), or
	 *                     in_ticket and out_ticket (check one ticket in, or undo that). Ticket buyers can't be
	 *                     removed or checked in as a group here: each seat checks in, and refunds are WooCommerce's.
	 * @param int    $id   Booking; for in_ticket and out_ticket, a ticket.
	 * @return int|\WP_Error The booking, or the ticket. Error codes for again: not_sent (it failed again) and
	 *                       not_needed (it's out of date, so it was dropped).
	 */
	public static function act( string $does, int $id ): int|\WP_Error {
		$error = new \WP_Error( 'failed', __( 'That didn\'t work. Reload this page, then try again.', 'ashbi-events' ) );
		if ( 'in_ticket' === $does || 'out_ticket' === $does ) {
			return self::seat( $id, 'in_ticket' === $does ) ? $id : $error;
		}
		$guest = Store::get( $id );
		if ( ! $guest || 'cancelled' === $guest->status || ! self::may( $guest->event_id ) ) {
			return $error;
		}
		if ( in_array( $does, array( 'remove', 'in', 'out' ), true ) && self::ticketed( $guest, Tickets::for_guest( $id ) ) ) {
			return $error;
		}
		switch ( $does ) {
			case 'remove':
				return Booking::cancel( $id ) ? $id : $error;
			case 'in':
			case 'out':
				Booking::check_in( $id, 'in' === $does );
				$now = Store::get( $id );
				$in  = $now && null !== $now->checked_utc && 'booked' === $now->status;
				return $now && ( 'in' === $does ) === $in ? $id : $error;
			case 'again':
				$mail = Queue::failed( array( $id ) )[ $id ] ?? 0;
				if ( ! $mail ) {
					return $error;
				}
				if ( Queue::again( $mail ) ) {
					return $id;
				}
				return ( Queue::failed( array( $id ) )[ $id ] ?? 0 ) === $mail
					? new \WP_Error( 'not_sent', __( 'The email still didn\'t send.', 'ashbi-events' ) )
					: new \WP_Error( 'not_needed', __( 'That email is out of date, so it wasn\'t sent.', 'ashbi-events' ) );
		}
		return $error;
	}

	/**
	 * Check one seat of a ticket buyer's in, or undo that, if this person may: a valid ticket of a booking with a
	 * place, on a date that's on, as on the ticket's own page. The booking itself isn't marked; its seats are counted.
	 *
	 * @param int  $ticket_id Ticket.
	 * @param bool $in        In, or out again.
	 * @return bool It's now as asked.
	 */
	private static function seat( int $ticket_id, bool $in ): bool {
		$ticket = Tickets::get( $ticket_id );
		$guest  = $ticket ? Store::get( $ticket->guest_id ) : null;
		$row    = $guest ? Dates::get( $ticket->date_id ) : null;
		if ( ! $row || 'booked' !== $guest->status || 'valid' !== $ticket->status || 'on' !== $row->status || ! self::may( $guest->event_id ) ) {
			return false;
		}
		Tickets::check_in( $ticket_id, $in );
		$now = Tickets::get( $ticket_id );
		return $now && 'valid' === $now->status && ( null !== $now->checked_utc ) === $in;
	}

	/**
	 * Is this a ticket buyer's booking? It has a ticket for each seat instead of one check-in for the group.
	 *
	 * @param object   $guest   Booking.
	 * @param object[] $tickets Its tickets.
	 */
	private static function ticketed( object $guest, array $tickets ): bool {
		return 'order' === $guest->source || array() !== $tickets;
	}

	/**
	 * "2 Adult, 1 Child": the tickets that aren't cancelled, by type, in the event's order. A type removed since is
	 * "Ticket".
	 *
	 * @param object[] $tickets  A booking's tickets.
	 * @param int      $event_id Event.
	 */
	private static function kinds( array $tickets, int $event_id ): string {
		$names = array();
		foreach ( Types::get( $event_id ) as $id => $type ) {
			$names[ (string) $id ] = $type['name'];
		}
		$count = array_fill_keys( array_keys( $names ), 0 );
		foreach ( $tickets as $ticket ) {
			if ( 'cancelled' !== $ticket->status ) {
				$type           = isset( $names[ (string) $ticket->type ] ) ? (string) $ticket->type : '';
				$count[ $type ] = ( $count[ $type ] ?? 0 ) + 1;
			}
		}
		$parts = array();
		foreach ( array_filter( $count ) as $type => $n ) {
			$parts[] = $n . ' ' . ( '' === (string) $type ? __( 'Ticket', 'ashbi-events' ) : $names[ (string) $type ] );
		}
		return implode( ', ', $parts );
	}

	/**
	 * Queue again every email to a date's guests that didn't send, if this person may.
	 *
	 * @param int $date_id Date.
	 * @return int How many were queued.
	 */
	public static function resend_all( int $date_id ): int {
		$row = Dates::get( $date_id );
		if ( ! $row || ! self::may( $row->event_id ) ) {
			return 0;
		}
		$queued = 0;
		foreach ( Queue::failed( array_column( Store::for_date( $date_id ), 'id' ) ) as $mail ) {
			$queued += Queue::again( $mail, false ) ? 1 : 0;
		}
		return $queued;
	}

	/**
	 * Says at the top of the Events and Guests screens when emails to guests didn't send, with a link to who.
	 */
	public static function unsent(): string {
		if ( ! current_user_can( Access::CAP ) ) {
			return '';
		}
		$dates = Queue::unsent();
		$count = array_sum( $dates );
		if ( ! $count ) {
			return '';
		}
		$link = 1 === count( $dates ) ? Menu::url( self::PAGE, array( 'date' => array_key_first( $dates ) ) ) : Menu::url( self::PAGE );
		return sprintf(
			'<div class="notice inline notice-warning" role="status"><p>%s <a href="%s">%s</a></p></div>',
			esc_html( self::missed( $count ) . '.' ),
			esc_url( $link ),
			esc_html__( 'See who', 'ashbi-events' )
		);
	}

	/**
	 * "3 emails didn't send".
	 *
	 * @param int $count How many.
	 */
	private static function missed( int $count ): string {
		/* translators: %d: how many emails. */
		return sprintf( _n( '%d email didn\'t send', '%d emails didn\'t send', $count, 'ashbi-events' ), $count );
	}

	/**
	 * Add someone by hand, if this person may.
	 *
	 * @param int   $date_id Date.
	 * @param array $who     name, email and seats, as typed.
	 * @param bool  $over    Even if it's full.
	 * @param bool  $send    Email them their booking.
	 * @return object|\WP_Error As Booking::add().
	 */
	public static function add( int $date_id, array $who, bool $over, bool $send = true ): object {
		$row = Dates::get( $date_id );
		if ( ! $row || ! self::may( $row->event_id ) ) {
			return new \WP_Error( 'failed', __( 'That didn\'t work. Reload this page, then try again.', 'ashbi-events' ) );
		}
		return Booking::add( $date_id, $who, $over, $send );
	}

	/**
	 * A date's guests, as a spreadsheet: UTF-8 with the mark Excel looks for, a header row, a line per booking. Anything
	 * a spreadsheet would run as a formula starts with an apostrophe, so it's only text. For a ticket event, or a date
	 * with orders, each line also has its order and tickets, and a ticket buyer's "Checked in" is when their first seat
	 * came.
	 *
	 * @param int $date_id Date.
	 */
	public static function csv( int $date_id ): string {
		$row     = Dates::get( $date_id );
		$ask     = $row ? Fields::get( $row->event_id )['question'] : '';
		$rows    = $row ? Store::for_date( $date_id ) : array();
		$asked   = '' !== $ask || array_filter( array_column( $rows, 'answer' ) );
		$tickets = Tickets::for_guests( array_column( $rows, 'id' ) );
		$sold    = $row && ( Places::sells( $row->event_id ) || array_filter( array_column( $rows, 'order_id' ) ) );
		$head    = array( __( 'Name', 'ashbi-events' ), __( 'Email', 'ashbi-events' ), __( 'People', 'ashbi-events' ) );
		if ( $sold ) {
			array_push( $head, __( 'Order', 'ashbi-events' ), __( 'Tickets', 'ashbi-events' ) );
		}
		array_push( $head, __( 'Status', 'ashbi-events' ), __( 'Checked in', 'ashbi-events' ), __( 'Signed up', 'ashbi-events' ) );
		if ( $asked ) {
			$head[] = '' !== $ask ? $ask : __( 'Answer', 'ashbi-events' );
		}
		$out = "\xEF\xBB\xBF" . self::line( $head );
		foreach ( $rows as $guest ) {
			$mine    = $tickets[ $guest->id ] ?? array();
			$checked = $guest->checked_utc;
			if ( self::ticketed( $guest, $mine ) ) {
				$times   = array_filter( array_map( static fn( object $t ): ?string => 'valid' === $t->status ? $t->checked_utc : null, $mine ) );
				$checked = $times ? min( $times ) : null;
			}
			$cells = array( $guest->name, $guest->email, (string) $guest->seats );
			if ( $sold ) {
				array_push( $cells, $guest->order_id ? Shop::number( $guest->order_id ) : '', self::kinds( $mine, $guest->event_id ) );
			}
			array_push(
				$cells,
				self::status( $guest ),
				$checked ? self::local( $checked, 'Y-m-d H:i' ) : '',
				self::local( $guest->created_utc, 'Y-m-d H:i' )
			);
			if ( $asked ) {
				$cells[] = $guest->answer;
			}
			$out .= self::line( $cells );
		}
		return $out;
	}

	/**
	 * Where a booking stands, in a word or two: Coming, Waiting, Waiting for payment or Payment time ran out.
	 *
	 * @param object $guest Booking.
	 */
	private static function status( object $guest ): string {
		if ( 'waiting' === $guest->status ) {
			return __( 'Waiting', 'ashbi-events' );
		}
		if ( 'held' === $guest->status ) {
			return Store::paying_for( $guest ) ? __( 'Waiting for payment', 'ashbi-events' ) : __( 'Payment time ran out', 'ashbi-events' );
		}
		return __( 'Coming', 'ashbi-events' );
	}

	/**
	 * The screen.
	 */
	public static function screen(): void {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- only reads what to show.
		$args = array( 'date' => self::date_id() );
		foreach ( array( 's', 'paged' ) as $key ) {
			$args[ $key ] = isset( $_GET[ $key ] ) && is_string( $_GET[ $key ] ) ? sanitize_text_field( wp_unslash( $_GET[ $key ] ) ) : '';
		}
		// phpcs:enable
		echo '<div class="wrap ashbev-studio ashbev-admin ashbev-guests">';
		echo '<div class="ashbev-studio__header"><div class="ashbev-studio__brand"><h1>' . esc_html__( 'Guests', 'ashbi-events' ) . '</h1></div>';
		if ( $args['date'] ) {
			printf( '<div class="ashbev-studio__actions"><a class="button" href="%s">%s</a></div>', esc_url( Menu::url( self::PAGE ) ), esc_html__( 'All dates', 'ashbi-events' ) );
		}
		echo '</div>';
		echo Menu::notice(), self::unsent(), Needs::panel(), self::html( $args ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped where it's built.
		echo '</div>';
	}

	/**
	 * What's on the screen.
	 *
	 * @param array $args date, s (search) and paged.
	 */
	public static function html( array $args ): string {
		if ( ! current_user_can( Access::CAP ) ) {
			return '';
		}
		$date = (int) ( $args['date'] ?? 0 );
		if ( ! $date ) {
			return self::dates( max( 1, (int) ( $args['paged'] ?? 1 ) ) );
		}
		$row = Dates::get( $date );
		if ( ! $row || ! self::may( $row->event_id ) ) {
			return self::nothing( __( 'We couldn\'t find that date. It may have been deleted.', 'ashbi-events' ) );
		}
		$search  = trim( (string) ( $args['s'] ?? '' ) );
		$event   = Fields::get( $row->event_id );
		$all     = Store::for_date( $date );
		$shown   = '' === $search ? $all : Store::for_date( $date, $search );
		$tickets = Tickets::for_guests( array_column( $all, 'id' ) );
		$place   = Details::place( $row, $event );
		$missed  = count( Queue::failed( array_column( $all, 'id' ) ) );

		$html = sprintf(
			'<div class="ashbev-guests__head"><div><h2>%s</h2><p>%s</p><p class="ashbev-guests__numbers"><strong>%s</strong>%s</p></div>%s</div>',
			esc_html( '' !== $event['name'] ? $event['name'] : __( '(no name)', 'ashbi-events' ) ),
			esc_html( Details::when( $row ) . ( '' !== $place ? ' · ' . $place : '' ) ) . ( 'cancelled' === $row->status ? ' <strong class="ashbev-tag">' . esc_html__( 'Cancelled', 'ashbi-events' ) . '</strong>' : '' ),
			esc_html( self::numbers( $row, self::count( $all, $tickets ), true ) ),
			$missed ? ' <strong class="ashbev-tag">' . esc_html( self::missed( $missed ) ) . '</strong>' : '',
			$all ? '<div class="ashbev-guests__tools">'
				. ( $missed ? self::form( $date, '<button class="button" name="do" value="again_all">' . esc_html__( 'Resend all that didn\'t send', 'ashbi-events' ) . '</button>' ) : '' )
				. self::form( $date, '<input type="hidden" name="do" value="csv"><button class="button">' . esc_html__( 'Download the list', 'ashbi-events' ) . '</button>', 'ashbev-guests__download' )
				. '</div>' : ''
		);
		$html .= sprintf(
			'<form class="ashbev-find" method="get" action="%1$s" role="search"><input type="hidden" name="page" value="%2$s"><input type="hidden" name="date" value="%3$d"><label class="screen-reader-text" for="ashbev-guest-find">%4$s</label><input type="search" id="ashbev-guest-find" name="s" value="%5$s" placeholder="%4$s"><button class="button">%6$s</button></form>',
			esc_url( admin_url( 'admin.php' ) ),
			esc_attr( self::PAGE ),
			$date,
			esc_attr__( 'Find a guest by name or email', 'ashbi-events' ),
			esc_attr( $search ),
			esc_html__( 'Find', 'ashbi-events' )
		);
		if ( '' !== $search ) {
			$html .= sprintf( '<p><a href="%s">%s</a></p>', esc_url( Menu::url( self::PAGE, array( 'date' => $date ) ) ), esc_html__( 'Show everyone', 'ashbi-events' ) );
		}

		if ( $shown ) {
			// phpcs:disable WordPress.Security.NonceVerification.Recommended -- only says where the focus goes back to.
			$focus = array(
				'guest'  => isset( $_GET['ashbev_seen'] ) && is_scalar( $_GET['ashbev_seen'] ) ? absint( $_GET['ashbev_seen'] ) : 0,
				'ticket' => isset( $_GET['ashbev_ticket'] ) && is_scalar( $_GET['ashbev_ticket'] ) ? absint( $_GET['ashbev_ticket'] ) : 0,
			);
			// phpcs:enable
			$failed = Queue::failed( array_column( $shown, 'id' ) );
			$html  .= '<ul class="ashbev-rows ashbev-guests__list">';
			foreach ( $shown as $guest ) {
				$html .= self::guest( $guest, $row, $event['question'], $tickets[ $guest->id ] ?? array(), isset( $failed[ $guest->id ] ), $focus );
			}
			$html .= '</ul>';
		} else {
			$html .= self::nothing( '' !== $search ? __( 'Nobody matches. Check the spelling, or try part of their email.', 'ashbi-events' ) : __( 'Nobody has signed up yet.', 'ashbi-events' ) );
		}

		if ( 'on' === $row->status && Places::counted( $row->event_id ) ) {
			$html .= self::adding( $date, Places::sells( $row->event_id ) );
		}
		return $html;
	}

	/**
	 * One guest. A ticket buyer has their order, their tickets and a check-in for each seat, and is refunded in
	 * WooCommerce instead of removed.
	 *
	 * @param object   $guest    Booking.
	 * @param object   $row      Its date.
	 * @param string   $question The owner's question.
	 * @param object[] $tickets  Its tickets.
	 * @param bool     $failed   Their latest email didn't send.
	 * @param int[]    $focus    guest and ticket: whose button was pressed last, to put the focus back.
	 */
	private static function guest( object $guest, object $row, string $question, array $tickets, bool $failed, array $focus ): string {
		$name     = $guest->name;
		$sr       = static fn( string $text ): string => ' <span class="screen-reader-text">' . esc_html( $text ) . '</span>';
		$ticketed = self::ticketed( $guest, $tickets );
		$about    = esc_html(
			$guest->email . ' · ' . ( $ticketed
				/* translators: %d: how many tickets. */
				? sprintf( _n( '%d ticket', '%d tickets', $guest->seats, 'ashbi-events' ), $guest->seats )
				/* translators: %d: how many people. */
				: sprintf( _n( '%d person', '%d people', $guest->seats, 'ashbi-events' ), $guest->seats ) )
		);
		$order = '';
		if ( $ticketed ) {
			$parts = array();
			if ( $guest->order_id ) {
				/* translators: %s: an order's number, such as #123. */
				$parts[] = Shop::link( $guest->order_id, esc_html( sprintf( __( 'Order %s', 'ashbi-events' ), Shop::number( $guest->order_id ) ) ) );
			}
			$kinds = self::kinds( $tickets, $guest->event_id );
			if ( '' !== $kinds ) {
				$parts[] = esc_html( $kinds );
			}
			$order = $parts ? '<span>' . implode( ' · ', $parts ) . '</span>' : '';
		}
		$door  = array_filter( $tickets, static fn( object $t ): bool => 'valid' === $t->status && 'door' === $t->pay );
		$facts = '';
		if ( 'waiting' === $guest->status ) {
			$facts .= '<strong class="ashbev-tag is-waiting">' . esc_html__( 'Waiting', 'ashbi-events' ) . '</strong> ';
		}
		if ( 'held' === $guest->status ) {
			$facts .= Store::paying_for( $guest )
				? '<strong class="ashbev-tag is-waiting">' . esc_html__( 'Waiting for payment', 'ashbi-events' ) . '</strong> '
				: '<strong class="ashbev-tag">' . esc_html__( 'Payment time ran out', 'ashbi-events' ) . '</strong> ';
		}
		if ( 'booked' === $guest->status && $door ) {
			$facts .= '<strong class="ashbev-tag">' . esc_html__( 'Pay at the door', 'ashbi-events' ) . '</strong> ';
		}
		if ( $guest->checked_utc && ! $ticketed ) {
			/* translators: %s: a time. */
			$facts .= '<strong class="ashbev-tag is-in">' . esc_html( sprintf( __( 'Checked in at %s', 'ashbi-events' ), self::local( $guest->checked_utc, (string) get_option( 'time_format' ) ) ) ) . '</strong> ';
		}
		if ( $failed ) {
			$facts .= '<strong class="ashbev-tag">' . esc_html__( 'Email didn\'t send', 'ashbi-events' ) . '</strong>';
		}
		$answer = '' !== $guest->answer ? '<span>' . esc_html( ( '' !== $question ? $question : __( 'Answer', 'ashbi-events' ) ) . ' ' . $guest->answer ) . '</span>' : '';

		$buttons = '';
		if ( 'booked' === $guest->status && ! $ticketed ) {
			$in       = null === $guest->checked_utc;
			$buttons .= self::form(
				$guest->date_id,
				sprintf(
					'<input type="hidden" name="guest" value="%d"><button class="button%s" name="do" value="%s"%s>%s</button>',
					$guest->id,
					$in ? ' button-primary' : '',
					$in ? 'in' : 'out',
					$focus['guest'] === $guest->id ? ' autofocus' : '',
					$in ? esc_html__( 'Check in', 'ashbi-events' ) . $sr( $name ) : esc_html__( 'Undo', 'ashbi-events' ) . $sr( sprintf( /* translators: %s: a name. */ __( 'check-in for %s', 'ashbi-events' ), $name ) )
				)
			);
		}
		if ( $failed ) {
			$buttons .= self::form( $guest->date_id, sprintf( '<input type="hidden" name="guest" value="%d"><button class="button" name="do" value="again">%s</button>', $guest->id, esc_html__( 'Resend', 'ashbi-events' ) . $sr( sprintf( /* translators: %s: a name. */ __( 'email to %s', 'ashbi-events' ), $name ) ) ) );
		}
		if ( ! $ticketed ) {
			$buttons .= sprintf(
				'<details class="ashbev-guest__remove"><summary class="button">%s</summary>%s</details>',
				esc_html__( 'Remove', 'ashbi-events' ) . $sr( $name ),
				self::form(
					$guest->date_id,
					sprintf(
						'<input type="hidden" name="guest" value="%d"><p>%s</p><button class="button" name="do" value="remove">%s</button>',
						$guest->id,
						/* translators: %s: a name. */
						esc_html( sprintf( 'waiting' === $guest->status ? __( 'Take %s off the waiting list?', 'ashbi-events' ) : __( 'Remove %s? Their place goes to the next person waiting.', 'ashbi-events' ), $name ) ),
						esc_html__( 'Yes, remove', 'ashbi-events' ) . $sr( $name )
					)
				)
			);
		} elseif ( 'booked' === $guest->status && $guest->order_id ) {
			// Removing here would leave their tickets valid and their money paid. A refund in WooCommerce does both.
			$refund   = esc_html__( 'Refund in WooCommerce', 'ashbi-events' ) . $sr( $name );
			$linked   = Shop::link( $guest->order_id, $refund, 'button' );
			$buttons .= $linked !== $refund ? $linked : '<span class="ashbev-guest__refund">' . $refund . '</span>';
		}

		return sprintf(
			'<li class="ashbev-row ashbev-guest" id="ashbev-guest-%d"><div class="ashbev-row__what"><strong>%s</strong><span>%s</span>%s%s%s</div><div class="ashbev-row__buttons">%s</div>%s</li>',
			$guest->id,
			esc_html( $name ),
			$about,
			$order,
			$answer,
			'' !== $facts ? '<span>' . $facts . '</span>' : '',
			$buttons,
			$ticketed && 'booked' === $guest->status && 'on' === $row->status ? self::seats( $guest, $tickets, $focus['ticket'] ) : ''
		);
	}

	/**
	 * A ticket buyer's seats, each with its own check-in. Cancelled tickets aren't shown.
	 *
	 * @param object   $guest   Booking.
	 * @param object[] $tickets Its tickets.
	 * @param int      $focus   The ticket whose button was pressed last.
	 */
	private static function seats( object $guest, array $tickets, int $focus ): string {
		$labels = TicketPage::labels( $tickets, $guest->event_id );
		$sr     = static fn( string $text ): string => ' <span class="screen-reader-text">' . esc_html( $text ) . '</span>';
		$html   = '';
		foreach ( $tickets as $ticket ) {
			if ( 'valid' !== $ticket->status ) {
				continue;
			}
			$label = $labels[ $ticket->id ];
			$whose = $label . ', ' . $guest->name;
			$in    = null === $ticket->checked_utc;
			$html .= sprintf(
				'<li><span class="ashbev-guest__seat">%s</span>%s%s</li>',
				esc_html( $label ),
				/* translators: %s: a time. */
				$in ? '' : ' <strong class="ashbev-tag is-in">' . esc_html( sprintf( __( 'Checked in at %s', 'ashbi-events' ), self::local( $ticket->checked_utc, (string) get_option( 'time_format' ) ) ) ) . '</strong>',
				self::form(
					$guest->date_id,
					sprintf(
						'<input type="hidden" name="ticket" value="%d"><button class="button%s" name="do" value="%s"%s>%s</button>',
						$ticket->id,
						$in ? ' button-primary' : '',
						$in ? 'in_ticket' : 'out_ticket',
						$focus === $ticket->id ? ' autofocus' : '',
						$in ? esc_html__( 'Check in', 'ashbi-events' ) . $sr( $whose ) : esc_html__( 'Undo', 'ashbi-events' ) . $sr( sprintf( /* translators: %s: a ticket and a name. */ __( 'check-in for %s', 'ashbi-events' ), $whose ) )
					)
				)
			);
		}
		/* translators: %s: a name. */
		return '' === $html ? '' : '<ul class="ashbev-guest__tickets" aria-label="' . esc_attr( sprintf( __( 'Tickets for %s', 'ashbi-events' ), $guest->name ) ) . '">' . $html . '</ul>';
	}

	/**
	 * Adding someone by hand. Open, with what was typed, when it didn't work. At a ticket event, it's a free booking
	 * that checks in as a group.
	 *
	 * @param int  $date_id Date.
	 * @param bool $sells   It's a ticket event.
	 */
	private static function adding( int $date_id, bool $sells = false ): string {
		$who   = self::$tried['who'] ?? array();
		$error = self::$tried['error'] ?? null;
		$value = static fn( string $key ): string => is_scalar( $who[ $key ] ?? null ) ? (string) $who[ $key ] : '';
		$codes = $error ? $error->get_error_codes() : array();
		$bad   = static fn( string $key ): string => in_array( $key, $codes, true ) ? ' aria-invalid="true" aria-describedby="ashbev-add-wrong"' : '';
		$full  = in_array( 'full', $codes, true );

		$said = '';
		if ( $full ) {
			$left = (int) $error->get_error_data( 'full' );
			$said = $left
				/* translators: %d: how many places. */
				? sprintf( _n( 'Only %d spot left. Add them anyway?', 'Only %d spots left. Add them anyway?', $left, 'ashbi-events' ), $left )
				: __( 'This date is full. Add them anyway?', 'ashbi-events' );
		} elseif ( $error ) {
			$said = implode( ' ', $error->get_error_messages() );
		}

		$seats = '';
		for ( $i = 1; $i <= Booking::MOST; $i++ ) {
			$seats .= sprintf( '<option value="%1$d"%2$s>%1$d</option>', $i, selected( (int) $value( 'seats' ), $i, false ) );
		}
		$inner = '<input type="hidden" name="do" value="add">';
		$inner .= '' !== $said ? '<div class="notice inline notice-' . ( $full ? 'warning' : 'error' ) . '" role="alert" id="ashbev-add-wrong"><p>' . esc_html( $said ) . '</p></div>' : '';
		$inner .= sprintf(
			'<p><label for="ashbev-add-name">%s</label><input type="text" id="ashbev-add-name" name="ashbev[name]" value="%s" maxlength="100" autocomplete="off" required%s></p>',
			esc_html__( 'Name', 'ashbi-events' ),
			esc_attr( $value( 'name' ) ),
			$bad( 'name' )
		);
		$inner .= sprintf(
			'<p><label for="ashbev-add-email">%s</label><input type="email" id="ashbev-add-email" name="ashbev[email]" value="%s" autocomplete="off" required%s></p>',
			esc_html__( 'Email', 'ashbi-events' ),
			esc_attr( $value( 'email' ) ),
			$bad( 'email' ) . $bad( 'again' )
		);
		$inner .= sprintf( '<p><label for="ashbev-add-seats">%s</label><select id="ashbev-add-seats" name="ashbev[seats]"%s>%s</select></p>', esc_html__( 'People', 'ashbi-events' ), $bad( 'seats' ), $seats );
		// An unticked box sends nothing, so the hidden 0 says so; a ticked one's 1 comes after it and wins.
		$inner .= sprintf(
			'<p><input type="hidden" name="ashbev[send]" value="0"><label><input type="checkbox" name="ashbev[send]" value="1"%s> %s</label></p>',
			'0' === $value( 'send' ) ? '' : ' checked',
			esc_html__( 'Email them their booking', 'ashbi-events' )
		);
		// Plain Add comes first: pressing Enter in a field uses the first button, and going over must be pressed for.
		$inner .= '<p class="ashbev-panel__do"><button class="button' . ( $full ? '' : ' button-primary' ) . '">' . esc_html__( 'Add', 'ashbi-events' ) . '</button>' . ( $full ? ' <button class="button button-primary" name="over" value="1">' . esc_html__( 'Add anyway', 'ashbi-events' ) . '</button>' : '' ) . '</p>';
		$inner .= '<p class="description">' . esc_html__( 'The email has their booking, with a link to cancel.', 'ashbi-events' ) . ( $sells ? ' ' . esc_html__( 'They don\'t pay or get tickets: they check in as a group.', 'ashbi-events' ) : '' ) . '</p>';

		return sprintf(
			'<details class="ashbev-panel ashbev-guests__add"%s><summary>%s</summary>%s</details>',
			self::$tried ? ' open' : '',
			esc_html__( 'Add someone by hand', 'ashbi-events' ),
			self::form( $date_id, $inner )
		);
	}

	/**
	 * Upcoming dates people sign up for, with their numbers.
	 *
	 * @param int $page Page.
	 */
	private static function dates( int $page ): string {
		$args  = array(
			'any_status' => true,
			'guests'     => true,
		);
		$total = Dates::count( $args );
		$rows  = Dates::find(
			$args + array(
				'limit'  => self::PER_PAGE,
				'offset' => ( $page - 1 ) * self::PER_PAGE,
			)
		);
		if ( ! $rows ) {
			return self::nothing( __( 'Nothing coming up that people sign up for. To take sign-ups, edit an event and pick "Sign up here (RSVP)".', 'ashbi-events' ) );
		}
		$counts = Store::seats( array_column( $rows, 'id' ) );
		$paying = Store::paying( array_column( $rows, 'id' ) );
		$missed = Queue::unsent();
		$html   = '<ul class="ashbev-rows">';
		foreach ( $rows as $row ) {
			$name  = wp_specialchars_decode( get_post_field( 'post_title', $row->event_id ), ENT_QUOTES );
			$name  = '' === $name ? __( '(no name)', 'ashbi-events' ) : $name;
			$link  = Menu::url( self::PAGE, array( 'date' => $row->id ) );
			$html .= sprintf(
				'<li class="ashbev-row"><div class="ashbev-row__what"><strong><a href="%s">%s</a></strong><span>%s</span><span>%s</span></div></li>',
				esc_url( $link ),
				esc_html( $name ),
				esc_html( Details::when( $row ) ) . ( 'cancelled' === $row->status ? ' <strong class="ashbev-tag">' . esc_html__( 'Cancelled', 'ashbi-events' ) . '</strong>' : '' ),
				esc_html(
					self::numbers(
						$row,
						array(
							// Store::seats() counts held seats as taken; here they're said apart.
							'booked'  => $counts[ $row->id ]['booked'] - $paying[ $row->id ],
							'waiting' => $counts[ $row->id ]['waiting'],
							'held'    => $paying[ $row->id ],
						)
					)
				) . ( isset( $missed[ $row->id ] ) ? ' <strong class="ashbev-tag">' . esc_html( self::missed( $missed[ $row->id ] ) ) . '</strong>' : '' )
			);
		}
		$html .= '</ul>';
		$links = paginate_links(
			array(
				'base'    => str_replace( '999999', '%#%', esc_url( Menu::url( self::PAGE, array( 'paged' => 999999 ) ) ) ),
				'format'  => '',
				'current' => $page,
				'total'   => (int) ceil( $total / self::PER_PAGE ),
			)
		);
		return $html . ( $links ? '<nav class="ashbev-pages" aria-label="' . esc_attr__( 'Pages', 'ashbi-events' ) . '">' . $links . '</nav>' : '' );
	}

	/**
	 * A date's people, counted: with a place, waiting, waiting for payment (a hold that hasn't run out), and checked
	 * in. A ticket buyer counts each seat checked in; anyone else, their group.
	 *
	 * @param object[]            $guests  Its bookings.
	 * @param array<int,object[]> $tickets Their tickets, by booking.
	 * @return array{booked:int,waiting:int,held:int,here:int}
	 */
	private static function count( array $guests, array $tickets ): array {
		$out = array(
			'booked'  => 0,
			'waiting' => 0,
			'held'    => 0,
			'here'    => 0,
		);
		foreach ( $guests as $guest ) {
			if ( 'waiting' === $guest->status ) {
				$out['waiting'] += $guest->seats;
				continue;
			}
			if ( 'held' === $guest->status ) {
				$out['held'] += Store::paying_for( $guest ) ? $guest->seats : 0;
				continue;
			}
			$mine           = $tickets[ $guest->id ] ?? array();
			$out['booked'] += $guest->seats;
			if ( self::ticketed( $guest, $mine ) ) {
				$out['here'] += count( array_filter( $mine, static fn( object $t ): bool => 'valid' === $t->status && null !== $t->checked_utc ) );
			} else {
				$out['here'] += $guest->checked_utc ? $guest->seats : 0;
			}
		}
		return $out;
	}

	/**
	 * "23 of 40 people, 2 waiting, 5 checked in". A ticket event says how many seats wait for payment instead of who's
	 * on a waiting list: "23 of 40 people, 3 waiting for payment".
	 *
	 * @param object $row     Date.
	 * @param array  $n       From count(), or as much of it as is known.
	 * @param bool   $checked Say how many are checked in.
	 */
	private static function numbers( object $row, array $n, bool $checked = false ): string {
		$booked  = (int) ( $n['booked'] ?? 0 );
		$waiting = (int) ( $n['waiting'] ?? 0 );
		$held    = (int) ( $n['held'] ?? 0 );
		$most    = Places::capacity( $row );
		$sells   = Places::sells( $row->event_id );
		$parts   = array(
			null === $most
				/* translators: %d: how many people. */
				? sprintf( _n( '%d person', '%d people', $booked, 'ashbi-events' ), $booked )
				/* translators: 1: how many people. 2: how many fit. */
				: sprintf( _n( '%1$d of %2$d person', '%1$d of %2$d people', $most, 'ashbi-events' ), $booked, $most ),
		);
		if ( $waiting || ( null !== $most && ! $sells ) ) {
			/* translators: %d: how many people. */
			$parts[] = sprintf( __( '%d waiting', 'ashbi-events' ), $waiting );
		}
		if ( $held || $sells ) {
			/* translators: %d: how many seats. */
			$parts[] = sprintf( __( '%d waiting for payment', 'ashbi-events' ), $held );
		}
		if ( $checked ) {
			/* translators: %d: how many people. */
			$parts[] = sprintf( __( '%d checked in', 'ashbi-events' ), (int) ( $n['here'] ?? 0 ) );
		}
		return implode( ', ', $parts );
	}

	/**
	 * A form that posts back to a date's guest list, with the nonce.
	 *
	 * @param int    $date_id Date.
	 * @param string $inner   HTML.
	 * @param string $class   Class.
	 */
	private static function form( int $date_id, string $inner, string $class = '' ): string {
		return sprintf(
			'<form method="post" action="%s"%s>%s%s</form>',
			esc_url( Menu::url( self::PAGE, array( 'date' => $date_id ) ) ),
			'' !== $class ? ' class="' . esc_attr( $class ) . '"' : '',
			str_replace( ' id="_wpnonce"', '', wp_nonce_field( self::NONCE, '_wpnonce', true, false ) ),
			$inner
		);
	}

	/**
	 * Send the download, and stop.
	 *
	 * @param int $date_id Date.
	 */
	private static function download( int $date_id ): void {
		$row = Dates::get( $date_id );
		if ( ! $row || ! self::may( $row->event_id ) ) {
			wp_die( esc_html__( 'We couldn\'t find that date. It may have been deleted.', 'ashbi-events' ), 404 );
		}
		$name = sanitize_title( Fields::get( $row->event_id )['name'] . ' ' . substr( $row->start_local, 0, 10 ) );
		nocache_headers();
		header( 'Cache-Control: no-store, no-cache, must-revalidate, max-age=0, private' );
		header( 'Content-Type: text/csv; charset=utf-8' );
		header( 'Content-Disposition: attachment; filename="' . ( '' !== $name ? $name : 'event' ) . '-guests.csv"' );
		header( 'X-Content-Type-Options: nosniff' );
		echo self::csv( $date_id ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- a spreadsheet file, not a page. Formulas are made harmless in csv().
		exit;
	}

	/**
	 * Go back to where the button was, saying what happened.
	 *
	 * @param string $said Message, for Menu::notice().
	 * @param int    $seen The guest whose button it was, to put the focus back.
	 * @param int    $seat The ticket whose button it was, likewise.
	 */
	private static function back( string $said, int $seen = 0, int $seat = 0 ): void {
		$back = wp_get_referer();
		$back = $back ? remove_query_arg( array( 'ashbev_said', 'ashbev_seen', 'ashbev_ticket' ), $back ) : Menu::url( self::PAGE, array( 'date' => self::date_id() ) );
		$args = array( 'ashbev_said' => $said );
		if ( $seen ) {
			$args['ashbev_seen'] = $seen;
		}
		if ( $seat ) {
			$args['ashbev_ticket'] = $seat;
		}
		wp_safe_redirect( add_query_arg( $args, $back ) ); // No #fragment: browsers skip autofocus when there's one.
		exit;
	}

	/**
	 * May this person see and change this event's guests?
	 *
	 * @param int $event_id Event.
	 */
	private static function may( int $event_id ): bool {
		return current_user_can( Access::CAP ) && current_user_can( 'edit_post', $event_id );
	}

	/**
	 * The date in the address.
	 */
	private static function date_id(): int {
		return isset( $_GET['date'] ) && is_scalar( $_GET['date'] ) ? absint( $_GET['date'] ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- only says which date.
	}

	/**
	 * A time from the database, in the site's time zone.
	 *
	 * @param string $utc    UTC.
	 * @param string $format Format.
	 */
	private static function local( string $utc, string $format ): string {
		return (string) wp_date( $format, (int) strtotime( $utc . ' UTC' ) );
	}

	/**
	 * One line of the spreadsheet.
	 *
	 * @param string[] $cells Cells.
	 */
	private static function line( array $cells ): string {
		$quote = static function ( string $cell ): string {
			if ( '' !== $cell && in_array( $cell[0], array( '=', '+', '-', '@', "\t", "\r" ), true ) ) {
				$cell = "'" . $cell;
			}
			return '"' . str_replace( '"', '""', $cell ) . '"';
		};
		return implode( ',', array_map( $quote, $cells ) ) . "\r\n";
	}

	/**
	 * Says a list is empty.
	 *
	 * @param string $text Text.
	 */
	private static function nothing( string $text ): string {
		return '<p class="ashbev-nothing">' . esc_html( $text ) . '</p>';
	}
}
