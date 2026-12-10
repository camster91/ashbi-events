<?php
/**
 * Bringing events in from somewhere else.
 *
 * @package AshbiEvents
 */

declare( strict_types=1 );

namespace Ashbi\Events\Admin;

use Ashbi\Events\Display\Details;
use Ashbi\Events\Event\Access;
use Ashbi\Events\Import\Importer;
use Ashbi\Events\Import\TecReader;

defined( 'ABSPATH' ) || exit;

/**
 * Pick a file, see what's in it, then import it.
 */
final class ImportPage {

	public const PAGE = 'ashbev-import';

	/**
	 * What went wrong, if anything.
	 *
	 * @var string
	 */
	private static string $wrong = '';

	/**
	 * Before the screen shows: do what was asked.
	 */
	public static function load(): void {
		if ( ! isset( $_SERVER['REQUEST_METHOD'] ) || 'POST' !== $_SERVER['REQUEST_METHOD'] ) {
			return;
		}
		if ( ! $_POST && ! $_FILES ) { // phpcs:ignore WordPress.Security.NonceVerification.Missing -- nothing came: PHP drops everything when a file is over its own limit.
			self::$wrong = __( 'That file is too big for this site. Export fewer events, such as one year at a time, then try again.', 'ashbi-events' );
			return;
		}
		check_admin_referer( 'ashbev_import' );
		if ( ! current_user_can( Access::CAP ) ) {
			wp_die( esc_html__( 'You can\'t import events. Ask whoever runs this site.', 'ashbi-events' ) );
		}
		$does   = isset( $_POST['does'] ) && is_string( $_POST['does'] ) ? sanitize_key( $_POST['does'] ) : '';
		$coming = ! empty( $_POST['coming'] );
		if ( 'forget' === $does ) {
			Importer::forget();
		} elseif ( 'run' === $does ) {
			self::run();
		} else {
			$read = 'tec' === $does ? Importer::within( TecReader::read(), $coming ) : self::upload( $coming );
			if ( is_wp_error( $read ) ) {
				self::$wrong = $read->get_error_message();
				return;
			}
			if ( ! Importer::keep( $read ) ) {
				self::$wrong = __( 'We read your file, but your site couldn\'t hold on to it. Try again, or export fewer events.', 'ashbi-events' );
				return;
			}
		}
		wp_safe_redirect( Menu::url( self::PAGE ) );
		exit;
	}

	/**
	 * Read the file that was picked. It's never kept.
	 *
	 * @param bool $coming Leave out events that are over.
	 */
	private static function upload( bool $coming ): array|\WP_Error {
		// phpcs:disable WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput -- load() checked; only PHP's own name for the file is used.
		$error = isset( $_FILES['file']['error'] ) && is_int( $_FILES['file']['error'] ) ? $_FILES['file']['error'] : UPLOAD_ERR_NO_FILE;
		if ( in_array( $error, array( UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE ), true ) ) {
			return new \WP_Error( 'big', __( 'That file is too big for this site. Export fewer events, such as one year at a time, then try again.', 'ashbi-events' ) );
		}
		$path = isset( $_FILES['file']['tmp_name'] ) && is_string( $_FILES['file']['tmp_name'] ) ? $_FILES['file']['tmp_name'] : '';
		if ( UPLOAD_ERR_OK !== $error || ! is_uploaded_file( $path ) ) {
			return new \WP_Error( 'file', __( 'Pick a file first.', 'ashbi-events' ) );
		}
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- the uploaded file. One byte over the limit is enough to refuse it.
		return Importer::read( (string) file_get_contents( $path, false, null, 0, Importer::MAX_BYTES + 1 ), $coming );
		// phpcs:enable
	}

	/**
	 * Add the next few.
	 */
	private static function run(): void {
		$kept = Importer::kept();
		if ( ! $kept ) {
			wp_safe_redirect( Menu::url( self::PAGE ) );
			exit;
		}
		$done = $kept['done'] ?? array(
			'added'   => 0,
			'skipped' => 0,
			'failed'  => 0,
			'next'    => 0,
		);
		$now  = Importer::run( $kept['items'], (int) $done['next'] );
		foreach ( array( 'added', 'skipped', 'failed' ) as $key ) {
			$done[ $key ] += $now[ $key ];
		}
		$done['next'] = $now['next'];
		if ( null === $now['next'] ) {
			Importer::forget();
			unset( $done['next'] );
			wp_safe_redirect( Menu::url( self::PAGE, array_map( 'intval', $done ) ) );
			exit;
		}
		Importer::keep( array( 'done' => $done ) + $kept );
	}

	/**
	 * The screen.
	 */
	public static function screen(): void {
		echo '<div class="wrap ashbev-studio ashbev-admin"><div class="ashbev-studio__header"><div class="ashbev-studio__brand"><h1>' . esc_html__( 'Import events', 'ashbi-events' ) . '</h1></div></div>';
		if ( '' !== self::$wrong ) {
			echo '<div class="notice inline notice-error" role="alert"><p>' . esc_html( self::$wrong ) . '</p></div>';
		}
		echo self::html(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped where it's built.
		echo '</div>';
	}

	/**
	 * What's on the screen.
	 */
	public static function html(): string {
		$kept = Importer::kept();
		if ( $kept ) {
			return isset( $kept['done'] ) ? self::progress( $kept ) : self::preview( $kept );
		}
		return self::finished() . self::start();
	}

	/**
	 * A form that does one thing.
	 *
	 * @param string $does What.
	 * @param string $html What's in it, already escaped.
	 * @param string $more More for the form tag.
	 */
	private static function form( string $does, string $html, string $more = '' ): string {
		return sprintf( '<form method="post" action="%s"%s><input type="hidden" name="does" value="%s">%s%s</form>', esc_url( Menu::url( self::PAGE ) ), $more, esc_attr( $does ), wp_nonce_field( 'ashbev_import', '_wpnonce', true, false ), $html );
	}

	/**
	 * Pick where they come from.
	 */
	private static function start(): string {
		$old  = '<p><label><input type="checkbox" name="coming" value="1" checked> ' . esc_html__( 'Leave out events that are over', 'ashbi-events' ) . '</label></p>';
		$html = '';
		$tec  = TecReader::count();
		if ( $tec ) {
			/* translators: %d: how many events. */
			$says  = sprintf( _n( 'You have %d event from The Events Calendar on this site. Bring it in, with its venue, photo and category.', 'You have %d events from The Events Calendar on this site. Bring them in, with their venues, photos and categories.', $tec, 'ashbi-events' ), $tec );
			$html .= '<div class="ashbev-panel"><h2>' . esc_html__( 'From The Events Calendar', 'ashbi-events' ) . '</h2>' . self::form( 'tec', '<p>' . esc_html( $says ) . '</p>' . $old . '<button class="button button-primary">' . esc_html__( 'See what would come in', 'ashbi-events' ) . '</button>' ) . '</div>';
		}
		$html .= '<div class="ashbev-panel"><h2>' . esc_html__( 'From a file', 'ashbi-events' ) . '</h2>' . self::form(
			'file',
			'<p>' . esc_html__( 'Pick a calendar file (.ics) from Google, Apple or Outlook, or a spreadsheet saved as CSV. A spreadsheet needs a "name" and a "start" column. It can also have end, place, address, description, category and link.', 'ashbi-events' ) . '</p>'
			. '<p><label for="ashbev-file" class="screen-reader-text">' . esc_html__( 'File', 'ashbi-events' ) . '</label><input type="file" id="ashbev-file" name="file" accept=".ics,.ical,.csv,.txt,text/calendar,text/csv" required></p>' . $old
			. '<button class="button button-primary">' . esc_html__( 'See what\'s in it', 'ashbi-events' ) . '</button>',
			' enctype="multipart/form-data"'
		) . '</div>';
		return $html . '<p>' . esc_html__( 'Events come in as drafts, so nothing shows on your site until you publish it.', 'ashbi-events' ) . '</p>';
	}

	/**
	 * Look before importing.
	 *
	 * @param array $kept What was read.
	 */
	private static function preview( array $kept ): string {
		$rows = '';
		$new  = 0;
		foreach ( $kept['items'] as $i => $item ) {
			$here = Importer::is_here( $item['key'] );
			$new += $here ? 0 : 1;
			if ( $i < 100 ) {
				$rows .= sprintf( '<li class="ashbev-row"><span class="ashbev-row__what"><strong>%s</strong><span>%s</span></span>%s</li>', esc_html( $item['name'] ), esc_html( self::when( $item ) ), $here ? '<span>' . esc_html__( 'Already here', 'ashbi-events' ) . '</span>' : '' );
			}
		}
		$html = '<h2>' . esc_html(
			$new
				/* translators: %d: how many events. */
				? sprintf( _n( '%d event to bring in', '%d events to bring in', $new, 'ashbi-events' ), $new )
				: __( 'You have all of these already', 'ashbi-events' )
		) . '</h2>';
		if ( $kept['warnings'] ) {
			$html .= '<div class="notice inline notice-warning"><ul>' . implode( '', array_map( static fn( string $line ): string => '<li>' . esc_html( $line ) . '</li>', array_slice( $kept['warnings'], 0, 50 ) ) ) . '</ul></div>';
		}
		$html .= '<div class="ashbev-import__do">' . ( $new ? self::form( 'run', '<button class="button button-primary">' . esc_html__( 'Import as drafts', 'ashbi-events' ) . '</button>' ) : '' ) . self::form( 'forget', '<button class="button">' . esc_html__( 'Start again', 'ashbi-events' ) . '</button>' ) . '</div>';
		$html .= '<ul class="ashbev-rows">' . $rows . '</ul>';
		$more  = count( $kept['items'] ) - 100;
		if ( $more > 0 ) {
			/* translators: %d: how many events. */
			$html .= '<p>' . esc_html( sprintf( _n( 'And %d more.', 'And %d more.', $more, 'ashbi-events' ), $more ) ) . '</p>';
		}
		return $html;
	}

	/**
	 * When an event is, for the preview.
	 *
	 * @param array $item Event.
	 */
	private static function when( array $item ): string {
		$start = substr( $item['start'] . ' 00:00', 0, 16 );
		$end   = '' === $item['end'] ? $start : substr( $item['end'] . ' 00:00', 0, 16 );
		$when  = Details::when(
			(object) array(
				'start_local' => $start,
				'end_local'   => $end,
				'all_day'     => $item['all_day'],
			)
		);
		/* translators: %s: a day and time. */
		return 'none' === ( $item['rule']['freq'] ?? 'none' ) ? $when : sprintf( __( '%s, repeating', 'ashbi-events' ), $when );
	}

	/**
	 * Part way through. With JavaScript it carries on by itself.
	 *
	 * @param array $kept What was read, and how far we've got.
	 */
	private static function progress( array $kept ): string {
		$done = (int) $kept['done']['next'];
		$all  = count( $kept['items'] );
		/* translators: 1: how many so far. 2: how many in all. */
		return '<h2 role="status">' . esc_html( sprintf( __( '%1$d of %2$d done', 'ashbi-events' ), $done, $all ) ) . '</h2>'
			. sprintf( '<progress max="%d" value="%d" aria-hidden="true"></progress>', $all, $done )
			. self::form( 'run', '<p><button class="button button-primary">' . esc_html__( 'Carry on', 'ashbi-events' ) . '</button></p>', ' data-ashbev-go' );
	}

	/**
	 * What came of it.
	 */
	private static function finished(): string {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- only numbers, to say what happened.
		if ( ! isset( $_GET['added'], $_GET['skipped'], $_GET['failed'] ) || ! is_scalar( $_GET['added'] ) || ! is_scalar( $_GET['skipped'] ) || ! is_scalar( $_GET['failed'] ) ) {
			return '';
		}
		$added   = absint( $_GET['added'] );
		$skipped = absint( $_GET['skipped'] );
		$failed  = absint( $_GET['failed'] );
		// phpcs:enable
		/* translators: %d: how many events. */
		$says = array( sprintf( _n( '%d event is in your drafts.', '%d events are in your drafts.', $added, 'ashbi-events' ), $added ) );
		if ( $skipped ) {
			/* translators: %d: how many events. */
			$says[] = sprintf( _n( '%d was here already.', '%d were here already.', $skipped, 'ashbi-events' ), $skipped );
		}
		if ( $failed ) {
			/* translators: %d: how many events. */
			$says[] = sprintf( _n( '%d couldn\'t be read, so add it by hand.', '%d couldn\'t be read, so add them by hand.', $failed, 'ashbi-events' ), $failed );
		}
		return sprintf( '<div class="notice inline notice-%s" role="status"><p>%s <a href="%s">%s</a></p></div>', $failed ? 'warning' : 'success', esc_html( implode( ' ', $says ) ), esc_url( Menu::url( Menu::TOP, array( 'tab' => 'drafts' ) ) ), esc_html__( 'Check and publish them', 'ashbi-events' ) );
	}
}
