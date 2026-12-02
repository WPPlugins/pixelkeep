<?php
/**
 * Removes plugin data on uninstall, only when the site asked for that.
 *
 * Images and backup files are never deleted here.
 *
 * @package PixelKeep
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

/**
 * Removes the current site's plugin data if "Delete data on uninstall" is on.
 *
 * @return void
 */
function pixelkeep_uninstall_site() {
	global $wpdb;

	$settings = get_option( 'pixelkeep_settings' );
	$network  = is_multisite() ? get_site_option( 'pixelkeep_network_settings' ) : false;
	if ( get_option( 'pixelkeep_site_override' ) || ! is_array( $network ) ) {
		$wants_delete = is_array( $settings ) && ! empty( $settings['delete_on_uninstall'] );
	} else {
		$wants_delete = ! empty( $network['delete_on_uninstall'] );
	}
	if ( ! $wants_delete ) {
		return;
	}

	// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table names come from $wpdb->prefix; schema changes cannot use placeholders.
	$wpdb->query( "DROP TABLE IF EXISTS {$wpdb->prefix}pixelkeep_items" );
	$wpdb->query( "DROP TABLE IF EXISTS {$wpdb->prefix}pixelkeep_log" );
	$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name LIKE %s", $wpdb->esc_like( 'pixelkeep_' ) . '%' ) );
	$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name LIKE %s", $wpdb->esc_like( '_transient_pixelkeep_' ) . '%' ) );
	$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name LIKE %s", $wpdb->esc_like( '_transient_timeout_pixelkeep_' ) . '%' ) );
	$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->postmeta} WHERE meta_key LIKE %s", $wpdb->esc_like( '_pixelkeep' ) . '%' ) );
	// phpcs:enable

	wp_cache_flush();
}

if ( is_multisite() ) {
	foreach ( get_sites( array( 'fields' => 'ids' ) ) as $pixelkeep_site_id ) {
		switch_to_blog( $pixelkeep_site_id );
		pixelkeep_uninstall_site();
		restore_current_blog();
	}
	$pixelkeep_network = get_site_option( 'pixelkeep_network_settings' );
	if ( is_array( $pixelkeep_network ) && ! empty( $pixelkeep_network['delete_on_uninstall'] ) ) {
		delete_site_option( 'pixelkeep_network_settings' );
	}
} else {
	pixelkeep_uninstall_site();
}
