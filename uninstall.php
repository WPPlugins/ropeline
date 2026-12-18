<?php
/**
 * Removes everything Ropeline stored when the plugin is deleted, on every site of a multisite network.
 *
 * @package Ropeline
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

/**
 * Removes Ropeline's table, settings, counters and scheduled jobs from the current site.
 */
function ropeline_uninstall_site() {
	global $wpdb;
	$wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i', $wpdb->prefix . 'ropeline_log' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.DirectDatabaseQuery.SchemaChange

	foreach ( array( 'ropeline_settings', 'ropeline_installed_at', 'ropeline_db_version', 'ropeline_allowlist', 'ropeline_totals', 'ropeline_attack_until', 'ropeline_network_keys', 'ropeline_network_queue', 'ropeline_network_feed', 'ropeline_network_status', 'ropeline_scripts', 'ropeline_scripts_started', 'ropeline_forms_printed', 'ropeline_proxy_dismissed', 'ropeline_review_ask', 'ropeline_pro_prompt', 'ropeline_pro_key', 'ropeline_account_check', 'ropeline_card_alarm', 'ropeline_lookback', 'ropeline_tells_shoppers_apart' ) as $option ) {
		delete_option( $option );
	}

	// Counters and lockouts are transients named ropeline_* (and counter locks ropeline_lock_*); they expire on their own, but go now.
	$wpdb->query( "DELETE FROM {$wpdb->options} WHERE option_name LIKE '\_transient\_ropeline\_%' OR option_name LIKE '\_transient\_timeout\_ropeline\_%' OR option_name LIKE 'ropeline\_lock\_%'" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery

	wp_clear_scheduled_hook( 'ropeline_daily' );
	wp_clear_scheduled_hook( 'ropeline_weekly' );
	wp_clear_scheduled_hook( 'ropeline_network_sync' );
}

if ( is_multisite() ) {
	foreach ( get_sites(
		array(
			'fields' => 'ids',
			'number' => 0,
		)
	) as $ropeline_site ) {
		switch_to_blog( $ropeline_site );
		ropeline_uninstall_site();
		restore_current_blog();
	}
} else {
	ropeline_uninstall_site();
}

// Accounts are shared by every site in a network, so their marks go once.
delete_metadata( 'user', 0, 'ropeline_leaked_password', '', true );
delete_metadata( 'user', 0, 'ropeline_password_checked', '', true );
delete_metadata( 'user', 0, 'ropeline_not_fake', '', true );
