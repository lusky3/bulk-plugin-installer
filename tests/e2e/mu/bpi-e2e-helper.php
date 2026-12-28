<?php
/**
 * E2E-only helper: expires batch manifests, runs the cleanup cron and lists backups.
 */
add_action( 'wp_ajax_bpi_e2e_expire', function () {
	if ( ! current_user_can( 'manage_options' ) ) {
		wp_die( 'no', 403 );
	}
	global $wpdb;
	$wpdb->query( "UPDATE {$wpdb->options} SET option_value='1' WHERE option_name LIKE '\\_transient\\_timeout\\_bpi\\_batch\\_%'" );
	wp_cache_flush();
	do_action( 'bpi_cleanup_expired_backups' );
	wp_send_json( array( 'ok' => true ) );
} );
add_action( 'wp_ajax_bpi_e2e_backups', function () {
	if ( ! current_user_can( 'manage_options' ) ) {
		wp_die( 'no', 403 );
	}
	$dir = WP_CONTENT_DIR . '/bpi-backups';
	wp_send_json( array( 'backups' => is_dir( $dir ) ? array_values( array_diff( scandir( $dir ), array( '.', '..' ) ) ) : array() ) );
} );
