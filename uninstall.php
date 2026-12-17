<?php
/**
 * Uninstall routine.
 *
 * Data is preserved by default. Everything is removed only when an
 * administrator explicitly enabled "Remove all plugin data on uninstall" in
 * WooCommerce → eMedical → Data & privacy.
 *
 * WooCommerce orders themselves are never deleted or modified beyond removing
 * this plugin's own meta keys.
 *
 * @package WCEMed
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

/**
 * Remove the plugin's data for the current site.
 */
function wc_emed_uninstall_site() {
	global $wpdb;

	$settings = get_option( 'wc_emed_settings', array() );
	$settings = is_array( $settings ) ? $settings : array();

	if ( ! isset( $settings['uninstall_remove_data'] ) || 'yes' !== $settings['uninstall_remove_data'] ) {
		return;
	}

	// 1. Order meta, in bounded pages so a large store cannot exhaust memory.
	if ( function_exists( 'wc_get_orders' ) ) {
		$meta_keys = array(
			'_emed_visit_id',
			'_emed_patient_id',
			'_emed_sync_status',
			'_emed_sync_date',
			'_emed_last_api_status',
			'_emed_last_status',
			'_emed_last_modified',
			'_emed_mode',
			'_emed_visit_type',
			'_emed_prescriber',
			'_emed_pharmacy',
			'_emed_script_status',
			'_emed_script_number',
			'_emed_ship_status',
			'_emed_tracking_number',
			'_emed_ship_date',
			'_emed_shipment_type',
			'_emed_scripts',
			'_emed_prescription_held',
			'_emed_attempts',
			'_emed_last_error',
			'_emed_last_result',
			'_emed_last_webhook',
			'_emed_state_history',
			'_emed_submitted_at',
			'_emed_intake',
			'_emed_intake_complete',
			'_emed_intake_token',
			'_emed_intake_date',
			'_emed_shipped_notified',
		);

		$page      = 1;
		$max_pages = 500; // Hard stop: 100 orders per page.

		do {
			$orders = wc_get_orders(
				array(
					'limit'      => 100,
					'page'       => $page,
					'status'     => 'any',
					'type'       => 'shop_order',
					'return'     => 'objects',
					'meta_query' => array( // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query
						array(
							'key'     => '_emed_patient_id',
							'compare' => 'EXISTS',
						),
					),
				)
			);

			if ( ! is_array( $orders ) || array() === $orders ) {
				break;
			}

			foreach ( $orders as $order ) {
				if ( ! is_a( $order, 'WC_Order' ) ) {
					continue;
				}

				foreach ( $meta_keys as $key ) {
					$order->delete_meta_data( $key );
				}

				$order->save();
			}

			++$page;
		} while ( $page <= $max_pages );
	}

	// 2. User meta.
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery
	$wpdb->delete( $wpdb->usermeta, array( 'meta_key' => '_wc_emed_patient_id' ), array( '%s' ) ); // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key

	// 3. Product meta.
	// phpcs:disable WordPress.DB.DirectDatabaseQuery
	$wpdb->query( "DELETE FROM {$wpdb->postmeta} WHERE meta_key LIKE '\_wc\_emed\_%'" );

	// 4. Plugin tables.
	$wpdb->query( "DROP TABLE IF EXISTS {$wpdb->prefix}wc_emed_events" );
	$wpdb->query( "DROP TABLE IF EXISTS {$wpdb->prefix}wc_emed_patients" );

	// 5. Options, locks and transients.
	$wpdb->query( "DELETE FROM {$wpdb->options} WHERE option_name LIKE 'wc\_emed\_%'" );
	$wpdb->query( "DELETE FROM {$wpdb->options} WHERE option_name LIKE '\_transient\_wc\_emed\_%' OR option_name LIKE '\_transient\_timeout\_wc\_emed\_%'" );
	// phpcs:enable WordPress.DB.DirectDatabaseQuery

	// 6. Protected uploads.
	$uploads = wp_get_upload_dir();

	if ( empty( $uploads['error'] ) ) {
		wc_emed_uninstall_rmdir( trailingslashit( $uploads['basedir'] ) . 'wc-emed-secure' );
	}
}

/**
 * Recursively remove a directory that belongs to this plugin.
 *
 * @param string $dir Absolute path.
 */
function wc_emed_uninstall_rmdir( $dir ) {
	if ( ! is_string( $dir ) || '' === $dir || ! is_dir( $dir ) ) {
		return;
	}

	// Refuse to touch anything outside the uploads directory.
	$uploads = wp_get_upload_dir();

	if ( empty( $uploads['basedir'] ) || 0 !== strpos( $dir, (string) $uploads['basedir'] ) ) {
		return;
	}

	$entries = scandir( $dir );

	if ( ! is_array( $entries ) ) {
		return;
	}

	foreach ( $entries as $entry ) {
		if ( '.' === $entry || '..' === $entry ) {
			continue;
		}

		$path = $dir . '/' . $entry;

		if ( is_dir( $path ) ) {
			wc_emed_uninstall_rmdir( $path );
			continue;
		}

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_unlink
		@unlink( $path );
	}

	// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir
	@rmdir( $dir );
}

if ( is_multisite() ) {
	$wc_emed_sites = get_sites( array( 'number' => 1000 ) );

	foreach ( $wc_emed_sites as $wc_emed_site ) {
		switch_to_blog( (int) $wc_emed_site->blog_id );
		wc_emed_uninstall_site();
		restore_current_blog();
	}
} else {
	wc_emed_uninstall_site();
}
