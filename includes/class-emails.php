<?php
/**
 * Optional, individually configurable customer notifications.
 *
 * All are disabled by default and none of them contains medical information —
 * only the fact that a step has happened, plus a secure link where relevant.
 *
 * @package WCEMed
 */

declare( strict_types=1 );

namespace WCEMed;

defined( 'ABSPATH' ) || exit;

/**
 * Emails.
 */
class Emails {

	/**
	 * Intake service, used to build secure links.
	 *
	 * @var Intake
	 */
	private $intake;

	/**
	 * Constructor.
	 *
	 * @param Intake $intake Intake service.
	 */
	public function __construct( Intake $intake ) {
		$this->intake = $intake;
	}

	/**
	 * Register hooks.
	 */
	public function register_hooks(): void {
		add_filter( 'woocommerce_email_classes', array( $this, 'register_email_classes' ) );
		add_filter( 'woocommerce_email_actions', array( $this, 'register_email_actions' ) );

		// Expose the secure intake URL to the email templates.
		add_filter( 'wc_emed_intake_url', array( $this, 'intake_url' ), 10, 2 );
	}

	/**
	 * Add the plugin's WC_Email implementations.
	 *
	 * @param array<string,\WC_Email> $emails Registered emails.
	 * @return array<string,\WC_Email>
	 */
	public function register_email_classes( $emails ) {
		if ( ! class_exists( 'WC_Email' ) ) {
			return $emails;
		}

		require_once WC_EMED_PLUGIN_DIR . 'includes/emails/email-classes.php';

		$emails['WC_Email_EMed_Intake_Required'] = new \WC_Email_EMed_Intake_Required();
		$emails['WC_Email_EMed_Clarification']   = new \WC_Email_EMed_Clarification();
		$emails['WC_Email_EMed_Approved']        = new \WC_Email_EMed_Approved();
		$emails['WC_Email_EMed_Shipped']         = new \WC_Email_EMed_Shipped();

		return $emails;
	}

	/**
	 * Register the actions WooCommerce should listen to for these emails.
	 *
	 * @param string[] $actions Actions.
	 * @return string[]
	 */
	public function register_email_actions( $actions ) {
		$actions[] = 'wc_emed_notify_intake_required';
		$actions[] = 'wc_emed_notify_clarification';
		$actions[] = 'wc_emed_notify_approved';
		$actions[] = 'wc_emed_notify_shipped';

		return $actions;
	}

	/**
	 * Provide the secure intake URL for an order.
	 *
	 * @param string    $url   Current value.
	 * @param \WC_Order $order Order.
	 */
	public function intake_url( $url, $order ) {
		if ( $order instanceof \WC_Order ) {
			return $this->intake->order_url( $order );
		}

		return $url;
	}
}
