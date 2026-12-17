<?php
/**
 * HPOS-safe order lookup.
 *
 * Uses wc_get_orders(), which the HPOS datastore translates into a query
 * against the orders meta table and the legacy datastore into a postmeta query.
 * No raw SQL against wp_posts / wp_postmeta / wc_orders anywhere.
 *
 * @package WCEMed
 */

declare( strict_types=1 );

namespace WCEMed;

use WC_Order;

defined( 'ABSPATH' ) || exit;

/**
 * Order_Lookup.
 */
class Order_Lookup {

	/**
	 * Find the order carrying a given eMedical VisitId.
	 *
	 * For External Prescription mode the documented webhook `data.VisitId`
	 * equals the OrderId returned by POST /emed/order, and the plugin stores
	 * that value in the same meta key — so one lookup serves both modes.
	 *
	 * @param int|string $visit_id Visit id.
	 */
	public function by_visit_id( $visit_id ): ?WC_Order {
		$visit_id = trim( (string) $visit_id );

		if ( '' === $visit_id ) {
			return null;
		}

		$orders = wc_get_orders(
			array(
				'limit'      => 1,
				'orderby'    => 'ID',
				'order'      => 'DESC',
				'status'     => 'any',
				'type'       => 'shop_order',
				'return'     => 'objects',
				'meta_query' => array( // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- Indexed lookup on a single meta key; the only way to resolve a webhook to an order.
					array(
						'key'     => Order_Meta::VISIT_ID,
						'value'   => $visit_id,
						'compare' => '=',
					),
				),
			)
		);

		if ( ! is_array( $orders ) || array() === $orders ) {
			return null;
		}

		$order = $orders[0];

		return $order instanceof WC_Order ? $order : null;
	}

	/**
	 * Orders in a given sync state, oldest first.
	 *
	 * @param string[] $states Sync states.
	 * @param int      $limit  Maximum orders.
	 * @return WC_Order[]
	 */
	public function by_sync_state( array $states, int $limit = 20 ): array {
		if ( array() === $states ) {
			return array();
		}

		$orders = wc_get_orders(
			array(
				'limit'      => max( 1, min( 200, $limit ) ),
				'orderby'    => 'date',
				'order'      => 'ASC',
				'status'     => 'any',
				'type'       => 'shop_order',
				'return'     => 'objects',
				'meta_query' => array( // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query
					array(
						'key'     => Order_Meta::SYNC_STATUS,
						'value'   => array_values( $states ),
						'compare' => 'IN',
					),
				),
			)
		);

		return is_array( $orders ) ? array_filter( $orders, static fn( $order ) => $order instanceof WC_Order ) : array();
	}

	/**
	 * Sent orders whose last update is older than a cutoff — reconciliation
	 * candidates. Deliberately bounded: never a full order-table scan.
	 *
	 * @param int $stale_hours Hours since the last update.
	 * @param int $limit       Maximum orders.
	 * @return WC_Order[]
	 */
	public function stale_active( int $stale_hours, int $limit ): array {
		$cutoff = gmdate( 'Y-m-d H:i:s', time() - ( max( 1, $stale_hours ) * HOUR_IN_SECONDS ) );

		$orders = wc_get_orders(
			array(
				'limit'      => max( 1, min( 100, $limit ) ),
				'orderby'    => 'date',
				'order'      => 'ASC',
				'status'     => 'any',
				'type'       => 'shop_order',
				'return'     => 'objects',
				'meta_query' => array( // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query
					'relation' => 'AND',
					array(
						'key'     => Order_Meta::SYNC_STATUS,
						'value'   => Order_Meta::STATE_SENT,
						'compare' => '=',
					),
					array(
						'key'     => Order_Meta::SYNC_DATE,
						'value'   => $cutoff,
						'compare' => '<',
					),
				),
			)
		);

		return is_array( $orders ) ? array_filter( $orders, static fn( $order ) => $order instanceof WC_Order ) : array();
	}
}
