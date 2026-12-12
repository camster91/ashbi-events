<?php
/**
 * The list of events.
 *
 * @package AshbiEvents
 */

declare( strict_types=1 );

namespace Ashbi\Events\Admin;

use Ashbi\Events\Dates\Store;
use Ashbi\Events\Display\Details;
use Ashbi\Events\Event\Access;
use Ashbi\Events\Guests\Store as Guests;
use Ashbi\Events\Guests\Booking;
use Ashbi\Events\Guests\Places;
use Ashbi\Events\Dates\Sync;
use Ashbi\Events\Event\Fields;
use Ashbi\Events\Event\Type;
use Ashbi\Events\Tickets\Needs;
use Ashbi\Events\Tickets\Shop;

defined( 'ABSPATH' ) || exit;

/**
 * Opens on what's coming up, with a button for everything people do often.
 */
final class EventList {

	private const PER_PAGE = 20;

	private const LIVE = array( 'publish', 'private', 'future' );

	/**
	 * Hook in.
	 */
	public static function register(): void {
		add_action( 'admin_post_ashbev_act', array( self::class, 'handle' ) );
	}

	/**
	 * The screen.
	 */
	public static function screen(): void {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- only reads what to show.
		$args = array();
		foreach ( array( 'tab', 's', 'paged' ) as $key ) {
			$args[ $key ] = isset( $_GET[ $key ] ) && is_string( $_GET[ $key ] ) ? sanitize_text_field( wp_unslash( $_GET[ $key ] ) ) : '';
		}
		// phpcs:enable
		echo '<div class="wrap ashbev-studio ashbev-admin">';
		echo '<div class="ashbev-studio__header"><div class="ashbev-studio__brand"><h1>' . esc_html__( 'Events', 'ashbi-events' ) . '</h1></div>';
		printf( '<div class="ashbev-studio__actions"><a class="button button-primary" href="%s">%s</a></div></div>', esc_url( Menu::url( EventForm::PAGE ) ), esc_html__( 'Add event', 'ashbi-events' ) );
		echo Menu::notice(), GuestList::unsent(), Ask::panel(), Needs::panel(), self::html( $args ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped where it's built.
		echo '</div>';
	}

	/**
	 * The tabs and the list.
	 *
	 * @param array $args tab, s (search) and paged.
	 */
	public static function html( array $args ): string {
		$tabs = array(
			''       => __( 'Upcoming', 'ashbi-events' ),
			'past'   => __( 'Past', 'ashbi-events' ),
			'drafts' => __( 'Drafts', 'ashbi-events' ),
			'bin'    => __( 'Bin', 'ashbi-events' ),
		);
		$tab    = isset( $tabs[ $args['tab'] ?? '' ] ) ? (string) ( $args['tab'] ?? '' ) : '';
		$search = trim( (string) ( $args['s'] ?? '' ) );
		$page   = max( 1, (int) ( $args['paged'] ?? 1 ) );

		if ( '' === $tab && '' === $search && ! self::any() ) {
			return self::welcome();
		}

		$html  = '' === $tab && QuickStart::waiting() ? QuickStart::panel() : '';
		$html .= '<nav class="ashbev-studio__tabs" aria-label="' . esc_attr__( 'Events to show', 'ashbi-events' ) . '">';
		foreach ( $tabs as $key => $label ) {
			$html .= sprintf( '<a href="%s"%s>%s</a>', esc_url( Menu::url( Menu::TOP, $key ? array( 'tab' => $key ) : array() ) ), $key === $tab ? ' aria-current="page"' : '', esc_html( $label ) );
		}
		$html .= '</nav>';
		$html .= sprintf(
			'<form class="ashbev-find" method="get" action="%1$s" role="search"><input type="hidden" name="page" value="%2$s"><input type="hidden" name="tab" value="%3$s"><label class="screen-reader-text" for="ashbev-find">%4$s</label><input type="search" id="ashbev-find" name="s" value="%5$s" placeholder="%4$s"><button class="button">%6$s</button></form>',
			esc_url( admin_url( 'admin.php' ) ),
			esc_attr( Menu::TOP ),
			esc_attr( $tab ),
			esc_attr__( 'Find an event', 'ashbi-events' ),
			esc_attr( $search ),
			esc_html__( 'Find', 'ashbi-events' )
		);

		return $html . ( in_array( $tab, array( 'drafts', 'bin' ), true ) ? self::events( $tab, $search, $page ) : self::dates( $tab, $search, $page ) );
	}

	/**
	 * Is there any event at all?
	 */
	private static function any(): bool {
		return (bool) get_posts(
			array(
				'post_type'   => Type::POST,
				'post_status' => array_merge( Store::STATUSES, array( 'trash' ) ),
				'numberposts' => 1,
				'fields'      => 'ids',
			)
		);
	}

	/**
	 * What a newcomer sees.
	 */
	private static function welcome(): string {
		return sprintf(
			'<div class="ashbev-welcome"><h2>%s</h2><p>%s</p><a class="button button-primary button-hero" href="%s">%s</a><p><a href="%s">%s</a></p></div>',
			esc_html__( 'What\'s on?', 'ashbi-events' ),
			esc_html__( 'Add an event, then put it on your site with one click.', 'ashbi-events' ),
			esc_url( Menu::url( EventForm::PAGE ) ),
			esc_html__( 'Add your first event', 'ashbi-events' ),
			esc_url( Menu::url( ImportPage::PAGE ) ),
			esc_html__( 'Or bring events in from another calendar', 'ashbi-events' )
		);
	}

	/**
	 * A list of dates.
	 *
	 * @param string $tab    '' or 'past'.
	 * @param string $search Search.
	 * @param int    $page   Page.
	 */
	private static function dates( string $tab, string $search, int $page ): string {
		$args  = array(
			'status' => self::LIVE,
			'past'   => 'past' === $tab,
			'search' => $search,
		);
		$total = Store::count( $args );
		$rows  = Store::find(
			$args + array(
				'limit'  => self::PER_PAGE,
				'offset' => ( $page - 1 ) * self::PER_PAGE,
			)
		);
		if ( ! $rows ) {
			return self::nothing( '' !== $search ? __( 'No events match. Try fewer words.', 'ashbi-events' ) : ( $tab ? __( 'No past events yet.', 'ashbi-events' ) : __( 'Nothing coming up. Add an event, or check your drafts.', 'ashbi-events' ) ) );
		}
		$counts = Guests::seats( array_column( $rows, 'id' ) );
		$html   = '<ul class="ashbev-rows">';
		foreach ( $rows as $row ) {
			$name  = get_post_field( 'post_title', $row->event_id );
			$name  = wp_specialchars_decode( $name, ENT_QUOTES );
			$edit  = Menu::url(
				EventForm::PAGE,
				array(
					'event' => $row->event_id,
					'date'  => $row->id,
				)
			);
			$off   = 'cancelled' === $row->status;
			$place = Details::place( $row );
			$meta  = esc_html( Details::when( $row ) . ( '' !== $place ? ' · ' . $place : '' ) );
			if ( $off ) {
				$meta = '<strong class="ashbev-tag">' . esc_html__( 'Cancelled', 'ashbi-events' ) . '</strong> ' . $meta;
			}
			$buttons = sprintf( '<a class="button" href="%s">%s</a>', esc_url( $edit ), self::label( __( 'Edit', 'ashbi-events' ), $name ) );
			if ( Places::counted( $row->event_id ) || $counts[ $row->id ]['bookings'] ) {
				/* translators: %d: how many bookings. */
				$buttons .= sprintf( '<a class="button" href="%s">%s</a>', esc_url( Menu::url( GuestList::PAGE, array( 'date' => $row->id ) ) ), self::label( sprintf( __( 'Guests (%d)', 'ashbi-events' ), $counts[ $row->id ]['bookings'] ), $name ) );
			}
			$buttons .= self::button( 'duplicate', __( 'Duplicate', 'ashbi-events' ), $name );
			if ( ! $tab ) {
				$buttons .= $off ? self::button( 'restore', __( 'Restore', 'ashbi-events' ), $name ) : self::button( 'cancel', __( 'Cancel', 'ashbi-events' ), $name );
			}
			$html .= self::row( $name, $edit, $meta, $row->event_id, $row->id, $buttons );
		}
		return $html . '</ul>' . self::pages( $tab, $search, $page, $total );
	}

	/**
	 * A list of drafts, or of what's in the bin.
	 *
	 * @param string $tab    'drafts' or 'bin'.
	 * @param string $search Search.
	 * @param int    $page   Page.
	 */
	private static function events( string $tab, string $search, int $page ): string {
		$query = new \WP_Query(
			array(
				'post_type'      => Type::POST,
				'post_status'    => 'bin' === $tab ? 'trash' : array( 'draft', 'pending' ),
				's'              => $search,
				'posts_per_page' => self::PER_PAGE,
				'paged'          => $page,
				'orderby'        => 'modified',
			)
		);
		if ( ! $query->posts ) {
			return self::nothing( 'bin' === $tab ? __( 'The bin is empty.', 'ashbi-events' ) : __( 'No drafts.', 'ashbi-events' ) );
		}
		$many = 'drafts' === $tab;
		$html = '';
		if ( $many ) {
			// Each tick box below belongs to this form, by its name.
			$html .= sprintf(
				'<form id="ashbev-many" class="ashbev-many" method="post" action="%s"><input type="hidden" name="action" value="ashbev_act">%s<label><input type="checkbox" data-ashbev-all> %s</label> <button class="button" name="do" value="publish">%s</button> <button class="button" name="do" value="trash">%s</button></form>',
				esc_url( admin_url( 'admin-post.php' ) ),
				wp_nonce_field( 'ashbev_act', '_wpnonce', true, false ),
				esc_html__( 'All on this page', 'ashbi-events' ),
				esc_html__( 'Publish ticked', 'ashbi-events' ),
				esc_html__( 'Move ticked to bin', 'ashbi-events' )
			);
		}
		$html .= '<ul class="ashbev-rows">';
		foreach ( $query->posts as $post ) {
			$name  = wp_specialchars_decode( $post->post_title, ENT_QUOTES );
			$dates = Store::rows( $post->ID );
			$meta  = $dates ? esc_html( Details::when( $dates[0] ) . ( count( $dates ) > 1 ? ' · ' . __( 'Repeats', 'ashbi-events' ) : '' ) ) : '';
			$edit  = $many ? Menu::url( EventForm::PAGE, array( 'event' => $post->ID ) ) : '';
			if ( $many ) {
				$buttons  = sprintf( '<a class="button" href="%s">%s</a>', esc_url( $edit ), self::label( __( 'Edit', 'ashbi-events' ), $name ) );
				$buttons .= self::button( 'publish', __( 'Publish', 'ashbi-events' ), $name ) . self::button( 'duplicate', __( 'Duplicate', 'ashbi-events' ), $name );
			} else {
				$buttons = self::button( 'untrash', __( 'Put back', 'ashbi-events' ), $name ) . self::button( 'delete', __( 'Delete for good', 'ashbi-events' ), $name );
			}
			$html .= self::row( $name, $edit, $meta, $post->ID, 0, $buttons, $many );
		}
		return $html . '</ul>' . self::pages( $tab, $search, $page, (int) $query->found_posts );
	}

	/**
	 * One line of a list.
	 *
	 * @param string $name    Name.
	 * @param string $edit    Link, or ''.
	 * @param string $meta    HTML.
	 * @param int    $event   Event.
	 * @param int    $date    Date.
	 * @param string $buttons HTML.
	 * @param bool   $tick    With a tick box.
	 */
	private static function row( string $name, string $edit, string $meta, int $event, int $date, string $buttons, bool $tick = false ): string {
		$name = '' === $name ? __( '(no name)', 'ashbi-events' ) : $name;
		return sprintf(
			'<li class="ashbev-row">%s<div class="ashbev-row__what"><strong>%s</strong><span>%s</span></div><form class="ashbev-row__buttons" method="post" action="%s"><input type="hidden" name="action" value="ashbev_act"><input type="hidden" name="event" value="%d"><input type="hidden" name="date" value="%d">%s%s</form></li>',
			/* translators: %s: event name. */
			$tick ? sprintf( '<input type="checkbox" form="ashbev-many" name="events[]" value="%d" aria-label="%s">', $event, esc_attr( sprintf( __( 'Tick %s', 'ashbi-events' ), $name ) ) ) : '',
			$edit ? sprintf( '<a href="%s">%s</a>', esc_url( $edit ), esc_html( $name ) ) : esc_html( $name ),
			$meta,
			esc_url( admin_url( 'admin-post.php' ) ),
			$event,
			$date,
			str_replace( ' id="_wpnonce"', '', wp_nonce_field( 'ashbev_act', '_wpnonce', true, false ) ),
			$buttons
		);
	}

	/**
	 * A button that does something.
	 *
	 * @param string $does What.
	 * @param string $text Label.
	 * @param string $name Event's name.
	 */
	private static function button( string $does, string $text, string $name ): string {
		return sprintf( '<button class="button" name="do" value="%s">%s</button>', esc_attr( $does ), self::label( $text, $name ) );
	}

	/**
	 * A label that says which event it's for, to a screen reader.
	 *
	 * @param string $text Label.
	 * @param string $name Event's name.
	 */
	private static function label( string $text, string $name ): string {
		return esc_html( $text ) . ' <span class="screen-reader-text">' . esc_html( $name ) . '</span>';
	}

	/**
	 * Says a list is empty.
	 *
	 * @param string $text Text.
	 */
	private static function nothing( string $text ): string {
		return '<p class="ashbev-nothing">' . esc_html( $text ) . '</p>';
	}

	/**
	 * Links to the next and last page.
	 *
	 * @param string $tab    Tab.
	 * @param string $search Search.
	 * @param int    $page   Page.
	 * @param int    $total  How many in all.
	 */
	private static function pages( string $tab, string $search, int $page, int $total ): string {
		$links = paginate_links(
			array(
				'base'    => str_replace( '999999', '%#%', esc_url( Menu::url( Menu::TOP, array_filter( array( 'tab' => $tab, 's' => rawurlencode( $search ), 'paged' => 999999 ) ) ) ) ), // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound
				'format'  => '',
				'current' => $page,
				'total'   => (int) ceil( $total / self::PER_PAGE ),
			)
		);
		return $links ? '<nav class="ashbev-pages" aria-label="' . esc_attr__( 'Pages', 'ashbi-events' ) . '">' . $links . '</nav>' : '';
	}

	/**
	 * A button was pressed.
	 */
	public static function handle(): void {
		check_admin_referer( 'ashbev_act' );
		$does = isset( $_POST['do'] ) && is_string( $_POST['do'] ) ? sanitize_key( $_POST['do'] ) : '';
		$one  = in_array( $does, array( 'cancel', 'restore' ), true ) ? 'date' : 'event';
		$ids  = isset( $_POST['events'] ) ? array_map( 'absint', (array) wp_unslash( $_POST['events'] ) ) : array( isset( $_POST[ $one ] ) && is_scalar( $_POST[ $one ] ) ? absint( $_POST[ $one ] ) : 0 );
		$ids  = array_filter( $ids );
		$said = $ids ? $does : 'none';
		$got  = 0;
		foreach ( $ids as $id ) {
			$got = self::act( $does, $id );
			if ( is_wp_error( $got ) ) {
				$said = in_array( $got->get_error_code(), array( 'guests', 'shop' ), true ) ? $got->get_error_code() : 'failed';
				break;
			}
		}
		$back = wp_get_referer();
		$back = $back ? remove_query_arg( array( 'ashbev_said', 'ashbev_seen' ), $back ) : Menu::url( Menu::TOP );
		if ( 'duplicate' === $said ) {
			$said = 'copied';
			$back = Menu::url( EventForm::PAGE, array( 'event' => (int) $got ) );
		} elseif ( 'trash' === $said && str_contains( $back, EventForm::PAGE ) ) {
			$back = Menu::url( Menu::TOP ); // The form it came from is gone.
		}
		wp_safe_redirect( add_query_arg( 'ashbev_said', $said, $back ) );
		exit;
	}

	/**
	 * Do what a button says, if this person may.
	 *
	 * @param string $does What.
	 * @param int    $id   A date for cancel and restore, an event for the rest.
	 * @return int|\WP_Error The date or event (for duplicate, the new one).
	 */
	public static function act( string $does, int $id ): int|\WP_Error {
		$error = new \WP_Error( 'ashbev', __( 'That didn\'t work. Reload this page, then try again.', 'ashbi-events' ) );
		$date  = in_array( $does, array( 'cancel', 'restore' ), true ) ? Store::get( $id ) : null;
		$event = $date ? $date->event_id : $id;
		if ( Type::POST !== get_post_type( $event ) || ! current_user_can( Access::CAP ) ) {
			return $error;
		}
		$deleting = in_array( $does, array( 'trash', 'untrash', 'delete' ), true );
		if ( ! current_user_can( $deleting ? 'delete_post' : 'edit_post', $event ) ) {
			return $error;
		}

		switch ( $does ) {
			case 'cancel':
			case 'restore':
				try {
					$done = $date && Ask::watch( $event, static fn() => Sync::locked( $event, static fn() => Store::set_status( $id, 'cancel' === $does ? 'cancelled' : 'on' ) ) );
				} catch ( \RuntimeException $e ) {
					return $error;
				}
				if ( $done ) {
					Booking::refill( $event );
				}
				return $done ? $id : $error;
			case 'duplicate':
				return self::duplicate( $id );
			case 'publish':
				if ( ! current_user_can( 'publish_post', $id ) || ! Fields::schedule( $id ) ) {
					return $error;
				}
				$did = wp_update_post( // Unlike wp_publish_post(), this gives it an address.
					array(
						'ID'          => $id,
						'post_status' => 'publish',
					),
					true
				);
				Booking::refill( $id );
				return $did;
			case 'trash':
				if ( Guests::upcoming( $id ) ) {
					return new \WP_Error( 'guests' );
				}
				return wp_trash_post( $id ) ? $id : $error;
			case 'untrash':
				return wp_untrash_post( $id ) ? $id : $error;
			case 'delete':
				return 'trash' === get_post_status( $id ) && wp_delete_post( $id, true ) ? $id : $error;
		}
		return $error;
	}

	/**
	 * Copy an event, as a draft. Not a ticket event while WooCommerce is off.
	 *
	 * @param int $id Event.
	 * @return int|\WP_Error The copy.
	 */
	private static function duplicate( int $id ): int|\WP_Error {
		$event = Fields::get( $id );
		/* translators: %s: event name. */
		$copy = Fields::save( 0, array( 'name' => sprintf( __( '%s (copy)', 'ashbi-events' ), $event['name'] ) ) + $event );
		if ( is_wp_error( $copy ) && 'tickets' === $event['join'] && ! Shop::ready() ) {
			// A new event can't sell tickets without WooCommerce. Trying again won't help, so say why.
			return new \WP_Error( 'shop', $copy->get_error_message() );
		}
		return $copy;
	}
}
