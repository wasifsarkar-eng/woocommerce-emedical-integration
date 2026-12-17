<?php
/**
 * Action Scheduler integration.
 *
 * All background work runs through Action Scheduler as bundled with
 * WooCommerce. The plugin never registers a custom high-frequency WP-Cron job.
 *
 * @package WCEMed
 */

declare( strict_types=1 );

namespace WCEMed;

defined( 'ABSPATH' ) || exit;

/**
 * Scheduler.
 */
class Scheduler {

	public const GROUP = 'wc-emed';

	public const HOOK_SUBMIT    = 'wc_emed_submit_order';
	public const HOOK_REFRESH   = 'wc_emed_refresh_status';
	public const HOOK_WEBHOOK   = 'wc_emed_process_webhook_event';
	public const HOOK_CANCEL    = 'wc_emed_cancel_visit';
	public const HOOK_RECONCILE = 'wc_emed_reconcile';
	public const HOOK_CLEANUP   = 'wc_emed_cleanup';

	/**
	 * Settings.
	 *
	 * @var Settings
	 */
	private $settings;

	/**
	 * Logger.
	 *
	 * @var Logger
	 */
	private $logger;

	/**
	 * Order service (set after construction to break the cycle).
	 *
	 * @var Order_Service|null
	 */
	private $orders = null;

	/**
	 * Status sync.
	 *
	 * @var Status_Sync|null
	 */
	private $status_sync = null;

	/**
	 * Webhook store.
	 *
	 * @var Webhook_Store|null
	 */
	private $events = null;

	/**
	 * Order lookup.
	 *
	 * @var Order_Lookup|null
	 */
	private $lookup = null;

	/**
	 * Constructor.
	 *
	 * @param Settings $settings Settings.
	 * @param Logger   $logger   Logger.
	 */
	public function __construct( Settings $settings, Logger $logger ) {
		$this->settings = $settings;
		$this->logger   = $logger;
	}

	/**
	 * Late-bind the services the callbacks need.
	 *
	 * @param Order_Service $orders      Order service.
	 * @param Status_Sync   $status_sync Status sync.
	 * @param Webhook_Store $events      Webhook store.
	 * @param Order_Lookup  $lookup      Order lookup.
	 */
	public function set_services( Order_Service $orders, Status_Sync $status_sync, Webhook_Store $events, Order_Lookup $lookup ): void {
		$this->orders      = $orders;
		$this->status_sync = $status_sync;
		$this->events      = $events;
		$this->lookup      = $lookup;
	}

	/**
	 * Register callbacks and the recurring maintenance jobs.
	 */
	public function register_hooks(): void {
		add_action( self::HOOK_SUBMIT, array( $this, 'run_submit' ), 10, 2 );
		add_action( self::HOOK_REFRESH, array( $this, 'run_refresh' ), 10, 1 );
		add_action( self::HOOK_WEBHOOK, array( $this, 'run_webhook' ), 10, 1 );
		add_action( self::HOOK_CANCEL, array( $this, 'run_cancel' ), 10, 1 );
		add_action( self::HOOK_RECONCILE, array( $this, 'run_reconcile' ), 10, 0 );
		add_action( self::HOOK_CLEANUP, array( $this, 'run_cleanup' ), 10, 0 );

		add_action( 'init', array( $this, 'ensure_recurring' ), 20 );
	}

	/**
	 * Whether Action Scheduler is available.
	 */
	public function is_available(): bool {
		return function_exists( 'as_schedule_single_action' ) && function_exists( 'as_has_scheduled_action' );
	}

	/* ---------------------------------------------------------------------
	 * Scheduling
	 * ------------------------------------------------------------------ */

	/**
	 * Queue a submission.
	 *
	 * @param int $order_id Order id.
	 * @param int $delay    Delay in seconds.
	 * @param int $attempt  Attempt number.
	 */
	public function schedule_submit( int $order_id, int $delay = 0, int $attempt = 1 ): void {
		if ( ! $this->is_available() ) {
			// Without Action Scheduler, run inline rather than dropping the order.
			$this->logger->warning( 'Action Scheduler is unavailable; submitting inline.' );
			$this->run_submit( $order_id, $attempt );
			return;
		}

		as_schedule_single_action(
			time() + max( 0, $delay ),
			self::HOOK_SUBMIT,
			array(
				'order_id' => $order_id,
				'attempt'  => $attempt,
			),
			self::GROUP
		);
	}

	/**
	 * Whether a submission is already pending for an order.
	 *
	 * @param int $order_id Order id.
	 */
	public function has_pending_submit( int $order_id ): bool {
		if ( ! $this->is_available() || ! function_exists( 'as_get_scheduled_actions' ) ) {
			return false;
		}

		if ( ! class_exists( '\ActionScheduler_Store' ) || ! class_exists( '\ActionScheduler' ) ) {
			return false;
		}

		$actions = as_get_scheduled_actions(
			array(
				'hook'     => self::HOOK_SUBMIT,
				'status'   => array( \ActionScheduler_Store::STATUS_PENDING, \ActionScheduler_Store::STATUS_RUNNING ),
				'group'    => self::GROUP,
				'per_page' => 50,
			),
			'ids'
		);

		if ( ! is_array( $actions ) || array() === $actions ) {
			return false;
		}

		$store = \ActionScheduler::store();

		foreach ( $actions as $action_id ) {
			$action = $store->fetch_action( (string) $action_id );

			if ( ! $action ) {
				continue;
			}

			$args = $action->get_args();

			if ( isset( $args['order_id'] ) && (int) $args['order_id'] === $order_id ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Queue a status refresh.
	 *
	 * @param int $order_id Order id.
	 * @param int $delay    Delay in seconds.
	 */
	public function schedule_refresh( int $order_id, int $delay = 0 ): void {
		if ( ! $this->is_available() ) {
			return;
		}

		as_schedule_single_action(
			time() + max( 0, $delay ),
			self::HOOK_REFRESH,
			array( 'order_id' => $order_id ),
			self::GROUP
		);
	}

	/**
	 * Queue a cancellation.
	 *
	 * @param int $order_id Order id.
	 */
	public function schedule_cancel( int $order_id ): void {
		if ( ! $this->is_available() ) {
			return;
		}

		as_schedule_single_action( time(), self::HOOK_CANCEL, array( 'order_id' => $order_id ), self::GROUP );
	}

	/**
	 * Queue webhook processing as soon as possible.
	 *
	 * @param int $event_row_id Row id in the events table.
	 */
	public function enqueue_webhook( int $event_row_id ): void {
		if ( ! $this->is_available() ) {
			$this->run_webhook( $event_row_id );
			return;
		}

		if ( function_exists( 'as_enqueue_async_action' ) ) {
			as_enqueue_async_action( self::HOOK_WEBHOOK, array( 'event_row_id' => $event_row_id ), self::GROUP );
			return;
		}

		as_schedule_single_action( time(), self::HOOK_WEBHOOK, array( 'event_row_id' => $event_row_id ), self::GROUP );
	}

	/**
	 * Keep the recurring maintenance jobs in step with the settings.
	 */
	public function ensure_recurring(): void {
		if ( ! $this->is_available() || ! function_exists( 'as_unschedule_all_actions' ) ) {
			return;
		}

		// Daily cleanup is always wanted while the plugin is active.
		if ( ! as_has_scheduled_action( self::HOOK_CLEANUP, array(), self::GROUP ) ) {
			as_schedule_recurring_action( time() + HOUR_IN_SECONDS, DAY_IN_SECONDS, self::HOOK_CLEANUP, array(), self::GROUP );
		}

		$want_reconcile = 'yes' === $this->settings->get( 'reconcile_enabled', 'no' ) && $this->settings->is_enabled();
		$scheduled      = as_has_scheduled_action( self::HOOK_RECONCILE, array(), self::GROUP );

		if ( $want_reconcile && ! $scheduled ) {
			// Hourly at most; eMed's own pharmacy ETL only runs every 15 minutes.
			as_schedule_recurring_action( time() + HOUR_IN_SECONDS, HOUR_IN_SECONDS, self::HOOK_RECONCILE, array(), self::GROUP );
		} elseif ( ! $want_reconcile && $scheduled ) {
			as_unschedule_all_actions( self::HOOK_RECONCILE, array(), self::GROUP );
		}
	}

	/* ---------------------------------------------------------------------
	 * Callbacks
	 * ------------------------------------------------------------------ */

	/**
	 * Submit an order.
	 *
	 * @param int|array<string,mixed> $order_id Order id (or full args array).
	 * @param int                     $attempt  Attempt number.
	 */
	public function run_submit( $order_id, $attempt = 1 ): void {
		if ( is_array( $order_id ) ) {
			$attempt  = isset( $order_id['attempt'] ) ? (int) $order_id['attempt'] : 1;
			$order_id = isset( $order_id['order_id'] ) ? (int) $order_id['order_id'] : 0;
		}

		if ( ! $this->orders || (int) $order_id <= 0 ) {
			return;
		}

		$this->orders->submit( (int) $order_id, max( 1, (int) $attempt ) );
	}

	/**
	 * Refresh a visit status.
	 *
	 * @param int|array<string,mixed> $order_id Order id.
	 */
	public function run_refresh( $order_id ): void {
		if ( is_array( $order_id ) ) {
			$order_id = isset( $order_id['order_id'] ) ? (int) $order_id['order_id'] : 0;
		}

		if ( ! $this->orders || (int) $order_id <= 0 ) {
			return;
		}

		$this->orders->refresh_status( (int) $order_id );
	}

	/**
	 * Cancel a visit.
	 *
	 * @param int|array<string,mixed> $order_id Order id.
	 */
	public function run_cancel( $order_id ): void {
		if ( is_array( $order_id ) ) {
			$order_id = isset( $order_id['order_id'] ) ? (int) $order_id['order_id'] : 0;
		}

		if ( ! $this->orders || (int) $order_id <= 0 ) {
			return;
		}

		$this->orders->cancel( (int) $order_id );
	}

	/**
	 * Process one stored webhook event.
	 *
	 * @param int|array<string,mixed> $event_row_id Row id.
	 */
	public function run_webhook( $event_row_id ): void {
		if ( is_array( $event_row_id ) ) {
			$event_row_id = isset( $event_row_id['event_row_id'] ) ? (int) $event_row_id['event_row_id'] : 0;
		}

		if ( ! $this->status_sync || (int) $event_row_id <= 0 ) {
			return;
		}

		$this->status_sync->process_stored_event( (int) $event_row_id );
	}

	/**
	 * Reconcile active orders whose webhooks may have been missed.
	 *
	 * Bounded and conservative by design: only orders already sent, only those
	 * untouched for the configured number of hours, only a small batch.
	 */
	public function run_reconcile(): void {
		if ( ! $this->orders || ! $this->lookup || ! $this->settings->is_enabled() ) {
			return;
		}

		if ( 'yes' !== $this->settings->get( 'reconcile_enabled', 'no' ) ) {
			return;
		}

		$stale = max( 1, (int) $this->settings->get( 'reconcile_stale_hours', 24 ) );
		$batch = max( 1, min( 50, (int) $this->settings->get( 'reconcile_batch', 20 ) ) );

		$orders = $this->lookup->stale_active( $stale, $batch );

		if ( array() === $orders ) {
			return;
		}

		$this->logger->info( sprintf( 'Reconciliation sweep: %d order(s) queued for a status refresh.', count( $orders ) ) );

		$offset = 0;

		foreach ( $orders as $order ) {
			// Spread the requests out so the sweep cannot approach the API rate limit.
			$this->schedule_refresh( $order->get_id(), $offset );
			$offset += 5;
		}
	}

	/**
	 * Daily maintenance: expire locks and prune old webhook event records.
	 */
	public function run_cleanup(): void {
		Lock::purge_expired();

		if ( ! $this->events ) {
			return;
		}

		$days    = max( 1, (int) $this->settings->get( 'event_retention_days', 90 ) );
		$deleted = $this->events->purge_older_than( $days );

		if ( $deleted > 0 ) {
			$this->logger->info( sprintf( 'Cleanup: %d webhook event record(s) older than %d days removed.', $deleted, $days ) );
		}
	}
}
