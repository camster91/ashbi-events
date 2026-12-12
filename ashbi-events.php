<?php
/**
 * Plugin Name:       Ashbi Events
 * Plugin URI:        https://github.com/camster91/ashbi-events
 * Description:       Add events in seconds, repeat them, and show them in any design. Lists, cards, a month calendar, calendar files and import. Free.
 * Version:           1.0.0
 * Requires at least: 6.6
 * Requires PHP:      8.2
 * Author:            Ashbi Design
 * Author URI:        https://ashbi.ca
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       ashbi-events
 * WC requires at least: 9.0
 *
 * @package AshbiEvents
 */

defined( 'ABSPATH' ) || exit;

define( 'ASHBEV_VERSION', '1.0.0' );
define( 'ASHBEV_FILE', __FILE__ );
define( 'ASHBEV_PATH', plugin_dir_path( __FILE__ ) );
define( 'ASHBEV_URL', plugin_dir_url( __FILE__ ) );

require_once ASHBEV_PATH . 'assets/ashbi-ui/looks.php';
require_once ASHBEV_PATH . 'src/Autoloader.php';
\Ashbi\Events\Autoloader::register( ASHBEV_PATH . 'src' );

register_activation_hook( __FILE__, array( \Ashbi\Events\Install::class, 'activate' ) );
register_deactivation_hook( __FILE__, array( \Ashbi\Events\Install::class, 'deactivate' ) );
\Ashbi\Events\Plugin::boot();
