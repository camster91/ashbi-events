<?php
/**
 * What AI assistants may do.
 */

require dirname( __DIR__ ) . '/wp.php';

use Ashbi\Events\Abilities;
use Ashbi\Events\Dates\Store;

fresh();
at( '2027-01-10 12:00' );
// Older WordPress has no abilities: nothing happens, and nothing breaks.
if ( ! function_exists( 'wp_get_ability' ) ) {
	Abilities::add();
	Abilities::add_category();
	ok( true, 'quiet on an older WordPress' );
	done();
}

$get = static fn( string $name ) => wp_get_ability( "ashbi-events/$name" );
foreach ( array( 'list-events', 'draft-event', 'cancel-date' ) as $name ) {
	ok( (bool) $get( $name ), "$name exists" );
}

// A draft, whatever it's asked.
$made = $get( 'draft-event' )->execute( array( 'name' => 'Fair & <b>fun</b>', 'start' => '2027-02-01 10:00', 'end' => '2027-02-01 12:00', 'place' => 'Hall', 'status' => 'publish', 'repeat' => array( 'freq' => 'weekly', 'interval' => 1, 'days' => array( 1 ), 'count' => 3 ) ) );
same( 'draft', get_post_status( $made['event'] ) );
same( 'draft', $made['status'] );
same( 3, count( rows( $made['event'] ) ) );
has( (string) $made['event'], $made['edit'] );

// A mistake says what to do, and saves nothing.
$bad = $get( 'draft-event' )->execute( array( 'name' => 'X', 'start' => 'soon' ) );
ok( is_wp_error( $bad ), 'refused' );
has( 'Pick the day', $bad->get_error_message() );
$bad = $get( 'draft-event' )->execute( array( 'name' => 'X', 'start' => '2027-02-01 10:00', 'repeat' => array( 'freq' => 'never' ) ) );
ok( is_wp_error( $bad ), 'a repeat that isn\'t one' );
same( 1, count( get_posts( array( 'post_type' => 'ashbev_event', 'post_status' => 'any', 'numberposts' => -1 ) ) ) );

// The list.
$id   = event( array( 'start' => '2027-01-20 10:00', 'end' => '2027-01-20 11:00', 'place' => 'Barn' ), array( 'post_title' => 'Talk' ) );
$past = event( array( 'start' => '2026-12-20 10:00', 'end' => '2026-12-20 11:00' ), array( 'post_title' => 'Old' ) );
$list = $get( 'list-events' )->execute( array() );
same( array( 'Talk', 'Fair & fun' ), array_values( array_unique( array_column( $list['dates'], 'name' ) ) ) );
$first = $list['dates'][0];
same( array( $id, '2027-01-20 10:00', 'Barn', false, 'publish' ), array( $first['event'], $first['start'], $first['place'], $first['cancelled'], $first['status'] ) );
same( array( 'Talk' ), array_column( $get( 'list-events' )->execute( array( 'search' => 'tal' ) )['dates'], 'name' ) );
same( 1, count( $get( 'list-events' )->execute( array( 'limit' => 1 ) )['dates'] ) );
same( array( 'Old' ), array_column( $get( 'list-events' )->execute( array( 'past' => true ) )['dates'], 'name' ) );

// Calling a date off.
same( array( 'date' => $first['date'], 'cancelled' => true, 'guests' => 0, 'emailed' => false ), $get( 'cancel-date' )->execute( array( 'date' => $first['date'] ) ) );
same( 'cancelled', Store::get( $first['date'] )->status );
ok( is_wp_error( $get( 'cancel-date' )->execute( array( 'date' => 999999 ) ) ), 'no such date' );

// Not for everyone.
require_once ABSPATH . 'wp-admin/includes/user.php';
$who = wp_insert_user( array( 'user_login' => 'sub' . wp_rand(), 'user_pass' => wp_generate_password(), 'role' => 'author' ) );
wp_set_current_user( $who );
ok( is_wp_error( $get( 'list-events' )->execute( array() ) ), 'list' );
ok( is_wp_error( $get( 'draft-event' )->execute( array( 'name' => 'X', 'start' => '2027-02-01 10:00' ) ) ), 'draft' );
ok( is_wp_error( $get( 'cancel-date' )->execute( array( 'date' => $first['date'] ) ) ), 'cancel' );
wp_set_current_user( 1 );
wp_delete_user( $who );
fresh();
done();
