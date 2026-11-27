<?php
/**
 * Uninstall: remove data only if the site owner opted in under Freight Tracking > Settings.
 *
 * @package ExZalted_Freight_Tracking
 */

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

$consignly_settings = get_option( 'consignly_settings', array() );

if ( is_array( $consignly_settings ) && ! empty( $consignly_settings['delete_on_uninstall'] ) ) {
	global $wpdb;

	// Table names are built from the trusted $wpdb->prefix.
	foreach ( array( 'shipments', 'events', 'quotes' ) as $consignly_table ) {
		$wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i', $wpdb->prefix . 'consignly_' . $consignly_table ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.SchemaChange
	}

	delete_option( 'consignly_settings' );
	delete_option( 'consignly_db_version' );
	delete_metadata( 'user', 0, 'consignly_promo_dismissed', '', true );
}
