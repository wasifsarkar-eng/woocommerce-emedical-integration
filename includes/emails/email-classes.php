<?php
/**
 * WC_Email implementations for the eMedical integration.
 *
 * Required procedurally from WCEMed\Emails::register_email_classes(), which only
 * runs once WC_Email exists. None of these emails contains medical information.
 *
 * @package WCEMed
 */

defined( 'ABSPATH' ) || exit;

if ( ! class_exists( 'WC_Email' ) ) {
	return;
}

if ( ! class_exists( 'WC_Email_EMed_Base', false ) ) {

	/**
	 * Shared behaviour for the plugin's customer notifications.
	 */
	abstract class WC_Email_EMed_Base extends WC_Email {

		/**
		 * Optional call-to-action link.
		 *
		 * @var string
		 */
		protected $cta_url = '';

		/**
		 * Optional call-to-action label.
		 *
		 * @var string
		 */
		protected $cta_label = '';

		/**
		 * Constructor.
		 */
		public function __construct() {
			$this->customer_email = true;
			$this->template_html  = '';
			$this->template_plain = '';

			parent::__construct();
		}

		/**
		 * Send the notification for an order.
		 *
		 * @param int           $order_id Order id.
		 * @param WC_Order|null $order    Order object.
		 */
		public function trigger( $order_id, $order = null ) {
			$this->setup_locale();

			if ( ! $order instanceof WC_Order ) {
				$order = wc_get_order( (int) $order_id );
			}

			if ( $order instanceof WC_Order ) {
				$this->object    = $order;
				$this->recipient = $order->get_billing_email();

				$this->placeholders['{order_number}'] = $order->get_order_number();
				$this->placeholders['{order_date}']   = wc_format_datetime( $order->get_date_created() );
			}

			if ( $this->is_enabled() && $this->get_recipient() ) {
				$this->send( $this->get_recipient(), $this->get_subject(), $this->get_content(), $this->get_headers(), $this->get_attachments() );
			}

			$this->restore_locale();
		}

		/**
		 * Body text. Subclasses supply the sentences.
		 *
		 * @return string[]
		 */
		abstract protected function body_lines();

		/**
		 * HTML body.
		 */
		public function get_content_html() {
			ob_start();

			wc_get_template( 'emails/email-header.php', array( 'email_heading' => $this->get_heading() ) );

			foreach ( $this->body_lines() as $line ) {
				echo '<p>' . esc_html( $line ) . '</p>';
			}

			if ( '' !== $this->cta_url && '' !== $this->cta_label ) {
				printf(
					'<p><a class="button" href="%1$s">%2$s</a></p>',
					esc_url( $this->cta_url ),
					esc_html( $this->cta_label )
				);
			}

			if ( $this->object instanceof WC_Order ) {
				printf(
					'<p>%s</p>',
					esc_html(
						sprintf(
							/* translators: %s: order number. */
							__( 'Order %s', 'woocommerce-emedical-integration' ),
							(string) $this->object->get_order_number()
						)
					)
				);
			}

			if ( $this->get_additional_content() ) {
				echo wp_kses_post( wpautop( wptexturize( $this->get_additional_content() ) ) );
			}

			wc_get_template( 'emails/email-footer.php' );

			return (string) ob_get_clean();
		}

		/**
		 * Plain-text body.
		 */
		public function get_content_plain() {
			$lines = $this->body_lines();

			if ( '' !== $this->cta_url ) {
				$lines[] = $this->cta_url;
			}

			if ( $this->object instanceof WC_Order ) {
				$lines[] = sprintf(
					/* translators: %s: order number. */
					__( 'Order %s', 'woocommerce-emedical-integration' ),
					(string) $this->object->get_order_number()
				);
			}

			if ( $this->get_additional_content() ) {
				$lines[] = wp_strip_all_tags( $this->get_additional_content() );
			}

			return implode( "\n\n", $lines );
		}

		/**
		 * Settings form. Deliberately minimal and native.
		 */
		public function init_form_fields() {
			$this->form_fields = array(
				'enabled'            => array(
					'title'   => __( 'Enable/Disable', 'woocommerce-emedical-integration' ),
					'type'    => 'checkbox',
					'label'   => __( 'Enable this notification', 'woocommerce-emedical-integration' ),
					'default' => 'no',
				),
				'subject'            => array(
					'title'       => __( 'Subject', 'woocommerce-emedical-integration' ),
					'type'        => 'text',
					'desc_tip'    => true,
					'description' => __( 'Available placeholders: {site_title}, {order_number}, {order_date}', 'woocommerce-emedical-integration' ),
					'placeholder' => $this->get_default_subject(),
					'default'     => '',
				),
				'heading'            => array(
					'title'       => __( 'Email heading', 'woocommerce-emedical-integration' ),
					'type'        => 'text',
					'desc_tip'    => true,
					'description' => __( 'Available placeholders: {site_title}, {order_number}, {order_date}', 'woocommerce-emedical-integration' ),
					'placeholder' => $this->get_default_heading(),
					'default'     => '',
				),
				'additional_content' => array(
					'title'       => __( 'Additional content', 'woocommerce-emedical-integration' ),
					'type'        => 'textarea',
					'description' => __( 'Text appended to the end of the email. Do not include medical information here.', 'woocommerce-emedical-integration' ),
					'placeholder' => '',
					'default'     => '',
				),
				'email_type'         => array(
					'title'       => __( 'Email type', 'woocommerce-emedical-integration' ),
					'type'        => 'select',
					'description' => __( 'Choose which format of email to send.', 'woocommerce-emedical-integration' ),
					'default'     => 'html',
					'class'       => 'email_type wc-enhanced-select',
					'options'     => $this->get_email_type_options(),
				),
			);
		}
	}
}

if ( ! class_exists( 'WC_Email_EMed_Intake_Required', false ) ) {

	/**
	 * "We need your medical information" notification.
	 */
	class WC_Email_EMed_Intake_Required extends WC_Email_EMed_Base {

		/**
		 * Constructor.
		 */
		public function __construct() {
			$this->id             = 'wc_emed_intake_required';
			$this->title          = __( 'eMedical: medical information required', 'woocommerce-emedical-integration' );
			$this->description    = __( 'Sent when a paid order cannot be reviewed until the customer completes their medical intake.', 'woocommerce-emedical-integration' );
			$this->template_base  = '';

			parent::__construct();

			add_action( 'wc_emed_notify_intake_required_notification', array( $this, 'trigger' ), 10, 2 );
		}

		/**
		 * Default subject.
		 */
		public function get_default_subject() {
			return __( '[{site_title}]: Medical information needed for order {order_number}', 'woocommerce-emedical-integration' );
		}

		/**
		 * Default heading.
		 */
		public function get_default_heading() {
			return __( 'We need a little more information', 'woocommerce-emedical-integration' );
		}

		/**
		 * Trigger, adding the secure intake link.
		 *
		 * @param int           $order_id Order id.
		 * @param WC_Order|null $order    Order.
		 */
		public function trigger( $order_id, $order = null ) {
			if ( ! $order instanceof WC_Order ) {
				$order = wc_get_order( (int) $order_id );
			}

			/** This filter is documented in includes/class-emails.php */
			$this->cta_url   = (string) apply_filters( 'wc_emed_intake_url', '', $order );
			$this->cta_label = __( 'Complete medical intake', 'woocommerce-emedical-integration' );

			parent::trigger( $order_id, $order );
		}

		/**
		 * Body.
		 *
		 * @return string[]
		 */
		protected function body_lines() {
			return array(
				__( 'Thank you for your order. Before a prescriber can review it, we need you to complete a short medical information form.', 'woocommerce-emedical-integration' ),
				__( 'Use the secure link below. It is unique to your order — please do not share it.', 'woocommerce-emedical-integration' ),
			);
		}
	}
}

if ( ! class_exists( 'WC_Email_EMed_Clarification', false ) ) {

	/**
	 * "The prescriber needs more information" notification.
	 */
	class WC_Email_EMed_Clarification extends WC_Email_EMed_Base {

		/**
		 * Constructor.
		 */
		public function __construct() {
			$this->id            = 'wc_emed_clarification';
			$this->title         = __( 'eMedical: consultation requires clarification', 'woocommerce-emedical-integration' );
			$this->description   = __( 'Sent when the reviewing prescriber needs more information before deciding.', 'woocommerce-emedical-integration' );
			$this->template_base = '';

			parent::__construct();

			add_action( 'wc_emed_notify_clarification_notification', array( $this, 'trigger' ), 10, 2 );
		}

		/**
		 * Default subject.
		 */
		public function get_default_subject() {
			return __( '[{site_title}]: More information needed for order {order_number}', 'woocommerce-emedical-integration' );
		}

		/**
		 * Default heading.
		 */
		public function get_default_heading() {
			return __( 'The reviewing prescriber needs more information', 'woocommerce-emedical-integration' );
		}

		/**
		 * Body.
		 *
		 * @return string[]
		 */
		protected function body_lines() {
			return array(
				__( 'The clinician reviewing your order needs some additional information before they can continue.', 'woocommerce-emedical-integration' ),
				__( 'Our team will be in touch shortly. There is nothing you need to do right now.', 'woocommerce-emedical-integration' ),
			);
		}
	}
}

if ( ! class_exists( 'WC_Email_EMed_Approved', false ) ) {

	/**
	 * "Consultation approved" notification.
	 */
	class WC_Email_EMed_Approved extends WC_Email_EMed_Base {

		/**
		 * Constructor.
		 */
		public function __construct() {
			$this->id            = 'wc_emed_approved';
			$this->title         = __( 'eMedical: consultation approved', 'woocommerce-emedical-integration' );
			$this->description   = __( 'Sent when the prescriber approves the consultation.', 'woocommerce-emedical-integration' );
			$this->template_base = '';

			parent::__construct();

			add_action( 'wc_emed_notify_approved_notification', array( $this, 'trigger' ), 10, 2 );
		}

		/**
		 * Default subject.
		 */
		public function get_default_subject() {
			return __( '[{site_title}]: Your consultation for order {order_number} has been reviewed', 'woocommerce-emedical-integration' );
		}

		/**
		 * Default heading.
		 */
		public function get_default_heading() {
			return __( 'Your consultation has been reviewed', 'woocommerce-emedical-integration' );
		}

		/**
		 * Body.
		 *
		 * @return string[]
		 */
		protected function body_lines() {
			return array(
				__( 'Good news — a prescriber has completed their review of your consultation.', 'woocommerce-emedical-integration' ),
				__( 'We will let you know as soon as your order ships.', 'woocommerce-emedical-integration' ),
			);
		}
	}
}

if ( ! class_exists( 'WC_Email_EMed_Shipped', false ) ) {

	/**
	 * "Order shipped" notification.
	 */
	class WC_Email_EMed_Shipped extends WC_Email_EMed_Base {

		/**
		 * Constructor.
		 */
		public function __construct() {
			$this->id            = 'wc_emed_shipped';
			$this->title         = __( 'eMedical: prescription shipped', 'woocommerce-emedical-integration' );
			$this->description   = __( 'Sent when the dispensing pharmacy provides a tracking number.', 'woocommerce-emedical-integration' );
			$this->template_base = '';

			parent::__construct();

			add_action( 'wc_emed_notify_shipped_notification', array( $this, 'trigger' ), 10, 2 );
		}

		/**
		 * Default subject.
		 */
		public function get_default_subject() {
			return __( '[{site_title}]: Order {order_number} has shipped', 'woocommerce-emedical-integration' );
		}

		/**
		 * Default heading.
		 */
		public function get_default_heading() {
			return __( 'Your order is on its way', 'woocommerce-emedical-integration' );
		}

		/**
		 * Body, including the tracking number when one is available.
		 *
		 * @return string[]
		 */
		protected function body_lines() {
			$lines = array( __( 'Your order has been dispatched by the dispensing pharmacy.', 'woocommerce-emedical-integration' ) );

			if ( $this->object instanceof WC_Order ) {
				$tracking = trim( (string) $this->object->get_meta( '_emed_tracking_number', true ) );

				if ( '' !== $tracking ) {
					$lines[] = sprintf(
						/* translators: %s: carrier tracking number. */
						__( 'Tracking number: %s', 'woocommerce-emedical-integration' ),
						$tracking
					);
				}
			}

			return $lines;
		}
	}
}
