<?php
/**
 * Adding and changing an event.
 *
 * @package AshbiEvents
 */

declare( strict_types=1 );

namespace Ashbi\Events\Admin;

use Ashbi\Events\Dates\Store;
use Ashbi\Events\Dates\Sync;
use Ashbi\Events\Display\Details;
use Ashbi\Events\Event\Access;
use Ashbi\Events\Guests\Booking;
use Ashbi\Events\Guests\Places;
use Ashbi\Events\Event\Fields;
use Ashbi\Events\Event\Type;
use Ashbi\Events\Tickets\Products;
use Ashbi\Events\Tickets\Shop;

defined( 'ABSPATH' ) || exit;

/**
 * One plain form. With JavaScript, choices that don't apply are hidden; without, they all show.
 */
final class EventForm {

	public const PAGE = 'ashbev-event';

	/**
	 * What was typed, when a save was refused.
	 *
	 * @var array|null
	 */
	private static ?array $typed = null;

	/**
	 * What was wrong with it, by field.
	 *
	 * @var array<string,string>
	 */
	private static array $wrong = array();

	/**
	 * Dates with guests to ask about, as Sync::questions().
	 *
	 * @var array
	 */
	private static array $asks = array();

	/**
	 * Hook in.
	 */
	public static function register(): void {
		add_action( 'admin_enqueue_scripts', array( self::class, 'scripts' ) );
	}

	/**
	 * Scripts for this screen.
	 *
	 * @param string $hook Screen.
	 */
	public static function scripts( $hook ): void {
		if ( ! Menu::ours( (string) $hook ) ) {
			return;
		}
		if ( str_ends_with( (string) $hook, self::PAGE ) ) {
			wp_enqueue_media();
		}
		wp_enqueue_script( 'ashbev-event-form', ASHBEV_URL . 'assets/js/event-form.js', array(), ASHBEV_VERSION, true );
		wp_localize_script(
			'ashbev-event-form',
			'ashbevForm',
			array(
				'pick'      => __( 'Pick a photo', 'ashbi-events' ),
				'use'       => __( 'Use this photo', 'ashbi-events' ),
				'library'   => __( 'Choose from your photos', 'ashbi-events' ),
				'another'   => __( 'Add another date', 'ashbi-events' ),
				/* translators: %d: a ticket type's place in the list, such as 2. */
				'ticket'    => __( 'Ticket %d', 'ashbi-events' ),
				'addTicket' => __( 'Add another ticket', 'ashbi-events' ),
				'max'       => self::most(),
				/* translators: %s: a size, such as "8 MB". */
				'big'       => sprintf( __( 'That photo is too big. Your site takes photos up to %s. Pick a smaller one.', 'ashbi-events' ), size_format( self::most() ) ),
				'leave'     => __( 'Leave without saving?', 'ashbi-events' ),
			)
		);
	}

	/**
	 * The event in the address, if this person may edit it.
	 */
	private static function event_id(): int {
		$id = isset( $_GET['event'] ) && is_scalar( $_GET['event'] ) ? absint( $_GET['event'] ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- only reads which event.
		if ( ! $id ) {
			return 0;
		}
		if ( Type::POST !== get_post_type( $id ) || 'trash' === get_post_status( $id ) || ! current_user_can( 'edit_post', $id ) ) {
			wp_die( esc_html__( 'That event isn\'t here any more, or you can\'t change it. Go back to your events and try again.', 'ashbi-events' ), '', array( 'back_link' => true ) );
		}
		return $id;
	}

	/**
	 * The date in the address, if it belongs to the event.
	 *
	 * @param int $event_id Event.
	 */
	private static function date( int $event_id ): ?object {
		$id  = isset( $_GET['date'] ) && is_scalar( $_GET['date'] ) ? absint( $_GET['date'] ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- only reads which date.
		$row = $id ? Store::get( $id ) : null;
		return $row && $row->event_id === $event_id ? $row : null;
	}

	/**
	 * Which dates are being edited: 'one', 'all', or '' when that hasn't been picked.
	 */
	private static function scope(): string {
		$scope = isset( $_GET['scope'] ) && is_string( $_GET['scope'] ) ? sanitize_key( $_GET['scope'] ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- only picks a form.
		return in_array( $scope, array( 'one', 'all' ), true ) ? $scope : '';
	}

	/**
	 * What to do about a photo that's too big.
	 */
	private static function too_big(): string {
		/* translators: %s: a size, such as "8 MB". */
		return sprintf( __( 'That photo is too big. Your site takes photos up to %s, so nothing was saved. Pick a smaller one.', 'ashbi-events' ), size_format( self::most() ) );
	}

	/**
	 * The most a photo can be, leaving room for the rest of the form.
	 */
	private static function most(): int {
		return max( 0, wp_max_upload_size() - 100 * KB_IN_BYTES );
	}

	/**
	 * Before the screen shows: save, if something was sent.
	 */
	public static function load(): void {
		$id = self::event_id();
		if ( ! isset( $_SERVER['REQUEST_METHOD'] ) || 'POST' !== $_SERVER['REQUEST_METHOD'] ) {
			return;
		}
		if ( ! $_POST && ! $_FILES ) { // phpcs:ignore WordPress.Security.NonceVerification.Missing -- nothing came: PHP drops everything when a photo is over its own limit.
			self::$wrong['photo'] = self::too_big();
			return;
		}
		check_admin_referer( 'ashbev_event_' . $id );
		if ( ! current_user_can( Access::CAP ) ) {
			wp_die( esc_html__( 'You can\'t change events. Ask whoever runs this site.', 'ashbi-events' ) );
		}
		$raw = isset( $_POST['ashbev'] ) && is_array( $_POST['ashbev'] ) ? wp_unslash( $_POST['ashbev'] ) : array(); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Fields::check() does it, field by field.
		$row = self::date( $id );
		if ( $row && 'one' === self::scope() ) {
			self::save_date( $row, $raw );
		} else {
			self::save_event( $id, $raw );
		}
	}

	/**
	 * Save the whole event.
	 *
	 * @param int   $id  Event, or 0.
	 * @param array $raw What was typed.
	 */
	private static function save_event( int $id, array $raw ): void {
		$field = static fn( string $key ): string => is_scalar( $raw[ $key ] ?? null ) ? trim( (string) $raw[ $key ] ) : '';

		// A photo first, so it isn't lost if something else is wrong.
		$raw['photo'] = empty( $raw['no_photo'] ) ? $field( 'photo' ) : '0';
		// phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput -- checked in load(); media_handle_upload() checks the file.
		if ( ! empty( $_FILES['ashbev_photo']['name'] ) && current_user_can( 'upload_files' ) ) {
			require_once ABSPATH . 'wp-admin/includes/image.php';
			require_once ABSPATH . 'wp-admin/includes/file.php';
			require_once ABSPATH . 'wp-admin/includes/media.php';
			$photo = media_handle_upload( 'ashbev_photo', $id, array(), array( 'test_form' => false, 'mimes' => self::image_types() ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound
			if ( is_wp_error( $photo ) ) {
				self::$wrong['photo'] = __( 'That photo didn\'t upload. Try a smaller JPG or PNG.', 'ashbi-events' );
			} else {
				$raw['photo'] = (string) $photo;
			}
		}

		$sent = array(
			'start'    => self::start( $raw, $field ),
			'end'      => self::end( $raw, $field ),
			'rule'     => self::rule( $raw ),
			'online'   => ! empty( $raw['online'] ),
			'category' => (array) ( $raw['category'] ?? array() ),
		) + $raw;

		$status = isset( $_POST['save'] ) && 'publish' === $_POST['save'] && current_user_can( 'publish_ashbev_events' ) ? 'publish' : 'draft'; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- checked in load().
		$picked = array_filter( (array) ( $raw['guests'] ?? array() ), 'is_string' );
		$shown  = (array) ( $raw['guests_to'] ?? array() );
		foreach ( $picked as $date => $choice ) {
			if ( 'move' === $choice ) {
				// Moving is to the day the owner saw. If the change now pairs it with another, they're asked again.
				$picked[ $date ] = 'move@' . ( is_string( $shown[ $date ] ?? null ) ? $shown[ $date ] : '' );
			}
		}
		$saved  = self::$wrong ? new \WP_Error() : Ask::watch( $id, static fn() => Fields::save( $id, $sent, $status, $picked ) );
		if ( is_wp_error( $saved ) ) {
			foreach ( $saved->get_error_codes() as $code ) {
				self::$wrong[ $code ] = implode( ' ', $saved->get_error_messages( $code ) );
			}
			self::$asks  = (array) $saved->get_error_data( 'guests' );
			self::$typed = $raw;
			return;
		}

		$new = sanitize_text_field( $field( 'new_category' ) );
		if ( '' !== $new ) {
			$term = wp_insert_term( wp_slash( $new ), Type::CATEGORY );
			$term = is_wp_error( $term ) ? (int) $term->get_error_data( 'term_exists' ) : $term['term_id'];
			if ( $term ) {
				wp_add_object_terms( $saved, $term, Type::CATEGORY );
			}
		}

		$said = 'publish' === $status
			? array(
				'ashbev_said' => 'published',
				'ashbev_seen' => $saved,
			)
			: array(
				'tab'         => 'drafts',
				'ashbev_said' => 'draft',
			);
		if ( Products::problem( $saved ) ) {
			// Saved, but its tickets aren't set up: back to its own screen, which says so, to save again.
			$said = array( 'event' => $saved ) + array_diff_key( $said, array( 'tab' => true ) );
		}
		wp_safe_redirect( Menu::url( isset( $said['event'] ) ? self::PAGE : Menu::TOP, $said ) );
		exit;
	}

	/**
	 * Save one date.
	 *
	 * @param object $row Date.
	 * @param array  $raw What was typed.
	 */
	private static function save_date( object $row, array $raw ): void {
		$field = static fn( string $key ): string => is_scalar( $raw[ $key ] ?? null ) ? trim( (string) $raw[ $key ] ) : '';
		$event = Fields::get( $row->event_id );
		$when  = Fields::schedule( $row->event_id );

		$own = array();
		if ( empty( $raw['reset'] ) ) {
			$checked = Fields::check(
				array(
					'name'    => $event['name'],
					'all_day' => $row->all_day,
					'start'   => self::start( $raw, $field ),
					'end'     => self::end( $raw, $field ),
					'place'   => $field( 'place' ),
					'address' => $field( 'address' ),
					'join'    => $event['join'],
					'capacity' => $field( 'capacity' ),
				) + ( 'link' === $event['join'] ? array( 'join_url' => $event['join_url'] ) : array() )
			);
			if ( is_wp_error( $checked ) ) {
				foreach ( $checked->get_error_codes() as $code ) {
					self::$wrong[ $code ] = $checked->get_error_message( $code );
				}
				self::$typed = $raw;
				return;
			}
			// Keep only what's different from the other dates.
			$usual = Sync::times( $row->slot, $when, array() );
			$mine  = Sync::times( $row->slot, $when, array( 'start' => $checked['start'], 'end' => $checked['end'] ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound
			if ( $mine !== $usual ) {
				$own['start'] = $checked['start'];
				$own['end']   = $checked['end'];
			}
			foreach ( $event['online'] ? array() : array( 'place', 'address' ) as $key ) {
				if ( $checked[ $key ] !== $event[ $key ] ) {
					$own[ $key ] = $checked[ $key ];
				}
			}
			if ( isset( $checked['capacity'] ) && $checked['capacity'] !== $event['capacity'] ) {
				$own['capacity'] = $checked['capacity'];
			}
			if ( isset( $row->overrides['pinned'] ) ) {
				$own['pinned'] = '1';
			}
		}
		try {
			Ask::watch( $row->event_id, static fn() => Sync::locked( $row->event_id, static fn() => Store::edit_date( $row->id, $own ) ) );
		} catch ( \RuntimeException $e ) {
			self::$wrong['busy'] = $e->getMessage();
			self::$typed         = $raw;
			return;
		}
		Booking::refill( $row->event_id ); // There may be more room.
		wp_safe_redirect( Menu::url( Menu::TOP, array( 'ashbev_said' => 'date' ) ) );
		exit;
	}

	/**
	 * The start, from its boxes.
	 *
	 * @param array    $raw   What was typed.
	 * @param callable $field Reads one of them.
	 */
	private static function start( array $raw, callable $field ): string {
		return trim( $field( 'start_date' ) . ( empty( $raw['all_day'] ) ? ' ' . $field( 'start_time' ) : '' ) );
	}

	/**
	 * The end, from its boxes. With no day, it's the day it starts, or the next one if it runs past midnight.
	 *
	 * @param array    $raw   What was typed.
	 * @param callable $field Reads one of them.
	 */
	private static function end( array $raw, callable $field ): string {
		$day  = $field( 'end_date' );
		$time = $field( 'end_time' );
		if ( ! empty( $raw['all_day'] ) ) {
			return $day;
		}
		if ( '' === $time ) {
			// A last day but no time: the same length of evening, if it's a later day.
			return '' === $day || $day === $field( 'start_date' ) ? '' : trim( $day . ' ' . $field( 'start_time' ) );
		}
		if ( '' === $day && Fields::is_time( $field( 'start_date' ) . ' ' . $field( 'start_time' ) ) ) {
			$day = $field( 'start_date' );
			if ( $time < $field( 'start_time' ) ) {
				$day = Sync::clock( $day )->modify( '+1 day' )->format( 'Y-m-d' );
			}
		}
		return trim( $day . ' ' . $time );
	}

	/**
	 * The repeat rule, from its boxes.
	 *
	 * @param array $raw What was typed.
	 */
	private static function rule( array $raw ): array {
		$rule = isset( $raw['repeat'] ) && is_array( $raw['repeat'] ) ? $raw['repeat'] : array();
		$ends = $rule['ends'] ?? '';
		if ( 'on' !== $ends ) {
			$rule['until'] = '';
		}
		if ( 'after' !== $ends ) {
			$rule['count'] = '';
		}
		foreach ( array( 'dates', 'except' ) as $key ) {
			$rule[ $key ] = array_filter( array_map( static fn( $d ) => is_scalar( $d ) ? (string) $d : '', (array) ( $rule[ $key ] ?? array() ) ) );
		}
		// Boxes for other kinds of repeat are still sent, so they're back if this one is refused. Don't check those.
		$uses = array(
			'weekly'          => array( 'interval', 'days', 'until', 'count', 'except' ),
			'monthly_weekday' => array( 'ordinal', 'weekday', 'until', 'count', 'except' ),
			'list'            => array( 'dates', 'except' ),
			'none'            => array(),
		);
		$freq = is_string( $rule['freq'] ?? null ) ? $rule['freq'] : 'none';
		return array( 'freq' => $freq ) + array_intersect_key( $rule, array_flip( $uses[ $freq ] ?? array( 'until', 'count', 'except' ) ) );
	}

	/**
	 * Picture files WordPress lets this site have.
	 *
	 * @return array<string,string>
	 */
	private static function image_types(): array {
		return array_filter( get_allowed_mime_types(), static fn( string $type ): bool => str_starts_with( $type, 'image/' ) );
	}

	/**
	 * The screen.
	 */
	public static function screen(): void {
		$id    = self::event_id();
		$row   = self::date( $id );
		$when  = $id ? Fields::schedule( $id ) : null;
		$many  = $when && $when['rule']->repeats();
		$scope = $row && $many ? self::scope() : 'all';
		$name  = $id ? Fields::get( $id )['name'] : '';

		echo '<div class="wrap ashbev-studio ashbev-admin">';
		printf(
			'<div class="ashbev-studio__header"><div class="ashbev-studio__brand"><h1>%s</h1></div><div class="ashbev-studio__actions"><a class="button" href="%s">%s</a>%s</div></div>',
			esc_html( $id ? $name : __( 'Add event', 'ashbi-events' ) ),
			esc_url( Menu::url( Menu::TOP ) ),
			esc_html__( 'All events', 'ashbi-events' ),
			'publish' === get_post_status( $id ) && $id ? sprintf( ' <a class="button" href="%s">%s</a>', esc_url( $row ? Details::link( $row ) : (string) get_permalink( $id ) ), esc_html__( 'See it', 'ashbi-events' ) ) : ''
		);
		echo Menu::notice(), Ask::panel(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped where it's built.
		if ( Products::problem( $id ) ) {
			printf( '<div class="notice inline notice-warning" role="alert"><p>%s</p></div>', esc_html( Products::problem( $id ) ) );
		}
		if ( '' === $scope ) {
			self::choose( $id, $row );
		} elseif ( 'one' === $scope ) {
			self::date_form( $row );
		} else {
			self::event_form( $id );
		}
		echo '</div>';
	}

	/**
	 * Which dates?
	 *
	 * @param int    $id  Event.
	 * @param object $row Date.
	 */
	private static function choose( int $id, object $row ): void {
		$link = static fn( string $scope ): string => Menu::url( self::PAGE, array( 'event' => $id, 'date' => $row->id, 'scope' => $scope ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound
		printf(
			'<div class="ashbev-choose"><h2>%s</h2><a href="%s"><strong>%s</strong><span>%s</span></a><a href="%s"><strong>%s</strong><span>%s</span></a></div>',
			esc_html__( 'This event repeats. What do you want to change?', 'ashbi-events' ),
			esc_url( $link( 'one' ) ),
			esc_html__( 'Just this date', 'ashbi-events' ),
			esc_html( Details::when( $row ) ),
			esc_url( $link( 'all' ) ),
			esc_html__( 'All upcoming dates', 'ashbi-events' ),
			esc_html__( 'The name, photo, time, how it repeats, and everything else', 'ashbi-events' )
		);
	}

	/**
	 * What was wrong, at the top.
	 */
	private static function problems(): void {
		if ( ! self::$wrong ) {
			return;
		}
		echo '<div class="notice inline notice-error ashbev-problems" role="alert" tabindex="-1"><p>' . esc_html__( 'Not saved yet. Fix this first:', 'ashbi-events' ) . '</p><ul>';
		foreach ( self::$wrong as $message ) {
			echo '<li>' . esc_html( $message ) . '</li>';
		}
		echo '</ul></div>';
	}

	/**
	 * Open a form.
	 *
	 * @param int  $id    Event.
	 * @param bool $files With a file.
	 */
	private static function open( int $id, bool $files = false ): void {
		$uri = isset( $_SERVER['REQUEST_URI'] ) ? esc_url_raw( wp_unslash( $_SERVER['REQUEST_URI'] ) ) : '';
		printf( '<form class="ashbev-form" method="post" action="%s"%s data-ashbev-form%s>', esc_url( remove_query_arg( array( 'ashbev_said', 'ashbev_seen' ), $uri ) ), $files ? ' enctype="multipart/form-data"' : '', self::$wrong ? ' data-changed' : '' );
		wp_nonce_field( 'ashbev_event_' . $id );
	}

	/**
	 * A box to type in, with its label.
	 *
	 * @param string $key   Field.
	 * @param string $label Label.
	 * @param string $value Value.
	 * @param string $type  Kind of box.
	 * @param string $help  More about it.
	 * @param string $more  More attributes. Already safe.
	 */
	private static function box( string $key, string $label, string $value, string $type = 'text', string $help = '', string $more = '' ): void {
		$id    = 'ashbev-' . trim( str_replace( array( '][', '[', ']' ), '-', $key ), '-' );
		$name  = str_contains( $key, '[' ) ? 'ashbev' . $key : "ashbev[$key]";
		$about = '' !== $help ? ' aria-describedby="' . esc_attr( $id ) . '-help"' : '';
		printf(
			'<p class="ashbev-box"><label for="%1$s">%2$s</label><input type="%3$s" id="%1$s" name="%4$s" value="%5$s"%6$s%7$s>%8$s</p>',
			esc_attr( $id ),
			esc_html( $label ),
			esc_attr( $type ),
			esc_attr( $name ),
			esc_attr( $value ),
			$about, // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- built just above.
			$more ? ' ' . $more : '', // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed text from this file.
			'' !== $help ? '<span class="ashbev-help" id="' . esc_attr( $id ) . '-help">' . esc_html( $help ) . '</span>' : ''
		);
	}

	/**
	 * Choose one from a list.
	 *
	 * @param string $key     Field, with its brackets.
	 * @param string $label   Label.
	 * @param array  $options Value to label.
	 * @param string $value   Value.
	 */
	private static function choice( string $key, string $label, array $options, string $value ): void {
		$id = 'ashbev-' . trim( str_replace( array( '][', '[', ']' ), '-', $key ), '-' );
		printf( '<p class="ashbev-box"><label for="%s">%s</label><select id="%s" name="ashbev%s">', esc_attr( $id ), esc_html( $label ), esc_attr( $id ), esc_attr( $key ) );
		foreach ( $options as $option => $text ) {
			printf( '<option value="%s"%s>%s</option>', esc_attr( (string) $option ), selected( (string) $option, $value, false ), esc_html( $text ) );
		}
		echo '</select></p>';
	}

	/**
	 * A tick box, with its label.
	 *
	 * @param string $key   Field, with its brackets.
	 * @param string $label Label.
	 * @param string $value Value.
	 * @param bool   $on    Ticked.
	 */
	private static function tick( string $key, string $label, string $value, bool $on ): void {
		printf( '<label class="ashbev-tick"><input type="checkbox" name="ashbev%s" value="%s"%s> %s</label>', esc_attr( $key ), esc_attr( $value ), checked( $on, true, false ), esc_html( $label ) );
	}

	/**
	 * Start a section.
	 *
	 * @param string $title Title.
	 */
	private static function section( string $title ): void {
		printf( '<fieldset class="ashbev-section"><legend>%s</legend>', esc_html( $title ) );
	}

	/**
	 * Boxes for when it starts and ends.
	 *
	 * @param array $f       Form values.
	 * @param bool  $all_day Offer All day.
	 * @param bool  $days    Show times (false when one date of an all-day event is edited).
	 */
	private static function when( array $f, bool $all_day, bool $days = true ): void {
		if ( $all_day ) {
			self::tick( '[all_day]', __( 'All day', 'ashbi-events' ), '1', ! empty( $f['all_day'] ) );
		}
		echo '<div class="ashbev-pair">';
		self::box( 'start_date', __( 'Starts', 'ashbi-events' ), $f['start_date'], 'date', '', 'required' );
		if ( $days ) {
			echo '<div data-ashbev-when="!all_day">';
			self::box( 'start_time', __( 'Start time', 'ashbi-events' ), $f['start_time'], 'time' );
			echo '</div>';
		}
		echo '</div><div class="ashbev-pair">';
		if ( $days ) {
			echo '<div data-ashbev-when="!all_day">';
			self::box( 'end_time', __( 'End time', 'ashbi-events' ), $f['end_time'], 'time', __( 'Blank means an hour long.', 'ashbi-events' ) );
			echo '</div>';
		}
		self::box( 'end_date', __( 'Last day (optional)', 'ashbi-events' ), $f['end_date'], 'date', __( 'Only if it runs over several days.', 'ashbi-events' ) );
		echo '</div>';
	}

	/**
	 * The start and end, split into boxes.
	 *
	 * @param string $start   Start.
	 * @param string $end     End.
	 * @param bool   $all_day All day.
	 */
	private static function split( string $start, string $end, bool $all_day ): array {
		$f = array(
			'start_date' => substr( $start, 0, 10 ),
			'start_time' => $all_day ? '' : substr( $start, 11 ),
			'end_date'   => substr( $end, 0, 10 ),
			'end_time'   => $all_day ? '' : substr( $end, 11 ),
		);
		// Leave the last day blank when it goes without saying.
		$next = '' !== $start && $f['end_time'] < $f['start_time'] ? Sync::clock( $f['start_date'] )->modify( '+1 day' )->format( 'Y-m-d' ) : $f['start_date'];
		if ( $f['end_date'] === $next ) {
			$f['end_date'] = '';
		}
		return $f;
	}

	/**
	 * Boxes for a date on its own.
	 *
	 * @param object $row Date.
	 */
	private static function date_form( object $row ): void {
		$event = Fields::get( $row->event_id );
		$f     = array_merge(
			self::split( $row->start_local, $row->end_local, $row->all_day ),
			array(
				'place'   => $row->overrides['place'] ?? $event['place'],
				'address' => $row->overrides['address'] ?? $event['address'],
				'capacity' => (string) ( Places::capacity( $row ) ?? '' ),
			)
		);
		if ( self::$typed ) {
			$f = array_merge( $f, array_filter( self::$typed, 'is_string' ) );
		}
		self::problems();
		self::open( $row->event_id );
		self::section( __( 'Just this date', 'ashbi-events' ) );
		self::when( $f, false, ! $row->all_day );
		if ( $row->all_day ) {
			echo '<input type="hidden" name="ashbev[all_day]" value="1">';
		}
		if ( ! $event['online'] ) {
			self::box( 'place', __( 'Place', 'ashbi-events' ), $f['place'] );
			self::box( 'address', __( 'Address', 'ashbi-events' ), $f['address'] );
		}
		if ( in_array( $event['join'], array( 'rsvp', 'tickets' ), true ) ) {
			self::capacity( (string) $f['capacity'] );
		}
		if ( $row->overrides ) {
			self::tick( '[reset]', __( 'Forget these changes: make this date like the others', 'ashbi-events' ), '1', false );
		}
		echo '</fieldset><div class="ashbev-save"><button class="button button-primary button-hero">' . esc_html__( 'Save', 'ashbi-events' ) . '</button></div></form>';
	}

	/**
	 * What to fill the event form with.
	 *
	 * @param int $id Event, or 0.
	 */
	private static function values( int $id ): array {
		$event = Fields::get( $id );
		$rule  = $event['rule'] + array( 'freq' => 'none' );
		$f     = array_merge(
			$event,
			self::split( $event['start'], $event['end'], $event['all_day'] ),
			array(
				'new_category' => '',
				'capacity'     => $event['capacity'] ? (string) $event['capacity'] : '',
				'repeat'       => $rule + array(
					'interval' => '1',
					'days'     => array(),
					'ordinal'  => '1',
					'weekday'  => '1',
					'dates'    => array(),
					'except'   => array(),
					'ends'     => isset( $rule['until'] ) ? 'on' : ( isset( $rule['count'] ) ? 'after' : 'never' ),
					'until'    => '',
					'count'    => '',
				),
			)
		);
		if ( self::$typed ) {
			$typed = self::$typed + array(
				'all_day'  => '',
				'online'   => '',
				'category' => array(),
			);
			$typed['repeat'] = ( isset( $typed['repeat'] ) && is_array( $typed['repeat'] ) ? $typed['repeat'] : array() ) + array( 'days' => array() ) + $f['repeat'];
			foreach ( $f as $key => $old ) {
				// Keep the shape each box expects, whatever was sent.
				if ( isset( $typed[ $key ] ) && is_array( $typed[ $key ] ) === is_array( $old ) ) {
					$f[ $key ] = $typed[ $key ];
				}
			}
		}
		foreach ( array( 'days', 'dates', 'except' ) as $key ) {
			$f['repeat'][ $key ] = array_map( 'strval', array_filter( (array) $f['repeat'][ $key ], 'is_scalar' ) );
		}
		foreach ( array( 'freq', 'interval', 'ordinal', 'weekday', 'ends', 'until', 'count' ) as $key ) {
			$f['repeat'][ $key ] = is_scalar( $f['repeat'][ $key ] ) ? (string) $f['repeat'][ $key ] : '';
		}
		return $f;
	}

	/**
	 * The form for a whole event.
	 *
	 * @param int $id Event, or 0.
	 */
	private static function event_form( int $id ): void {
		$f      = self::values( $id );
		$status = $id ? get_post_status( $id ) : '';
		$live   = 'publish' === $status;

		self::problems();
		self::open( $id, true );
		self::guests();

		self::section( __( 'What', 'ashbi-events' ) );
		self::box( 'name', __( 'Name', 'ashbi-events' ), (string) $f['name'], 'text', '', 'required autocomplete="off"' );
		echo '</fieldset>';

		self::section( __( 'When', 'ashbi-events' ) );
		self::when( $f, true );
		self::repeats( $f['repeat'] );
		echo '</fieldset>';

		self::section( __( 'Where', 'ashbi-events' ) );
		self::tick( '[online]', __( 'It\'s online', 'ashbi-events' ), '1', ! empty( $f['online'] ) );
		echo '<div data-ashbev-when="!online">';
		self::box( 'place', __( 'Place', 'ashbi-events' ), $f['place'], 'text', __( 'Such as "The Old Mill".', 'ashbi-events' ) );
		self::box( 'address', __( 'Address', 'ashbi-events' ), $f['address'], 'text', __( 'Adds a Directions link.', 'ashbi-events' ) );
		echo '</div><div data-ashbev-when="online">';
		self::box( 'online_url', __( 'Link to join online', 'ashbi-events' ), $f['online_url'], 'text', __( 'Anyone who sees the event can see this link. If people sign up here, only they can.', 'ashbi-events' ), 'inputmode="url"' );
		echo '</div></fieldset>';

		self::section( __( 'About', 'ashbi-events' ) );
		self::photo( (int) $f['photo'] );
		echo '<div class="ashbev-box"><label for="ashbev_description">' . esc_html__( 'Description', 'ashbi-events' ) . '</label>';
		wp_editor(
			$f['description'],
			'ashbev_description',
			array(
				'textarea_name' => 'ashbev[description]',
				'textarea_rows' => 8,
				'media_buttons' => false,
				'teeny'         => true,
				'quicktags'     => false,
			)
		);
		echo '</div>';
		self::categories( array_map( 'absint', array_filter( $f['category'], 'is_scalar' ) ), (string) $f['new_category'] );
		echo '</fieldset>';

		self::section( __( 'How people join', 'ashbi-events' ) );
		$join = array(
			'none' => __( 'Just turn up', 'ashbi-events' ),
			'rsvp' => __( 'Sign up here (RSVP)', 'ashbi-events' ),
			'link' => __( 'Use a link to another site', 'ashbi-events' ),
		);
		$sells = 'tickets' === $f['join'];
		if ( Shop::ready() || $sells ) {
			$join['tickets'] = __( 'Sell tickets', 'ashbi-events' );
		}
		self::choice( '[join]', __( 'To come along, people', 'ashbi-events' ), $join, (string) $f['join'] );
		echo '<div data-ashbev-when="join=link">';
		self::box( 'join_url', __( 'Link', 'ashbi-events' ), $f['join_url'], 'text', '', 'inputmode="url"' );
		echo '</div><div data-ashbev-when="join=rsvp|tickets">';
		self::capacity( (string) $f['capacity'] );
		echo '</div><div data-ashbev-when="join=rsvp">';
		self::box( 'question', __( 'A question to ask (optional)', 'ashbi-events' ), $f['question'], 'text', __( 'Such as "Any allergies?"', 'ashbi-events' ) );
		echo '</div>';
		if ( isset( $join['tickets'] ) ) {
			if ( $sells && ! Shop::ready() ) {
				echo '<div class="notice inline notice-warning" data-ashbev-when="join=tickets"><p>' . esc_html__( 'WooCommerce is off, so tickets can\'t be sold. Turn it on in Plugins.', 'ashbi-events' ) . '</p></div>';
			}
			self::tickets( is_array( $f['tickets'] ) ? $f['tickets'] : array() );
		}
		echo '<div data-ashbev-when="join=link|rsvp">';
		self::box( 'join_label', __( 'Words on the button', 'ashbi-events' ), $f['join_label'], 'text', __( 'Blank means "Join", or "Sign up".', 'ashbi-events' ) );
		echo '</div></fieldset>';

		printf(
			'<div class="ashbev-save"><button class="button button-primary button-hero" name="save" value="publish">%s</button> <button class="button button-hero" name="save" value="draft">%s</button></div></form>',
			$live ? esc_html__( 'Save', 'ashbi-events' ) : esc_html__( 'Publish', 'ashbi-events' ),
			$live ? esc_html__( 'Take off the site', 'ashbi-events' ) : esc_html__( 'Save draft', 'ashbi-events' )
		);

		if ( $id && current_user_can( 'delete_post', $id ) ) {
			printf( '<form class="ashbev-bin" method="post" action="%s"><input type="hidden" name="action" value="ashbev_act"><input type="hidden" name="event" value="%d">', esc_url( admin_url( 'admin-post.php' ) ), absint( $id ) );
			wp_nonce_field( 'ashbev_act' );
			printf( '<button class="button-link button-link-delete" name="do" value="trash">%s</button></form>', esc_html__( 'Move this event to the bin', 'ashbi-events' ) );
		}
	}

	/**
	 * How many people can come.
	 *
	 * @param string $most What's typed, or ''.
	 */
	private static function capacity( string $most ): void {
		self::box( 'capacity', __( 'How many people can come?', 'ashbi-events' ), $most, 'text', __( 'For each date. Blank means no limit.', 'ashbi-events' ), 'inputmode="numeric"' );
	}

	/**
	 * Ticket types: the ones there are, then two blank rows for more. Clearing a row, or ticking Remove, takes it away.
	 *
	 * @param array $rows As Types::get(), or as typed.
	 */
	private static function tickets( array $rows ): void {
		$rows   = array_values( array_filter( $rows, 'is_array' ) );
		$rows[] = array();
		$rows[] = array();
		echo '<div class="ashbev-tickets" data-ashbev-when="join=tickets" data-ashbev-tickets>';
		foreach ( $rows as $i => $row ) {
			$value = static fn( string $key ): string => is_scalar( $row[ $key ] ?? null ) ? (string) $row[ $key ] : '';
			$limit = is_int( $row['limit'] ?? null ) && 0 === $row['limit'] ? '' : $value( 'limit' );
			/* translators: %d: a ticket type's place in the list, such as 2. */
			printf( '<fieldset class="ashbev-ticket"><legend>%s</legend>', esc_html( sprintf( __( 'Ticket %d', 'ashbi-events' ), $i + 1 ) ) );
			printf( '<input type="hidden" name="ashbev[tickets][%d][id]" value="%s">', absint( $i ), esc_attr( $value( 'id' ) ) );
			echo '<div class="ashbev-ticket__boxes">';
			self::box( "[tickets][$i][name]", __( 'Name', 'ashbi-events' ), $value( 'name' ), 'text', '', 'autocomplete="off"' );
			self::box( "[tickets][$i][price]", __( 'Price', 'ashbi-events' ), $value( 'price' ), 'text', __( '0 is free.', 'ashbi-events' ), 'inputmode="decimal"' );
			self::box( "[tickets][$i][limit]", __( 'Most for each date (optional)', 'ashbi-events' ), $limit, 'text', __( 'Blank means no limit.', 'ashbi-events' ), 'inputmode="numeric"' );
			echo '</div>';
			if ( '' !== $value( 'id' ) ) {
				self::tick( "[tickets][$i][remove]", __( 'Remove this ticket', 'ashbi-events' ), '1', ! empty( $row['remove'] ) );
			}
			echo '</fieldset>';
		}
		echo '</div>';
	}

	/**
	 * Dates with guests that this edit changes: what should happen to each?
	 */
	private static function guests(): void {
		if ( ! self::$asks ) {
			return;
		}
		$picked = (array) ( self::$typed['guests'] ?? array() );
		echo '<div class="ashbev-guests-ask">';
		foreach ( self::$asks as $ask ) {
			$options = array();
			if ( '' !== $ask['to'] ) {
				/* translators: %s: a day and time. */
				$options['move'] = sprintf( __( 'Move guests to %s', 'ashbi-events' ), $ask['to_when'] );
			}
			$options['keep']   = __( 'Keep this date too', 'ashbi-events' );
			$options['cancel'] = __( 'Cancel this date', 'ashbi-events' );
			$on                = $picked[ $ask['id'] ] ?? '';
			$on                = is_string( $on ) && isset( $options[ $on ] ) ? $on : (string) array_key_first( $options );
			/* translators: %d: how many sign-ups. */
			printf( '<fieldset><legend>%s <span>%s</span></legend>', esc_html( $ask['when'] ), esc_html( sprintf( _n( '%d sign-up', '%d sign-ups', $ask['guests'], 'ashbi-events' ), $ask['guests'] ) ) );
			printf( '<input type="hidden" name="ashbev[guests_to][%d]" value="%s">', absint( $ask['id'] ), esc_attr( $ask['to'] ) );
			foreach ( $options as $value => $label ) {
				printf( '<label><input type="radio" name="ashbev[guests][%d]" value="%s"%s> %s</label>', absint( $ask['id'] ), esc_attr( $value ), checked( $on, $value, false ), esc_html( $label ) );
			}
			echo '</fieldset>';
		}
		echo '</div>';
	}

	/**
	 * How it repeats.
	 *
	 * @param array $r Rule, as the form has it.
	 */
	private static function repeats( array $r ): void {
		global $wp_locale;
		$week = array();
		for ( $day = 1; $day <= 7; $day++ ) {
			$week[ $day ] = $wp_locale->get_weekday( $day % 7 );
		}
		self::choice(
			'[repeat][freq]',
			__( 'Repeats', 'ashbi-events' ),
			array(
				'none'            => __( 'Doesn\'t repeat', 'ashbi-events' ),
				'daily'           => __( 'Every day', 'ashbi-events' ),
				'weekly'          => __( 'Every week', 'ashbi-events' ),
				'monthly_date'    => __( 'Every month, on the same date', 'ashbi-events' ),
				'monthly_weekday' => __( 'Every month, on the same day of the week', 'ashbi-events' ),
				'yearly'          => __( 'Every year', 'ashbi-events' ),
				'list'            => __( 'On dates I pick', 'ashbi-events' ),
			),
			$r['freq']
		);

		echo '<div data-ashbev-when="freq=weekly"><div class="ashbev-days" role="group" aria-label="' . esc_attr__( 'Days', 'ashbi-events' ) . '">';
		foreach ( $week as $day => $name ) {
			self::tick( '[repeat][days][]', $wp_locale->get_weekday_abbrev( $name ), (string) $day, in_array( (string) $day, $r['days'], true ) );
		}
		echo '</div>';
		self::box( '[repeat][interval]', __( 'Weeks between', 'ashbi-events' ), $r['interval'], 'number', __( '1 is every week, 2 is every other week.', 'ashbi-events' ), 'min="1" max="52"' );
		echo '</div><div class="ashbev-pair" data-ashbev-when="freq=monthly_weekday">';
		self::choice(
			'[repeat][ordinal]',
			__( 'Which', 'ashbi-events' ),
			array(
				'1'  => __( 'First', 'ashbi-events' ),
				'2'  => __( 'Second', 'ashbi-events' ),
				'3'  => __( 'Third', 'ashbi-events' ),
				'4'  => __( 'Fourth', 'ashbi-events' ),
				'-1' => __( 'Last', 'ashbi-events' ),
			),
			$r['ordinal']
		);
		self::choice( '[repeat][weekday]', __( 'Day', 'ashbi-events' ), $week, $r['weekday'] );
		echo '</div><div data-ashbev-when="freq=list" data-ashbev-dates>';
		$dates = array_pad( $r['dates'], count( $r['dates'] ) + 3, '' );
		foreach ( $dates as $date ) {
			printf( '<p class="ashbev-box"><label>%s <input type="date" name="ashbev[repeat][dates][]" value="%s"></label></p>', esc_html__( 'Also on', 'ashbi-events' ), esc_attr( $date ) );
		}
		echo '</div><div data-ashbev-when="freq=daily|weekly|monthly_date|monthly_weekday|yearly">';
		self::choice(
			'[repeat][ends]',
			__( 'Stops', 'ashbi-events' ),
			array(
				'never' => __( 'Never', 'ashbi-events' ),
				'on'    => __( 'On a date', 'ashbi-events' ),
				'after' => __( 'After a number of times', 'ashbi-events' ),
			),
			$r['ends']
		);
		echo '<div data-ashbev-when="ends=on">';
		self::box( '[repeat][until]', __( 'Last date', 'ashbi-events' ), $r['until'], 'date' );
		echo '</div><div data-ashbev-when="ends=after">';
		self::box( '[repeat][count]', __( 'How many times', 'ashbi-events' ), $r['count'], 'number', '', 'min="1" max="1000"' );
		echo '</div></div>';
		foreach ( $r['except'] as $date ) {
			printf( '<input type="hidden" name="ashbev[repeat][except][]" value="%s">', esc_attr( $date ) );
		}
	}

	/**
	 * The photo.
	 *
	 * @param int $photo Photo, or 0.
	 */
	private static function photo( int $photo ): void {
		echo '<div class="ashbev-photo" data-ashbev-photo><input type="hidden" name="ashbev[photo]" value="' . absint( $photo ) . '">';
		if ( $photo ) {
			echo wp_get_attachment_image( $photo, 'medium' );
			self::tick( '[no_photo]', __( 'Remove this photo', 'ashbi-events' ), '1', false );
		}
		printf( '<p class="ashbev-box"><label for="ashbev-photo">%s</label><input type="file" id="ashbev-photo" name="ashbev_photo" accept="image/*"></p></div>', $photo ? esc_html__( 'Use a different photo', 'ashbi-events' ) : esc_html__( 'Photo', 'ashbi-events' ) );
	}

	/**
	 * Categories.
	 *
	 * @param int[]  $ticked Ticked.
	 * @param string $typed  A new one, as typed.
	 */
	private static function categories( array $ticked, string $typed ): void {
		$terms = get_terms(
			array(
				'taxonomy'   => Type::CATEGORY,
				'hide_empty' => false,
			)
		);
		if ( is_array( $terms ) && $terms ) {
			echo '<div class="ashbev-days" role="group" aria-label="' . esc_attr__( 'Category', 'ashbi-events' ) . '">';
			foreach ( $terms as $term ) {
				self::tick( '[category][]', wp_specialchars_decode( $term->name, ENT_QUOTES ), (string) $term->term_id, in_array( $term->term_id, $ticked, true ) );
			}
			echo '</div>';
		}
		self::box( 'new_category', __( 'New category (optional)', 'ashbi-events' ), $typed );
	}
}
