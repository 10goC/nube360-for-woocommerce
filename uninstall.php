<?php
/**
 * Runs when the user deletes the plugin from the WordPress admin (not on a
 * simple deactivation). Cleans up the options the plugin saved in wp_options.
 *
 * @package Nube360\WooCommerce
 */

// Exit if WordPress did not invoke this file.
if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

delete_option( 'nube360_url' );
delete_option( 'nube360_api_key' );
delete_option( 'nube360_wc_connected' );
delete_option( 'nube360_wc_last_handshake' );

// Undelivered events (log) and the sends still waiting in Action Scheduler.
global $wpdb;
$wpdb->query( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	$wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name LIKE %s", $wpdb->esc_like( 'nube360_wc_delivery_' ) . '%' )
);
if ( function_exists( 'as_unschedule_all_actions' ) && did_action( 'action_scheduler_init' ) ) {
	as_unschedule_all_actions( 'nube360_wc_send_event', null, 'nube360-for-woocommerce' );
}
