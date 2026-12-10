<?php
/**
 * Switching the plugin on.
 */

require dirname( __DIR__ ) . '/wp.php';

$plugin = 'ashbi-events/ashbi-events.php';
$need   = 'require_once ABSPATH . "wp-admin/includes/plugin.php";';
// Each in its own process, as each click is its own visit.
elsewhere( $need . "update_option( 'permalink_structure', '/%postname%/' ); deactivate_plugins( '$plugin' );" )();
elsewhere( $need . "activate_plugin( '$plugin' );" )();
$rules = elsewhere( 'echo wp_json_encode( array_keys( (array) get_option( "rewrite_rules" ) ) );' )();
has( '"event\\/', $rules, 'event pages have addresses at once' );
ok( '' !== elsewhere( 'echo get_option( "ashbev_version" );' )(), 'set up' );
done();
