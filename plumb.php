<?php
/**
 * Plugin Name:       Plumb (prototype)
 * Plugin URI:        https://github.com/Lokesh-Mangyani17/plumb
 * Description:       Finds hardcoded colors in a Divi 5 page, suggests the closest global color, and swaps one value safely. Prototype.
 * Version:           0.1.1
 * Requires at least: 6.5
 * Requires PHP:      7.4
 * Author:            Lokesh Mangyani
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       plumb
 *
 * @package Plumb
 */

defined( 'ABSPATH' ) || exit;

define( 'PLUMB_VERSION', '0.1.1' );
define( 'PLUMB_DIR', plugin_dir_path( __FILE__ ) );

require_once PLUMB_DIR . 'includes/class-plumb-color.php';
require_once PLUMB_DIR . 'includes/class-plumb-block-scanner.php';
require_once PLUMB_DIR . 'includes/class-plumb-global-colors.php';
require_once PLUMB_DIR . 'includes/class-plumb-swapper.php';

if ( is_admin() ) {
	require_once PLUMB_DIR . 'includes/class-plumb-admin.php';
	add_action( 'plugins_loaded', array( 'Plumb_Admin', 'init' ) );
}
