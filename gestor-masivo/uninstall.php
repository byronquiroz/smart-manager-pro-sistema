<?php
defined( 'WP_UNINSTALL_PLUGIN' ) || exit;
global $wpdb;
foreach ( array( 'tasks', 'details', 'queue', 'presets', 'stock_log' ) as $gmas_table ) {
	$wpdb->query( "DROP TABLE IF EXISTS {$wpdb->prefix}gmas_{$gmas_table}" ); // phpcs:ignore
}
foreach ( array( 'gmas_db_version', 'gmas_access', 'gmas_invoice', 'gmas_exports' ) as $gmas_option ) {
	delete_option( $gmas_option );
}
