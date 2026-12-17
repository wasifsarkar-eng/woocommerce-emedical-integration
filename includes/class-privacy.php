<?php
/**
 * WordPress personal-data exporter and eraser.
 *
 * The eraser deliberately refuses to remove records while the retention lock is
 * on, because dispensing records frequently must be retained for a period set
 * by law rather than by the customer. Site owners are told this in the README.
 *
 * @package WCEMed
 */

declare( strict_types=1 );

namespace WCEMed;

use WC_Order;

defined( 'ABSPATH' ) || exit;

/**
 * Privacy.
 */
class Privacy {

	/**
	 * Settings.
	 *
	 * @var Settings
	 */
	private $settings;

	/**
	 * Intake fields.
	 *
	 * @var Intake_Fields
	 */
	private $fields;

	/**
	 * File store.
	 *
	 * @var File_Store
	 */
	private $files;

	/**
	 * Constructor.
	 *
	 * @param Settings      $settings Settings.
	 * @param Intake_Fields $fields   Intake fields.
	 * @param File_Store    $files    File store.
	 */
	public function __construct( Settings $settings, Intake_Fields $fields, File_Store $files ) {
		$this->settings = $settings;
		$this->fields   = $fields;
		$this->files    = $files;
	}

	/**
	 * Register hooks.
	 */
	public function register_hooks(): void {
		add_filter( 'wp_privacy_personal_data_exporters', array( $this, 'register_exporter' ) );
		add_filter( 'wp_privacy_personal_data_erasers', array( $this, 'register_eraser' ) );
		add_action( 'admin_init', array( $this, 'add_privacy_policy_content' ) );
	}

	/**
	 * Register the exporter.
	 *
	 * @param array<string,mixed> $exporters Exporters.
	 * @return array<string,mixed>
	 */
	public function register_exporter( $exporters ) {
		$exporters['wc-emedical-integration'] = array(
			'exporter_friendly_name' => __( 'eMedical integration data', 'woocommerce-emedical-integration' ),
			'callback'               => array( $this, 'export' ),
		);

		return $exporters;
	}

	/**
	 * Register the eraser.
	 *
	 * @param array<string,mixed> $erasers Erasers.
	 * @return array<string,mixed>
	 */
	public function register_eraser( $erasers ) {
		$erasers['wc-emedical-integration'] = array(
			'eraser_friendly_name' => __( 'eMedical integration data', 'woocommerce-emedical-integration' ),
			'callback'             => array( $this, 'erase' ),
		);

		return $erasers;
	}

	/**
	 * Export eMedical data associated with an email address.
	 *
	 * @param string $email_address Email address.
	 * @param int    $page          Page number.
	 * @return array<string,mixed>
	 */
	public function export( $email_address, $page = 1 ): array {
		$page   = max( 1, (int) $page );
		$orders = $this->orders_for_email( (string) $email_address, $page );
		$items  = array();

		foreach ( $orders as $order ) {
			$data = array(
				array(
					'name'  => __( 'Order', 'woocommerce-emedical-integration' ),
					'value' => $order->get_order_number(),
				),
				array(
					'name'  => __( 'eMedical patient ID', 'woocommerce-emedical-integration' ),
					'value' => (string) $order->get_meta( Order_Meta::PATIENT_ID, true ),
				),
				array(
					'name'  => __( 'eMedical visit ID', 'woocommerce-emedical-integration' ),
					'value' => Order_Meta::visit_id( $order ),
				),
				array(
					'name'  => __( 'Integration status', 'woocommerce-emedical-integration' ),
					'value' => Order_Meta::state_label( Order_Meta::state( $order ) ),
				),
				array(
					'name'  => __( 'Consultation status', 'woocommerce-emedical-integration' ),
					'value' => (string) $order->get_meta( Order_Meta::LAST_STATUS, true ),
				),
			);

			$intake = $order->get_meta( Order_Meta::INTAKE, true );

			if ( is_array( $intake ) ) {
				foreach ( $this->fields->definitions() as $id => $definition ) {
					if ( ! array_key_exists( $id, $intake ) ) {
						continue;
					}

					$data[] = array(
						'name'  => (string) $definition['label'],
						'value' => $this->stringify( $intake[ $id ] ),
					);
				}
			}

			$items[] = array(
				'group_id'    => 'wc-emedical',
				'group_label' => __( 'eMedical integration', 'woocommerce-emedical-integration' ),
				'item_id'     => 'wc-emedical-order-' . $order->get_id(),
				'data'        => $data,
			);
		}

		return array(
			'data' => $items,
			'done' => count( $orders ) < 10,
		);
	}

	/**
	 * Erase eMedical medical data associated with an email address.
	 *
	 * @param string $email_address Email address.
	 * @param int    $page          Page number.
	 * @return array<string,mixed>
	 */
	public function erase( $email_address, $page = 1 ): array {
		$page     = max( 1, (int) $page );
		$messages = array();
		$removed  = false;
		$retained = false;

		if ( 'yes' === $this->settings->get( 'retention_lock', 'no' ) ) {
			return array(
				'items_removed'  => false,
				'items_retained' => true,
				'messages'       => array(
					__( 'eMedical integration records were retained because the retention lock is enabled in WooCommerce → eMedical → Data. Disable it only if you are certain no legal or clinical retention obligation applies.', 'woocommerce-emedical-integration' ),
				),
				'done'           => true,
			);
		}

		$orders = $this->orders_for_email( (string) $email_address, $page );

		foreach ( $orders as $order ) {
			$intake = $order->get_meta( Order_Meta::INTAKE, true );

			if ( is_array( $intake ) ) {
				$this->files->delete_intake_files( $intake );
			}

			$order->delete_meta_data( Order_Meta::INTAKE );
			$order->delete_meta_data( Order_Meta::INTAKE_TOKEN );
			$order->delete_meta_data( Order_Meta::INTAKE_DATE );
			$order->delete_meta_data( Order_Meta::INTAKE_COMPLETE );
			$order->delete_meta_data( Order_Meta::LAST_RESULT );
			$order->save();

			$removed = true;

			// The Visit ID and patient ID are integration keys, not medical
			// content; they stay so the clinic can reconcile its own records.
			$retained = true;
		}

		if ( $retained ) {
			$messages[] = __( 'eMedical patient and visit identifiers were retained so the dispensing clinic can reconcile its own records. Medical intake answers and uploaded documents were removed.', 'woocommerce-emedical-integration' );
		}

		return array(
			'items_removed'  => $removed,
			'items_retained' => $retained,
			'messages'       => $messages,
			'done'           => count( $orders ) < 10,
		);
	}

	/**
	 * Suggest privacy policy text.
	 */
	public function add_privacy_policy_content(): void {
		if ( ! function_exists( 'wp_add_privacy_policy_content' ) ) {
			return;
		}

		$content = '<p>' . __( 'When you order a treatment that requires a clinical review, we collect the medical information shown on our medical intake form and transmit it to our telehealth partner, eMedical Health, so that a licensed prescriber can review your request. This may include your date of birth, sex, height, weight, allergies, medical conditions, current medications, questionnaire answers and, where required, identity or clinical photographs.', 'woocommerce-emedical-integration' ) . '</p>'
			. '<p>' . __( 'This information is stored with your order and, where documents are uploaded, in a protected area of this site. Uploaded documents are deleted once they have been transmitted, unless retention has been enabled. We retain the resulting consultation and prescription identifiers for as long as required for clinical and legal record-keeping.', 'woocommerce-emedical-integration' ) . '</p>';

		wp_add_privacy_policy_content( __( 'WooCommerce eMedical Health Integration', 'woocommerce-emedical-integration' ), wp_kses_post( $content ) );
	}

	/**
	 * Orders belonging to an email address, one page at a time.
	 *
	 * @param string $email Email address.
	 * @param int    $page  Page.
	 * @return WC_Order[]
	 */
	private function orders_for_email( string $email, int $page ): array {
		if ( '' === $email || ! is_email( $email ) ) {
			return array();
		}

		$orders = wc_get_orders(
			array(
				'billing_email' => $email,
				'limit'         => 10,
				'page'          => $page,
				'status'        => 'any',
				'type'          => 'shop_order',
				'return'        => 'objects',
			)
		);

		if ( ! is_array( $orders ) ) {
			return array();
		}

		return array_values(
			array_filter(
				$orders,
				static function ( $order ) {
					return $order instanceof WC_Order && '' !== (string) $order->get_meta( Order_Meta::PATIENT_ID, true );
				}
			)
		);
	}

	/**
	 * Render a stored intake value for the export file.
	 *
	 * @param mixed $value Value.
	 */
	private function stringify( $value ): string {
		if ( is_bool( $value ) ) {
			return $value ? __( 'Yes', 'woocommerce-emedical-integration' ) : __( 'No', 'woocommerce-emedical-integration' );
		}

		if ( is_array( $value ) ) {
			if ( isset( $value['name'] ) ) {
				return sprintf(
					/* translators: %s: original file name. */
					__( 'Uploaded document: %s', 'woocommerce-emedical-integration' ),
					(string) $value['name']
				);
			}

			$parts = array();

			foreach ( $value as $key => $entry ) {
				$parts[] = is_scalar( $entry ) ? $key . ': ' . (string) $entry : $this->stringify( $entry );
			}

			return implode( ' | ', $parts );
		}

		return is_scalar( $value ) ? (string) $value : '';
	}
}
