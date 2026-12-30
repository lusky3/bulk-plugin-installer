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
	$dir = WP_CONTENT_DIR . '/bpi-backups';
	if ( is_dir( $dir ) ) {
		foreach ( array_diff( scandir( $dir ), array( '.', '..' ) ) as $name ) {
			if ( preg_match( '/^(.+)_(\d{10,})_([A-Za-z0-9]{6})$/', $name, $m ) ) {
				rename( "$dir/$name", "$dir/{$m[1]}_" . ( time() - 30 * DAY_IN_SECONDS ) . "_{$m[3]}" );
			}
		}
	}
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
add_action( 'wp_ajax_bpi_e2e_active', function () {
	if ( ! current_user_can( 'manage_options' ) ) {
		wp_die( 'no', 403 );
	}
	wp_cache_flush();
	wp_send_json( array( 'active' => array_values( (array) get_option( 'active_plugins', array() ) ) ) );
} );
