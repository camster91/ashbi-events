<?php
/**
 * What AI assistants may do.
 *
 * @package AshbiEvents
 */

declare( strict_types=1 );

namespace Ashbi\Events;

use Ashbi\Events\Admin\EventList;
use Ashbi\Events\Admin\EventForm;
use Ashbi\Events\Admin\Menu;
use Ashbi\Events\Dates\Store;
use Ashbi\Events\Dates\Sync;
use Ashbi\Events\Event\Access;
use Ashbi\Events\Event\Fields;
use Ashbi\Events\Guests\Store as Guests;

defined( 'ABSPATH' ) || exit;

/**
 * On WordPress 6.9 and up, says what we can do in a way an assistant can use. Each needs the same permission as doing it by hand.
 */
final class Abilities {

	private const CATEGORY = 'ashbi-events';

	/**
	 * Hook in. Older versions of WordPress never call these.
	 */
	public static function register(): void {
		add_action( 'wp_abilities_api_categories_init', array( self::class, 'add_category' ) );
		add_action( 'wp_abilities_api_init', array( self::class, 'add' ) );
	}

	/**
	 * May this person look after events?
	 */
	public static function may(): bool {
		return current_user_can( Access::CAP );
	}

	/**
	 * Add our group.
	 */
	public static function add_category(): void {
		if ( function_exists( 'wp_register_ability_category' ) ) {
			wp_register_ability_category(
				self::CATEGORY,
				array(
					'label'       => __( 'Events', 'ashbi-events' ),
					'description' => __( 'See, draft and cancel events on this site.', 'ashbi-events' ),
				)
			);
		}
	}

	/**
	 * Add what we can do.
	 */
	public static function add(): void {
		if ( ! function_exists( 'wp_register_ability' ) ) {
			return;
		}
		$string  = array( 'type' => 'string' );
		$number  = array( 'type' => 'integer' );
		$yes     = array( 'type' => 'boolean' );
		$ability = static function ( string $name, array $args, array $hints ): void {
			wp_register_ability(
				self::CATEGORY . '/' . $name,
				$args + array(
					'category'            => self::CATEGORY,
					'permission_callback' => array( self::class, 'may' ),
					'meta'                => array(
						'annotations'  => array_combine( array( 'readonly', 'destructive', 'idempotent' ), $hints ),
						'show_in_rest' => true,
					),
				)
			);
		};
		$ability(
			'list-events',
			array(
				'label'            => __( 'List events', 'ashbi-events' ),
				'description'      => __( 'Lists upcoming dates, soonest first, including drafts. Times are the site\'s local time.', 'ashbi-events' ),
				'input_schema'     => array(
					'type'       => 'object',
					'default'    => array(),
					'properties' => array(
						'search' => $string + array( 'description' => __( 'Words in the event\'s name.', 'ashbi-events' ) ),
						'past'   => $yes + array( 'description' => __( 'List dates that are over instead, newest first.', 'ashbi-events' ) ),
						'limit'  => $number + array( 'minimum' => 1, 'maximum' => 100 ), // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound
					),
				),
				'output_schema'    => array(
					'type'       => 'object',
					'properties' => array(
						'dates' => array(
							'type'  => 'array',
							'items' => array(
								'type'       => 'object',
								'properties' => array(
									'date'      => $number,
									'event'     => $number,
									'name'      => $string,
									'start'     => $string,
									'end'       => $string,
									'all_day'   => $yes,
									'place'     => $string,
									'cancelled' => $yes,
									'status'    => $string,
								),
							),
						),
					),
				),
				'execute_callback' => array( self::class, 'list_events' ),
			),
			array( true, false, true )
		);
		$ability(
			'draft-event',
			array(
				'label'            => __( 'Draft an event', 'ashbi-events' ),
				'description'      => __( 'Saves a new event as a draft, for a person to check and publish. It never publishes.', 'ashbi-events' ),
				'input_schema'     => array(
					'type'       => 'object',
					'required'   => array( 'name', 'start' ),
					'properties' => array(
						'name'        => $string,
						'start'       => $string + array( 'description' => __( 'Local time, as 2027-03-14 19:00. A day alone for all-day events.', 'ashbi-events' ) ),
						'end'         => $string + array( 'description' => __( 'As start. Blank means an hour later.', 'ashbi-events' ) ),
						'all_day'     => $yes,
						'place'       => $string,
						'address'     => $string,
						'description' => $string,
						'online_url'  => $string + array( 'description' => __( 'For online events: where to watch.', 'ashbi-events' ) ),
						'repeat'      => array(
							'type'        => 'object',
							'description' => __( 'How it repeats. days: 1 is Monday, 7 is Sunday. ordinal and weekday: for "2nd Tuesday", 2 and 2; the last is -1.', 'ashbi-events' ),
							'properties'  => array(
								'freq'     => $string + array( 'enum' => array( 'none', 'daily', 'weekly', 'monthly_date', 'monthly_weekday', 'yearly', 'list' ) ),
								'interval' => $number,
								'days'     => array(
									'type'  => 'array',
									'items' => $number,
								),
								'ordinal'  => $number,
								'weekday'  => $number,
								'until'    => $string,
								'count'    => $number,
								'dates'    => array(
									'type'  => 'array',
									'items' => $string,
								),
								'except'   => array(
									'type'  => 'array',
									'items' => $string,
								),
							),
						),
					),
				),
				'output_schema'    => array(
					'type'       => 'object',
					'properties' => array(
						'event'  => $number,
						'status' => $string,
						'edit'   => $string,
					),
				),
				'execute_callback' => array( self::class, 'draft' ),
			),
			array( false, false, false )
		);
		$ability(
			'cancel-date',
			array(
				'label'            => __( 'Cancel a date', 'ashbi-events' ),
				'description'      => __( 'Marks one date of an event as cancelled. It stays on the site, marked "Cancelled". A person can put it back. Guests are not emailed: guests says how many signed up, and the person you act for is asked on the Events screen whether to email them.', 'ashbi-events' ),
				'input_schema'     => array(
					'type'       => 'object',
					'required'   => array( 'date' ),
					'properties' => array( 'date' => $number + array( 'description' => __( 'The date\'s number, from list-events.', 'ashbi-events' ) ) ),
				),
				'output_schema'    => array(
					'type'       => 'object',
					'properties' => array(
						'date'      => $number,
						'cancelled' => $yes,
						'guests'    => $number,
						'emailed'   => $yes,
					),
				),
				'execute_callback' => array( self::class, 'cancel' ),
			),
			array( false, true, true )
		);
	}

	/**
	 * List dates.
	 *
	 * @param mixed $input search, past and limit.
	 */
	public static function list_events( mixed $input = null ): array {
		$input = is_array( $input ) ? $input : array();
		$past  = ! empty( $input['past'] );
		$now   = gmdate( 'Y-m-d H:i:s', Sync::now() );
		$args  = array(
			'any_status' => true,
			'past'       => $past,
			'search'     => isset( $input['search'] ) ? sanitize_text_field( $input['search'] ) : '',
			'limit'      => max( 1, min( 100, (int) ( $input['limit'] ?? 20 ) ) ),
			$past ? 'to' : 'from' => $now,
		);
		$dates = array();
		foreach ( Store::find( $args ) as $row ) {
			$event   = Fields::get( $row->event_id );
			$dates[] = array(
				'date'      => $row->id,
				'event'     => $row->event_id,
				'name'      => $event['name'],
				'start'     => $row->start_local,
				'end'       => $row->end_local,
				'all_day'   => (bool) $row->all_day,
				'place'     => Display\Details::place( $row, $event ),
				'cancelled' => 'cancelled' === $row->status,
				'status'    => (string) get_post_status( $row->event_id ),
			);
		}
		return array( 'dates' => $dates );
	}

	/**
	 * Draft an event.
	 *
	 * @param mixed $input What it is.
	 */
	public static function draft( mixed $input ): array|\WP_Error {
		$input = is_array( $input ) ? $input : array();
		$raw   = array_intersect_key( $input, array_flip( array( 'name', 'start', 'end', 'all_day', 'place', 'address', 'description', 'online_url' ) ) );
		if ( isset( $input['repeat'] ) ) {
			$raw['rule'] = $input['repeat'];
		}
		if ( ! empty( $raw['online_url'] ) ) {
			$raw['online'] = true;
		}
		$id = Fields::save( 0, $raw, 'draft' );
		if ( is_wp_error( $id ) ) {
			return new \WP_Error( 'ashbev', implode( ' ', $id->get_error_messages() ), array( 'status' => 400 ) );
		}
		return array(
			'event'  => $id,
			'status' => (string) get_post_status( $id ),
			'edit'   => Menu::url( EventForm::PAGE, array( 'event' => $id ) ),
		);
	}

	/**
	 * Call a date off.
	 *
	 * @param mixed $input Which.
	 */
	public static function cancel( mixed $input ): array|\WP_Error {
		$id     = is_array( $input ) ? absint( $input['date'] ?? 0 ) : 0;
		$guests = $id ? Guests::seats( array( $id ) )[ $id ]['bookings'] : 0;
		$did    = EventList::act( 'cancel', $id );
		return is_wp_error( $did ) ? $did : array(
			'date'      => $id,
			'cancelled' => true,
			'guests'    => $guests,
			'emailed'   => false, // Only a person pressing Send emails anyone.
		);
	}
}
