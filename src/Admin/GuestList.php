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

defined( 'ABSPATH' ) || exit;

/**
 * Who's coming to a date: find someone, check them in, add or remove people, resend an email, download the list.
 * Every button is a form that posts back to this screen with a nonce; opening a link changes nothing. Removing someone
 * is about that guest only, so nobody else is asked about or emailed, except whoever gets their place.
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
		$id     = isset( $_POST['guest'] ) && is_scalar( $_POST['guest'] ) ? absint( $_POST['guest'] ) : 0;
		$guest  = Store::get( $id );
		$line   = $guest ? count( Store::line( $guest->date_id ) ) : 0;
		$got    = self::act( $does, $id );
		$said   = is_wp_error( $got ) ? $got->get_error_code() : $does;
		$moved  = 'remove' === $does && ! is_wp_error( $got ) && 'booked' === $guest->status && count( Store::line( $guest->date_id ) ) < $line;
		$saying = array(
			'remove' => $moved ? 'removed_next' : 'removed',
			'again'  => 'resent',
		);
		$said = $saying[ $said ] ?? $said;
		self::back( in_array( $said, array( 'removed', 'removed_next', 'in', 'out', 'resent', 'not_sent', 'not_needed' ), true ) ? $said : 'failed', in_array( $does, array( 'in', 'out' ), true ) ? $id : 0 );
	}

	/**
	 * Do what a button says to a guest, if this person may.
	 *
	 * @param string $does remove, in (check in), out (undo that) or again (resend the email that didn't send).
	 * @param int    $id   Booking.
	 * @return int|\WP_Error The booking. Error codes for again: not_sent (it failed again) and not_needed (it's out
	 *                       of date, so it was dropped).
	 */
	public static function act( string $does, int $id ): int|\WP_Error {
		$error = new \WP_Error( 'failed', __( 'That didn\'t work. Reload this page, then try again.', 'ashbi-events' ) );
		$guest = Store::get( $id );
		if ( ! $guest || 'cancelled' === $guest->status || ! self::may( $guest->event_id ) ) {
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
	 * a spreadsheet would run as a formula starts with an apostrophe, so it's only text.
	 *
	 * @param int $date_id Date.
	 */
	public static function csv( int $date_id ): string {
		$row   = Dates::get( $date_id );
		$ask   = $row ? Fields::get( $row->event_id )['question'] : '';
		$rows  = $row ? Store::for_date( $date_id ) : array();
		$asked = '' !== $ask || array_filter( array_column( $rows, 'answer' ) );
		$head  = array( __( 'Name', 'ashbi-events' ), __( 'Email', 'ashbi-events' ), __( 'People', 'ashbi-events' ), __( 'Status', 'ashbi-events' ), __( 'Checked in', 'ashbi-events' ), __( 'Signed up', 'ashbi-events' ) );
		if ( $asked ) {
			$head[] = '' !== $ask ? $ask : __( 'Answer', 'ashbi-events' );
		}
		$out = "\xEF\xBB\xBF" . self::line( $head );
		foreach ( $rows as $guest ) {
			$cells = array(
				$guest->name,
				$guest->email,
				(string) $guest->seats,
				'waiting' === $guest->status ? __( 'Waiting', 'ashbi-events' ) : __( 'Coming', 'ashbi-events' ),
				$guest->checked_utc ? self::local( $guest->checked_utc, 'Y-m-d H:i' ) : '',
				self::local( $guest->created_utc, 'Y-m-d H:i' ),
			);
			if ( $asked ) {
				$cells[] = $guest->answer;
			}
			$out .= self::line( $cells );
		}
		return $out;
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
		$search = trim( (string) ( $args['s'] ?? '' ) );
		$event  = Fields::get( $row->event_id );
		$all    = Store::for_date( $date );
		$shown  = '' === $search ? $all : Store::for_date( $date, $search );
		$place  = Details::place( $row, $event );
		$missed = count( Queue::failed( array_column( $all, 'id' ) ) );

		$html = sprintf(
			'<div class="ashbev-guests__head"><div><h2>%s</h2><p>%s</p><p class="ashbev-guests__numbers"><strong>%s</strong>%s</p></div>%s</div>',
			esc_html( '' !== $event['name'] ? $event['name'] : __( '(no name)', 'ashbi-events' ) ),
			esc_html( Details::when( $row ) . ( '' !== $place ? ' · ' . $place : '' ) ) . ( 'cancelled' === $row->status ? ' <strong class="ashbev-tag">' . esc_html__( 'Cancelled', 'ashbi-events' ) . '</strong>' : '' ),
			esc_html( self::numbers( $row, $all, true ) ),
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
			$failed = Queue::failed( array_column( $shown, 'id' ) );
			$seen   = isset( $_GET['ashbev_seen'] ) && is_scalar( $_GET['ashbev_seen'] ) ? absint( $_GET['ashbev_seen'] ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- only says where the focus goes back to.
			$html  .= '<ul class="ashbev-rows ashbev-guests__list">';
			foreach ( $shown as $guest ) {
				$html .= self::guest( $guest, $event['question'], isset( $failed[ $guest->id ] ), $seen === $guest->id );
			}
			$html .= '</ul>';
		} else {
			$html .= self::nothing( '' !== $search ? __( 'Nobody matches. Check the spelling, or try part of their email.', 'ashbi-events' ) : __( 'Nobody has signed up yet.', 'ashbi-events' ) );
		}

		if ( 'on' === $row->status && Places::takes( $row->event_id ) ) {
			$html .= self::adding( $date );
		}
		return $html;
	}

	/**
	 * One guest.
	 *
	 * @param object $guest    Booking.
	 * @param string $question The owner's question.
	 * @param bool   $failed   Their latest email didn't send.
	 * @param bool   $seen     The last button pressed was theirs.
	 */
	private static function guest( object $guest, string $question, bool $failed, bool $seen ): string {
		$name  = $guest->name;
		$sr    = static fn( string $text ): string => ' <span class="screen-reader-text">' . esc_html( $text ) . '</span>';
		/* translators: %d: how many people. */
		$about = esc_html( $guest->email . ' · ' . sprintf( _n( '%d person', '%d people', $guest->seats, 'ashbi-events' ), $guest->seats ) );
		$facts = '';
		if ( 'waiting' === $guest->status ) {
			$facts .= '<strong class="ashbev-tag is-waiting">' . esc_html__( 'Waiting', 'ashbi-events' ) . '</strong> ';
		}
		if ( $guest->checked_utc ) {
			/* translators: %s: a time. */
			$facts .= '<strong class="ashbev-tag is-in">' . esc_html( sprintf( __( 'Checked in at %s', 'ashbi-events' ), self::local( $guest->checked_utc, (string) get_option( 'time_format' ) ) ) ) . '</strong> ';
		}
		if ( $failed ) {
			$facts .= '<strong class="ashbev-tag">' . esc_html__( 'Email didn\'t send', 'ashbi-events' ) . '</strong>';
		}
		$answer = '' !== $guest->answer ? '<span>' . esc_html( ( '' !== $question ? $question : __( 'Answer', 'ashbi-events' ) ) . ' ' . $guest->answer ) . '</span>' : '';

		$buttons = '';
		if ( 'booked' === $guest->status ) {
			$in       = null === $guest->checked_utc;
			$buttons .= self::form(
				$guest->date_id,
				sprintf(
					'<input type="hidden" name="guest" value="%d"><button class="button%s" name="do" value="%s"%s>%s</button>',
					$guest->id,
					$in ? ' button-primary' : '',
					$in ? 'in' : 'out',
					$seen ? ' autofocus' : '',
					$in ? esc_html__( 'Check in', 'ashbi-events' ) . $sr( $name ) : esc_html__( 'Undo', 'ashbi-events' ) . $sr( sprintf( /* translators: %s: a name. */ __( 'check-in for %s', 'ashbi-events' ), $name ) )
				)
			);
		}
		if ( $failed ) {
			$buttons .= self::form( $guest->date_id, sprintf( '<input type="hidden" name="guest" value="%d"><button class="button" name="do" value="again">%s</button>', $guest->id, esc_html__( 'Resend', 'ashbi-events' ) . $sr( sprintf( /* translators: %s: a name. */ __( 'email to %s', 'ashbi-events' ), $name ) ) ) );
		}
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

		return sprintf(
			'<li class="ashbev-row ashbev-guest" id="ashbev-guest-%d"><div class="ashbev-row__what"><strong>%s</strong><span>%s</span>%s%s</div><div class="ashbev-row__buttons">%s</div></li>',
			$guest->id,
			esc_html( $name ),
			$about,
			$answer,
			'' !== $facts ? '<span>' . $facts . '</span>' : '',
			$buttons
		);
	}

	/**
	 * Adding someone by hand. Open, with what was typed, when it didn't work.
	 *
	 * @param int $date_id Date.
	 */
	private static function adding( int $date_id ): string {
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
		$inner .= '<p class="description">' . esc_html__( 'The email has their booking, with a link to cancel.', 'ashbi-events' ) . '</p>';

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
				esc_html( self::numbers( $row, $counts[ $row->id ] ) ) . ( isset( $missed[ $row->id ] ) ? ' <strong class="ashbev-tag">' . esc_html( self::missed( $missed[ $row->id ] ) ) . '</strong>' : '' )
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
	 * "23 of 40 people, 2 waiting, 5 checked in".
	 *
	 * @param object      $row     Date.
	 * @param array       $guests  Its bookings, or counts from Store::seats().
	 * @param bool        $checked Say how many are checked in.
	 */
	private static function numbers( object $row, array $guests, bool $checked = false ): string {
		if ( isset( $guests['booked'] ) ) {
			$booked  = $guests['booked'];
			$waiting = $guests['waiting'];
			$here    = 0;
		} else {
			$booked  = 0;
			$waiting = 0;
			$here    = 0;
			foreach ( $guests as $guest ) {
				if ( 'waiting' === $guest->status ) {
					$waiting += $guest->seats;
				} else {
					$booked += $guest->seats;
					$here   += $guest->checked_utc ? $guest->seats : 0;
				}
			}
		}
		$most  = Places::capacity( $row );
		$parts = array(
			null === $most
				/* translators: %d: how many people. */
				? sprintf( _n( '%d person', '%d people', $booked, 'ashbi-events' ), $booked )
				/* translators: 1: how many people. 2: how many fit. */
				: sprintf( _n( '%1$d of %2$d person', '%1$d of %2$d people', $most, 'ashbi-events' ), $booked, $most ),
		);
		if ( $waiting || null !== $most ) {
			/* translators: %d: how many people. */
			$parts[] = sprintf( __( '%d waiting', 'ashbi-events' ), $waiting );
		}
		if ( $checked ) {
			/* translators: %d: how many people. */
			$parts[] = sprintf( __( '%d checked in', 'ashbi-events' ), $here );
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
	 */
	private static function back( string $said, int $seen = 0 ): void {
		$back = wp_get_referer();
		$back = $back ? remove_query_arg( array( 'ashbev_said', 'ashbev_seen' ), $back ) : Menu::url( self::PAGE, array( 'date' => self::date_id() ) );
		$args = array( 'ashbev_said' => $said );
		if ( $seen ) {
			$args['ashbev_seen'] = $seen;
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
