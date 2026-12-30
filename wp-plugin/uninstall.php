<?php
/**
 * Uninstall cleanup for Ads Tracking Toolkit.
 *
 * Removes plugin options and the custom event log table.
 *
 * @package AdsTrackingToolkit
 */

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

global $wpdb;

delete_option( 'att_settings' );
delete_option( 'att_db_version' );

$att_table = $wpdb->prefix . 'att_event_log';
$wpdb->query( "DROP TABLE IF EXISTS {$att_table}" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
