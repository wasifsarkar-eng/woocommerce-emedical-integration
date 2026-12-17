<?php
/**
 * Per-product / per-variation eMedical configuration.
 *
 * Every clinical value is an explicit administrator setting. Nothing is ever
 * inferred from price, product name, or cart quantity.
 *
 * @package WCEMed
 */

declare( strict_types=1 );

namespace WCEMed;

use WC_Order;
use WC_Order_Item_Product;
use WC_Product;

defined( 'ABSPATH' ) || exit;

/**
 * Product_Mapping.
 */
class Product_Mapping {

	public const META_ENABLED           = '_wc_emed_enabled';
	public const META_VISIT_TYPE        = '_wc_emed_visit_type';
	public const META_DRUG_NAME         = '_wc_emed_drug_name';
	public const META_DRUG_STRENGTH     = '_wc_emed_drug_strength';
	public const META_DRUG_QUANTITY     = '_wc_emed_drug_quantity';
	public const META_DRUG_METRIC       = '_wc_emed_drug_metric';
	public const META_DRUG_REFILLS      = '_wc_emed_drug_refills';
	public const META_DRUG_NOTES        = '_wc_emed_drug_notes';
	public const META_PRESCRIPTION_ONLY = '_wc_emed_prescription_only';
	public const META_DRUG_REFERENCE    = '_wc_emed_drug_reference';

	/* External Prescription mode only. */
	public const META_NDC           = '_wc_emed_ndc';
	public const META_IS_CONTROLLED = '_wc_emed_is_controlled';
	public const META_DOSAGE_FORM   = '_wc_emed_dosage_form';
	public const META_SIG           = '_wc_emed_sig';

	/**
	 * Every mapping key that may be overridden at variation level.
	 *
	 * @return string[]
	 */
	public static function keys(): array {
		return array(
			self::META_ENABLED,
			self::META_VISIT_TYPE,
			self::META_DRUG_NAME,
			self::META_DRUG_STRENGTH,
			self::META_DRUG_QUANTITY,
			self::META_DRUG_METRIC,
			self::META_DRUG_REFILLS,
			self::META_DRUG_NOTES,
			self::META_PRESCRIPTION_ONLY,
			self::META_DRUG_REFERENCE,
			self::META_NDC,
			self::META_IS_CONTROLLED,
			self::META_DOSAGE_FORM,
			self::META_SIG,
		);
	}

	/**
	 * Resolve the effective configuration for a product, applying variation
	 * overrides on top of the parent product's values.
	 *
	 * A variation value overrides the parent only when it is a non-empty string.
	 *
	 * @param WC_Product|null $product Product or variation.
	 * @return array<string,string>
	 */
	public function config( ?WC_Product $product ): array {
		$config = array_fill_keys( self::keys(), '' );

		if ( ! $product instanceof WC_Product ) {
			return $config;
		}

		$parent = null;

		if ( $product->is_type( 'variation' ) ) {
			$parent_id = $product->get_parent_id();
			$parent    = $parent_id ? wc_get_product( $parent_id ) : null;
		}

		foreach ( self::keys() as $key ) {
			$value = '';

			if ( $parent instanceof WC_Product ) {
				$value = (string) $parent->get_meta( $key, true );
			}

			$own = (string) $product->get_meta( $key, true );

			if ( '' !== trim( $own ) ) {
				$value = $own;
			}

			$config[ $key ] = trim( $value );
		}

		return $config;
	}

	/**
	 * Whether a product (or its parent) has the integration enabled.
	 *
	 * @param WC_Product|null $product Product.
	 */
	public function is_enabled( ?WC_Product $product ): bool {
		$config = $this->config( $product );
		return 'yes' === $config[ self::META_ENABLED ];
	}

	/**
	 * Whether an order line item should be sent to eMedical.
	 *
	 * @param WC_Order_Item_Product $item  Line item.
	 * @param WC_Order              $order Order.
	 */
	public function is_eligible_item( WC_Order_Item_Product $item, WC_Order $order ): bool {
		$product  = $item->get_product();
		$eligible = $this->is_enabled( $product );

		/**
		 * Filter whether a single order line is an eMedical treatment.
		 *
		 * @param bool                  $eligible Current decision.
		 * @param WC_Order_Item_Product $item     Line item.
		 * @param WC_Order              $order    Order.
		 */
		return (bool) apply_filters( 'wc_emed_is_eligible_item', $eligible, $item, $order );
	}

	/**
	 * All eligible line items on an order.
	 *
	 * @param WC_Order $order Order.
	 * @return WC_Order_Item_Product[]
	 */
	public function eligible_items( WC_Order $order ): array {
		$items = array();

		foreach ( $order->get_items() as $item ) {
			if ( ! $item instanceof WC_Order_Item_Product ) {
				continue;
			}

			if ( $this->is_eligible_item( $item, $order ) ) {
				$items[] = $item;
			}
		}

		return $items;
	}

	/**
	 * Whether an order contains at least one eMedical treatment.
	 *
	 * @param WC_Order $order Order.
	 */
	public function order_has_eligible_items( WC_Order $order ): bool {
		return array() !== $this->eligible_items( $order );
	}

	/**
	 * Whether a cart currently holds an eMedical treatment (used by Workflow B).
	 *
	 * @return bool
	 */
	public function cart_has_eligible_items(): bool {
		if ( ! function_exists( 'WC' ) || ! WC()->cart ) {
			return false;
		}

		foreach ( WC()->cart->get_cart() as $line ) {
			$product = isset( $line['data'] ) && $line['data'] instanceof WC_Product ? $line['data'] : null;

			if ( $this->is_enabled( $product ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * The VisitType for an order: the first non-empty configured value across
	 * its eligible items. eMed accepts a single VisitType per visit.
	 *
	 * @param WC_Order $order Order.
	 */
	public function visit_type( WC_Order $order ): string {
		$visit_type = '';

		foreach ( $this->eligible_items( $order ) as $item ) {
			$config = $this->config( $item->get_product() );

			if ( '' !== $config[ self::META_VISIT_TYPE ] ) {
				$visit_type = $config[ self::META_VISIT_TYPE ];
				break;
			}
		}

		/**
		 * Filter the VisitType sent to eMedical.
		 *
		 * @param string   $visit_type Resolved visit type.
		 * @param WC_Order $order      Order.
		 */
		return (string) apply_filters( 'wc_emed_visit_type', $visit_type, $order );
	}

	/**
	 * Whether any eligible item on the order is flagged PrescriptionOnly.
	 *
	 * @param WC_Order $order Order.
	 */
	public function is_prescription_only( WC_Order $order ): bool {
		foreach ( $this->eligible_items( $order ) as $item ) {
			$config = $this->config( $item->get_product() );

			if ( 'yes' === $config[ self::META_PRESCRIPTION_ONLY ] ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * A human label for an item, for admin display only.
	 *
	 * @param WC_Order_Item_Product $item Item.
	 */
	public function item_label( WC_Order_Item_Product $item ): string {
		$product = $item->get_product();
		$name    = $product instanceof WC_Product ? $product->get_name() : $item->get_name();

		return (string) $name;
	}
}
