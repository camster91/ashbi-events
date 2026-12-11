<?php
/**
 * Sending emails, and remembering which went.
 *
 * @package AshbiEvents
 */

declare( strict_types=1 );

namespace Ashbi\Events\Mail;

use Ashbi\Events\Dates\Sync;
use Ashbi\Events\Guests\Store as Guests;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders, PluginCheck.Security.DirectDB.UnescapedDBParameter -- this class is the only one that touches our own table. The name in each query is ours, and every value goes through prepare().

/**
 * One row for each email. A row is "queued", then "sending" while one process has it, then "sent" or "failed". A process
 * only sends a row it moved from queued to sending itself, so nobody gets the same email twice, even when two run at once.
 * A failed email is never tried again by itself: the owner sees it and can send it again.
 */
final class Queue {

	public const HOOK = 'ashbev_mail';

	/**
	 * Emails that go out at once, to one person.
	 */
	private const AT_ONCE = array( 'booked', 'waiting', 'place' );

	/**
	 * How long a process may take to send one, in seconds. After that it must have died.
	 */
	private const STUCK = 10 * MINUTE_IN_SECONDS;

	/**
	 * Hook in.
	 */
	public static function register(): void {
		add_action( 'ashbev_booking', array( self::class, 'booking' ), 10, 2 ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals -- ours, explained in Booking.
		add_action( self::HOOK, array( self::class, 'cron' ) );
	}

	/**
	 * The table's name.
	 */
	public static function table(): string {
		global $wpdb;
		return $wpdb->prefix . 'ashbev_mail';
	}

	/**
	 * Make the table, or bring it up to date.
	 */
	public static function create_table(): void {
		global $wpdb;
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		$table = self::table();
		dbDelta(
			"CREATE TABLE {$table} (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			guest_id bigint(20) unsigned NOT NULL,
			kind varchar(20) NOT NULL,
			state varchar(20) NOT NULL DEFAULT 'queued',
			changed_utc datetime NOT NULL,
			PRIMARY KEY  (id),
			KEY guest_id (guest_id),
			KEY state (state)
			) {$wpdb->get_charset_collate()};"
		);
	}

	/**
	 * Something happened to a booking. The emails about it go now: the event's lock is already let go.
	 *
	 * @param object $guest Booking.
	 * @param string $kind  What happened.
	 */
	public static function booking( $guest, $kind ): void {
		if ( is_object( $guest ) && empty( $guest->quiet ) && in_array( $kind, self::AT_ONCE, true ) ) {
			self::insert( array( (int) $guest->id ), $kind );
			self::run( count( self::AT_ONCE ), (int) $guest->id );
		}
	}

	/**
	 * Queue an email to each of these bookings. They go out a few at a time, from WordPress's scheduled jobs.
	 *
	 * @param int[]  $guest_ids Bookings.
	 * @param string $kind      One of Message::KINDS.
	 * @return int How many were queued.
	 */
	public static function add( array $guest_ids, string $kind ): int {
		$added = self::insert( $guest_ids, $kind );
		if ( $added ) {
			self::later( 0 );
		}
		return $added;
	}

	/**
	 * Make sure the queue runs if anything's waiting, or stuck sending. A run that dies, or a visit that dies before its
	 * email went, leaves nothing on the schedule; the hourly reminders job calls this to pick them up.
	 */
	public static function check(): void {
		global $wpdb;
		if ( $wpdb->get_var( 'SELECT id FROM ' . self::table() . " WHERE state IN ('queued','sending') LIMIT 1" ) ) {
			self::later( MINUTE_IN_SECONDS );
		}
	}

	/**
	 * Send what's queued.
	 *
	 * @param int $most     How many, at most.
	 * @param int $guest_id Only this booking's, or 0 for anyone's.
	 * @return int How many went.
	 */
	public static function run( int $most = 20, int $guest_id = 0 ): int {
		global $wpdb;
		$table = self::table();
		$now   = Guests::utc();
		// A process that died while sending: we can't know whether it went, so the owner decides.
		$wpdb->query( $wpdb->prepare( "UPDATE {$table} SET state = 'failed', changed_utc = %s WHERE state = 'sending' AND changed_utc < %s", $now, gmdate( 'Y-m-d H:i:s', Sync::now() - self::STUCK ) ) );

		$sql = "SELECT id, guest_id, kind FROM {$table} WHERE state = 'queued'";
		if ( $guest_id ) {
			$sql .= $wpdb->prepare( ' AND guest_id = %d', $guest_id );
		}
		$rows = $wpdb->get_results( $sql . $wpdb->prepare( ' ORDER BY id LIMIT %d', max( 1, $most ) ) );
		$went = 0;
		if ( $rows && ! $guest_id ) {
			// Booked before sending, so the rest still go if this run dies part way.
			self::later( MINUTE_IN_SECONDS );
		}
		foreach ( $rows as $row ) {
			// Ours only if we're the one who moved it on.
			if ( 1 !== (int) $wpdb->query( $wpdb->prepare( "UPDATE {$table} SET state = 'sending', changed_utc = %s WHERE id = %d AND state = 'queued'", Guests::utc(), $row->id ) ) ) {
				continue;
			}
			$guest = Guests::get( (int) $row->guest_id );
			$mail  = $guest ? Message::make( $guest, $row->kind ) : null;
			if ( ! $mail ) {
				// No longer true, such as a reminder for a booking that's been cancelled.
				$wpdb->delete( $table, array( 'id' => $row->id ) );
				continue;
			}
			$ok = self::send( $mail );
			$wpdb->update(
				$table,
				array(
					'state'       => $ok ? 'sent' : 'failed',
					'changed_utc' => Guests::utc(),
				),
				array( 'id' => $row->id )
			);
			$went += $ok ? 1 : 0;
		}
		if ( ! $guest_id && $rows && ! $wpdb->get_var( "SELECT id FROM {$table} WHERE state = 'queued' LIMIT 1" ) ) {
			wp_clear_scheduled_hook( self::HOOK ); // All done.
		}
		return $went;
	}

	/**
	 * The scheduled job.
	 */
	public static function cron(): void {
		self::run();
	}

	/**
	 * Which of these bookings missed their latest email. One that failed and was followed by one that went isn't
	 * counted: they've heard from us since, with their link.
	 *
	 * @param int[] $guest_ids Bookings.
	 * @return array<int,int> The email that didn't send, by booking.
	 */
	public static function failed( array $guest_ids ): array {
		global $wpdb;
		$guest_ids = array_values( array_filter( array_unique( array_map( 'intval', $guest_ids ) ) ) );
		if ( ! $guest_ids ) {
			return array();
		}
		$out = array();
		$table = self::table();
		foreach ( $wpdb->get_results( "SELECT m.guest_id, m.id FROM {$table} m JOIN (SELECT MAX(id) id FROM {$table} WHERE guest_id IN (" . implode( ',', $guest_ids ) . ") GROUP BY guest_id) latest ON latest.id = m.id WHERE m.state = 'failed'" ) as $row ) {
			$out[ (int) $row->guest_id ] = (int) $row->id;
		}
		return $out;
	}

	/**
	 * How many bookings missed their latest email, by date. Only bookings still on, for dates that haven't ended.
	 *
	 * @return array<int,int>
	 */
	public static function unsent(): array {
		global $wpdb;
		$table = self::table();
		$rows  = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT g.date_id, COUNT(*) n FROM {$table} m
				JOIN (SELECT MAX(id) id FROM {$table} WHERE guest_id IN (SELECT guest_id FROM {$table} WHERE state = 'failed') GROUP BY guest_id) latest ON latest.id = m.id
				JOIN " . Guests::table() . ' g ON g.id = m.guest_id JOIN ' . \Ashbi\Events\Dates\Store::table() . " d ON d.id = g.date_id
				WHERE m.state = 'failed' AND g.status != 'cancelled' AND d.end_utc >= %s GROUP BY g.date_id ORDER BY g.date_id",
				Guests::utc()
			)
		);
		$out = array();
		foreach ( $rows as $row ) {
			$out[ (int) $row->date_id ] = (int) $row->n;
		}
		return $out;
	}

	/**
	 * Try an email that didn't send once more: now, or with the next run of the queue.
	 *
	 * @param int  $mail_id Email.
	 * @param bool $now     Send it now. Otherwise it's queued, and this says whether it was.
	 * @return bool It went, or was queued.
	 */
	public static function again( int $mail_id, bool $now = true ): bool {
		global $wpdb;
		$table    = self::table();
		$guest_id = (int) $wpdb->get_var( $wpdb->prepare( "SELECT guest_id FROM {$table} WHERE id = %d AND state = 'failed'", $mail_id ) );
		if ( ! $guest_id || 1 !== (int) $wpdb->query( $wpdb->prepare( "UPDATE {$table} SET state = 'queued', changed_utc = %s WHERE id = %d AND state = 'failed'", Guests::utc(), $mail_id ) ) ) {
			return false;
		}
		if ( ! $now ) {
			self::later( 0 );
			return true;
		}
		self::run( 20, $guest_id );
		return 'sent' === $wpdb->get_var( $wpdb->prepare( "SELECT state FROM {$table} WHERE id = %d", $mail_id ) );
	}

	/**
	 * Remove every email row for these bookings, when the bookings go.
	 *
	 * @param int[] $guest_ids Bookings.
	 */
	public static function forget( array $guest_ids ): void {
		global $wpdb;
		$guest_ids = array_values( array_filter( array_unique( array_map( 'intval', $guest_ids ) ) ) );
		foreach ( array_chunk( $guest_ids, 500 ) as $chunk ) {
			$wpdb->query( 'DELETE FROM ' . self::table() . ' WHERE guest_id IN (' . implode( ',', $chunk ) . ')' );
		}
	}

	/**
	 * Write the rows.
	 *
	 * @param int[]  $guest_ids Bookings.
	 * @param string $kind      Kind.
	 * @return int How many were written.
	 */
	private static function insert( array $guest_ids, string $kind ): int {
		global $wpdb;
		$guest_ids = array_values( array_filter( array_unique( array_map( 'intval', $guest_ids ) ) ) );
		if ( ! $guest_ids || ! in_array( $kind, Message::KINDS, true ) ) {
			return 0;
		}
		$now   = Guests::utc();
		$added = 0;
		foreach ( array_chunk( $guest_ids, 500 ) as $chunk ) {
			$values = implode( ',', array_map( static fn( int $id ): string => $wpdb->prepare( "(%d, %s, 'queued', %s)", $id, $kind, $now ), $chunk ) );
			$added += (int) $wpdb->query( 'INSERT INTO ' . self::table() . " (guest_id, kind, state, changed_utc) VALUES {$values}" );
		}
		return $added;
	}

	/**
	 * Run again soon, unless that's planned already.
	 *
	 * @param int $wait Seconds.
	 */
	private static function later( int $wait ): void {
		if ( ! wp_next_scheduled( self::HOOK ) ) {
			wp_schedule_single_event( time() + $wait, self::HOOK );
		}
	}

	/**
	 * Send one, with its calendar file if it has one. The file is a real one for a moment, because that's what every
	 * mail plugin takes. If it can't be written, the email goes without it.
	 *
	 * @param array $mail From Message::make().
	 */
	private static function send( array $mail ): bool {
		$file    = '' !== $mail['ics'] ? self::file( $mail['ics'] ) : '';
		$headers = array( 'Content-Type: text/html; charset=UTF-8' );
		$reply   = Message::reply_to();
		if ( '' !== $reply ) {
			$headers[] = 'Reply-To: ' . $reply;
		}
		try {
			return (bool) wp_mail( $mail['to'], $mail['subject'], $mail['html'], $headers, '' === $file ? array() : array( $file ) );
		} finally {
			if ( '' !== $file ) {
				wp_delete_file( $file );
				@rmdir( dirname( $file ) ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- our own empty folder in the temporary folder; if it can't go, the system tidies it.
			}
		}
	}

	/**
	 * Write a calendar file called event.ics, in a folder of its own: ashbev- and 16 random hex digits, so leftovers()
	 * can tell it's ours.
	 *
	 * @param string $ics The file.
	 * @return string Where, or '' if it couldn't be written.
	 */
	private static function file( string $ics ): string {
		$dir = trailingslashit( get_temp_dir() ) . 'ashbev-' . bin2hex( random_bytes( 8 ) );
		if ( ! wp_mkdir_p( $dir ) ) {
			return '';
		}
		$path = $dir . '/event.ics';
		// A temporary file for an attachment. WP_Filesystem may need FTP details nobody can give during a sign-up. If it fails, the email goes without it.
		if ( strlen( $ics ) !== @file_put_contents( $path, $ics ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents, WordPress.PHP.NoSilencedErrors.Discouraged -- see above.
			wp_delete_file( $path );
			@rmdir( $dir ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- as above.
			return '';
		}
		return $path;
	}

	/**
	 * Remove calendar files a send left behind when it died part way. Only our own: a folder named as file() names
	 * them, in the temporary folder, holding nothing but event.ics, and over an hour old, so none is being sent now.
	 *
	 * @return int How many went.
	 */
	public static function leftovers(): int {
		$tmp  = trailingslashit( get_temp_dir() );
		$gone = 0;
		foreach ( glob( $tmp . 'ashbev-*', GLOB_ONLYDIR ) ?: array() as $dir ) {
			$file = $dir . '/event.ics';
			if ( ! preg_match( '/^ashbev-[0-9a-f]{16}$/', basename( $dir ) ) || is_link( $dir ) || is_link( $file ) ) {
				continue;
			}
			$inside = array_diff( scandir( $dir ) ?: array(), array( '.', '..' ) );
			if ( array( 'event.ics' ) !== array_values( $inside ) || ! is_file( $file ) || filemtime( $file ) > time() - HOUR_IN_SECONDS ) {
				continue;
			}
			wp_delete_file( $file );
			@rmdir( $dir ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- our own folder, as send().
			$gone += file_exists( $dir ) ? 0 : 1;
		}
		return $gone;
	}
}
