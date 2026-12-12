<?php
/**
 * What can be shown about a date.
 *
 * @package AshbiEvents
 */

declare( strict_types=1 );

namespace Ashbi\Events\Display;

use Ashbi\Events\Dates\Store;
use Ashbi\Events\Dates\Sync;
use Ashbi\Events\Event\Fields;
use Ashbi\Events\Event\Type;
use Ashbi\Events\Guests\Places;
use Ashbi\Events\Guests\SignUp;
use Ashbi\Events\Tickets\Cart;
use Ashbi\Events\Tickets\Types;

defined( 'ABSPATH' ) || exit;

/**
 * The details of one date, as plain text. Whoever prints them escapes them.
 */
final class Details {

	/**
	 * Dates being drawn, the innermost last.
	 *
	 * @var object[]
	 */
	private static array $drawing = array();

	/**
	 * Every detail, in the order a list of them should show, with its name.
	 *
	 * @return array<string,string>
	 */
	public static function labels(): array {
		return array(
			'name'    => __( 'Name', 'ashbi-events' ),
			'when'    => __( 'Date and time', 'ashbi-events' ),
			'date'    => __( 'Date', 'ashbi-events' ),
			'time'    => __( 'Time', 'ashbi-events' ),
			'place'   => __( 'Place', 'ashbi-events' ),
			'price'   => __( 'Price', 'ashbi-events' ),
			'spots'   => __( 'Spots left', 'ashbi-events' ),
			'photo'   => __( 'Photo', 'ashbi-events' ),
			'summary' => __( 'Summary', 'ashbi-events' ),
			'link'    => __( 'Link to the event', 'ashbi-events' ),
			'join'    => __( 'Join link', 'ashbi-events' ),
		);
	}

	/**
	 * One date's details.
	 *
	 * @param object $row Date.
	 * @return array<string,string>
	 */
	public static function for_date( object $row ): array {
		$event = Fields::get( $row->event_id );
		$open  = 'rsvp' === $event['join'] && Places::is_open( $row );
		$sale  = 'tickets' === $event['join'] && Places::on_sale( $row );
		$join  = 'link' === $event['join'] ? $event['join_url'] : '';
		if ( $open ) {
			$join = self::link( $row ) . '#' . SignUp::ID;
		} elseif ( $sale ) {
			$join = self::link( $row ) . '#' . Cart::ID;
		}
		return array(
			'name'    => $event['name'],
			'when'    => self::when( $row ),
			'date'    => self::date( $row ),
			'time'    => self::time( $row ),
			'place'   => self::place( $row, $event ),
			'price'   => 'tickets' === $event['join'] ? Types::price_text( $row->event_id ) : '',
			'spots'   => $open || $sale ? self::spots( $row, $sale ) : '',
			'photo'   => $event['photo'] ? (string) wp_get_attachment_image_url( $event['photo'], 'large' ) : '',
			'summary' => self::summary( $event['summary'] ? $event['summary'] : $event['description'] ),
			'link'    => self::link( $row ),
			'join'    => $join,
		);
	}

	/**
	 * Places left, in words: "3 spots left", "Full", or for tickets "Sold out". '' for no limit.
	 *
	 * @param object $row     Date.
	 * @param bool   $tickets It sells tickets.
	 */
	private static function spots( object $row, bool $tickets ): string {
		if ( ! $tickets ) {
			return SignUp::spots( Places::left( $row ) );
		}
		$left = Places::tickets_left( $row );
		return 0 === $left ? __( 'Sold out', 'ashbi-events' ) : SignUp::spots( $left );
	}

	/**
	 * The words on the button people join with.
	 *
	 * @param object $row   Date.
	 * @param array  $event The event's fields.
	 */
	public static function join_label( object $row, array $event ): string {
		if ( 'rsvp' === $event['join'] && 0 === Places::left( $row ) ) {
			return __( 'Join the waiting list', 'ashbi-events' );
		}
		if ( 'tickets' === $event['join'] && 0 === Places::tickets_left( $row ) ) {
			return __( 'Sold out', 'ashbi-events' );
		}
		if ( '' !== $event['join_label'] ) {
			return $event['join_label'];
		}
		if ( 'tickets' === $event['join'] ) {
			return __( 'Buy tickets', 'ashbi-events' );
		}
		return 'rsvp' === $event['join'] ? __( 'Sign up', 'ashbi-events' ) : __( 'Join', 'ashbi-events' );
	}

	/**
	 * The link to an online event, if anyone may see it. When people sign up, only they may.
	 *
	 * @param array $event The event's fields.
	 */
	public static function online_link( array $event ): string {
		return 'rsvp' === $event['join'] ? '' : $event['online_url'];
	}

	/**
	 * Day and time together, such as "Fri, Jan 8, 7:00 pm – 10:00 pm".
	 *
	 * @param object $row Date.
	 */
	public static function when( object $row ): string {
		$start = Sync::clock( $row->start_local );
		$end   = Sync::clock( $row->end_local );
		$year  = $start->format( 'Y' ) !== $end->format( 'Y' ) || $start->format( 'Y' ) !== wp_date( 'Y', Sync::now() );
		$first = substr( $row->start_local, 0, 10 );
		$last  = substr( $row->end_local, 0, 10 );

		if ( $row->all_day && $first !== $last ) {
			if ( $start->format( 'Y-m' ) !== $end->format( 'Y-m' ) ) {
				return self::range( self::show( self::pattern( false, $year ), $start ), self::show( self::pattern( false, $year ), $end ) );
			}
			return self::day_first()
				? self::range( self::show( 'j', $start ), self::show( self::pattern( false, $year ), $end ) )
				: self::range( self::show( 'M j', $start ), self::show( $year ? 'j, Y' : 'j', $end ) );
		}

		$day = self::show( self::pattern( true, $year ), $start );
		if ( $row->all_day ) {
			return $day;
		}
		if ( $first !== $last && ! self::overnight( $row ) ) {
			$format = self::pattern( true, $year ) . ', ' . self::time_format();
			return self::range( self::show( $format, $start ), self::show( $format, $end ) );
		}
		/* translators: 1: a day, such as "Fri, Jan 8". 2: a time, such as "7:00 pm – 10:00 pm". */
		return sprintf( _x( '%1$s, %2$s', 'day and time', 'ashbi-events' ), $day, self::time( $row ) );
	}

	/**
	 * When it starts, such as "Fri, Jan 8, 7:00 pm", or the first day when it's all day.
	 *
	 * @param object $row Date.
	 */
	public static function starts( object $row ): string {
		$start = Sync::clock( $row->start_local );
		$day   = self::show( self::pattern( true, $start->format( 'Y' ) !== wp_date( 'Y', Sync::now() ) ), $start );
		if ( $row->all_day ) {
			return $day;
		}
		/* translators: 1: a day, such as "Fri, Jan 8". 2: a time, such as "7:00 pm". */
		return sprintf( _x( '%1$s, %2$s', 'day and time', 'ashbi-events' ), $day, self::show( self::time_format(), $start ) );
	}

	/**
	 * The day in the site's own format.
	 *
	 * @param object $row Date.
	 */
	public static function date( object $row ): string {
		$format = (string) get_option( 'date_format' );
		$start  = self::show( $format, Sync::clock( $row->start_local ) );
		$end    = self::show( $format, Sync::clock( $row->end_local ) );
		return $start === $end || self::overnight( $row ) ? $start : self::range( $start, $end );
	}

	/**
	 * The time in the site's own format, or '' when it's all day.
	 *
	 * @param object $row Date.
	 */
	public static function time( object $row ): string {
		if ( $row->all_day ) {
			return '';
		}
		$start = self::show( self::time_format(), Sync::clock( $row->start_local ) );
		return $row->start_local === $row->end_local ? $start : self::range( $start, self::show( self::time_format(), Sync::clock( $row->end_local ) ) );
	}

	/**
	 * Where it is, on one line.
	 *
	 * @param object     $row   Date.
	 * @param array|null $event The event's fields, if at hand.
	 */
	public static function place( object $row, ?array $event = null ): string {
		$event ??= Fields::get( $row->event_id );
		if ( $event['online'] ) {
			return __( 'Online', 'ashbi-events' );
		}
		return implode( ', ', array_filter( array( $row->overrides['place'] ?? $event['place'], self::address( $row, $event ) ), 'strlen' ) );
	}

	/**
	 * The street address.
	 *
	 * @param object $row   Date.
	 * @param array  $event The event's fields.
	 */
	public static function address( object $row, array $event ): string {
		return $event['online'] ? '' : ( $row->overrides['address'] ?? $event['address'] );
	}

	/**
	 * The address of the event's page, for that date. A one-off with a date kept from before has two, so both say which.
	 *
	 * @param object $row Date.
	 */
	public static function link( object $row ): string {
		$link = (string) get_permalink( $row->event_id );
		$when = Fields::schedule( $row->event_id );
		return ( $when && $when['rule']->repeats() ) || Store::how_many( $row->event_id ) > 1 ? add_query_arg( 'ashbev_date', $row->id, $link ) : $link;
	}

	/**
	 * Start drawing a date.
	 *
	 * @param object $row Date.
	 */
	public static function push( object $row ): void {
		self::$drawing[] = $row;
	}

	/**
	 * Stop drawing the last one.
	 */
	public static function pop(): void {
		array_pop( self::$drawing );
	}

	/**
	 * The date being drawn, if any.
	 */
	public static function current(): ?object {
		return self::$drawing ? end( self::$drawing ) : null;
	}

	/**
	 * The date an event's details should come from: the next one, or the last one if it's over.
	 *
	 * @param int $event_id Event.
	 * @return object|null Null when there's none, or visitors can't see the event.
	 */
	public static function about( int $event_id ): ?object {
		$find = array(
			'event_id' => $event_id,
			'limit'    => 1,
		);
		return Store::find( $find )[0] ?? Store::find( $find + array( 'past' => true ) )[0] ?? null;
	}

	/**
	 * The date at hand: the one being drawn, or else the one whose page this is.
	 */
	public static function here(): ?object {
		$row = self::current();
		if ( $row || ! is_singular( Type::POST ) ) {
			return $row;
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- which date to show.
		$asked = isset( $_GET['ashbev_date'] ) && is_string( $_GET['ashbev_date'] ) ? Store::get( absint( $_GET['ashbev_date'] ) ) : null;
		$event = get_queried_object_id();
		if ( post_password_required( $event ) ) {
			return null;
		}
		return $asked && $asked->event_id === $event ? $asked : self::about( $event ) ?? Store::rows( $event )[0] ?? null;
	}

	/**
	 * Does it run on into the next day, as a night out does? More than twelve hours is two days.
	 *
	 * @param object $row Date.
	 */
	public static function overnight( object $row ): bool {
		return ! $row->all_day
			&& Sync::clock( $row->end_local ) <= Sync::clock( $row->start_local )->modify( '+12 hours' )
			&& substr( $row->end_local, 11 ) < substr( $row->start_local, 11 )
			&& Sync::clock( $row->start_local )->modify( '+1 day' )->format( 'Y-m-d' ) === substr( $row->end_local, 0, 10 );
	}

	/**
	 * A short plain-text version of a description.
	 *
	 * @param string $html Description.
	 */
	private static function summary( string $html ): string {
		$text = wp_strip_all_tags( strip_shortcodes( excerpt_remove_blocks( $html ) ), true );
		return wp_specialchars_decode( wp_trim_words( $text, 30, '…' ), ENT_QUOTES );
	}

	/**
	 * A short date format, in the order the site writes dates.
	 *
	 * @param bool $weekday With the day of the week.
	 * @param bool $year    With the year.
	 */
	private static function pattern( bool $weekday, bool $year ): string {
		if ( self::day_first() ) {
			return ( $weekday ? 'D j M' : 'j M' ) . ( $year ? ' Y' : '' );
		}
		return ( $weekday ? 'D, M j' : 'M j' ) . ( $year ? ', Y' : '' );
	}

	/**
	 * Does the site write "8 January" rather than "January 8"?
	 */
	private static function day_first(): bool {
		return 1 === preg_match( '/^[^FMmnYy]*[jd].*[FMmn]/', (string) get_option( 'date_format' ) );
	}

	/**
	 * The site's time format.
	 */
	private static function time_format(): string {
		return (string) get_option( 'time_format', 'g:i a' );
	}

	/**
	 * Show a clock time, in the site's language.
	 *
	 * @param string             $format Format.
	 * @param \DateTimeImmutable $time   Time.
	 */
	private static function show( string $format, \DateTimeImmutable $time ): string {
		return (string) wp_date( $format, $time->getTimestamp(), new \DateTimeZone( 'UTC' ) );
	}

	/**
	 * From one to another.
	 *
	 * @param string $from From.
	 * @param string $to   To.
	 */
	private static function range( string $from, string $to ): string {
		/* translators: 1: when something starts. 2: when it ends. */
		return sprintf( _x( '%1$s – %2$s', 'from and to', 'ashbi-events' ), $from, $to );
	}
}
