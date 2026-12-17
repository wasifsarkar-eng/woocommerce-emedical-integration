<?php
/**
 * "eMedical" product data tab and variation fields.
 *
 * Every clinical value is entered explicitly by an administrator. Nothing is
 * derived from price, product title or cart quantity.
 *
 * @package WCEMed
 */

declare( strict_types=1 );

namespace WCEMed\Admin;

use WCEMed\Product_Mapping;
use WCEMed\Settings;

defined( 'ABSPATH' ) || exit;

/**
 * Product_Data.
 */
class Product_Data {

	/**
	 * Settings.
	 *
	 * @var Settings
	 */
	private $settings;

	/**
	 * Constructor.
	 *
	 * @param Settings $settings Settings.
	 */
	public function __construct( Settings $settings ) {
		$this->settings = $settings;
	}

	/**
	 * Register hooks.
	 */
	public function register_hooks(): void {
		add_filter( 'woocommerce_product_data_tabs', array( $this, 'add_tab' ) );
		add_action( 'woocommerce_product_data_panels', array( $this, 'render_panel' ) );
		add_action( 'woocommerce_admin_process_product_object', array( $this, 'save_product' ), 10, 1 );

		add_action( 'woocommerce_product_after_variable_attributes', array( $this, 'render_variation_fields' ), 10, 3 );
		add_action( 'woocommerce_save_product_variation', array( $this, 'save_variation' ), 10, 2 );
	}

	/**
	 * Add the product data tab.
	 *
	 * @param array<string,mixed> $tabs Tabs.
	 * @return array<string,mixed>
	 */
	public function add_tab( $tabs ) {
		$tabs['wc_emed'] = array(
			'label'    => __( 'eMedical', 'woocommerce-emedical-integration' ),
			'target'   => 'wc_emed_product_data',
			'class'    => array(),
			'priority' => 80,
		);

		return $tabs;
	}

	/**
	 * Render the panel for simple and variable products.
	 */
	public function render_panel(): void {
		global $post;

		$product = $post ? wc_get_product( $post->ID ) : null;
		$get     = static function ( string $key ) use ( $product ): string {
			return $product ? (string) $product->get_meta( $key, true ) : '';
		};

		echo '<div id="wc_emed_product_data" class="panel woocommerce_options_panel hidden">';

		echo '<div class="options_group">';

		woocommerce_wp_checkbox(
			array(
				'id'          => Product_Mapping::META_ENABLED,
				'value'       => $get( Product_Mapping::META_ENABLED ),
				'label'       => __( 'Enable eMedical integration', 'woocommerce-emedical-integration' ),
				'description' => __( 'Orders containing this product are sent to eMedical Health for clinical review.', 'woocommerce-emedical-integration' ),
			)
		);

		woocommerce_wp_text_input(
			array(
				'id'          => Product_Mapping::META_VISIT_TYPE,
				'value'       => $get( Product_Mapping::META_VISIT_TYPE ),
				'label'       => __( 'Visit type', 'woocommerce-emedical-integration' ),
				'placeholder' => __( 'e.g. Weightloss', 'woocommerce-emedical-integration' ),
				'desc_tip'    => true,
				'description' => __( 'Free text agreed with your clinic. Sent as VisitType. The first eligible item on an order supplies it.', 'woocommerce-emedical-integration' ),
			)
		);

		echo '</div><div class="options_group">';

		echo '<p class="form-field"><strong>' . esc_html__( 'Medication mapping', 'woocommerce-emedical-integration' ) . '</strong><br />';
		echo '<span class="description">' . esc_html__( 'These values are sent exactly as entered. The plugin never infers a dose, quantity or strength from the product name, price or the quantity ordered.', 'woocommerce-emedical-integration' ) . '</span></p>';

		woocommerce_wp_text_input(
			array(
				'id'          => Product_Mapping::META_DRUG_NAME,
				'value'       => $get( Product_Mapping::META_DRUG_NAME ),
				'label'       => __( 'Drug name', 'woocommerce-emedical-integration' ),
				'placeholder' => __( 'e.g. Semaglutide 2.5mg/mL', 'woocommerce-emedical-integration' ),
				'desc_tip'    => true,
				'description' => __( 'Required when the integration is enabled. Sent as Drug[].Name.', 'woocommerce-emedical-integration' ),
			)
		);

		woocommerce_wp_text_input(
			array(
				'id'    => Product_Mapping::META_DRUG_STRENGTH,
				'value' => $get( Product_Mapping::META_DRUG_STRENGTH ),
				'label' => __( 'Strength', 'woocommerce-emedical-integration' ),
			)
		);

		woocommerce_wp_text_input(
			array(
				'id'          => Product_Mapping::META_DRUG_QUANTITY,
				'value'       => $get( Product_Mapping::META_DRUG_QUANTITY ),
				'label'       => __( 'Quantity', 'woocommerce-emedical-integration' ),
				'desc_tip'    => true,
				'description' => __( 'The dispensed quantity for one purchase of this product. Not the WooCommerce cart quantity.', 'woocommerce-emedical-integration' ),
			)
		);

		woocommerce_wp_text_input(
			array(
				'id'          => Product_Mapping::META_DRUG_METRIC,
				'value'       => $get( Product_Mapping::META_DRUG_METRIC ),
				'label'       => __( 'Metric', 'woocommerce-emedical-integration' ),
				'placeholder' => __( 'e.g. mL', 'woocommerce-emedical-integration' ),
			)
		);

		woocommerce_wp_text_input(
			array(
				'id'                => Product_Mapping::META_DRUG_REFILLS,
				'value'             => $get( Product_Mapping::META_DRUG_REFILLS ),
				'label'             => __( 'Refills', 'woocommerce-emedical-integration' ),
				'type'              => 'number',
				'custom_attributes' => array(
					'min'  => '0',
					'max'  => '99',
					'step' => '1',
				),
			)
		);

		woocommerce_wp_textarea_input(
			array(
				'id'    => Product_Mapping::META_DRUG_NOTES,
				'value' => $get( Product_Mapping::META_DRUG_NOTES ),
				'label' => __( 'Drug notes', 'woocommerce-emedical-integration' ),
				'rows'  => 3,
			)
		);

		woocommerce_wp_text_input(
			array(
				'id'          => Product_Mapping::META_DRUG_REFERENCE,
				'value'       => $get( Product_Mapping::META_DRUG_REFERENCE ),
				'label'       => __( 'eMedical drug reference', 'woocommerce-emedical-integration' ),
				'desc_tip'    => true,
				'description' => __( 'Optional internal reference for your own records. Not currently part of the documented eMedical request.', 'woocommerce-emedical-integration' ),
			)
		);

		woocommerce_wp_checkbox(
			array(
				'id'          => Product_Mapping::META_PRESCRIPTION_ONLY,
				'value'       => $get( Product_Mapping::META_PRESCRIPTION_ONLY ),
				'label'       => __( 'Prescription only', 'woocommerce-emedical-integration' ),
				'description' => __( 'Sends PrescriptionOnly = true, so eMedical returns a signed prescription instead of dispensing.', 'woocommerce-emedical-integration' ),
			)
		);

		echo '</div>';

		if ( Settings::MODE_EXTERNAL === $this->settings->mode() ) {
			echo '<div class="options_group">';
			echo '<p class="form-field"><strong>' . esc_html__( 'External Prescription mode', 'woocommerce-emedical-integration' ) . '</strong></p>';

			woocommerce_wp_text_input(
				array(
					'id'    => Product_Mapping::META_NDC,
					'value' => $get( Product_Mapping::META_NDC ),
					'label' => __( 'NDC', 'woocommerce-emedical-integration' ),
				)
			);

			woocommerce_wp_text_input(
				array(
					'id'    => Product_Mapping::META_DOSAGE_FORM,
					'value' => $get( Product_Mapping::META_DOSAGE_FORM ),
					'label' => __( 'Dosage form', 'woocommerce-emedical-integration' ),
				)
			);

			woocommerce_wp_textarea_input(
				array(
					'id'          => Product_Mapping::META_SIG,
					'value'       => $get( Product_Mapping::META_SIG ),
					'label'       => __( 'Sig', 'woocommerce-emedical-integration' ),
					'rows'        => 3,
					'desc_tip'    => true,
					'description' => __( 'Directions exactly as written by the authorised prescriber. Required in External Prescription mode.', 'woocommerce-emedical-integration' ),
				)
			);

			woocommerce_wp_checkbox(
				array(
					'id'          => Product_Mapping::META_IS_CONTROLLED,
					'value'       => $get( Product_Mapping::META_IS_CONTROLLED ),
					'label'       => __( 'Controlled substance', 'woocommerce-emedical-integration' ),
					'description' => __( 'eMedical requires a prescriber DEA number and a patient photo ID for controlled substances.', 'woocommerce-emedical-integration' ),
				)
			);

			echo '</div>';
		}

		echo '</div>';
	}

	/**
	 * Save the parent product mapping.
	 *
	 * @param \WC_Product $product Product object.
	 */
	public function save_product( $product ): void {
		if ( ! $product instanceof \WC_Product || ! current_user_can( 'edit_product', $product->get_id() ) ) {
			return;
		}

		// WooCommerce verifies the product nonce before this hook runs.
		// phpcs:disable WordPress.Security.NonceVerification.Missing
		foreach ( $this->checkbox_keys() as $key ) {
			$product->update_meta_data( $key, isset( $_POST[ $key ] ) ? 'yes' : 'no' );
		}

		foreach ( $this->text_keys() as $key => $multiline ) {
			if ( ! isset( $_POST[ $key ] ) ) {
				continue;
			}

			$value = wp_unslash( $_POST[ $key ] );
			$value = $multiline ? sanitize_textarea_field( (string) $value ) : sanitize_text_field( (string) $value );

			$product->update_meta_data( $key, $value );
		}
		// phpcs:enable WordPress.Security.NonceVerification.Missing
	}

	/**
	 * Render the variation-level override fields.
	 *
	 * @param int      $loop           Loop index.
	 * @param array    $variation_data Legacy variation data.
	 * @param \WP_Post $variation      Variation post.
	 */
	public function render_variation_fields( $loop, $variation_data, $variation ): void {
		unset( $variation_data );

		$product = wc_get_product( $variation->ID );

		if ( ! $product ) {
			return;
		}

		$get = static function ( string $key ) use ( $product ): string {
			return (string) $product->get_meta( $key, true );
		};

		echo '<div class="wc-emed-variation-fields">';
		echo '<p class="form-row form-row-full"><strong>' . esc_html__( 'eMedical overrides', 'woocommerce-emedical-integration' ) . '</strong><br />';
		echo '<span class="description">' . esc_html__( 'Leave a field blank to inherit the parent product value.', 'woocommerce-emedical-integration' ) . '</span></p>';

		woocommerce_wp_select(
			array(
				'id'            => Product_Mapping::META_ENABLED . '[' . $loop . ']',
				'name'          => Product_Mapping::META_ENABLED . '[' . $loop . ']',
				'value'         => $get( Product_Mapping::META_ENABLED ),
				'label'         => __( 'eMedical integration', 'woocommerce-emedical-integration' ),
				'wrapper_class' => 'form-row form-row-first',
				'options'       => array(
					''    => __( 'Inherit from parent', 'woocommerce-emedical-integration' ),
					'yes' => __( 'Enabled', 'woocommerce-emedical-integration' ),
					'no'  => __( 'Disabled', 'woocommerce-emedical-integration' ),
				),
			)
		);

		$text_fields = array(
			Product_Mapping::META_VISIT_TYPE    => __( 'Visit type', 'woocommerce-emedical-integration' ),
			Product_Mapping::META_DRUG_NAME     => __( 'Drug name', 'woocommerce-emedical-integration' ),
			Product_Mapping::META_DRUG_STRENGTH => __( 'Strength', 'woocommerce-emedical-integration' ),
			Product_Mapping::META_DRUG_QUANTITY => __( 'Quantity', 'woocommerce-emedical-integration' ),
			Product_Mapping::META_DRUG_METRIC   => __( 'Metric', 'woocommerce-emedical-integration' ),
			Product_Mapping::META_DRUG_REFILLS  => __( 'Refills', 'woocommerce-emedical-integration' ),
		);

		$index = 0;

		foreach ( $text_fields as $key => $label ) {
			woocommerce_wp_text_input(
				array(
					'id'            => $key . '[' . $loop . ']',
					'name'          => $key . '[' . $loop . ']',
					'value'         => $get( $key ),
					'label'         => $label,
					'wrapper_class' => 0 === $index % 2 ? 'form-row form-row-first' : 'form-row form-row-last',
				)
			);

			++$index;
		}

		woocommerce_wp_textarea_input(
			array(
				'id'            => Product_Mapping::META_DRUG_NOTES . '[' . $loop . ']',
				'name'          => Product_Mapping::META_DRUG_NOTES . '[' . $loop . ']',
				'value'         => $get( Product_Mapping::META_DRUG_NOTES ),
				'label'         => __( 'Drug notes', 'woocommerce-emedical-integration' ),
				'wrapper_class' => 'form-row form-row-full',
				'rows'          => 2,
			)
		);

		woocommerce_wp_select(
			array(
				'id'            => Product_Mapping::META_PRESCRIPTION_ONLY . '[' . $loop . ']',
				'name'          => Product_Mapping::META_PRESCRIPTION_ONLY . '[' . $loop . ']',
				'value'         => $get( Product_Mapping::META_PRESCRIPTION_ONLY ),
				'label'         => __( 'Prescription only', 'woocommerce-emedical-integration' ),
				'wrapper_class' => 'form-row form-row-full',
				'options'       => array(
					''    => __( 'Inherit from parent', 'woocommerce-emedical-integration' ),
					'yes' => __( 'Yes', 'woocommerce-emedical-integration' ),
					'no'  => __( 'No', 'woocommerce-emedical-integration' ),
				),
			)
		);

		echo '</div>';
	}

	/**
	 * Save variation overrides.
	 *
	 * @param int $variation_id Variation id.
	 * @param int $loop         Loop index.
	 */
	public function save_variation( $variation_id, $loop ): void {
		$variation = wc_get_product( (int) $variation_id );

		if ( ! $variation || ! current_user_can( 'edit_product', (int) $variation_id ) ) {
			return;
		}

		// WooCommerce verifies its own nonce before firing this hook.
		// phpcs:disable WordPress.Security.NonceVerification.Missing
		$keys = array(
			Product_Mapping::META_ENABLED           => false,
			Product_Mapping::META_VISIT_TYPE        => false,
			Product_Mapping::META_DRUG_NAME         => false,
			Product_Mapping::META_DRUG_STRENGTH     => false,
			Product_Mapping::META_DRUG_QUANTITY     => false,
			Product_Mapping::META_DRUG_METRIC       => false,
			Product_Mapping::META_DRUG_REFILLS      => false,
			Product_Mapping::META_DRUG_NOTES        => true,
			Product_Mapping::META_PRESCRIPTION_ONLY => false,
		);

		foreach ( $keys as $key => $multiline ) {
			if ( ! isset( $_POST[ $key ][ $loop ] ) ) {
				continue;
			}

			$value = wp_unslash( $_POST[ $key ][ $loop ] );
			$value = $multiline ? sanitize_textarea_field( (string) $value ) : sanitize_text_field( (string) $value );

			$variation->update_meta_data( $key, $value );
		}
		// phpcs:enable WordPress.Security.NonceVerification.Missing

		$variation->save();
	}

	/**
	 * Checkbox meta keys on the parent product.
	 *
	 * @return string[]
	 */
	private function checkbox_keys(): array {
		return array(
			Product_Mapping::META_ENABLED,
			Product_Mapping::META_PRESCRIPTION_ONLY,
			Product_Mapping::META_IS_CONTROLLED,
		);
	}

	/**
	 * Text meta keys on the parent product, mapped to "is multiline".
	 *
	 * @return array<string,bool>
	 */
	private function text_keys(): array {
		return array(
			Product_Mapping::META_VISIT_TYPE     => false,
			Product_Mapping::META_DRUG_NAME      => false,
			Product_Mapping::META_DRUG_STRENGTH  => false,
			Product_Mapping::META_DRUG_QUANTITY  => false,
			Product_Mapping::META_DRUG_METRIC    => false,
			Product_Mapping::META_DRUG_REFILLS   => false,
			Product_Mapping::META_DRUG_NOTES     => true,
			Product_Mapping::META_DRUG_REFERENCE => false,
			Product_Mapping::META_NDC            => false,
			Product_Mapping::META_DOSAGE_FORM    => false,
			Product_Mapping::META_SIG            => true,
		);
	}
}
