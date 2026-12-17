<?php
/**
 * Orders-list bulk action: "Retry eMedical sync".
 *
 * Selected orders are queued through Action Scheduler. The admin request never
 * performs the API calls itself, so selecting hundreds of orders cannot time
 * out the page or trip the eMedical rate limit.
 *
 * @package WCEMed
 */

declare( strict_types=1 );

namespace WCEMed\Admin;

use WC_Order;
use WCEMed\Order_Meta;
use WCEMed\Product_Mapping;
use WCEMed\Scheduler;
use WCEMed\Settings;

defined( 'ABSPATH' ) || exit;

/**
 * Bulk_Actions.
 */
class Bulk_Actions {

	private const ACTION = 'wc_emed_retry_sync';

	/**
	 * Settings.
	 *
	 * @var Settings
	 */
	private $settings;

	/**
	 * Scheduler.
	 *
	 * @var Scheduler
	 */
	private $scheduler;

	/**
	 * Product mapping.
	 *
	 * @var Product_Mapping
	 */
	private $mapping;

	/**
	 * Constructor.
	 *
	 * @param Settings        $settings  Settings.
	 * @param Scheduler       $scheduler Scheduler.
	 * @param Product_Mapping $mapping   Product mapping.
	 */
	public function __construct( Settings $settings, Scheduler $scheduler, Product_Mapping $mapping ) {
		$this->settings  = $settings;
		$this->scheduler = $scheduler;
		$this->mapping   = $mapping;
	}

	/**
	 * Register hooks for both order screens.
	 *
	 * The legacy screen id is a constant, but the HPOS one is not: it is built
	 * from the WooCommerce admin menu, which does not exist yet at
	 * plugins_loaded time. Calling wc_get_page_screen_id() this early returns
	 * the fallback "admin_page_wc-orders" instead of the real
	 * "woocommerce_page_wc-orders", so the HPOS registration is deferred to
	 * admin_init — which WordPress fires after wp-admin/menu.php and before
	 * the list table processes bulk actions on load-{page_hook}.
	 */
	public function register_hooks(): void {
		add_filter( 'bulk_actions-edit-shop_order', array( $this, 'add_bulk_action' ), 20 );
		add_filter( 'handle_bulk_actions-edit-shop_order', array( $this, 'handle' ), 20, 3 );

		add_action( 'admin_init', array( $this, 'register_hpos_hooks' ) );
		add_action( 'admin_notices', array( $this, 'notice' ) );
	}

	/**
	 * Register the bulk action against the real HPOS orders screen id.
	 */
	public function register_hpos_hooks(): void {
		if ( ! function_exists( 'wc_get_page_screen_id' ) ) {
			return;
		}

		$screen = wc_get_page_screen_id( 'shop-order' );

		if ( ! is_string( $screen ) || '' === $screen ) {
			return;
		}

		add_filter( 'bulk_actions-' . $screen, array( $this, 'add_bulk_action' ), 20 );
		add_filter( 'handle_bulk_actions-' . $screen, array( $this, 'handle' ), 20, 3 );
	}

	/**
	 * Add the bulk action.
	 *
	 * @param array<string,string> $actions Actions.
	 * @return array<string,string>
	 */
	public function add_bulk_action( $actions ) {
		if ( ! is_array( $actions ) || ! current_user_can( Admin::CAPABILITY ) ) {
			return $actions;
		}

		$actions[ self::ACTION ] = __( 'Retry eMedical sync', 'woocommerce-emedical-integration' );

		return $actions;
	}

	/**
	 * Queue the eligible selected orders.
	 *
	 * @param string $redirect_to Redirect URL.
	 * @param string $action      Chosen action.
	 * @param int[]  $ids         Selected order ids.
	 * @return string
	 */
	public function handle( $redirect_to, $action, $ids ) {
		if ( self::ACTION !== $action ) {
			return $redirect_to;
		}

		if ( ! current_user_can( Admin::CAPABILITY ) ) {
			return $redirect_to;
		}

		$queued  = 0;
		$skipped = 0;
		$delay   = 0;

		foreach ( (array) $ids as $id ) {
			$order = wc_get_order( (int) $id );

			if ( ! $order instanceof WC_Order || ! $this->is_retryable( $order ) ) {
				++$skipped;
				continue;
			}

			Order_Meta::set_state( $order, Order_Meta::STATE_QUEUED, 'bulk-retry' );
			$order->save();

			// Space submissions out so a large batch stays inside the documented
			// limit of 60 requests per minute.
			$this->scheduler->schedule_submit( $order->get_id(), $delay, 1 );
			$delay += 2;

			++$queued;
		}

		return add_query_arg(
			array(
				'wc_emed_queued'  => $queued,
				'wc_emed_skipped' => $skipped,
			),
			$redirect_to
		);
	}

	/**
	 * Whether an order is a legitimate retry candidate.
	 *
	 * @param WC_Order $order Order.
	 */
	private function is_retryable( WC_Order $order ): bool {
		if ( '' !== Order_Meta::visit_id( $order ) ) {
			return false;
		}

		$state = Order_Meta::state( $order );

		if ( in_array( $state, array( Order_Meta::STATE_SENDING, Order_Meta::STATE_SENT, Order_Meta::STATE_CANCELLED, Order_Meta::STATE_NEEDS_RECON ), true ) ) {
			return false;
		}

		if ( ! $this->settings->is_enabled() || ! $order->is_paid() ) {
			return false;
		}

		return $this->mapping->order_has_eligible_items( $order );
	}

	/**
	 * Result notice after a bulk run.
	 */
	public function notice(): void {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- Read-only display of counts produced by our own redirect.
		if ( ! isset( $_GET['wc_emed_queued'] ) ) {
			return;
		}

		$queued  = absint( wp_unslash( $_GET['wc_emed_queued'] ) );
		$skipped = isset( $_GET['wc_emed_skipped'] ) ? absint( wp_unslash( $_GET['wc_emed_skipped'] ) ) : 0;
		// phpcs:enable WordPress.Security.NonceVerification.Recommended

		printf(
			'<div class="notice notice-info is-dismissible"><p>%s</p></div>',
			esc_html(
				sprintf(
					/* translators: 1: number of orders queued, 2: number skipped. */
					__( 'eMedical: %1$d order(s) queued for submission, %2$d skipped because they were already sent, unpaid, or contain no eMedical products.', 'woocommerce-emedical-integration' ),
					$queued,
					$skipped
				)
			)
		);
	}
}
