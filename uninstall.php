<?php
/**
 * Removes everything the Emailit plugin stored when it's deleted.
 *
 * The webhook it created in Emailit is deleted too, when the API key is still available.
 *
 * @package Emailit
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

/**
 * Whether Emailit for WooCommerce is installed, so the 1.x store data it imports must stay.
 *
 * @return bool
 */
function emailit_uninstall_keeps_store_data() {
	return defined( 'EMAILIT_WOOCOMMERCE_VERSION' ) || file_exists( WP_PLUGIN_DIR . '/emailit-for-woocommerce/emailit-for-woocommerce.php' );
}

/**
 * Remove the plugin's data from the current site.
 *
 * @return void
 */
function emailit_uninstall_site() {
	global $wpdb;

	$webhook = get_option( 'emailit_webhook' );
	if ( is_array( $webhook ) && ! empty( $webhook['id'] ) ) {
		if ( ! class_exists( '\Emailit\WordPress\Settings' ) ) {
			require_once __DIR__ . '/includes/class-settings.php';
		}
		$key = \Emailit\WordPress\Settings::api_key();
		if ( '' !== $key ) {
			wp_remote_request(
				\Emailit\WordPress\Settings::api_base() . 'webhooks/' . rawurlencode( (string) $webhook['id'] ),
				array(
					'method'  => 'DELETE',
					'timeout' => 10,
					'headers' => array( 'Authorization' => 'Bearer ' . $key ),
				)
			);
		}
	}

	// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange -- Dropping the plugin's own tables.
	$wpdb->query( "DROP TABLE IF EXISTS {$wpdb->prefix}emailit_emails" );
	$wpdb->query( "DROP TABLE IF EXISTS {$wpdb->prefix}emailit_jobs" );
	// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange

	foreach ( array( 'emailit_settings', 'emailit_throttle', 'emailit_db_version', 'emailit_queue_lock', 'emailit_account', 'emailit_webhook', 'emailit_integrations', 'emailit_commerce', 'emailit_seen_forms', 'emailit_wc_products', 'emailit_wc_import', 'emailit_activated' ) as $option ) {
		delete_option( $option );
	}
	delete_transient( 'emailit_audiences' );
	delete_transient( 'emailit_coupons' );
	wp_clear_scheduled_hook( 'emailit_wc_coupons_sync' );
	// Left by the 1.x WooCommerce store sync: newsletter consent, coupon links and back in stock counters.
	// Emailit for WooCommerce imports them when it's activated, so they stay while it's installed.
	// WooCommerce coupons 1.x created always stay, so sent codes keep working.
	if ( ! emailit_uninstall_keeps_store_data() ) {
		delete_option( 'emailit_wc_coupons' );
		delete_metadata( 'user', 0, 'emailit_marketing', '', true );
		delete_metadata( 'user', 0, 'emailit_marketing_at', '', true );
		delete_metadata( 'post', 0, '_emailit_bis_waiting', '', true );
	}
	delete_transient( 'emailit_webhook_seen' );
	wp_clear_scheduled_hook( 'emailit_process_queue' );
	wp_clear_scheduled_hook( 'emailit_cleanup' );

	// Stored attachments: uploads/emailit, and uploads/emailit-queue from version 2.0 and older.
	$uploads = wp_upload_dir( null, false );
	if ( empty( $uploads['error'] ) ) {
		foreach ( array( 'emailit', 'emailit-queue' ) as $folder ) {
			$dir = trailingslashit( $uploads['basedir'] ) . $folder;
			if ( ! is_dir( $dir ) ) {
				continue;
			}
			foreach ( (array) scandir( $dir ) as $file ) {
				if ( is_file( $dir . '/' . $file ) ) {
					wp_delete_file( $dir . '/' . $file );
				}
			}
			rmdir( $dir ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Empty folder the plugin created.
		}
	}
}

if ( is_multisite() ) {
	foreach ( get_sites(
		array(
			'fields' => 'ids',
			'number' => 0,
		)
	) as $emailit_site_id ) {
		switch_to_blog( $emailit_site_id );
		emailit_uninstall_site();
		restore_current_blog();
	}
} else {
	emailit_uninstall_site();
}
