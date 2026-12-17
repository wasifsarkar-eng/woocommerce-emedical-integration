<?php
/**
 * Order meta key registry and small helpers.
 *
 * All access goes through the WooCommerce CRUD API so the plugin works
 * identically with HPOS and with legacy post storage.
 *
 * @package WCEMed
 */

declare( strict_types=1 );

namespace WCEMed;

use WC_Order;

defined( 'ABSPATH' ) || exit;

/**
 * Order_Meta.
 */
class Order_Meta {

	/* Core integration state. */
	public const VISIT_ID        = '_emed_visit_id';
	public const PATIENT_ID      = '_emed_patient_id';
	public const SYNC_STATUS     = '_emed_sync_status';
	public const SYNC_DATE       = '_emed_sync_date';
	public const LAST_API_STATUS = '_emed_last_api_status';
	public const LAST_STATUS     = '_emed_last_status';
	public const LAST_MODIFIED   = '_emed_last_modified';

	/* Detail mirrored from eMedical. */
	public const MODE           = '_emed_mode';
	public const VISIT_TYPE     = '_emed_visit_type';
	public const PRESCRIBER     = '_emed_prescriber';
	public const PHARMACY       = '_emed_pharmacy';
	public const SCRIPT_STATUS  = '_emed_script_status';
	public const SCRIPT_NUMBER  = '_emed_script_number';
	public const SHIP_STATUS    = '_emed_ship_status';
	public const TRACKING       = '_emed_tracking_number';
	public const SHIP_DATE      = '_emed_ship_date';
	public const SHIPMENT_TYPE  = '_emed_shipment_type';
	public const SCRIPTS        = '_emed_scripts';
	public const HELD           = '_emed_prescription_held';

	/* Operational. */
	public const ATTEMPTS      = '_emed_attempts';
	public const LAST_ERROR    = '_emed_last_error';
	public const LAST_RESULT   = '_emed_last_result';
	public const LAST_WEBHOOK  = '_emed_last_webhook';
	public const STATE_HISTORY = '_emed_state_history';
	public const SUBMITTED_AT  = '_emed_submitted_at';

	/* Intake. */
	public const INTAKE          = '_emed_intake';
	public const INTAKE_COMPLETE = '_emed_intake_complete';
	public const INTAKE_TOKEN    = '_emed_intake_token';
	public const INTAKE_DATE     = '_emed_intake_date';

	/* Sync states. */
	public const STATE_AWAITING_INTAKE = 'awaiting_intake';
	public const STATE_QUEUED          = 'queued';
	public const STATE_SENDING         = 'sending';
	public const STATE_SENT            = 'sent';
	public const STATE_RETRYING        = 'retrying';
	public const STATE_FAILED          = 'failed';
	public const STATE_CANCELLED       = 'cancelled';
	public const STATE_NEEDS_RECON     = 'needs_reconciliation';

	/**
	 * Human labels for sync states.
	 *
	 * @return array<string,string>
	 */
	public static function state_labels(): array {
		return array(
			''                       => __( 'Not sent', 'woocommerce-emedical-integration' ),
			self::STATE_AWAITING_INTAKE => __( 'Awaiting medical intake', 'woocommerce-emedical-integration' ),
			self::STATE_QUEUED       => __( 'Queued', 'woocommerce-emedical-integration' ),
			self::STATE_SENDING      => __( 'Sending', 'woocommerce-emedical-integration' ),
			self::STATE_SENT         => __( 'Sent', 'woocommerce-emedical-integration' ),
			self::STATE_RETRYING     => __( 'Retrying', 'woocommerce-emedical-integration' ),
			self::STATE_FAILED       => __( 'Failed', 'woocommerce-emedical-integration' ),
			self::STATE_CANCELLED    => __( 'Cancelled', 'woocommerce-emedical-integration' ),
			self::STATE_NEEDS_RECON  => __( 'Needs reconciliation', 'woocommerce-emedical-integration' ),
		);
	}

	/**
	 * Label for a state key.
	 *
	 * @param string $state State.
	 */
	public static function state_label( string $state ): string {
		$labels = self::state_labels();
		return $labels[ $state ] ?? $state;
	}

	/**
	 * Current sync state of an order.
	 *
	 * @param WC_Order $order Order.
	 */
	public static function state( WC_Order $order ): string {
		return (string) $order->get_meta( self::SYNC_STATUS, true );
	}

	/**
	 * Stored VisitId (or external OrderId), as a string. Empty when unsent.
	 *
	 * @param WC_Order $order Order.
	 */
	public static function visit_id( WC_Order $order ): string {
		return trim( (string) $order->get_meta( self::VISIT_ID, true ) );
	}

	/**
	 * Record a state transition, capping the history to the last 20 entries.
	 *
	 * Contains no PHI: state, timestamp and an optional short code only.
	 *
	 * @param WC_Order $order Order.
	 * @param string   $state New state.
	 * @param string   $note  Short machine-ish note (error code, event type).
	 */
	public static function set_state( WC_Order $order, string $state, string $note = '' ): void {
		$order->update_meta_data( self::SYNC_STATUS, $state );
		$order->update_meta_data( self::SYNC_DATE, current_time( 'mysql', true ) );

		$history = $order->get_meta( self::STATE_HISTORY, true );
		$history = is_array( $history ) ? $history : array();

		$history[] = array(
			'state' => $state,
			'note'  => Redactor::message( $note, 120 ),
			'at'    => current_time( 'mysql', true ),
		);

		if ( count( $history ) > 20 ) {
			$history = array_slice( $history, -20 );
		}

		$order->update_meta_data( self::STATE_HISTORY, $history );
	}
}
