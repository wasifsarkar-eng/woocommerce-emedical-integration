<?php
/**
 * The single, idempotent submission service.
 *
 * Every WooCommerce hook, admin button and bulk action funnels through
 * maybe_enqueue() / submit(). No other code path calls the create endpoints.
 *
 * @package WCEMed
 */

declare( strict_types=1 );

namespace WCEMed;

use WC_Order;
use WP_Error;

defined( 'ABSPATH' ) || exit;

/**
 * Order_Service.
 */
class Order_Service {

	/**
	 * Settings.
	 *
	 * @var Settings
	 */
	private $settings;

	/**
	 * API client.
	 *
	 * @var Api_Client
	 */
	private $api;

	/**
	 * Payload builder.
	 *
	 * @var Payload_Builder
	 */
	private $builder;

	/**
	 * Validator.
	 *
	 * @var Validator
	 */
	private $validator;

	/**
	 * Product mapping.
	 *
	 * @var Product_Mapping
	 */
	private $mapping;

	/**
	 * Scheduler.
	 *
	 * @var Scheduler
	 */
	private $scheduler;

	/**
	 * Status sync.
	 *
	 * @var Status_Sync
	 */
	private $status_sync;

	/**
	 * File store.
	 *
	 * @var File_Store
	 */
	private $files;

	/**
	 * Logger.
	 *
	 * @var Logger
	 */
	private $logger;

	/**
	 * Constructor.
	 *
	 * @param Settings        $settings    Settings.
	 * @param Api_Client      $api         API client.
	 * @param Payload_Builder $builder     Payload builder.
	 * @param Validator       $validator   Validator.
	 * @param Product_Mapping $mapping     Product mapping.
	 * @param Scheduler       $scheduler   Scheduler.
	 * @param Status_Sync     $status_sync Status sync.
	 * @param File_Store      $files       File store.
	 * @param Logger          $logger      Logger.
	 */
	public function __construct(
		Settings $settings,
		Api_Client $api,
		Payload_Builder $builder,
		Validator $validator,
		Product_Mapping $mapping,
		Scheduler $scheduler,
		Status_Sync $status_sync,
		File_Store $files,
		Logger $logger
	) {
		$this->settings    = $settings;
		$this->api         = $api;
		$this->builder     = $builder;
		$this->validator   = $validator;
		$this->mapping     = $mapping;
		$this->scheduler   = $scheduler;
		$this->status_sync = $status_sync;
		$this->files       = $files;
		$this->logger      = $logger;
	}

	/**
	 * Register the WooCommerce triggers. All of them converge on maybe_enqueue().
	 */
	public function register_hooks(): void {
		add_action( 'woocommerce_payment_complete', array( $this, 'on_payment_complete' ), 20, 1 );
		add_action( 'woocommerce_order_status_processing', array( $this, 'on_status_processing' ), 20, 1 );
		add_action( 'woocommerce_order_status_completed', array( $this, 'on_status_completed' ), 20, 1 );
		add_action( 'woocommerce_order_status_on-hold', array( $this, 'on_status_on_hold' ), 20, 1 );

		// Optional, explicitly opt-in cancellation mirroring.
		add_action( 'woocommerce_order_status_cancelled', array( $this, 'on_order_cancelled' ), 20, 1 );
		add_action( 'woocommerce_order_refunded', array( $this, 'on_order_refunded' ), 20, 1 );
	}

	/* ---------------------------------------------------------------------
	 * Trigger adapters
	 * ------------------------------------------------------------------ */

	/**
	 * woocommerce_payment_complete.
	 *
	 * @param int $order_id Order id.
	 */
	public function on_payment_complete( $order_id ): void {
		$this->maybe_enqueue( (int) $order_id, 'payment_complete' );
	}

	/**
	 * Processing status transition.
	 *
	 * @param int $order_id Order id.
	 */
	public function on_status_processing( $order_id ): void {
		$this->maybe_enqueue( (int) $order_id, 'processing' );
	}

	/**
	 * Completed status transition.
	 *
	 * @param int $order_id Order id.
	 */
	public function on_status_completed( $order_id ): void {
		$this->maybe_enqueue( (int) $order_id, 'completed' );
	}

	/**
	 * On-hold transition (for manual/offline gateways that treat it as paid).
	 *
	 * @param int $order_id Order id.
	 */
	public function on_status_on_hold( $order_id ): void {
		$this->maybe_enqueue( (int) $order_id, 'on-hold' );
	}

	/**
	 * Intake completion resumes a submission that was waiting for it.
	 *
	 * @param int $order_id Order id.
	 */
	public function on_intake_completed( int $order_id ): void {
		$this->maybe_enqueue( $order_id, 'intake_complete' );
	}

	/* ---------------------------------------------------------------------
	 * Queueing
	 * ------------------------------------------------------------------ */

	/**
	 * Decide whether an order should be queued, and queue it.
	 *
	 * @param int    $order_id Order id.
	 * @param string $trigger  Trigger name.
	 * @return bool True when a submission was queued.
	 */
	public function maybe_enqueue( int $order_id, string $trigger ): bool {
		if ( ! $this->settings->is_enabled() ) {
			return false;
		}

		$allowed = $this->settings->submission_triggers();

		if ( 'intake_complete' !== $trigger && ! in_array( $trigger, $allowed, true ) ) {
			return false;
		}

		$order = wc_get_order( $order_id );

		if ( ! $order instanceof WC_Order ) {
			return false;
		}

		// Already sent, sending, or explicitly cancelled: nothing to do.
		$state = Order_Meta::state( $order );

		if ( '' !== Order_Meta::visit_id( $order ) ) {
			return false;
		}

		if ( in_array( $state, array( Order_Meta::STATE_SENDING, Order_Meta::STATE_SENT, Order_Meta::STATE_CANCELLED, Order_Meta::STATE_NEEDS_RECON ), true ) ) {
			return false;
		}

		if ( ! $this->mapping->order_has_eligible_items( $order ) ) {
			return false;
		}

		if ( ! $order->is_paid() && ! $this->settings->allows_unpaid_test_submission() ) {
			return false;
		}

		/**
		 * Filter whether an order should be submitted to eMedical.
		 *
		 * @param bool     $should  Current decision.
		 * @param WC_Order $order   Order.
		 * @param string   $trigger Trigger name.
		 */
		if ( ! apply_filters( 'wc_emed_should_submit_order', true, $order, $trigger ) ) {
			return false;
		}

		// Intake gate: never send an incomplete consultation.
		$intake = $this->validator->validate_intake( $order );

		if ( is_wp_error( $intake ) ) {
			if ( Order_Meta::STATE_AWAITING_INTAKE !== $state ) {
				Order_Meta::set_state( $order, Order_Meta::STATE_AWAITING_INTAKE, $intake->get_error_code() );
				$order->add_order_note( __( 'eMedical: awaiting medical intake. The consultation will be submitted once the customer completes their medical information.', 'woocommerce-emedical-integration' ) );
				$order->save();

				do_action( 'wc_emed_awaiting_intake', $order );
			}

			return false;
		}

		if ( $this->scheduler->has_pending_submit( $order->get_id() ) ) {
			return false;
		}

		Order_Meta::set_state( $order, Order_Meta::STATE_QUEUED, $trigger );
		$order->save();

		$this->scheduler->schedule_submit( $order->get_id(), 0, 1 );

		$this->logger->info( sprintf( 'Order #%d queued for eMedical submission (trigger: %s).', $order->get_id(), $trigger ) );

		return true;
	}

	/* ---------------------------------------------------------------------
	 * Submission
	 * ------------------------------------------------------------------ */

	/**
	 * Submit an order to eMedical. Safe to call more than once.
	 *
	 * @param int  $order_id     Order id.
	 * @param int  $attempt      Attempt number, starting at 1.
	 * @param bool $require_paid Whether payment is required.
	 * @return true|WP_Error
	 */
	public function submit( int $order_id, int $attempt = 1, bool $require_paid = true ) {
		$lock_name = 'order_' . $order_id;

		if ( ! Lock::acquire( $lock_name ) ) {
			$this->logger->info( sprintf( 'Order #%d is already being submitted; skipping this run.', $order_id ) );
			return new WP_Error( 'EMED_LOCKED', __( 'Another submission for this order is already in progress.', 'woocommerce-emedical-integration' ) );
		}

		try {
			// Re-read from the datastore inside the lock: a concurrent process
			// may have completed the submission while we were waiting.
			$order = wc_get_order( $order_id );

			if ( ! $order instanceof WC_Order ) {
				return new WP_Error( 'EMED_NO_ORDER', __( 'Order not found.', 'woocommerce-emedical-integration' ) );
			}

			if ( '' !== Order_Meta::visit_id( $order ) ) {
				return new WP_Error(
					Validator::ERR_ALREADY_SUBMITTED,
					__( 'This order already has an eMedical Visit ID.', 'woocommerce-emedical-integration' )
				);
			}

			if ( Order_Meta::STATE_NEEDS_RECON === Order_Meta::state( $order ) ) {
				return new WP_Error(
					'EMED_NEEDS_RECONCILIATION',
					__( 'This order needs manual reconciliation before it can be sent again.', 'woocommerce-emedical-integration' )
				);
			}

			$valid = $this->validator->validate_order( $order, $require_paid && ! $this->settings->allows_unpaid_test_submission() );

			if ( is_wp_error( $valid ) ) {
				return $this->handle_failure( $order, $valid, $attempt );
			}

			Order_Meta::set_state( $order, Order_Meta::STATE_SENDING, 'attempt ' . $attempt );
			$order->update_meta_data( Order_Meta::ATTEMPTS, $attempt );
			$order->update_meta_data( Order_Meta::MODE, $this->settings->mode() );
			$order->save();

			$external = Settings::MODE_EXTERNAL === $this->settings->mode();
			$payload  = $external
				? $this->builder->build_external_payload( $order )
				: $this->builder->build_moct_payload( $order );

			/**
			 * Fires immediately before a payload is transmitted to eMedical.
			 *
			 * @param WC_Order $order   Order.
			 * @param array    $payload Payload (contains PHI — do not log it).
			 */
			do_action( 'wc_emed_before_submit', $order, $payload );

			$response = $external
				? $this->api->create_external_order( $payload )
				: $this->api->create_visit( $payload );

			if ( is_wp_error( $response ) ) {
				return $this->handle_failure( $order, $response, $attempt );
			}

			return $this->handle_success( $order, $response, $external );
		} finally {
			Lock::release( $lock_name );
		}
	}

	/**
	 * Record a successful creation.
	 *
	 * @param WC_Order            $order    Order.
	 * @param array<string,mixed> $response Decoded response.
	 * @param bool                $external Whether external mode was used.
	 * @return true|WP_Error
	 */
	private function handle_success( WC_Order $order, array $response, bool $external ) {
		$visit_id = '';

		if ( $external && isset( $response['OrderId'] ) && is_scalar( $response['OrderId'] ) ) {
			$visit_id = (string) $response['OrderId'];
		} elseif ( isset( $response['VisitId'] ) && is_scalar( $response['VisitId'] ) ) {
			$visit_id = (string) $response['VisitId'];
		}

		if ( '' === $visit_id || '0' === $visit_id ) {
			$error = new WP_Error(
				Api_Client::ERR_INVALID_RESPONSE,
				__( 'eMedical accepted the request but did not return a Visit ID.', 'woocommerce-emedical-integration' ),
				array( 'retryable' => false )
			);

			return $this->handle_failure( $order, $error, (int) $order->get_meta( Order_Meta::ATTEMPTS, true ) );
		}

		$order->update_meta_data( Order_Meta::VISIT_ID, $visit_id );
		$order->update_meta_data( Order_Meta::LAST_API_STATUS, 200 );
		$order->update_meta_data( Order_Meta::SUBMITTED_AT, current_time( 'mysql', true ) );
		$order->update_meta_data( Order_Meta::LAST_RESULT, $this->safe_result( $response, 200 ) );
		$order->delete_meta_data( Order_Meta::LAST_ERROR );

		$visit_type = $this->mapping->visit_type( $order );

		if ( '' !== $visit_type ) {
			$order->update_meta_data( Order_Meta::VISIT_TYPE, $visit_type );
		}

		if ( isset( $response['Status'] ) && is_scalar( $response['Status'] ) ) {
			$order->update_meta_data( Order_Meta::LAST_STATUS, (string) $response['Status'] );
		}

		Order_Meta::set_state( $order, Order_Meta::STATE_SENT, 'created' );

		$order->add_order_note(
			sprintf(
				/* translators: %s: eMedical Visit ID. */
				__( 'eMedical consultation submitted successfully. Visit ID: %s', 'woocommerce-emedical-integration' ),
				$visit_id
			)
		);

		$order->save();

		$this->logger->info( sprintf( 'Order #%d submitted to eMedical. Visit ID %s.', $order->get_id(), $visit_id ) );

		$this->maybe_delete_uploads( $order );

		/**
		 * Fires after a successful eMedical submission.
		 *
		 * @param WC_Order $order    Order.
		 * @param string   $visit_id Visit id.
		 * @param array    $response Decoded response.
		 */
		do_action( 'wc_emed_after_submit', $order, $visit_id, $response );

		// One follow-up status pull so the admin panel is populated even before
		// the first webhook arrives. This is a single request, not polling.
		$this->scheduler->schedule_refresh( $order->get_id(), 5 * MINUTE_IN_SECONDS );

		return true;
	}

	/**
	 * Record a failure and decide whether to retry.
	 *
	 * @param WC_Order $order   Order.
	 * @param WP_Error $error   Error.
	 * @param int      $attempt Attempt number.
	 * @return WP_Error The same error, for the caller.
	 */
	private function handle_failure( WC_Order $order, WP_Error $error, int $attempt ): WP_Error {
		$code    = (string) $error->get_error_code();
		$message = Redactor::message( $error->get_error_message() );
		$data    = $error->get_error_data();
		$status  = is_array( $data ) && isset( $data['status'] ) ? (int) $data['status'] : 0;

		$order->update_meta_data( Order_Meta::LAST_ERROR, $code . ': ' . $message );
		$order->update_meta_data( Order_Meta::LAST_API_STATUS, $status );
		$order->update_meta_data( Order_Meta::ATTEMPTS, $attempt );

		// Missing intake is not a failure; it is a wait state.
		if ( Validator::ERR_MISSING_INTAKE === $code ) {
			Order_Meta::set_state( $order, Order_Meta::STATE_AWAITING_INTAKE, $code );
			$order->save();
			return $error;
		}

		if ( Api_Client::is_ambiguous( $error ) ) {
			Order_Meta::set_state( $order, Order_Meta::STATE_NEEDS_RECON, $code );
			$order->add_order_note(
				__( 'eMedical submission timed out after the request was sent. The consultation may or may not exist. Automatic retries are stopped to avoid creating a duplicate — reconcile this order from the eMedical panel.', 'woocommerce-emedical-integration' )
			);
			$order->save();

			$this->logger->error( sprintf( 'Order #%d: ambiguous eMedical submission outcome (%s). Manual reconciliation required.', $order->get_id(), $code ) );

			/** This action is documented in docs/architecture.md */
			do_action( 'wc_emed_submission_failed', $order, $error, $attempt );

			return $error;
		}

		$permanent = Validator::is_permanent( $code ) || ! Api_Client::is_retryable( $error );
		$max       = $this->settings->retry_count();

		if ( ! $permanent && $attempt < $max ) {
			$delay = $this->retry_delay( $attempt, Api_Client::retry_after( $error ) );

			Order_Meta::set_state( $order, Order_Meta::STATE_RETRYING, $code );
			$order->save();

			$this->scheduler->schedule_submit( $order->get_id(), $delay, $attempt + 1 );

			$this->logger->warning(
				sprintf( 'Order #%d submission attempt %d failed (%s); retrying in %ds.', $order->get_id(), $attempt, $code, $delay )
			);

			/** This action is documented in docs/architecture.md */
			do_action( 'wc_emed_submission_failed', $order, $error, $attempt );

			return $error;
		}

		Order_Meta::set_state( $order, Order_Meta::STATE_FAILED, $code );
		$order->add_order_note(
			sprintf(
				/* translators: %s: internal error code. */
				__( 'eMedical submission failed (%s). See the eMedical integration panel for details.', 'woocommerce-emedical-integration' ),
				$code
			)
		);
		$order->save();

		$this->logger->error( sprintf( 'Order #%d submission failed permanently: %s %s', $order->get_id(), $code, $message ) );

		/** This action is documented in docs/architecture.md */
		do_action( 'wc_emed_submission_failed', $order, $error, $attempt );

		return $error;
	}

	/**
	 * Exponential backoff, honouring Retry-After when eMedical supplies it.
	 *
	 * @param int $attempt     Attempt just failed.
	 * @param int $retry_after Seconds requested by the API, or 0.
	 */
	private function retry_delay( int $attempt, int $retry_after ): int {
		$delays = array( MINUTE_IN_SECONDS, 5 * MINUTE_IN_SECONDS, 15 * MINUTE_IN_SECONDS, HOUR_IN_SECONDS, 3 * HOUR_IN_SECONDS );

		/**
		 * Filter the retry backoff schedule, in seconds.
		 *
		 * @param int[] $delays Delays per attempt.
		 */
		$delays = apply_filters( 'wc_emed_retry_delays', $delays );
		$delays = is_array( $delays ) && array() !== $delays ? array_values( array_map( 'intval', $delays ) ) : array( MINUTE_IN_SECONDS );

		$index = max( 0, min( count( $delays ) - 1, $attempt - 1 ) );
		$delay = $delays[ $index ];

		if ( $retry_after > 0 ) {
			$delay = max( $delay, $retry_after );
		}

		return max( 30, min( DAY_IN_SECONDS, $delay ) );
	}

	/* ---------------------------------------------------------------------
	 * Status, cancellation, reconciliation
	 * ------------------------------------------------------------------ */

	/**
	 * Pull the current visit status from eMedical.
	 *
	 * @param int $order_id Order id.
	 * @return true|WP_Error
	 */
	public function refresh_status( int $order_id ) {
		$order = wc_get_order( $order_id );

		if ( ! $order instanceof WC_Order ) {
			return new WP_Error( 'EMED_NO_ORDER', __( 'Order not found.', 'woocommerce-emedical-integration' ) );
		}

		$visit_id = Order_Meta::visit_id( $order );

		if ( '' === $visit_id ) {
			return new WP_Error( 'EMED_NO_VISIT', __( 'This order has no eMedical Visit ID yet.', 'woocommerce-emedical-integration' ) );
		}

		$external = Settings::MODE_EXTERNAL === (string) $order->get_meta( Order_Meta::MODE, true );

		$response = $external
			? $this->api->get_external_order( $visit_id )
			: $this->api->get_visit( $visit_id );

		if ( is_wp_error( $response ) ) {
			$order->update_meta_data( Order_Meta::LAST_ERROR, $response->get_error_code() . ': ' . Redactor::message( $response->get_error_message() ) );
			$order->save();
			return $response;
		}

		$order->update_meta_data( Order_Meta::LAST_RESULT, $this->safe_result( $response, 200 ) );
		$order->save();

		$this->status_sync->apply_visit_data( $order, $response, 'manual-refresh' );

		return true;
	}

	/**
	 * Cancel an eMedical visit. Always an explicit action, never automatic
	 * unless the administrator enabled auto-cancellation.
	 *
	 * @param int $order_id Order id.
	 * @return true|WP_Error
	 */
	public function cancel( int $order_id ) {
		$order = wc_get_order( $order_id );

		if ( ! $order instanceof WC_Order ) {
			return new WP_Error( 'EMED_NO_ORDER', __( 'Order not found.', 'woocommerce-emedical-integration' ) );
		}

		$visit_id = Order_Meta::visit_id( $order );

		if ( '' === $visit_id ) {
			return new WP_Error( 'EMED_NO_VISIT', __( 'This order has no eMedical Visit ID to cancel.', 'woocommerce-emedical-integration' ) );
		}

		$external = Settings::MODE_EXTERNAL === (string) $order->get_meta( Order_Meta::MODE, true );

		$response = $external
			? $this->api->cancel_external_order( $visit_id )
			: $this->api->cancel_visit( $visit_id );

		if ( is_wp_error( $response ) ) {
			$message = Redactor::message( $response->get_error_message() );

			$order->update_meta_data( Order_Meta::LAST_ERROR, $response->get_error_code() . ': ' . $message );
			$order->add_order_note( __( 'eMedical refused the cancellation request. The consultation or prescription may already be approved, shipped or picked up.', 'woocommerce-emedical-integration' ) );
			$order->save();

			$this->logger->warning( sprintf( 'Order #%d cancellation refused: %s', $order_id, $message ) );

			return $response;
		}

		Order_Meta::set_state( $order, Order_Meta::STATE_CANCELLED, 'cancelled' );
		$order->update_meta_data( Order_Meta::LAST_RESULT, $this->safe_result( $response, 200 ) );
		$order->add_order_note(
			sprintf(
				/* translators: %s: eMedical Visit ID. */
				__( 'eMedical visit cancelled. Visit ID: %s', 'woocommerce-emedical-integration' ),
				$visit_id
			)
		);
		$order->save();

		/**
		 * Fires after an eMedical visit is cancelled.
		 *
		 * @param WC_Order $order    Order.
		 * @param string   $visit_id Visit id.
		 */
		do_action( 'wc_emed_visit_cancelled', $order, $visit_id );

		return true;
	}

	/**
	 * Attach a VisitId that already exists in eMedical to a WooCommerce order.
	 *
	 * The documented API has no "find visit by OrderId" lookup, so an ambiguous
	 * timeout can only be resolved by an administrator reading the VisitId from
	 * the eMedical portal. The value is verified against the API before it is
	 * stored, so a typo cannot silently bind the wrong patient's visit.
	 *
	 * @param int    $order_id Order id.
	 * @param string $visit_id Visit id from the eMedical portal.
	 * @return true|WP_Error
	 */
	public function link_visit( int $order_id, string $visit_id ) {
		$order = wc_get_order( $order_id );

		if ( ! $order instanceof WC_Order ) {
			return new WP_Error( 'EMED_NO_ORDER', __( 'Order not found.', 'woocommerce-emedical-integration' ) );
		}

		$visit_id = trim( $visit_id );

		if ( '' === $visit_id || ! preg_match( '/^[A-Za-z0-9_\-]{1,64}$/', $visit_id ) ) {
			return new WP_Error( 'EMED_INVALID_VISIT_ID', __( 'That Visit ID is not in a valid format.', 'woocommerce-emedical-integration' ) );
		}

		if ( '' !== Order_Meta::visit_id( $order ) ) {
			return new WP_Error( Validator::ERR_ALREADY_SUBMITTED, __( 'This order already has an eMedical Visit ID.', 'woocommerce-emedical-integration' ) );
		}

		$external = Settings::MODE_EXTERNAL === $this->settings->mode();
		$response = $external ? $this->api->get_external_order( $visit_id ) : $this->api->get_visit( $visit_id );

		if ( is_wp_error( $response ) ) {
			return $response;
		}

		$order->update_meta_data( Order_Meta::VISIT_ID, $visit_id );
		$order->update_meta_data( Order_Meta::MODE, $this->settings->mode() );
		$order->update_meta_data( Order_Meta::SUBMITTED_AT, current_time( 'mysql', true ) );
		Order_Meta::set_state( $order, Order_Meta::STATE_SENT, 'linked' );
		$order->add_order_note(
			sprintf(
				/* translators: %s: eMedical Visit ID. */
				__( 'eMedical visit linked manually by an administrator. Visit ID: %s', 'woocommerce-emedical-integration' ),
				$visit_id
			)
		);
		$order->save();

		$this->status_sync->apply_visit_data( $order, $response, 'linked' );

		$this->maybe_delete_uploads( $order );

		return true;
	}

	/**
	 * Mark an order as not having produced a visit, so it can be sent again.
	 *
	 * @param int $order_id Order id.
	 * @return true|WP_Error
	 */
	public function clear_reconciliation( int $order_id ) {
		$order = wc_get_order( $order_id );

		if ( ! $order instanceof WC_Order ) {
			return new WP_Error( 'EMED_NO_ORDER', __( 'Order not found.', 'woocommerce-emedical-integration' ) );
		}

		if ( '' !== Order_Meta::visit_id( $order ) ) {
			return new WP_Error( Validator::ERR_ALREADY_SUBMITTED, __( 'This order already has an eMedical Visit ID.', 'woocommerce-emedical-integration' ) );
		}

		Order_Meta::set_state( $order, Order_Meta::STATE_FAILED, 'reconciled-no-visit' );
		$order->add_order_note( __( 'eMedical: an administrator confirmed no consultation was created. The order can be sent again.', 'woocommerce-emedical-integration' ) );
		$order->save();

		return true;
	}

	/* ---------------------------------------------------------------------
	 * Optional cancellation mirroring
	 * ------------------------------------------------------------------ */

	/**
	 * WooCommerce order cancelled.
	 *
	 * @param int $order_id Order id.
	 */
	public function on_order_cancelled( $order_id ): void {
		$this->maybe_auto_cancel( (int) $order_id, 'cancelled' );
	}

	/**
	 * WooCommerce order refunded.
	 *
	 * @param int $order_id Order id.
	 */
	public function on_order_refunded( $order_id ): void {
		$this->maybe_auto_cancel( (int) $order_id, 'refunded' );
	}

	/**
	 * Mirror a WooCommerce cancellation to eMedical, only when enabled.
	 *
	 * @param int    $order_id Order id.
	 * @param string $reason   cancelled|refunded.
	 */
	private function maybe_auto_cancel( int $order_id, string $reason ): void {
		$setting = (string) $this->settings->get( 'auto_cancel', 'no' );

		if ( 'no' === $setting ) {
			return;
		}

		if ( 'both' !== $setting && $setting !== $reason ) {
			return;
		}

		$order = wc_get_order( $order_id );

		if ( ! $order instanceof WC_Order || '' === Order_Meta::visit_id( $order ) ) {
			return;
		}

		if ( Order_Meta::STATE_CANCELLED === Order_Meta::state( $order ) ) {
			return;
		}

		$this->scheduler->schedule_cancel( $order_id );
	}

	/* ---------------------------------------------------------------------
	 * Helpers
	 * ------------------------------------------------------------------ */

	/**
	 * Delete intake uploads once they are no longer needed.
	 *
	 * @param WC_Order $order Order.
	 */
	private function maybe_delete_uploads( WC_Order $order ): void {
		if ( 'yes' !== $this->settings->get( 'delete_uploads_after_send', 'yes' ) ) {
			return;
		}

		$intake = $order->get_meta( Order_Meta::INTAKE, true );

		if ( ! is_array( $intake ) ) {
			return;
		}

		$deleted = $this->files->delete_intake_files( $intake );

		if ( $deleted < 1 ) {
			return;
		}

		// Keep the descriptors (name/mime/size) as an audit record, drop paths.
		foreach ( $intake as $key => $value ) {
			if ( is_array( $value ) && isset( $value['path'] ) ) {
				$intake[ $key ]['path']    = '';
				$intake[ $key ]['deleted'] = current_time( 'mysql', true );
				continue;
			}

			if ( is_array( $value ) ) {
				foreach ( $value as $index => $entry ) {
					if ( is_array( $entry ) && isset( $entry['path'] ) ) {
						$intake[ $key ][ $index ]['path']    = '';
						$intake[ $key ][ $index ]['deleted'] = current_time( 'mysql', true );
					}
				}
			}
		}

		$order->update_meta_data( Order_Meta::INTAKE, $intake );
		$order->save();

		$this->logger->info( sprintf( 'Order #%d: %d intake upload(s) deleted after successful transmission.', $order->get_id(), $deleted ) );
	}

	/**
	 * Build the redacted "last API result" record shown to administrators.
	 *
	 * @param array<string,mixed> $response Decoded response.
	 * @param int                 $status   HTTP status.
	 * @return array<string,mixed>
	 */
	private function safe_result( array $response, int $status ): array {
		return array(
			'at'     => current_time( 'mysql', true ),
			'status' => $status,
			'body'   => Redactor::redact( $response ),
		);
	}
}
