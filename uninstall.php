<?php
/**
 * Runs when the plugin is deleted from the Plugins screen (not when it is only deactivated).
 * Removes the groups, the prices set on products and variations, and the group assigned to each user.
 *
 * Nothing is removed if the Pro version is still installed: the free and the Pro version share the same data.
 */

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

/**
 * True when the Pro version is installed, even if it is not active.
 */
function acwpg_lite_uninstall_pro_is_installed() {
	if ( ! function_exists( 'get_plugins' ) ) {
		require_once ABSPATH . 'wp-admin/includes/plugin.php';
	}

	foreach ( get_plugins() as $plugin ) {
		if ( isset( $plugin['TextDomain'] ) && 'prezzi-grossisti' === $plugin['TextDomain'] ) {
			return true;
		}
	}
	return false;
}

/**
 * Removes the data of the current site.
 */
function acwpg_lite_uninstall_site() {
	global $wpdb;

	// Options (groups).
	$wpdb->query( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$wpdb->prepare(
			"DELETE FROM {$wpdb->options} WHERE option_name LIKE %s",
			$wpdb->esc_like( 'acwpg_' ) . '%'
		)
	);

	// Prices and extra discounts on products and variations.
	$wpdb->query( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$wpdb->prepare(
			"DELETE FROM {$wpdb->postmeta} WHERE meta_key LIKE %s",
			$wpdb->esc_like( '_acwpg_' ) . '%'
		)
	);

	// The group of each user.
	$wpdb->query( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$wpdb->prepare(
			"DELETE FROM {$wpdb->usermeta} WHERE meta_key LIKE %s",
			$wpdb->esc_like( '_acwpg_' ) . '%'
		)
	);

	wp_cache_flush();
}

if ( ! acwpg_lite_uninstall_pro_is_installed() ) {
	if ( is_multisite() ) {
		foreach ( get_sites( array( 'fields' => 'ids', 'number' => 0 ) ) as $acwpg_site_id ) {
			switch_to_blog( $acwpg_site_id );
			acwpg_lite_uninstall_site();
			restore_current_blog();
		}
	} else {
		acwpg_lite_uninstall_site();
	}
}
