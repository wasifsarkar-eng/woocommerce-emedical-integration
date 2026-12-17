<?php
/**
 * Installation, schema and upgrade routines.
 *
 * @package WCEMed
 */

declare( strict_types=1 );

namespace WCEMed;

defined( 'ABSPATH' ) || exit;

/**
 * Creates and migrates plugin storage.
 */
class Install {

	public const SCHEMA_VERSION_OPTION = 'wc_emed_schema_version';
	public const SCHEMA_VERSION        = '1.0.0';
	public const SECURE_DIR            = 'wc-emed-secure';

	/**
	 * Runs on activation. Must not fatal when WooCommerce is absent.
	 */
	public static function activate(): void {
		self::install_schema();
		self::create_secure_upload_dir();
		self::ensure_salt();

		if ( false === get_option( Settings::OPTION ) ) {
			add_option( Settings::OPTION, Settings::defaults(), '', 'no' );
		}

		self::ensure_intake_page();

		update_option( 'wc_emed_version', WC_EMED_VERSION, 'no' );
		set_transient( 'wc_emed_activation_redirect', 1, 60 );
	}

	/**
	 * Runs on deactivation. Never deletes customer data.
	 */
	public static function deactivate(): void {
		if ( function_exists( 'as_unschedule_all_actions' ) ) {
			as_unschedule_all_actions( 'wc_emed_reconcile', array(), 'wc-emed' );
			as_unschedule_all_actions( 'wc_emed_cleanup_events', array(), 'wc-emed' );
		}
	}

	/**
	 * Runs on every boot; cheap no-op once the schema is current.
	 */
	public static function maybe_upgrade(): void {
		$current = (string) get_option( self::SCHEMA_VERSION_OPTION, '' );

		if ( self::SCHEMA_VERSION === $current ) {
			return;
		}

		self::install_schema();
		self::create_secure_upload_dir();
		self::ensure_salt();
	}

	/**
	 * dbDelta schema for webhook event dedupe and guest patient mapping.
	 */
	public static function install_schema(): void {
		global $wpdb;

		require_once ABSPATH . 'wp-admin/includes/upgrade.php';

		$charset = $wpdb->get_charset_collate();
		$events  = self::events_table();
		$patient = self::patients_table();

		// Deliberately no payload column: webhook bodies contain PHI and are not retained.
		$sql = "CREATE TABLE {$events} (
			id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
			event_id VARCHAR(64) NOT NULL,
			event_type VARCHAR(64) NOT NULL,
			visit_id VARCHAR(64) DEFAULT '' NOT NULL,
			order_id BIGINT UNSIGNED DEFAULT 0 NOT NULL,
			received_at DATETIME NOT NULL,
			processed_at DATETIME DEFAULT NULL,
			status VARCHAR(20) DEFAULT 'received' NOT NULL,
			message VARCHAR(255) DEFAULT '' NOT NULL,
			PRIMARY KEY  (id),
			UNIQUE KEY event_id (event_id),
			KEY visit_id (visit_id),
			KEY order_id (order_id),
			KEY received_at (received_at),
			KEY status (status)
		) {$charset};";

		dbDelta( $sql );

		$sql = "CREATE TABLE {$patient} (
			id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
			email_hash CHAR(64) NOT NULL,
			patient_id VARCHAR(64) NOT NULL,
			created_at DATETIME NOT NULL,
			PRIMARY KEY  (id),
			UNIQUE KEY email_hash (email_hash),
			KEY patient_id (patient_id)
		) {$charset};";

		dbDelta( $sql );

		update_option( self::SCHEMA_VERSION_OPTION, self::SCHEMA_VERSION, 'no' );
	}

	/**
	 * Webhook event table name.
	 */
	public static function events_table(): string {
		global $wpdb;
		return $wpdb->prefix . 'wc_emed_events';
	}

	/**
	 * Guest patient mapping table name.
	 */
	public static function patients_table(): string {
		global $wpdb;
		return $wpdb->prefix . 'wc_emed_patients';
	}

	/**
	 * Create the medical intake page once, and remember its id.
	 *
	 * The page is a normal WordPress page holding the plugin shortcode, so it
	 * works with any theme and can be moved, renamed or replaced freely.
	 */
	public static function ensure_intake_page(): int {
		$stored   = get_option( Settings::OPTION, array() );
		$stored   = is_array( $stored ) ? $stored : array();
		$existing = isset( $stored['intake_page_id'] ) ? (int) $stored['intake_page_id'] : 0;

		if ( $existing > 0 && 'page' === get_post_type( $existing ) && 'trash' !== get_post_status( $existing ) ) {
			return $existing;
		}

		$shortcode = '[' . Intake::SHORTCODE . ']';

		$page_id = wp_insert_post(
			array(
				'post_title'     => __( 'Medical Information', 'woocommerce-emedical-integration' ),
				'post_name'      => 'medical-information',
				'post_content'   => $shortcode,
				'post_status'    => 'publish',
				'post_type'      => 'page',
				'comment_status' => 'closed',
				'ping_status'    => 'closed',
			),
			true
		);

		if ( is_wp_error( $page_id ) || ! $page_id ) {
			return 0;
		}

		$stored['intake_page_id'] = (int) $page_id;
		update_option( Settings::OPTION, $stored, 'no' );

		return (int) $page_id;
	}

	/**
	 * Site-specific salt used for hashing guest emails. Never leaves the DB.
	 */
	public static function ensure_salt(): string {
		$salt = get_option( 'wc_emed_hash_salt', '' );

		if ( ! is_string( $salt ) || '' === $salt ) {
			$salt = wp_generate_password( 64, true, true );
			update_option( 'wc_emed_hash_salt', $salt, 'no' );
		}

		return $salt;
	}

	/**
	 * Absolute path to the protected upload directory, creating it if needed.
	 *
	 * @return string Empty string when the directory could not be secured.
	 */
	public static function create_secure_upload_dir(): string {
		$uploads = wp_get_upload_dir();

		if ( ! empty( $uploads['error'] ) ) {
			return '';
		}

		$dir = trailingslashit( $uploads['basedir'] ) . self::SECURE_DIR;

		if ( ! is_dir( $dir ) && ! wp_mkdir_p( $dir ) ) {
			return '';
		}

		$guards = array(
			'.htaccess'  => "# WooCommerce eMedical Health Integration\n"
				. "<IfModule mod_authz_core.c>\n\tRequire all denied\n</IfModule>\n"
				. "<IfModule !mod_authz_core.c>\n\tOrder deny,allow\n\tDeny from all\n</IfModule>\n",
			'web.config' => "<?xml version=\"1.0\" encoding=\"UTF-8\"?>\n<configuration>\n\t<system.webServer>\n\t\t<authorization>\n\t\t\t<deny users=\"*\" />\n\t\t</authorization>\n\t</system.webServer>\n</configuration>\n",
			'index.php'  => "<?php\n// Silence is golden.\n",
		);

		foreach ( $guards as $file => $contents ) {
			$path = $dir . '/' . $file;
			if ( ! file_exists( $path ) ) {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
				@file_put_contents( $path, $contents );
			}
		}

		return $dir;
	}
}
