<?php
/**
 * What an owner fills in for an event.
 *
 * @package AshbiEvents
 */

declare( strict_types=1 );

namespace Ashbi\Events\Event;

use Ashbi\Events\Dates\Store as Dates;
use Ashbi\Events\Dates\Sync;
use Ashbi\Events\Domain\Rule;
use Ashbi\Events\Guests\Booking;
use Ashbi\Events\Guests\Store as Guests;
use Ashbi\Events\Tickets\Products;
use Ashbi\Events\Tickets\Shop;
use Ashbi\Events\Tickets\Store as Tickets;
use Ashbi\Events\Tickets\Types;

defined( 'ABSPATH' ) || exit;

/**
 * Reads and saves an event's details.
 */
final class Fields {

	public const META = '_ashbev_';

	/**
	 * Details kept as plain text, as they are.
	 */
	private const TEXT = array( 'question', 'place', 'address', 'join_label' );

	/**
	 * How people join.
	 */
	public const JOIN = array( 'none', 'link', 'rsvp', 'tickets' );

	/**
	 * Everything about an event.
	 *
	 * @param int $event_id Event.
	 */
	public static function get( int $event_id ): array {
		$post = get_post( $event_id );
		$meta = static fn( string $key ): string => (string) get_post_meta( $event_id, self::META . $key, true );
		$rule = get_post_meta( $event_id, self::META . 'rule', true );
		$ids  = wp_get_object_terms( $event_id, Type::CATEGORY, array( 'fields' => 'ids' ) );
		return array(
			'name'        => $post ? wp_specialchars_decode( $post->post_title, ENT_QUOTES ) : '',
			'start'       => $meta( 'start' ),
			'end'         => $meta( 'end' ),
			'all_day'     => (bool) $meta( 'all_day' ),
			'rule'        => is_array( $rule ) ? $rule : array( 'freq' => 'none' ),
			'online'      => (bool) $meta( 'online' ),
			'place'       => $meta( 'place' ),
			'address'     => $meta( 'address' ),
			'online_url'  => $meta( 'online_url' ),
			'photo'       => (int) get_post_thumbnail_id( $event_id ),
			'description' => $post ? $post->post_content : '',
			'summary'     => $post ? $post->post_excerpt : '',
			'category'    => is_array( $ids ) ? array_map( 'intval', $ids ) : array(),
			'join'        => in_array( $meta( 'join' ), self::JOIN, true ) ? $meta( 'join' ) : 'none',
			'capacity'    => max( 0, (int) $meta( 'capacity' ) ),
			'question'    => $meta( 'question' ),
			'join_url'    => $meta( 'join_url' ),
			'join_label'  => $meta( 'join_label' ),
			'tickets'     => Types::get( $event_id ),
		);
	}

	/**
	 * Check and tidy what was typed. Only what was sent comes back, plus the end if it was left blank.
	 *
	 * @param array $raw Unslashed. Keys as get(). Times are 'Y-m-d H:i', or 'Y-m-d' for all day.
	 * @return array|\WP_Error Every problem at once, coded by field.
	 */
	public static function check( array $raw ): array|\WP_Error {
		$error = new \WP_Error();
		$out   = array();
		$text  = static fn( string $key ): string => is_scalar( $raw[ $key ] ?? null ) ? trim( (string) $raw[ $key ] ) : '';

		$out['name'] = sanitize_text_field( $text( 'name' ) );
		if ( '' === $out['name'] ) {
			$error->add( 'name', __( 'Give your event a name.', 'ashbi-events' ) );
		}

		self::check_when( $raw, $text, $out, $error );

		if ( isset( $raw['rule'] ) ) {
			try {
				$rule        = Rule::from_array( (array) $raw['rule'] );
				$out['rule'] = $rule->to_array();
				if ( isset( $out['start'] ) ) {
					$first = new \DateTimeImmutable( $out['start'], new \DateTimeZone( 'UTC' ) );
					if ( ! $rule->starts( $first, $first->modify( '+10 years' ) ) ) {
						$error->add( 'rule', __( 'These repeat settings don\'t give any dates. Check the start and end.', 'ashbi-events' ) );
					}
				}
			} catch ( \InvalidArgumentException $e ) {
				$error->add( 'rule', $e->getMessage() );
			}
		}

		foreach ( self::TEXT as $key ) {
			if ( isset( $raw[ $key ] ) ) {
				$out[ $key ] = sanitize_text_field( $text( $key ) );
			}
		}
		if ( isset( $raw['online'] ) ) {
			$out['online'] = (bool) $raw['online'];
		}
		if ( isset( $raw['join'] ) ) {
			$out['join'] = in_array( $raw['join'], self::JOIN, true ) ? $raw['join'] : 'none';
		}
		if ( isset( $raw['capacity'] ) && in_array( $out['join'] ?? 'rsvp', array( 'rsvp', 'tickets' ), true ) ) {
			$most = $text( 'capacity' );
			if ( '' === $most || 0 === $raw['capacity'] ) {
				$out['capacity'] = 0;
			} elseif ( preg_match( '/^[1-9]\d{0,4}$/', $most ) ) {
				$out['capacity'] = (int) $most;
			} else {
				$error->add( 'capacity', __( 'Type how many people can come, or leave it blank for no limit.', 'ashbi-events' ) );
			}
		}
		if ( isset( $raw['tickets'] ) && 'tickets' === ( $out['join'] ?? 'tickets' ) ) {
			$types = Types::check( $raw['tickets'] );
			if ( is_wp_error( $types ) ) {
				foreach ( $types->get_error_messages() as $message ) {
					$error->add( 'tickets', $message );
				}
			} else {
				$out['tickets'] = $types;
			}
		}
		if ( isset( $raw['description'] ) ) {
			$out['description'] = wp_kses_post( $text( 'description' ) );
		}
		if ( isset( $raw['category'] ) ) {
			$out['category'] = array_values( array_filter( array_map( 'absint', (array) $raw['category'] ), static fn( int $id ): bool => (bool) get_term( $id, Type::CATEGORY ) ) );
		}
		if ( isset( $raw['photo'] ) ) {
			$photo        = absint( $text( 'photo' ) );
			$out['photo'] = $photo && wp_attachment_is_image( $photo ) ? $photo : 0;
		}

		foreach ( array( 'online_url', 'join_url' ) as $key ) {
			if ( ! isset( $raw[ $key ] ) ) {
				continue;
			}
			$used        = 'online_url' === $key ? ! empty( $out['online'] ) : 'link' === ( $out['join'] ?? '' );
			$link        = self::link( $text( $key ) );
			$out[ $key ] = (string) $link;
			if ( $used && null === $link ) {
				$error->add( $key, __( 'That link doesn\'t look right. It should start with https://', 'ashbi-events' ) );
			} elseif ( $used && 'join_url' === $key && '' === $link ) {
				$error->add( $key, __( 'Add the link people should use to join.', 'ashbi-events' ) );
			}
		}

		return $error->has_errors() ? $error : $out;
	}

	/**
	 * Check the start and end.
	 *
	 * @param array     $raw   What was typed.
	 * @param callable  $text  Reads one of them.
	 * @param array     $out   Checked so far.
	 * @param \WP_Error $error Problems so far.
	 */
	private static function check_when( array $raw, callable $text, array &$out, \WP_Error $error ): void {
		$all_day        = ! empty( $raw['all_day'] );
		$out['all_day'] = $all_day;
		$times          = array();
		foreach ( array( 'start', 'end' ) as $key ) {
			$time          = str_replace( 'T', ' ', $text( $key ) );
			$times[ $key ] = $all_day && '' !== $time ? substr( $time, 0, 10 ) . ' 00:00' : $time;
		}

		if ( ! self::is_time( $times['start'] ) ) {
			$error->add(
				'start',
				Rule::is_day( trim( $times['start'] ) )
					? __( 'Pick the time your event starts.', 'ashbi-events' )
					: __( 'Pick the day your event starts.', 'ashbi-events' )
			);
			return;
		}
		if ( '' === $times['end'] ) {
			$start        = new \DateTimeImmutable( $times['start'], new \DateTimeZone( 'UTC' ) );
			$times['end'] = $all_day ? $times['start'] : $start->modify( '+1 hour' )->format( 'Y-m-d H:i' );
		}
		if ( ! self::is_time( $times['end'] ) ) {
			$error->add( 'end', __( 'Check the day and time your event ends.', 'ashbi-events' ) );
			return;
		}
		if ( $times['end'] < $times['start'] ) {
			$error->add( 'end', __( 'The end is before the start.', 'ashbi-events' ) );
			return;
		}
		$out = $times + $out;
	}

	/**
	 * Save an event and bring its dates up to date. Whoever calls this checks the person may.
	 *
	 * @param int    $event_id Event, or 0 for a new one.
	 * @param array  $raw      As check().
	 * @param string $status   'publish', 'draft', or '' to leave it (new events are drafts).
	 * @param array  $choices  What to do with dates that have guests, as Sync::apply(). 'move@' and a slot moves only if
	 *                         that's still where it would move to.
	 * @return int|\WP_Error The event. The error 'guests' means there are more dates to choose for: its data is Sync::questions().
	 */
	public static function save( int $event_id, array $raw, string $status = '', array $choices = array() ): int|\WP_Error {
		$new = self::check( $raw );
		if ( is_wp_error( $new ) ) {
			return $new;
		}
		// Tickets are sold through WooCommerce. An event that already sells them keeps that while it's off, so it can still
		// be edited, and its sold tickets still check in.
		if ( 'tickets' === ( $new['join'] ?? '' ) && ! Shop::ready() && ( ! $event_id || 'tickets' !== self::get( $event_id )['join'] ) ) {
			return new \WP_Error( 'join', __( 'Selling tickets needs WooCommerce. Install and turn it on in Plugins, then try again.', 'ashbi-events' ) );
		}

		$post = array(
			'post_type'  => Type::POST,
			'post_title' => $new['name'],
		);
		if ( isset( $new['description'] ) ) {
			$post['post_content'] = $new['description'];
		}
		if ( in_array( $status, array( 'publish', 'draft' ), true ) ) {
			$post['post_status'] = $status;
		} elseif ( ! $event_id ) {
			$post['post_status'] = 'draft';
		}

		$write = static function ( int $id ) use ( $new, $choices ): ?\WP_Error {
			$before = self::schedule( $id );
			$was    = $before ? ! $before['rule']->repeats() : null; // Read before the new rule is saved.
			if ( isset( $new['tickets'] ) ) {
				$new['tickets'] = Types::settle( $new['tickets'], Types::get( $id ) );
			}
			$stop = self::may_change( $id, $new, $choices, $was );
			if ( $stop ) {
				return $stop;
			}
			if ( isset( $new['tickets'] ) ) {
				update_post_meta( $id, self::META . Types::KEY, wp_slash( array_values( $new['tickets'] ) ) );
			}
			foreach ( array( 'start', 'end', 'all_day', 'rule', 'online', 'online_url', 'join', 'join_url', 'capacity', ...self::TEXT ) as $key ) {
				if ( isset( $new[ $key ] ) ) {
					update_post_meta( $id, self::META . $key, is_bool( $new[ $key ] ) ? ( $new[ $key ] ? '1' : '' ) : wp_slash( $new[ $key ] ) );
				}
			}
			if ( isset( $new['category'] ) ) {
				wp_set_object_terms( $id, $new['category'], Type::CATEGORY );
			}
			if ( isset( $new['photo'] ) ) {
				$new['photo'] ? set_post_thumbnail( $id, $new['photo'] ) : delete_post_thumbnail( $id );
			}
			Sync::apply( $id, array_map( static fn( $choice ) => is_string( $choice ) && str_starts_with( $choice, 'move@' ) ? 'move' : $choice, $choices ), $was );
			return null;
		};

		// Its details go in first, so an event is never public without its dates.
		if ( ! $event_id ) {
			$made = wp_insert_post( wp_slash( array( 'post_status' => 'draft' ) + $post ), true );
			if ( is_wp_error( $made ) ) {
				return $made;
			}
			$event_id = $made;
		}
		try {
			$stop = Sync::locked( $event_id, static fn() => $write( $event_id ) );
		} catch ( \RuntimeException $e ) {
			return new \WP_Error( 'busy', $e->getMessage() );
		}
		if ( $stop ) {
			return $stop;
		}
		$saved = wp_update_post( wp_slash( array( 'ID' => $event_id ) + $post ), true );
		Booking::refill( $event_id ); // There may be more room.
		if ( ! is_wp_error( $saved ) && Shop::ready() ) {
			// After the lock: WooCommerce runs its own hooks as products save. A problem there doesn't undo the save, so
			// a new event isn't made twice: Products::problem() says so on the event's screen, and saving again retries.
			Products::sync( $event_id );
		}
		return $saved;
	}

	/**
	 * Would this change get in the way of people who've signed up?
	 *
	 * @param int       $id      Event.
	 * @param array     $new     Checked details.
	 * @param array     $choices As save().
	 * @param bool|null $was     Whether it happened once before this change, as Sync::apply().
	 */
	private static function may_change( int $id, array $new, array $choices, ?bool $was = null ): ?\WP_Error {
		if ( isset( $new['tickets'] ) ) {
			$stop = self::sold_types( $id, $new['tickets'] );
			if ( $stop ) {
				return $stop;
			}
		}
		if ( ! Guests::dates( $id ) ) {
			return null;
		}
		if ( isset( $new['join'] ) && self::get( $id )['join'] !== $new['join'] && Guests::upcoming( $id ) ) {
			return new \WP_Error( 'join', __( 'People have already signed up, so this can\'t change. Cancel the upcoming dates first.', 'ashbi-events' ) );
		}
		$when = self::schedule( $id, $new );
		$asks = $when ? Sync::questions( $id, $when, $was ) : array();
		foreach ( $asks as $ask ) {
			$choice = $choices[ $ask['id'] ] ?? '';
			$to     = $ask['to'];
			if ( is_string( $choice ) && str_starts_with( $choice, 'move@' ) ) {
				$to     = substr( $choice, 5 ) === $ask['to'] ? $to : ''; // Not the day they were shown: ask again.
				$choice = 'move';
			}
			if ( ! in_array( $choice, array( 'move', 'keep', 'cancel' ), true ) || ( 'move' === $choice && '' === $to ) ) {
				return new \WP_Error( 'guests', __( 'People have signed up for dates this changes. Choose what to do with each one, then save again.', 'ashbi-events' ), $asks );
			}
		}
		return null;
	}

	/**
	 * A ticket type can't be taken away while it's sold for dates still to come.
	 *
	 * @param int   $id    Event.
	 * @param array $types The types it would have, by id.
	 */
	private static function sold_types( int $id, array $types ): ?\WP_Error {
		$gone = array_diff_key( Types::get( $id ), $types );
		if ( ! $gone ) {
			return null;
		}
		$now = Guests::utc();
		foreach ( Dates::rows( $id ) as $row ) {
			if ( 'on' !== $row->status || $row->end_utc < $now ) {
				continue;
			}
			foreach ( array_intersect_key( $gone, Tickets::sold( $row->id ) ) as $type ) {
				/* translators: %s: a ticket type, such as Child. */
				return new \WP_Error( 'tickets', sprintf( __( 'People have bought %s tickets for upcoming dates, so it can\'t be removed.', 'ashbi-events' ), $type['name'] ) );
			}
		}
		return null;
	}

	/**
	 * Tidy a web address. A bare one, such as example.com, gets https.
	 *
	 * @param string $link Address.
	 * @return string|null Null when it isn't one we'd link to.
	 */
	public static function link( string $link ): ?string {
		if ( '' === $link ) {
			return '';
		}
		if ( ! preg_match( '/^[a-z][a-z0-9+.-]*:/i', $link ) ) {
			$link = 'https://' . ltrim( $link, '/' );
		}
		$clean = esc_url_raw( $link, array( 'http', 'https', 'mailto', 'tel' ) );
		return '' === $clean ? null : $clean;
	}

	/**
	 * When an event happens, or null when that hasn't been filled in.
	 *
	 * @param int   $event_id Event.
	 * @param array $new      Details about to be saved, which win.
	 * @return array{start:string,end:string,all_day:bool,rule:Rule}|null Times are the site's clock, 'Y-m-d H:i'.
	 */
	public static function schedule( int $event_id, array $new = array() ): ?array {
		$get   = static fn( string $key ): mixed => $new[ $key ] ?? get_post_meta( $event_id, self::META . $key, true );
		$start = (string) $get( 'start' );
		$end   = (string) $get( 'end' );
		if ( ! self::is_time( $start ) || ! self::is_time( $end ) ) {
			return null;
		}
		$rule = $get( 'rule' );
		try {
			$rule = Rule::from_array( is_array( $rule ) ? $rule : array() );
		} catch ( \InvalidArgumentException $e ) {
			$rule = Rule::from_array( array() );
		}
		return array(
			'start'   => $start,
			'end'     => max( $start, $end ),
			'all_day' => (bool) $get( 'all_day' ),
			'rule'    => $rule,
		);
	}

	/**
	 * Is this a real time, written Y-m-d H:i?
	 *
	 * @param string $time Time.
	 */
	public static function is_time( string $time ): bool {
		return 1 === preg_match( '/^(\S+) ([01]\d|2[0-3]):[0-5]\d$/', $time, $m ) && Rule::is_day( $m[1] );
	}
}
