<?php
/**
 * Admin bootstrap: assets, notices and the AJAX router.
 *
 * Every AJAX entry point checks a capability and a nonce before doing anything.
 *
 * @package WCEMed
 */

declare( strict_types=1 );

namespace WCEMed\Admin;

use WCEMed\Api_Client;
use WCEMed\Logger;
use WCEMed\Order_Service;
use WCEMed\Redactor;
use WCEMed\Settings;

defined( 'ABSPATH' ) || exit;

/**
 * Admin.
 */
class Admin {

	public const CAPABILITY   = 'manage_woocommerce';
	public const NONCE_ACTION = 'wc_emed_admin';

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
	 * Order service.
	 *
	 * @var Order_Service
	 */
	private $orders;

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
	 * @param Api_Client    $api      API client.
	 * @param Order_Service $orders   Order service.
	 * @param Logger        $logger   Logger.
	 */
	public function __construct( Settings $settings, Api_Client $api, Order_Service $orders, Logger $logger ) {
		$this->settings = $settings;
		$this->api      = $api;
		$this->orders   = $orders;
		$this->logger   = $logger;
	}

	/**
	 * Register hooks.
	 */
	public function register_hooks(): void {
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue_assets' ) );
		add_action( 'admin_notices', array( $this, 'configuration_notice' ) );

		add_action( 'wp_ajax_wc_emed_test_connection', array( $this, 'ajax_test_connection' ) );
		add_action( 'wp_ajax_wc_emed_order_action', array( $this, 'ajax_order_action' ) );

		add_filter( 'plugin_action_links_' . WC_EMED_PLUGIN_BASENAME, array( $this, 'plugin_action_links' ) );
	}

	/**
	 * Enqueue admin assets on the screens that need them.
	 *
	 * @param string $hook Current admin page hook.
	 */
	public function enqueue_assets( $hook ): void {
		if ( ! $this->is_plugin_screen( (string) $hook ) ) {
			return;
		}

		wp_enqueue_style( 'wc-emed-admin', WC_EMED_PLUGIN_URL . 'admin/css/admin.css', array(), WC_EMED_VERSION );

		wp_enqueue_script( 'wc-emed-admin', WC_EMED_PLUGIN_URL . 'admin/js/admin.js', array( 'jquery' ), WC_EMED_VERSION, true );

		// Only a nonce and UI strings cross into JavaScript — never a credential.
		wp_localize_script(
			'wc-emed-admin',
			'wcEmedAdmin',
			array(
				'ajaxUrl' => admin_url( 'admin-ajax.php' ),
				'nonce'   => wp_create_nonce( self::NONCE_ACTION ),
				'i18n'    => array(
					'testing'      => __( 'Testing…', 'woocommerce-emedical-integration' ),
					'working'      => __( 'Working…', 'woocommerce-emedical-integration' ),
					'genericError' => __( 'The request could not be completed. Please try again.', 'woocommerce-emedical-integration' ),
					'confirmSend'  => __( 'Send this order to eMedical now?', 'woocommerce-emedical-integration' ),
					'confirmCancel' => __( 'Ask eMedical to cancel this visit? This cannot be undone from here.', 'woocommerce-emedical-integration' ),
					'visitPrompt'  => __( 'Enter the Visit ID shown in the eMedical portal for this order:', 'woocommerce-emedical-integration' ),
				),
			)
		);
	}

	/**
	 * Whether the current screen belongs to this plugin.
	 *
	 * @param string $hook Admin page hook.
	 */
	private function is_plugin_screen( string $hook ): bool {
		if ( in_array( $hook, array( 'post.php', 'post-new.php', 'woocommerce_page_wc-settings', 'woocommerce_page_wc-orders' ), true ) ) {
			return true;
		}

		if ( ! function_exists( 'get_current_screen' ) ) {
			return false;
		}

		$screen = get_current_screen();

		return $screen && in_array( $screen->id, array( 'shop_order', 'product', 'edit-shop_order' ), true );
	}

	/**
	 * Nudge the administrator when the integration is half-configured.
	 */
	public function configuration_notice(): void {
		if ( ! current_user_can( self::CAPABILITY ) ) {
			return;
		}

		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;

		if ( ! $screen || false === strpos( (string) $screen->id, 'woocommerce' ) ) {
			return;
		}

		if ( 'yes' !== $this->settings->get( 'enabled' ) ) {
			return;
		}

		$problems = array();

		if ( ! $this->settings->has_credentials() ) {
			$problems[] = __( 'API credentials are incomplete.', 'woocommerce-emedical-integration' );
		}

		if ( '' === $this->settings->webhook_secret() ) {
			$problems[] = __( 'No webhook signing secret is configured, so status updates from eMedical will be rejected.', 'woocommerce-emedical-integration' );
		}

		if ( array() === $problems ) {
			return;
		}

		printf(
			'<div class="notice notice-warning"><p><strong>%s</strong> %s <a href="%s">%s</a></p></div>',
			esc_html__( 'eMedical integration:', 'woocommerce-emedical-integration' ),
			esc_html( implode( ' ', $problems ) ),
			esc_url( admin_url( 'admin.php?page=wc-settings&tab=emedical' ) ),
			esc_html__( 'Review settings', 'woocommerce-emedical-integration' )
		);
	}

	/**
	 * Add a settings shortcut to the plugins list.
	 *
	 * @param string[] $links Existing links.
	 * @return string[]
	 */
	public function plugin_action_links( $links ) {
		$settings = sprintf(
			'<a href="%s">%s</a>',
			esc_url( admin_url( 'admin.php?page=wc-settings&tab=emedical' ) ),
			esc_html__( 'Settings', 'woocommerce-emedical-integration' )
		);

		array_unshift( $links, $settings );

		return $links;
	}

	/* ---------------------------------------------------------------------
	 * AJAX
	 * ------------------------------------------------------------------ */

	/**
	 * "Test eMedical Connection" button.
	 */
	public function ajax_test_connection(): void {
		$this->authorise();

		$response = $this->api->ping();

		if ( is_wp_error( $response ) ) {
			$code    = (string) $response->get_error_code();
			$message = Redactor::message( $response->get_error_message() );

			/*
			 * On /ping specifically, a 403 can never mean "not permitted for the
			 * current visit status" — there is no visit.
			 *
			 * eMedical answers 401 only when the Authorization header is absent
			 * entirely; every rejected credential returns the same 403, so the
			 * message must not single out any one field as the likely culprit.
			 */
			if ( Api_Client::ERR_FORBIDDEN === $code ) {
				$message = __( 'eMedical rejected these credentials (403). It returns the same response for a wrong API username, a wrong password, a Customer / clinic name it does not recognise, or an account that is not enabled for the public API — so any of those could be the cause. Confirm all three values with eMedical, and that public API access is active for this user. Note that the API username and password are issued by eMedical for API use and are not necessarily your eMedical website login. Enter the clinic name in plain text — the plugin Base64-encodes it for you.', 'woocommerce-emedical-integration' );
			}

			if ( Api_Client::ERR_AUTH_FAILED === $code ) {
				$message = __( 'eMedical received no usable Authorization header (401). Check that the API username and password are both saved.', 'woocommerce-emedical-integration' );
			}

			wp_send_json_error(
				array(
					'code'    => $code,
					'message' => $message,
				)
			);
		}

		$lines = array( __( 'Connection successful.', 'woocommerce-emedical-integration' ) );

		if ( ! empty( $response['account'] ) && is_scalar( $response['account'] ) ) {
			$lines[] = sprintf(
				/* translators: %s: API account name. */
				__( 'Authenticated account: %s', 'woocommerce-emedical-integration' ),
				sanitize_text_field( (string) $response['account'] )
			);
		}

		if ( ! empty( $response['clinic'] ) && is_scalar( $response['clinic'] ) ) {
			$lines[] = sprintf(
				/* translators: %s: clinic name. */
				__( 'Clinic: %s', 'woocommerce-emedical-integration' ),
				sanitize_text_field( (string) $response['clinic'] )
			);
		}

		if ( ! empty( $response['time'] ) && is_scalar( $response['time'] ) ) {
			$lines[] = sprintf(
				/* translators: %s: server time reported by eMedical. */
				__( 'eMedical server time: %s', 'woocommerce-emedical-integration' ),
				sanitize_text_field( (string) $response['time'] )
			);
		}

		wp_send_json_success( array( 'lines' => $lines ) );
	}

	/**
	 * Order panel actions.
	 */
	public function ajax_order_action(): void {
		$this->authorise();

		$order_id = isset( $_POST['order_id'] ) ? absint( wp_unslash( $_POST['order_id'] ) ) : 0;
		$action   = isset( $_POST['emed_action'] ) ? sanitize_key( wp_unslash( $_POST['emed_action'] ) ) : '';

		$order = wc_get_order( $order_id );

		if ( ! $order ) {
			wp_send_json_error( array( 'message' => __( 'Order not found.', 'woocommerce-emedical-integration' ) ) );
		}

		switch ( $action ) {
			case 'send':
			case 'retry':
				$override = isset( $_POST['override_paid'] ) && '1' === sanitize_text_field( wp_unslash( $_POST['override_paid'] ) );
				$result   = $this->orders->submit( $order_id, 1, ! $override );
				$message  = __( 'Order sent to eMedical.', 'woocommerce-emedical-integration' );
				break;

			case 'refresh':
				$result  = $this->orders->refresh_status( $order_id );
				$message = __( 'Status refreshed from eMedical.', 'woocommerce-emedical-integration' );
				break;

			case 'cancel':
				$result  = $this->orders->cancel( $order_id );
				$message = __( 'Cancellation request accepted by eMedical.', 'woocommerce-emedical-integration' );
				break;

			case 'link_visit':
				$visit_id = isset( $_POST['visit_id'] ) ? sanitize_text_field( wp_unslash( $_POST['visit_id'] ) ) : '';
				$result   = $this->orders->link_visit( $order_id, $visit_id );
				$message  = __( 'Visit linked to this order.', 'woocommerce-emedical-integration' );
				break;

			case 'clear_reconciliation':
				$result  = $this->orders->clear_reconciliation( $order_id );
				$message = __( 'Order cleared for resending.', 'woocommerce-emedical-integration' );
				break;

			default:
				wp_send_json_error( array( 'message' => __( 'Unknown action.', 'woocommerce-emedical-integration' ) ) );
				return;
		}

		if ( is_wp_error( $result ) ) {
			wp_send_json_error(
				array(
					'code'    => $result->get_error_code(),
					'message' => Redactor::message( $result->get_error_message() ),
				)
			);
		}

		$this->logger->info( sprintf( 'Admin action "%s" completed for order #%d.', $action, $order_id ) );

		wp_send_json_success( array( 'message' => $message ) );
	}

	/**
	 * Capability and nonce gate shared by every AJAX handler.
	 */
	private function authorise(): void {
		if ( ! current_user_can( self::CAPABILITY ) ) {
			wp_send_json_error( array( 'message' => __( 'You do not have permission to do that.', 'woocommerce-emedical-integration' ) ), 403 );
		}

		$nonce = isset( $_POST['nonce'] ) ? sanitize_text_field( wp_unslash( $_POST['nonce'] ) ) : '';

		if ( ! wp_verify_nonce( $nonce, self::NONCE_ACTION ) ) {
			wp_send_json_error( array( 'message' => __( 'Your session expired. Reload the page and try again.', 'woocommerce-emedical-integration' ) ), 403 );
		}
	}
}
