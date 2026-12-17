<?php
/**
 * Stable eMedical PatientId minting and persistence.
 *
 * A registered customer keeps one PatientId for life; a guest keeps one per
 * email address (hashed with a site salt, so the email itself is not stored in
 * the mapping table).
 *
 * @package WCEMed
 */

declare( strict_types=1 );

namespace WCEMed;

use WC_Order;

defined( 'ABSPATH' ) || exit;

/**
 * Patient.
 */
class Patient {

	public const USER_META  = '_wc_emed_patient_id';
	public const ORDER_META = '_emed_patient_id';
	public const PREFIX     = 'EMED-WP-';

	/**
	 * Resolve — and persist — the PatientId for an order.
	 *
	 * Deliberately never derived from the numeric WordPress user id.
	 *
	 * @param WC_Order $order Order.
	 */
	public function get_for_order( WC_Order $order ): string {
		$existing = (string) $order->get_meta( self::ORDER_META, true );

		if ( '' !== $existing ) {
			return $this->filter( $existing, $order );
		}

		$user_id = (int) $order->get_customer_id();

		$patient_id = $user_id > 0
			? $this->get_for_user( $user_id )
			: $this->get_for_guest( $order );

		$order->update_meta_data( self::ORDER_META, $patient_id );

		return $this->filter( $patient_id, $order );
	}

	/**
	 * PatientId for a registered user, minting and storing one on first use.
	 *
	 * @param int $user_id WordPress user id.
	 */
	public function get_for_user( int $user_id ): string {
		if ( $user_id <= 0 ) {
			return $this->mint();
		}

		$stored = get_user_meta( $user_id, self::USER_META, true );

		if ( is_string( $stored ) && '' !== $stored ) {
			return $stored;
		}

		$patient_id = $this->mint();
		add_user_meta( $user_id, self::USER_META, $patient_id, true );

		// add_user_meta with $unique = true loses a race; re-read to be certain.
		$stored = get_user_meta( $user_id, self::USER_META, true );

		return ( is_string( $stored ) && '' !== $stored ) ? $stored : $patient_id;
	}

	/**
	 * PatientId for a guest, keyed on a salted hash of the billing email.
	 *
	 * @param WC_Order $order Order.
	 */
	private function get_for_guest( WC_Order $order ): string {
		global $wpdb;

		$email = strtolower( trim( (string) $order->get_billing_email() ) );

		if ( '' === $email || ! is_email( $email ) ) {
			return $this->mint();
		}

		$hash  = $this->hash_email( $email );
		$table = Install::patients_table();

		// Custom SQL against a plugin-owned table only; never a WooCommerce order table.
		// phpcs:disable WordPress.DB.DirectDatabaseQuery
		$existing = $wpdb->get_var( $wpdb->prepare( "SELECT patient_id FROM {$table} WHERE email_hash = %s LIMIT 1", $hash ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared

		if ( is_string( $existing ) && '' !== $existing ) {
			return $existing;
		}

		$patient_id = $this->mint();

		$wpdb->query(
			$wpdb->prepare(
				"INSERT IGNORE INTO {$table} (email_hash, patient_id, created_at) VALUES (%s, %s, %s)", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				$hash,
				$patient_id,
				current_time( 'mysql', true )
			)
		);

		// A concurrent insert may have won; the stored value is authoritative.
		$stored = $wpdb->get_var( $wpdb->prepare( "SELECT patient_id FROM {$table} WHERE email_hash = %s LIMIT 1", $hash ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		// phpcs:enable WordPress.DB.DirectDatabaseQuery

		return ( is_string( $stored ) && '' !== $stored ) ? $stored : $patient_id;
	}

	/**
	 * Salted SHA-256 of an email address.
	 *
	 * @param string $email Lowercased email.
	 */
	public function hash_email( string $email ): string {
		return hash( 'sha256', Install::ensure_salt() . '|' . $email );
	}

	/**
	 * Generate a new identifier, e.g. EMED-WP-3f0a....
	 */
	public function mint(): string {
		return self::PREFIX . wp_generate_uuid4();
	}

	/**
	 * Allow sites to substitute their own identifier scheme.
	 *
	 * @param string   $patient_id Resolved id.
	 * @param WC_Order $order      Order.
	 */
	private function filter( string $patient_id, WC_Order $order ): string {
		/**
		 * Filter the PatientId sent to eMedical for an order.
		 *
		 * @param string   $patient_id Resolved identifier.
		 * @param WC_Order $order      Order.
		 */
		$filtered = (string) apply_filters( 'wc_emed_patient_id', $patient_id, $order );

		return '' !== trim( $filtered ) ? trim( $filtered ) : $patient_id;
	}
}
