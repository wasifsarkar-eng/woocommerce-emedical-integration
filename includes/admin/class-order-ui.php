<?php
/**
 * eMedical panel on the WooCommerce order screen.
 *
 * Registered for both the HPOS order screen and the legacy post screen.
 *
 * @package WCEMed
 */

declare( strict_types=1 );

namespace WCEMed\Admin;

use WC_Order;
use WCEMed\Intake;
use WCEMed\Order_Meta;
use WCEMed\Product_Mapping;
use WCEMed\Settings;
use WCEMed\Validator;

defined( 'ABSPATH' ) || exit;

/**
 * Order_Ui.
 */
class Order_Ui {

	/**
	 * Settings.
	 *
	 * @var Settings
	 */
	private $settings;

	/**
	 * Product mapping.
	 *
	 * @var Product_Mapping
	 */
	private $mapping;

	/**
	 * Validator.
	 *
	 * @var Validator
	 */
	private $validator;

	/**
	 * Intake service.
	 *
	 * @var Intake
	 */
	private $intake;

	/**
	 * Constructor.
	 *
	 * @param Settings        $settings  Settings.
	 * @param Product_Mapping $mapping   Product mapping.
	 * @param Validator       $validator Validator.
	 * @param Intake          $intake    Intake service.
	 */
	public function __construct( Settings $settings, Product_Mapping $mapping, Validator $validator, Intake $intake ) {
		$this->settings  = $settings;
		$this->mapping   = $mapping;
		$this->validator = $validator;
		$this->intake    = $intake;
	}

	/**
	 * Register hooks.
	 */
	public function register_hooks(): void {
		add_action( 'add_meta_boxes', array( $this, 'add_meta_box' ), 30 );
		add_filter( 'manage_woocommerce_page_wc-orders_columns', array( $this, 'add_column' ), 20 );
		add_filter( 'manage_edit-shop_order_columns', array( $this, 'add_column' ), 20 );
		add_action( 'manage_woocommerce_page_wc-orders_custom_column', array( $this, 'render_column' ), 20, 2 );
		add_action( 'manage_shop_order_posts_custom_column', array( $this, 'render_column' ), 20, 2 );
	}

	/**
	 * Register the metabox on whichever order screen is in use.
	 */
	public function add_meta_box(): void {
		$screens = array( 'shop_order' );

		if ( function_exists( 'wc_get_page_screen_id' ) ) {
			$hpos = wc_get_page_screen_id( 'shop-order' );

			if ( is_string( $hpos ) && '' !== $hpos ) {
				$screens[] = $hpos;
			}
		}

		foreach ( array_unique( $screens ) as $screen ) {
			add_meta_box(
				'wc-emed-order-panel',
				__( 'eMedical Health', 'woocommerce-emedical-integration' ),
				array( $this, 'render' ),
				$screen,
				'side',
				'default'
			);
		}
	}

	/**
	 * Render the panel.
	 *
	 * @param mixed $post_or_order Post or order object supplied by WordPress.
	 */
	public function render( $post_or_order ): void {
		$order = $post_or_order instanceof WC_Order ? $post_or_order : wc_get_order( is_object( $post_or_order ) ? ( $post_or_order->ID ?? 0 ) : 0 );

		if ( ! $order instanceof WC_Order ) {
			echo '<p>' . esc_html__( 'Order not available.', 'woocommerce-emedical-integration' ) . '</p>';
			return;
		}

		if ( ! current_user_can( Admin::CAPABILITY ) ) {
			echo '<p>' . esc_html__( 'You do not have permission to view this panel.', 'woocommerce-emedical-integration' ) . '</p>';
			return;
		}

		$eligible = $this->mapping->order_has_eligible_items( $order );
		$state    = Order_Meta::state( $order );
		$visit_id = Order_Meta::visit_id( $order );

		if ( ! $eligible && '' === $visit_id ) {
			echo '<p>' . esc_html__( 'This order contains no eMedical-enabled products.', 'woocommerce-emedical-integration' ) . '</p>';
			return;
		}

		echo '<div class="wc-emed-panel" data-order-id="' . esc_attr( (string) $order->get_id() ) . '">';

		printf(
			'<p class="wc-emed-state wc-emed-state--%1$s"><strong>%2$s</strong></p>',
			esc_attr( '' !== $state ? $state : 'none' ),
			esc_html( Order_Meta::state_label( $state ) )
		);

		$rows = array(
			__( 'Patient ID', 'woocommerce-emedical-integration' )         => (string) $order->get_meta( Order_Meta::PATIENT_ID, true ),
			__( 'Visit ID', 'woocommerce-emedical-integration' )           => $visit_id,
			__( 'Mode', 'woocommerce-emedical-integration' )               => $this->mode_label( (string) $order->get_meta( Order_Meta::MODE, true ) ),
			__( 'Visit type', 'woocommerce-emedical-integration' )         => (string) $order->get_meta( Order_Meta::VISIT_TYPE, true ),
			__( 'Consultation status', 'woocommerce-emedical-integration' ) => (string) $order->get_meta( Order_Meta::LAST_STATUS, true ),
			__( 'Prescriber', 'woocommerce-emedical-integration' )         => (string) $order->get_meta( Order_Meta::PRESCRIBER, true ),
			__( 'Pharmacy', 'woocommerce-emedical-integration' )           => (string) $order->get_meta( Order_Meta::PHARMACY, true ),
			__( 'Prescription status', 'woocommerce-emedical-integration' ) => (string) $order->get_meta( Order_Meta::SCRIPT_STATUS, true ),
			__( 'Script number', 'woocommerce-emedical-integration' )      => (string) $order->get_meta( Order_Meta::SCRIPT_NUMBER, true ),
			__( 'Shipping status', 'woocommerce-emedical-integration' )    => (string) $order->get_meta( Order_Meta::SHIP_STATUS, true ),
			__( 'Tracking number', 'woocommerce-emedical-integration' )    => (string) $order->get_meta( Order_Meta::TRACKING, true ),
			__( 'Ship date', 'woocommerce-emedical-integration' )          => (string) $order->get_meta( Order_Meta::SHIP_DATE, true ),
			__( 'Last sync', 'woocommerce-emedical-integration' )          => (string) $order->get_meta( Order_Meta::SYNC_DATE, true ),
			__( 'Last webhook', 'woocommerce-emedical-integration' )       => (string) $order->get_meta( Order_Meta::LAST_WEBHOOK, true ),
			__( 'eMedical last modified', 'woocommerce-emedical-integration' ) => (string) $order->get_meta( Order_Meta::LAST_MODIFIED, true ),
			__( 'Attempts', 'woocommerce-emedical-integration' )           => (string) $order->get_meta( Order_Meta::ATTEMPTS, true ),
		);

		echo '<table class="wc-emed-panel__table">';

		foreach ( $rows as $label => $value ) {
			if ( '' === trim( (string) $value ) ) {
				continue;
			}

			printf(
				'<tr><th>%s</th><td>%s</td></tr>',
				esc_html( (string) $label ),
				esc_html( (string) $value )
			);
		}

		echo '</table>';

		$this->render_scripts( $order );
		$this->render_intake_status( $order );

		$error = (string) $order->get_meta( Order_Meta::LAST_ERROR, true );

		if ( '' !== $error ) {
			printf(
				'<p class="wc-emed-panel__error"><strong>%s</strong><br /><span>%s</span></p>',
				esc_html__( 'Last error', 'woocommerce-emedical-integration' ),
				esc_html( $error )
			);
		}

		$this->render_actions( $order, $state, $visit_id );
		$this->render_last_result( $order );

		echo '<p class="wc-emed-panel__status" id="wc-emed-panel-status"></p>';
		echo '</div>';
	}

	/**
	 * Prescription lines returned by eMedical.
	 *
	 * @param WC_Order $order Order.
	 */
	private function render_scripts( WC_Order $order ): void {
		$scripts = $order->get_meta( Order_Meta::SCRIPTS, true );

		if ( ! is_array( $scripts ) || array() === $scripts ) {
			return;
		}

		echo '<h4>' . esc_html__( 'Prescriptions', 'woocommerce-emedical-integration' ) . '</h4>';
		echo '<ul class="wc-emed-scripts">';

		foreach ( $scripts as $script ) {
			if ( ! is_array( $script ) ) {
				continue;
			}

			$parts = array_filter(
				array(
					(string) ( $script['drug_name'] ?? '' ),
					(string) ( $script['order_status'] ?? '' ),
					'' !== (string) ( $script['tracking'] ?? '' )
						? sprintf(
							/* translators: %s: tracking number. */
							__( 'Tracking %s', 'woocommerce-emedical-integration' ),
							(string) $script['tracking']
						)
						: '',
				)
			);

			if ( array() === $parts ) {
				continue;
			}

			echo '<li>' . esc_html( implode( ' — ', $parts ) ) . '</li>';
		}

		echo '</ul>';
	}

	/**
	 * Intake completeness, and the secure link staff can resend.
	 *
	 * @param WC_Order $order Order.
	 */
	private function render_intake_status( WC_Order $order ): void {
		$complete = 'yes' === (string) $order->get_meta( Order_Meta::INTAKE_COMPLETE, true );
		$date     = (string) $order->get_meta( Order_Meta::INTAKE_DATE, true );

		echo '<h4>' . esc_html__( 'Medical intake', 'woocommerce-emedical-integration' ) . '</h4>';

		if ( $complete ) {
			printf(
				'<p>%s%s</p>',
				esc_html__( 'Complete.', 'woocommerce-emedical-integration' ),
				'' !== $date ? ' ' . esc_html( $date ) : ''
			);
		} else {
			$missing = $this->validator->validate_intake( $order );

			echo '<p>' . esc_html__( 'Incomplete.', 'woocommerce-emedical-integration' ) . '</p>';

			if ( is_wp_error( $missing ) ) {
				$data = $missing->get_error_data();

				if ( is_array( $data ) && ! empty( $data['missing'] ) && is_array( $data['missing'] ) ) {
					printf(
						'<p class="description">%s %s</p>',
						esc_html__( 'Missing:', 'woocommerce-emedical-integration' ),
						esc_html( implode( ', ', array_map( 'strval', $data['missing'] ) ) )
					);
				}
			}
		}

		printf(
			'<p><a href="%s" target="_blank" rel="noopener noreferrer">%s</a></p>',
			esc_url( $this->intake->order_url( $order ) ),
			esc_html__( 'Open the customer intake link', 'woocommerce-emedical-integration' )
		);

		echo '<p class="description">' . esc_html__( 'Medical answers are stored on the order and are never written to order notes or customer emails.', 'woocommerce-emedical-integration' ) . '</p>';
	}

	/**
	 * Action buttons, filtered to what is valid in the current state.
	 *
	 * @param WC_Order $order    Order.
	 * @param string   $state    Sync state.
	 * @param string   $visit_id Visit id.
	 */
	private function render_actions( WC_Order $order, string $state, string $visit_id ): void {
		$buttons = array();

		if ( '' === $visit_id && Order_Meta::STATE_NEEDS_RECON !== $state ) {
			$label = in_array( $state, array( Order_Meta::STATE_FAILED, Order_Meta::STATE_RETRYING ), true )
				? __( 'Retry sync', 'woocommerce-emedical-integration' )
				: __( 'Send to eMedical', 'woocommerce-emedical-integration' );

			$buttons[] = array(
				'action'  => 'send',
				'label'   => $label,
				'confirm' => 'confirmSend',
			);
		}

		if ( '' !== $visit_id ) {
			$buttons[] = array(
				'action' => 'refresh',
				'label'  => __( 'Refresh status', 'woocommerce-emedical-integration' ),
			);

			if ( Order_Meta::STATE_CANCELLED !== $state ) {
				$buttons[] = array(
					'action'  => 'cancel',
					'label'   => __( 'Cancel eMedical visit', 'woocommerce-emedical-integration' ),
					'confirm' => 'confirmCancel',
				);
			}
		}

		if ( Order_Meta::STATE_NEEDS_RECON === $state ) {
			$buttons[] = array(
				'action' => 'link_visit',
				'label'  => __( 'Link an existing Visit ID', 'woocommerce-emedical-integration' ),
				'prompt' => 'visitPrompt',
			);

			$buttons[] = array(
				'action' => 'clear_reconciliation',
				'label'  => __( 'No visit was created — allow resend', 'woocommerce-emedical-integration' ),
			);
		}

		if ( array() === $buttons ) {
			return;
		}

		echo '<div class="wc-emed-panel__actions">';

		if ( Order_Meta::STATE_NEEDS_RECON === $state ) {
			echo '<p class="wc-emed-panel__warning">' . esc_html__( 'The last submission timed out after it was transmitted, so a consultation may already exist. Check the eMedical portal before resending.', 'woocommerce-emedical-integration' ) . '</p>';
		}

		foreach ( $buttons as $button ) {
			printf(
				'<button type="button" class="button wc-emed-action" data-action="%1$s" %2$s %3$s>%4$s</button> ',
				esc_attr( (string) $button['action'] ),
				isset( $button['confirm'] ) ? 'data-confirm="' . esc_attr( (string) $button['confirm'] ) . '"' : '',
				isset( $button['prompt'] ) ? 'data-prompt="' . esc_attr( (string) $button['prompt'] ) . '"' : '',
				esc_html( (string) $button['label'] )
			);
		}

		if ( ! $order->is_paid() && '' === $visit_id ) {
			printf(
				'<p><label><input type="checkbox" class="wc-emed-override-paid" value="1" /> %s</label></p>',
				esc_html__( 'Send even though this order is not paid', 'woocommerce-emedical-integration' )
			);
		}

		echo '</div>';
	}

	/**
	 * The redacted last API result, collapsed by default.
	 *
	 * @param WC_Order $order Order.
	 */
	private function render_last_result( WC_Order $order ): void {
		$result = $order->get_meta( Order_Meta::LAST_RESULT, true );

		if ( ! is_array( $result ) || array() === $result ) {
			return;
		}

		$json = wp_json_encode( $result, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES );

		echo '<details class="wc-emed-panel__result"><summary>' . esc_html__( 'View last safe API result', 'woocommerce-emedical-integration' ) . '</summary>';
		echo '<pre>' . esc_html( is_string( $json ) ? $json : '' ) . '</pre>';
		echo '<p class="description">' . esc_html__( 'Credentials and medical content are removed from this record before it is stored.', 'woocommerce-emedical-integration' ) . '</p>';
		echo '</details>';
	}

	/**
	 * Add an "eMedical" column to the orders list.
	 *
	 * @param array<string,string> $columns Columns.
	 * @return array<string,string>
	 */
	public function add_column( $columns ) {
		if ( ! is_array( $columns ) ) {
			return $columns;
		}

		$columns['wc_emed_status'] = __( 'eMedical', 'woocommerce-emedical-integration' );

		return $columns;
	}

	/**
	 * Render the orders-list column.
	 *
	 * @param string       $column Column key.
	 * @param mixed        $value  Order object (HPOS) or post id (legacy).
	 */
	public function render_column( $column, $value ): void {
		if ( 'wc_emed_status' !== $column ) {
			return;
		}

		$order = $value instanceof WC_Order ? $value : wc_get_order( (int) $value );

		if ( ! $order instanceof WC_Order ) {
			return;
		}

		$state = Order_Meta::state( $order );

		if ( '' === $state ) {
			echo '&mdash;';
			return;
		}

		printf(
			'<span class="wc-emed-badge wc-emed-badge--%1$s">%2$s</span>',
			esc_attr( $state ),
			esc_html( Order_Meta::state_label( $state ) )
		);

		$status = (string) $order->get_meta( Order_Meta::LAST_STATUS, true );

		if ( '' !== $status ) {
			echo '<br /><small>' . esc_html( $status ) . '</small>';
		}
	}

	/**
	 * Human label for an integration mode.
	 *
	 * @param string $mode Mode.
	 */
	private function mode_label( string $mode ): string {
		if ( Settings::MODE_EXTERNAL === $mode ) {
			return __( 'External Prescription', 'woocommerce-emedical-integration' );
		}

		return '' !== $mode ? __( 'MOCT Consultation', 'woocommerce-emedical-integration' ) : '';
	}
}
