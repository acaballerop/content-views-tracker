<?php
/**
 * Installer utilities.
 *
 * @package ContentViewsTracker
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Handles plugin install tasks.
 */
class CVT_Installer {

	/**
	 * Create required table and seed defaults.
	 *
	 * @return void
	 */
	public static function activate() {
		self::create_tables();

		if ( ! get_option( 'cvt_settings' ) ) {
			$legacy_settings = get_option( 'pvc_settings', array() );

			if ( empty( $legacy_settings ) ) {
				$legacy_settings = get_option( 'post_view_counter_settings', array() );
			}

			add_option(
				'cvt_settings',
				wp_parse_args( is_array( $legacy_settings ) ? $legacy_settings : array(), Content_Views_Tracker::get_default_settings() )
			);
		}
	}

	/**
	 * Create the daily stats table.
	 *
	 * @return void
	 */
	public static function create_tables() {
		global $wpdb;

		require_once ABSPATH . 'wp-admin/includes/upgrade.php';

		$table_name      = $wpdb->prefix . 'cvt_daily_views';
		$charset_collate = $wpdb->get_charset_collate();

		$sql = "CREATE TABLE {$table_name} (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			post_id bigint(20) unsigned NOT NULL,
			view_date date NOT NULL,
			views bigint(20) unsigned NOT NULL DEFAULT 0,
			PRIMARY KEY  (id),
			UNIQUE KEY post_date (post_id, view_date),
			KEY view_date (view_date)
		) {$charset_collate};";

		dbDelta( $sql );
	}
}
