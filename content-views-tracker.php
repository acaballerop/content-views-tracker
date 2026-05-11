<?php
/**
 * Plugin Name: Content Views Tracker
 * Description: Track and display WordPress content view counts with historical stats and admin charts.
 * Version: 0.3.0
 * Author: Armando Caballero
 * Author URI: https://armandi.es
 * Text Domain: content-views-tracker
 * Domain Path: /languages
 * License: GPL-2.0-or-later
 * Requires at least: 6.2
 * Requires PHP: 7.4
 *
 * @package ContentViewsTracker
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'CVT_VERSION', '0.3.0' );
define( 'CVT_FILE', __FILE__ );
define( 'CVT_BASENAME', plugin_basename( __FILE__ ) );
define( 'CVT_PATH', plugin_dir_path( __FILE__ ) );
define( 'CVT_URL', plugin_dir_url( __FILE__ ) );

require_once CVT_PATH . 'includes/class-cvt-installer.php';
require_once CVT_PATH . 'includes/class-content-views-tracker.php';

/**
 * Bootstrap the plugin instance.
 *
 * @return Content_Views_Tracker
 */
function content_views_tracker() {
	static $plugin = null;

	if ( null === $plugin ) {
		$plugin = new Content_Views_Tracker();
	}

	return $plugin;
}

register_activation_hook( __FILE__, array( 'CVT_Installer', 'activate' ) );

content_views_tracker()->run();
