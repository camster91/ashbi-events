<?php
/**
 * An event's ticket types, such as Adult and Child.
 *
 * @package AshbiEvents
 */

declare( strict_types=1 );

namespace Ashbi\Events\Tickets;

use Ashbi\Events\Event\Fields;

defined( 'ABSPATH' ) || exit;

/**
 * Each type has a short id of its own, a name, a price, and a limit for each date (0 for none). They're kept in the
 * event's meta, in the order the owner put them. Works without WooCommerce, so sold tickets still check in.
 */
final class Types {

	/**
	 * Meta key, after Fields::META.
	 */
	public const KEY = 'tickets';

	/**
	 * What an id looks like.
	 */
	private const ID = '/^[0-9a-f]{8}$/';

	/**
	 * An event's ticket types, by id, in order.
	 *
	 * @param int $event_id Event.
	 * @return array<string,array{id:string,name:string,price:string,limit:int}>
	 */
	public static function get( int $event_id ): array {
		$saved = $event_id ? get_post_meta( $event_id, Fields::META . self::KEY, true ) : array();
		$out   = array();
		foreach ( is_array( $saved ) ? $saved : array() as $type ) {
			if ( ! is_array( $type ) || ! is_string( $type['id'] ?? null ) || ! preg_match( self::ID, $type['id'] ) ) {
				continue;
			}
			$out[ $type['id'] ] = array(
				'id'    => $type['id'],
				'name'  => (string) ( $type['name'] ?? '' ),
				'price' => (string) ( $type['price'] ?? '0' ),
				'limit' => max( 0, (int) ( $type['limit'] ?? 0 ) ),
			);
		}
		return $out;
	}

	/**
	 * Check and tidy the rows typed. Rows left blank, or ticked to remove, are skipped.
	 *
	 * @param mixed $raw A list of rows: id (from the form, if it has one), name, price, limit, and remove.
	 * @return array|\WP_Error A list of rows as get() gives, with the id as sent ('' if none or not an id). Every
	 *                         problem at once, each said once, coded 'tickets'.
	 */
	public static function check( mixed $raw ): array|\WP_Error {
		$said  = array();
		$out   = array();
		$names = array();
		foreach ( is_array( $raw ) ? $raw : array() as $row ) {
			if ( ! is_array( $row ) || ! empty( $row['remove'] ) ) {
				continue;
			}
			$text  = static fn( string $key ): string => is_scalar( $row[ $key ] ?? null ) ? trim( (string) $row[ $key ] ) : '';
			$name  = sanitize_text_field( $text( 'name' ) );
			$price = $text( 'price' );
			$limit = 0 === ( $row['limit'] ?? null ) ? '' : $text( 'limit' );
			if ( '' === $name && '' === $price && '' === $limit ) {
				continue;
			}
			if ( '' === $name ) {
				$said[] = __( 'Give each ticket a name.', 'ashbi-events' );
			} elseif ( isset( $names[ strtolower( $name ) ] ) ) {
				$said[] = __( 'Give each ticket a different name.', 'ashbi-events' );
			}
			$names[ strtolower( $name ) ] = true;
			if ( ! preg_match( '/^\d{1,7}(\.\d{1,2})?$/', $price ) ) {
				$said[] = __( 'Type a price, such as 12.50, or 0 for free.', 'ashbi-events' );
			}
			if ( '' !== $limit && ! preg_match( '/^[1-9]\d{0,4}$/', $limit ) ) {
				$said[] = __( 'Type how many of this ticket each date can sell, or leave it blank for no limit.', 'ashbi-events' );
			}
			$id    = $text( 'id' );
			$out[] = array(
				'id'    => preg_match( self::ID, $id ) ? $id : '',
				'name'  => $name,
				'price' => str_contains( $price, '.' ) ? sprintf( '%.2f', (float) $price ) : (string) (int) $price,
				'limit' => (int) $limit,
			);
		}
		if ( ! $out && ! $said ) {
			$said[] = __( 'Add at least one ticket type.', 'ashbi-events' );
		}
		if ( $said ) {
			$error = new \WP_Error();
			foreach ( array_unique( $said ) as $message ) {
				$error->add( 'tickets', $message );
			}
			return $error;
		}
		return $out;
	}

	/**
	 * Give checked rows their ids: the one the form sent, if the type is still there. A row without one is a new type,
	 * except when no row sent an id the event has (a caller that doesn't send ids): then it's the type of the same name.
	 * Never by place, so a row added where one was removed or cleared doesn't take that type's id, its sold tickets or
	 * its product. A type no row claims has been removed.
	 *
	 * @param array $rows As check() gives.
	 * @param array $old  As get() gives, before this change.
	 * @return array<string,array{id:string,name:string,price:string,limit:int}> As get() gives.
	 */
	public static function settle( array $rows, array $old ): array {
		$ids   = array_fill( 0, count( $rows ), '' );
		$taken = array();
		$claim = static function ( int $i, string $id ) use ( &$ids, &$taken ): void {
			$ids[ $i ]    = $id;
			$taken[ $id ] = true;
		};
		foreach ( $rows as $i => $row ) {
			if ( '' !== $row['id'] && isset( $old[ $row['id'] ] ) && ! isset( $taken[ $row['id'] ] ) ) {
				$claim( $i, $row['id'] );
			}
		}
		if ( ! $taken ) {
			$by_name = array();
			foreach ( $old as $type ) {
				$by_name[ strtolower( $type['name'] ) ] ??= $type['id'];
			}
			foreach ( $rows as $i => $row ) {
				$id = $by_name[ strtolower( $row['name'] ) ] ?? '';
				if ( '' !== $id && ! isset( $taken[ $id ] ) ) {
					$claim( $i, $id );
				}
			}
		}
		$out = array();
		foreach ( $rows as $i => $row ) {
			if ( '' === $ids[ $i ] ) {
				do {
					$id = bin2hex( random_bytes( 4 ) );
				} while ( ctype_digit( $id ) || isset( $taken[ $id ] ) || isset( $old[ $id ] ) ); // All digits would turn into a number as an array key.
				$claim( $i, $id );
			}
			$out[ $ids[ $i ] ] = array( 'id' => $ids[ $i ] ) + $row;
		}
		return $out;
	}

	/**
	 * What tickets cost, to show: "$10", "$5 to $10", or "Free". '' when the event doesn't sell tickets, or WooCommerce
	 * is off.
	 *
	 * @param int $event_id Event.
	 */
	public static function price_text( int $event_id ): string {
		if ( ! Shop::ready() || 'tickets' !== get_post_meta( $event_id, Fields::META . 'join', true ) ) {
			return '';
		}
		$prices = array_map( static fn( array $type ): float => (float) $type['price'], self::get( $event_id ) );
		if ( ! $prices ) {
			return '';
		}
		$low  = min( $prices );
		$high = max( $prices );
		if ( $high <= 0 ) {
			return __( 'Free', 'ashbi-events' );
		}
		if ( $low === $high ) {
			return self::money( $low );
		}
		/* translators: 1: the lowest price, such as $5. 2: the highest, such as $10. */
		return sprintf( __( '%1$s to %2$s', 'ashbi-events' ), self::money( $low ), self::money( $high ) );
	}

	/**
	 * "2 Adult, 1 Child": a booking's tickets that aren't cancelled, by type, in the event's order. A type removed since
	 * is "Ticket". Needs no WooCommerce.
	 *
	 * @param object[] $tickets  A booking's tickets.
	 * @param int      $event_id Event.
	 */
	public static function tally( array $tickets, int $event_id ): string {
		$names = array();
		foreach ( self::get( $event_id ) as $id => $type ) {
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
	 * A price as plain text in the shop's currency, without cents when there are none: "$10", "$12.50".
	 *
	 * @param float $price Price.
	 */
	private static function money( float $price ): string {
		$whole  = abs( $price - round( $price ) ) < 0.005;
		$amount = number_format( $price, $whole ? 0 : max( 2, wc_get_price_decimals() ), wc_get_price_decimal_separator(), wc_get_price_thousand_separator() );
		return html_entity_decode( sprintf( get_woocommerce_price_format(), get_woocommerce_currency_symbol(), $amount ), ENT_QUOTES, 'UTF-8' );
	}
}
