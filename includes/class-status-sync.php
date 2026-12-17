<?php
/**
 * Applies eMedical visit, script and prescription data to WooCommerce orders.
 *
 * Core WooCommerce order statuses are only ever changed when an administrator
 * has explicitly configured a mapping. Defaults change nothing.
 *
 * @package WCEMed
 */

declare( strict_types=1 );

namespace WCEMed;

use WC_Order;

defined( 'ABSPATH' ) || exit;

/**
 * Status_Sync.
 */
class Status_Sync {

	/**
	 * Visit statuses documented by eMedical, used to seed the mapping UI.
	 *
	 * Runtime values are not restricted to this list.
	 *
	 * @return string[]
	 */
	public static function known_statuses(): array {
		return array(
			'Received',
			'Missing Forms',
			'Needs Clarification',
			'Pending Consultation',
			'Approved by Prescriber',
			'Approved OTC',
			'Approved Refills',
			'Externally Prescribed',
			'Rejected',
			'Cancelled',
			'RTS Refill Too Soon',
		);
	}

	/**
	 * Settings.
	 *
	 * @var Settings
	 */
	private $settings;

	/**
	 * Event store.
	 *
	 * @var Webhook_Store
	 */
	private $events;

	/**
	 * Order lookup.
	 *
	 * @var Order_Lookup
	 */
	private $lookup;

	/**
	 * Logger.
	 *
	 * @var Logger
	 */
	private $logger;

	/**
	 * Constructor.
	 *
	 * @param Settings      $settings Settings.
	 * @param Webhook_Store $events   Event store.
	 * @param Order_Lookup  $lookup   Order lookup.
	 * @param Logger        $logger   Logger.
	 */
	public function __construct( Settings $settings, Webhook_Store $events, Order_Lookup $lookup, Logger $logger ) {
		$this->settings = $settings;
		$this->events   = $events;
		$this->lookup   = $lookup;
		$this->logger   = $logger;
	}

	/**
	 * Process one queued webhook event.
	 *
	 * @param int $row_id Event row id.
	 */
	public function process_stored_event( int $row_id ): void {
		$row = $this->events->get( $row_id );

		if ( null === $row ) {
			return;
		}

		if ( Webhook_Store::STATUS_RECEIVED !== (string) $row['status'] ) {
			// Already handled (a retried Action Scheduler run).
			return;
		}

		$envelope = $this->events->get_payload( $row_id );

		if ( null === $envelope ) {
			$this->events->mark( $row_id, Webhook_Store::STATUS_ERROR, 0, 'payload expired before processing' );
			$this->logger->warning( sprintf( 'Webhook event %d could not be processed: the payload transient expired.', $row_id ) );
			return;
		}

		$visit_id = (string) $row['visit_id'];
		$type     = (string) $row['event_type'];

		if ( '' === $visit_id ) {
			$this->events->mark( $row_id, Webhook_Store::STATUS_IGNORED, 0, 'no visit id in envelope' );
			$this->events->forget_payload( $row_id );
			return;
		}

		$order = $this->lookup->by_visit_id( $visit_id );

		if ( ! $order instanceof WC_Order ) {
			// Common and harmless: clinic-wide pharmacy.* events cover scripts
			// that did not originate from this store.
			$this->events->mark( $row_id, Webhook_Store::STATUS_ORPHAN, 0, 'no matching WooCommerce order' );
			$this->events->forget_payload( $row_id );
			$this->logger->debug( sprintf( 'Webhook %s for visit %s has no matching order.', $type, $visit_id ) );
			return;
		}

		$this->apply_event( $order, $envelope, $type );

		$this->events->mark( $row_id, Webhook_Store::STATUS_PROCESSED, $order->get_id(), $type );
		$this->events->forget_payload( $row_id );
	}

	/**
	 * Apply a decoded webhook envelope to an order.
	 *
	 * @param WC_Order            $order    Order.
	 * @param array<string,mixed> $envelope Envelope.
	 * @param string              $type     Event type.
	 */
	public function apply_event( WC_Order $order, array $envelope, string $type ): void {
		$data   = isset( $envelope['data'] ) && is_array( $envelope['data'] ) ? $envelope['data'] : array();
		$change = isset( $envelope['change'] ) && is_array( $envelope['change'] ) ? $envelope['change'] : array();

		$order->update_meta_data( Order_Meta::LAST_WEBHOOK, current_time( 'mysql', true ) );

		// Event-specific notes first, so the note reflects the transition even
		// when the visit payload has already been applied by an earlier event.
		switch ( $type ) {
			case 'moct.visit.status_changed':
				$previous = isset( $change['previous_status'] ) ? (string) $change['previous_status'] : '';
				$next     = isset( $change['new_status'] ) ? (string) $change['new_status'] : '';

				if ( '' !== $next ) {
					$order->add_order_note(
						sprintf(
							/* translators: 1: previous status, 2: new status. */
							__( 'eMedical consultation status changed: %1$s → %2$s', 'woocommerce-emedical-integration' ),
							'' !== $previous ? $previous : __( 'unknown', 'woocommerce-emedical-integration' ),
							$next
						)
					);
				}
				break;

			case 'moct.script.tracking_added':
			case 'pharmacy.script.tracking_added':
				$order->add_order_note( __( 'eMedical tracking number received.', 'woocommerce-emedical-integration' ) );
				break;

			case 'moct.prescription.signed':
				$order->add_order_note( __( 'eMedical prescription signed and available.', 'woocommerce-emedical-integration' ) );
				break;

			case 'moct.prescription.held':
				$order->update_meta_data( Order_Meta::HELD, 'yes' );
				$order->add_order_note( __( 'eMedical prescription placed on hold by a clinical review rule.', 'woocommerce-emedical-integration' ) );
				break;

			case 'moct.prescription.released':
				$order->update_meta_data( Order_Meta::HELD, 'no' );
				$order->add_order_note( __( 'eMedical prescription hold released.', 'woocommerce-emedical-integration' ) );
				break;

			case 'moct.visit.created':
				$order->add_order_note( __( 'eMedical confirmed the consultation was registered.', 'woocommerce-emedical-integration' ) );
				break;

			default:
				// Unknown or script-status events: no note beyond what the visit
				// data application below produces.
				break;
		}

		$order->save();

		if ( array() !== $data ) {
			$this->apply_visit_data( $order, $data, $type );
			return;
		}

		// Some pharmacy.* events describe a script without a full visit object.
		if ( array() !== $change ) {
			$this->apply_script_change( $order, $change );
		}
	}

	/**
	 * Apply a visit object (from a webhook or a GET) to an order.
	 *
	 * Every field is treated as optional — eMedical does not guarantee any of
	 * them are present.
	 *
	 * @param WC_Order            $order  Order.
	 * @param array<string,mixed> $data   Visit object.
	 * @param string              $source What produced this data, for logging.
	 */
	public function apply_visit_data( WC_Order $order, array $data, string $source = '' ): void {
		$incoming_modified = isset( $data['LastModified'] ) && is_scalar( $data['LastModified'] ) ? (string) $data['LastModified'] : '';
		$stored_modified   = (string) $order->get_meta( Order_Meta::LAST_MODIFIED, true );

		// Deliveries are not ordered. Never let an older snapshot overwrite a newer one.
		if ( '' !== $incoming_modified && '' !== $stored_modified ) {
			$incoming_ts = strtotime( $incoming_modified );
			$stored_ts   = strtotime( $stored_modified );

			if ( false !== $incoming_ts && false !== $stored_ts && $incoming_ts < $stored_ts ) {
				$this->logger->debug(
					sprintf( 'Order #%d: ignoring out-of-order eMedical snapshot (%s < %s).', $order->get_id(), $incoming_modified, $stored_modified )
				);
				return;
			}
		}

		$previous_status = (string) $order->get_meta( Order_Meta::LAST_STATUS, true );
		$new_status      = isset( $data['Status'] ) && is_scalar( $data['Status'] ) ? (string) $data['Status'] : '';

		$this->set_if_present( $order, Order_Meta::LAST_STATUS, $data, 'Status' );
		$this->set_if_present( $order, Order_Meta::VISIT_TYPE, $data, 'VisitType' );
		$this->set_if_present( $order, Order_Meta::PHARMACY, $data, 'Pharmacy' );
		$this->set_if_present( $order, Order_Meta::SHIP_STATUS, $data, 'ShipStatus' );
		$this->set_if_present( $order, Order_Meta::TRACKING, $data, 'TrackingNumber' );
		$this->set_if_present( $order, Order_Meta::SHIP_DATE, $data, 'ShipDate' );
		$this->set_if_present( $order, Order_Meta::SHIPMENT_TYPE, $data, 'ShipmentType' );

		// Prescriber is a string on GET /moct/visit and an object on
		// /moct/visit/:id/prescriptions. Normalise both.
		if ( isset( $data['Prescriber'] ) ) {
			$prescriber = $data['Prescriber'];

			if ( is_array( $prescriber ) ) {
				$prescriber = isset( $prescriber['Name'] ) && is_scalar( $prescriber['Name'] ) ? (string) $prescriber['Name'] : '';
			}

			if ( is_scalar( $prescriber ) && '' !== (string) $prescriber ) {
				$order->update_meta_data( Order_Meta::PRESCRIBER, (string) $prescriber );
			}
		}

		if ( '' !== $incoming_modified ) {
			$order->update_meta_data( Order_Meta::LAST_MODIFIED, $incoming_modified );
		}

		$scripts = $this->extract_scripts( $data );

		if ( array() !== $scripts ) {
			$order->update_meta_data( Order_Meta::SCRIPTS, $scripts );

			$summary = $this->summarise_scripts( $scripts );

			if ( '' !== $summary['status'] ) {
				$order->update_meta_data( Order_Meta::SCRIPT_STATUS, $summary['status'] );
			}

			if ( '' !== $summary['script_number'] ) {
				$order->update_meta_data( Order_Meta::SCRIPT_NUMBER, $summary['script_number'] );
			}

			if ( '' !== $summary['tracking'] ) {
				$order->update_meta_data( Order_Meta::TRACKING, $summary['tracking'] );
			}

			if ( '' !== $summary['ship_date'] ) {
				$order->update_meta_data( Order_Meta::SHIP_DATE, $summary['ship_date'] );
			}

			if ( '' !== $summary['shipment_type'] ) {
				$order->update_meta_data( Order_Meta::SHIPMENT_TYPE, $summary['shipment_type'] );
			}
		}

		$order->save();

		if ( '' !== $new_status && $new_status !== $previous_status ) {
			if ( 'manual-refresh' === $source || 'linked' === $source ) {
				// A webhook already wrote its own transition note; only add one
				// when the change was discovered by a pull.
				$order->add_order_note(
					sprintf(
						/* translators: %s: eMedical consultation status. */
						__( 'eMedical consultation status: %s', 'woocommerce-emedical-integration' ),
						$new_status
					)
				);
				$order->save();
			}

			$this->maybe_map_order_status( $order, $new_status );
			$this->notify( $order, $new_status );
		}

		$this->maybe_notify_shipped( $order );

		/**
		 * Fires after eMedical data has been applied to an order.
		 *
		 * @param WC_Order $order  Order.
		 * @param array    $data   Visit object.
		 * @param string   $source Source of the data.
		 */
		do_action( 'wc_emed_status_updated', $order, $data, $source );
	}

	/**
	 * Apply a script-level change block that arrived without a visit object.
	 *
	 * @param WC_Order            $order  Order.
	 * @param array<string,mixed> $change Change block.
	 */
	private function apply_script_change( WC_Order $order, array $change ): void {
		$map = array(
			'new_order_status' => Order_Meta::SCRIPT_STATUS,
			'script_number'    => Order_Meta::SCRIPT_NUMBER,
			'tracking_number'  => Order_Meta::TRACKING,
			'ship_date'        => Order_Meta::SHIP_DATE,
			'pharmacy'         => Order_Meta::PHARMACY,
		);

		$changed = false;

		foreach ( $map as $key => $meta ) {
			if ( isset( $change[ $key ] ) && is_scalar( $change[ $key ] ) && '' !== (string) $change[ $key ] ) {
				$order->update_meta_data( $meta, (string) $change[ $key ] );
				$changed = true;
			}
		}

		if ( $changed ) {
			$order->save();
			$this->maybe_notify_shipped( $order );

			/** This action is documented in apply_visit_data(). */
			do_action( 'wc_emed_status_updated', $order, $change, 'script-change' );
		}
	}

	/**
	 * Normalise the Prescriptions array into a compact admin-facing record.
	 *
	 * @param array<string,mixed> $data Visit object.
	 * @return array<int,array<string,string>>
	 */
	private function extract_scripts( array $data ): array {
		$raw = isset( $data['Prescriptions'] ) && is_array( $data['Prescriptions'] ) ? $data['Prescriptions'] : array();

		$scripts = array();

		foreach ( $raw as $entry ) {
			if ( ! is_array( $entry ) ) {
				continue;
			}

			$scripts[] = array(
				'drug_name'     => $this->string_field( $entry, 'DrugName' ),
				'order_status'  => $this->string_field( $entry, 'OrderStatus' ),
				'script_number' => $this->string_field( $entry, 'ScriptNumber' ),
				'refill_number' => $this->string_field( $entry, 'RefillNumber' ),
				'rx_id'         => $this->string_field( $entry, 'RxId' ),
				'tracking'      => $this->string_field( $entry, 'TrackingNumber' ),
				'ship_date'     => $this->string_field( $entry, 'ShipDate' ),
				'shipment_type' => $this->string_field( $entry, 'ShipmentType' ),
				'packages'      => $this->string_field( $entry, 'PackageCount' ),
				'dispensed'     => $this->string_field( $entry, 'DateDispensedSQL' ),
				'modified'      => $this->string_field( $entry, 'LastModified' ),
			);
		}

		return $scripts;
	}

	/**
	 * Roll a script list up into single display values.
	 *
	 * @param array<int,array<string,string>> $scripts Scripts.
	 * @return array<string,string>
	 */
	private function summarise_scripts( array $scripts ): array {
		$statuses      = array();
		$tracking      = '';
		$script_number = '';
		$ship_date     = '';
		$shipment_type = '';

		foreach ( $scripts as $script ) {
			if ( '' !== $script['order_status'] ) {
				$statuses[] = $script['order_status'];
			}

			if ( '' === $tracking && '' !== $script['tracking'] ) {
				$tracking = $script['tracking'];
			}

			if ( '' === $script_number && '' !== $script['script_number'] ) {
				$script_number = $script['script_number'];
			}

			if ( '' === $ship_date && '' !== $script['ship_date'] ) {
				$ship_date = $script['ship_date'];
			}

			if ( '' === $shipment_type && '' !== $script['shipment_type'] ) {
				$shipment_type = $script['shipment_type'];
			}
		}

		$unique = array_values( array_unique( $statuses ) );

		$status = '';

		if ( 1 === count( $unique ) ) {
			$status = $unique[0];
		} elseif ( count( $unique ) > 1 ) {
			$status = implode( ' / ', $unique );
		}

		return array(
			'status'        => $status,
			'tracking'      => $tracking,
			'script_number' => $script_number,
			'ship_date'     => $ship_date,
			'shipment_type' => $shipment_type,
		);
	}

	/**
	 * Change the WooCommerce order status, but only when mapped.
	 *
	 * @param WC_Order $order      Order.
	 * @param string   $emed_status eMedical visit status.
	 */
	private function maybe_map_order_status( WC_Order $order, string $emed_status ): void {
		$map = $this->settings->status_map();

		$target = '';

		foreach ( $map as $status => $wc_status ) {
			if ( 0 === strcasecmp( (string) $status, $emed_status ) ) {
				$target = trim( (string) $wc_status );
				break;
			}
		}

		if ( '' === $target ) {
			return;
		}

		$target = 'wc-' === substr( $target, 0, 3 ) ? substr( $target, 3 ) : $target;

		if ( $order->has_status( $target ) ) {
			return;
		}

		if ( ! array_key_exists( 'wc-' . $target, wc_get_order_statuses() ) ) {
			$this->logger->warning( sprintf( 'Status mapping points at unknown WooCommerce status "%s"; ignored.', $target ) );
			return;
		}

		$order->update_status(
			$target,
			sprintf(
				/* translators: %s: eMedical consultation status. */
				__( 'Status mapped from eMedical status: %s.', 'woocommerce-emedical-integration' ),
				$emed_status
			)
		);

		$this->logger->info( sprintf( 'Order #%d moved to %s by eMedical status mapping (%s).', $order->get_id(), $target, $emed_status ) );
	}

	/**
	 * Fire the configurable customer notifications for a visit status.
	 *
	 * @param WC_Order $order  Order.
	 * @param string   $status eMedical status.
	 */
	private function notify( WC_Order $order, string $status ): void {
		$normalised = strtolower( $status );

		if ( 'needs clarification' === $normalised || 'missing forms' === $normalised ) {
			do_action( 'wc_emed_notify_clarification', $order->get_id(), $order );
			return;
		}

		if ( 0 === strpos( $normalised, 'approved' ) || 'externally prescribed' === $normalised ) {
			do_action( 'wc_emed_notify_approved', $order->get_id(), $order );
		}
	}

	/**
	 * Fire the shipped notification once, when tracking first appears.
	 *
	 * @param WC_Order $order Order.
	 */
	private function maybe_notify_shipped( WC_Order $order ): void {
		$tracking = trim( (string) $order->get_meta( Order_Meta::TRACKING, true ) );

		if ( '' === $tracking ) {
			return;
		}

		if ( 'yes' === (string) $order->get_meta( '_emed_shipped_notified', true ) ) {
			return;
		}

		$order->update_meta_data( '_emed_shipped_notified', 'yes' );
		$order->save();

		do_action( 'wc_emed_notify_shipped', $order->get_id(), $order );
	}

	/**
	 * Copy a scalar field into order meta when present and non-empty.
	 *
	 * @param WC_Order            $order Order.
	 * @param string              $meta  Meta key.
	 * @param array<string,mixed> $data  Source data.
	 * @param string              $key   Source key.
	 */
	private function set_if_present( WC_Order $order, string $meta, array $data, string $key ): void {
		if ( ! isset( $data[ $key ] ) || ! is_scalar( $data[ $key ] ) ) {
			return;
		}

		$value = trim( (string) $data[ $key ] );

		if ( '' === $value ) {
			return;
		}

		$order->update_meta_data( $meta, $value );
	}

	/**
	 * Read a scalar field as a trimmed string.
	 *
	 * @param array<string,mixed> $data Data.
	 * @param string              $key  Key.
	 */
	private function string_field( array $data, string $key ): string {
		return isset( $data[ $key ] ) && is_scalar( $data[ $key ] ) ? trim( (string) $data[ $key ] ) : '';
	}
}
