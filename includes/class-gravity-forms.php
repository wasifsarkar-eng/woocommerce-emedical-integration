<?php
/**
 * Optional Gravity Forms intake bridge.
 *
 * Renders a mapped Gravity Form on the plugin's own secure, token-protected
 * intake page and writes the result into the normal intake store, so every
 * downstream behaviour — validation, payload building, log redaction, upload
 * retention, the privacy eraser — is unchanged.
 *
 * Gravity Forms is designed to retain and surface submissions, which is close
 * to the opposite of what medical intake needs. This bridge therefore:
 *
 *   * moves entry uploads out of the publicly served Gravity Forms upload tree
 *     into the plugin's protected store, and blanks the entry value;
 *   * suppresses Gravity Forms notifications for the mapped form, because the
 *     default admin notification emails {all_fields} in plaintext;
 *   * can delete the entry once the consultation has been created.
 *
 * The whole class is inert unless Gravity Forms is active and a form has been
 * selected; the built-in intake form is used otherwise.
 *
 * @package WCEMed
 */

declare( strict_types=1 );

namespace WCEMed;

use WC_Order;

defined( 'ABSPATH' ) || exit;

/**
 * Gravity_Forms.
 */
class Gravity_Forms {

	public const SECTION = 'gravityforms';
	public const PREORDER_PRODUCT_FIELD = 'wc_emed_preorder_product';

	/**
	 * Settings.
	 *
	 * @var Settings
	 */
	private $settings;

	/**
	 * Intake service.
	 *
	 * @var Intake
	 */
	private $intake;

	/**
	 * Intake field registry.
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
	 * Logger.
	 *
	 * @var Logger
	 */
	private $logger;

	/** @var int Product currently being rendered in a pre-order modal. */
	private $rendering_product_id = 0;

	/** @var array<int,\WC_Product> Eligible products whose modal must be printed in the page footer. */
	private $preorder_products = array();

	/** @var array<int,int> Entry id => newly created order id for the confirmation. */
	private $created_orders = array();

	/** @var array<int,string> Entry id => safe creation error. */
	private $creation_errors = array();

	/** @var array<int,string> Entry id => standard WooCommerce checkout URL. */
	private $checkout_redirects = array();

	/**
	 * Constructor.
	 *
	 * @param Settings      $settings Settings.
	 * @param Intake        $intake   Intake service.
	 * @param Intake_Fields $fields   Field registry.
	 * @param File_Store    $files    File store.
	 * @param Logger        $logger   Logger.
	 */
	public function __construct( Settings $settings, Intake $intake, Intake_Fields $fields, File_Store $files, Logger $logger ) {
		$this->settings = $settings;
		$this->intake   = $intake;
		$this->fields   = $fields;
		$this->files    = $files;
		$this->logger   = $logger;
	}

	/**
	 * Whether Gravity Forms is present.
	 */
	public static function is_available(): bool {
		return class_exists( 'GFAPI' ) && class_exists( 'GFCommon' );
	}

	/**
	 * Register hooks. Admin hooks are registered even without Gravity Forms so
	 * the settings section can explain that it is missing.
	 */
	public function register_hooks(): void {
		add_filter( 'wc_emed_settings_sections', array( $this, 'register_section' ) );
		add_action( 'wc_emed_settings_render_section', array( $this, 'render_section' ) );
		add_filter( 'wc_emed_settings_save_section', array( $this, 'save_section' ), 10, 3 );

		if ( ! self::is_available() ) {
			return;
		}

		add_filter( 'wc_emed_intake_form_output', array( $this, 'render_form' ), 10, 4 );
		add_action( 'wp_enqueue_scripts', array( $this, 'enqueue_form_scripts' ) );
		add_action( 'woocommerce_after_add_to_cart_button', array( $this, 'render_product_modal' ), 25 );
		add_shortcode( 'wc_emed_start_intake', array( $this, 'render_start_intake_shortcode' ) );
		add_action( 'wp_footer', array( $this, 'render_preorder_modals' ), 30 );
		add_action( 'woocommerce_before_calculate_totals', array( $this, 'apply_gravity_plan_price' ), 20 );
		add_filter( 'woocommerce_get_item_data', array( $this, 'render_gravity_plan_in_cart' ), 10, 2 );

		$form_id = $this->settings->gf_form_id();

		if ( $form_id > 0 ) {
			add_filter( 'gform_form_tag', array( $this, 'inject_context_fields' ), 10, 2 );
			add_filter( 'gform_validation_' . $form_id, array( $this, 'validate_submission' ) );
			add_action( 'gform_after_submission_' . $form_id, array( $this, 'handle_submission' ), 10, 2 );
			add_filter( 'gform_confirmation_' . $form_id, array( $this, 'preorder_confirmation' ), 20, 4 );

			if ( 'yes' === $this->settings->get( 'gf_suppress_notifications', 'yes' ) ) {
				add_filter( 'gform_pre_send_email', array( $this, 'suppress_email' ), 10, 4 );
				add_filter( 'gform_disable_notification', array( $this, 'disable_notification' ), 10, 4 );
			}
		}
	}

	/* ---------------------------------------------------------------------
	 * Rendering
	 * ------------------------------------------------------------------ */

	/**
	 * Enqueue the form's own scripts and styles where this integration renders it.
	 *
	 * Gravity Forms decides what to enqueue by scanning post content for its
	 * own shortcode or block. Our intake page contains neither — it holds
	 * [wc_emed_medical_intake] — so without this call the form would render
	 * with no JavaScript, silently breaking conditional logic, date pickers and
	 * multi-page navigation.
	 */
	public function enqueue_form_scripts(): void {
		if ( ! $this->settings->gf_enabled() || ! function_exists( 'gravity_form_enqueue_scripts' ) ) {
			return;
		}

		$page_id            = (int) $this->settings->get( 'intake_page_id', 0 );
		$current_post       = get_post();
		$has_preorder_embed = $current_post instanceof \WP_Post && has_shortcode( (string) $current_post->post_content, 'wc_emed_start_intake' );

		if ( ( $page_id <= 0 || ! is_page( $page_id ) ) && ! is_product() && ! $has_preorder_embed ) {
			return;
		}

		gravity_form_enqueue_scripts( $this->settings->gf_form_id(), false );
		wp_enqueue_script(
			'wc-emed-preorder-redirect',
			WC_EMED_PLUGIN_URL . 'public/js/preorder-redirect.js',
			array(),
			WC_EMED_VERSION,
			true
		);
	}

	/**
	 * Add the assessment launcher to an eligible product page. A theme that does
	 * not use the standard WooCommerce button hook can place a direct intake
	 * form with [wc_emed_start_intake product_id="123"].
	 */
	public function render_product_modal(): void {
		global $product;
		$this->render_preorder_launcher( $product instanceof \WC_Product ? $product : null );
	}

	/** @param array<string,mixed> $atts */
	public function render_start_intake_shortcode( $atts = array() ): string {
		$atts    = shortcode_atts( array( 'product_id' => 0 ), (array) $atts, 'wc_emed_start_intake' );
		$selected_product = ! empty( $atts['product_id'] ) ? wc_get_product( absint( $atts['product_id'] ) ) : null;

		if ( ! $selected_product instanceof \WC_Product ) {
			global $product;
			$selected_product = $product instanceof \WC_Product ? $product : null;
		}

		ob_start();
		$this->render_preorder_form( $selected_product );
		return (string) ob_get_clean();
	}

	/** @param \WC_Product|null $product */
	private function render_preorder_form( $product ): void {
		if ( ! $this->settings->gf_preorder_enabled() || ! $product instanceof \WC_Product || ! ( new Product_Mapping() )->is_enabled( $product ) ) {
			return;
		}

		$form = \GFAPI::get_form( $this->settings->gf_form_id() );

		if ( ! is_array( $form ) || empty( $form['is_active'] ) ) {
			return;
		}

		echo '<div class="wc-emed-preorder-form">';
		printf( '<p class="wc-emed-preorder-form__intro">%s</p>', esc_html__( 'Complete your medical assessment to begin provider review. Your WooCommerce order is created when you submit.', 'woocommerce-emedical-integration' ) );

		// Use Gravity Forms' normal multi-page postback here. This form includes
		// legacy iframe Ajax markup, which can otherwise race Gravity Forms'
		// newer submission handler and trigger its duplicate-submission lock.
		// Our validation runs only on the final submit, so Next still validates
		// and advances one page at a time without creating an order.
		$this->rendering_product_id = $product->get_id();
		gravity_form( $this->settings->gf_form_id(), false, false, false, null, false, 0, true );
		$this->rendering_product_id = 0;

		echo '</div>';
	}

	/**
	 * Print queued assessment modals outside WooCommerce's cart form.
	 *
	 * The product hook above is intentionally inside <form class="cart">.
	 * A Gravity Form cannot be nested inside it; browsers repair nested forms
	 * unpredictably, which breaks multi-page navigation and submission data.
	 */
	public function render_preorder_modals(): void {
		foreach ( $this->preorder_products as $product ) {
			$this->render_preorder_modal( $product );
		}
	}

	/** @param \WC_Product|null $product */
	private function render_preorder_launcher( $product ): void {
		if ( ! $this->settings->gf_preorder_enabled() || ! $product instanceof \WC_Product || ! ( new Product_Mapping() )->is_enabled( $product ) ) {
			return;
		}

		$form = \GFAPI::get_form( $this->settings->gf_form_id() );

		if ( ! is_array( $form ) || empty( $form['is_active'] ) ) {
			return;
		}

		$this->preorder_products[ $product->get_id() ] = $product;

		$modal_id = 'wc-emed-preorder-' . $product->get_id();
		printf(
			'<button type="button" class="wc-emed-preorder-launch" aria-haspopup="dialog" aria-controls="%1$s" data-wc-emed-open="%1$s">%2$s</button>',
			esc_attr( $modal_id ),
			esc_html__( 'Start medical assessment', 'woocommerce-emedical-integration' )
		);
	}

	/** @param \WC_Product $product */
	private function render_preorder_modal( $product ): void {
		$modal_id = 'wc-emed-preorder-' . $product->get_id();

		printf( '<div id="%s" class="wc-emed-preorder-modal" hidden role="dialog" aria-modal="true" aria-labelledby="%s-title">', esc_attr( $modal_id ), esc_attr( $modal_id ) );
		echo '<button type="button" class="wc-emed-preorder-modal__backdrop" data-wc-emed-close aria-label="' . esc_attr__( 'Close medical assessment', 'woocommerce-emedical-integration' ) . '"></button>';
		echo '<div class="wc-emed-preorder-modal__dialog" role="document">';
		printf( '<div class="wc-emed-preorder-modal__eyebrow">%s</div><h2 id="%s-title">%s</h2>', esc_html__( 'Private medical intake', 'woocommerce-emedical-integration' ), esc_attr( $modal_id ), esc_html( $product->get_name() ) );
		echo '<p class="wc-emed-preorder-modal__copy">' . esc_html__( 'Complete this short assessment to begin your provider review. Your order is created after you submit.', 'woocommerce-emedical-integration' ) . '</p>';
		echo '<button type="button" class="wc-emed-preorder-modal__close" data-wc-emed-close aria-label="' . esc_attr__( 'Close', 'woocommerce-emedical-integration' ) . '">&times;</button>';

		$this->rendering_product_id = $product->get_id();
		gravity_form( $this->settings->gf_form_id(), false, false, false, null, false, 0, true );
		$this->rendering_product_id = 0;

		echo '<p class="wc-emed-preorder-modal__privacy">' . esc_html__( 'Your health information is used only for your clinical review and is not included in order emails.', 'woocommerce-emedical-integration' ) . '</p>';
		echo '</div></div>';
	}

	/**
	 * Render the mapped Gravity Form in place of the built-in intake form.
	 *
	 * @param string|null         $output  Existing replacement markup.
	 * @param WC_Order|null       $order   Order, when the request is order-scoped.
	 * @param array<string,mixed> $values  Stored intake values (unused).
	 * @param array<int,mixed>    $notices Queued notices.
	 * @return string|null
	 */
	public function render_form( $output, $order, $values = array(), $notices = array() ) {
		unset( $values );

		if ( null !== $output || ! $this->settings->gf_enabled() || ! function_exists( 'gravity_form' ) ) {
			return $output;
		}

		// Order context is required: without it there is nothing to attach the
		// answers to, and the page has no authorisation to check.
		if ( ! $order instanceof WC_Order ) {
			return $output;
		}

		$form_id = $this->settings->gf_form_id();
		$form    = \GFAPI::get_form( $form_id );

		if ( ! is_array( $form ) ) {
			$this->logger->warning( sprintf( 'Gravity Forms intake form %d no longer exists; falling back to the built-in form.', $form_id ) );
			return $output;
		}

		// gravity_form() renders nothing at all for an inactive form, which
		// would leave the customer staring at an empty page. Fall back instead.
		if ( empty( $form['is_active'] ) ) {
			$this->logger->warning( sprintf( 'Gravity Forms intake form %d is inactive; falling back to the built-in form.', $form_id ) );
			return $output;
		}

		ob_start();

		echo '<div class="wc-emed-intake wc-emed-intake--gf">';

		foreach ( (array) $notices as $notice ) {
			if ( ! is_array( $notice ) ) {
				continue;
			}

			printf(
				'<div class="wc-emed-notice wc-emed-notice--%1$s">%2$s</div>',
				esc_attr( (string) ( $notice['type'] ?? 'info' ) ),
				esc_html( (string) ( $notice['text'] ?? '' ) )
			);
		}

		$intro = (string) $this->settings->get( 'intake_notice', '' );

		if ( '' !== $intro ) {
			echo '<div class="wc-emed-intake__intro">' . wp_kses_post( wpautop( $intro ) ) . '</div>';
		}

		printf(
			'<p class="wc-emed-intake__order">%s</p>',
			esc_html(
				sprintf(
					/* translators: %s: order number. */
					__( 'Order %s', 'woocommerce-emedical-integration' ),
					(string) $order->get_order_number()
				)
			)
		);

		// Ajax is deliberately off: a normal submit keeps the order context in
		// the request without depending on Gravity Forms' iframe transport.
		gravity_form( $form_id, false, false, false, null, false, 0, true );

		printf(
			'<p class="wc-emed-intake__privacy">%s</p>',
			esc_html__( 'Your medical information is transmitted securely to the reviewing clinic and is not shown in your order confirmation or emails.', 'woocommerce-emedical-integration' )
		);

		echo '</div>';

		return (string) ob_get_clean();
	}

	/**
	 * Append the order context to the mapped form's markup.
	 *
	 * These inputs are a convenience for multi-page and AJAX submissions only.
	 * They are never trusted: handle_submission() re-authorises the order with
	 * the same order-key and token comparison the intake page itself uses.
	 *
	 * @param string              $form_tag Opening form tag.
	 * @param array<string,mixed> $form     Form object.
	 * @return string
	 */
	public function inject_context_fields( $form_tag, $form ) {
		if ( ! is_array( $form ) || (int) ( $form['id'] ?? 0 ) !== $this->settings->gf_form_id() ) {
			return $form_tag;
		}

		$order = $this->intake->resolve_request_order();

		if ( $order instanceof WC_Order ) {
			$fields = sprintf(
				'<input type="hidden" name="wc_emed_order" value="%1$s" />'
				. '<input type="hidden" name="key" value="%2$s" />'
				. '<input type="hidden" name="token" value="%3$s" />',
				esc_attr( (string) $order->get_id() ),
				esc_attr( (string) $order->get_order_key() ),
				esc_attr( $this->intake->ensure_token( $order ) )
			);

			return $form_tag . $fields;
		}

		if ( $this->rendering_product_id <= 0 ) {
			return $form_tag;
		}

		$fields = sprintf( '<input type="hidden" name="%1$s" value="%2$d" />', esc_attr( self::PREORDER_PRODUCT_FIELD ), $this->rendering_product_id );

		return $form_tag . $fields;
	}

	/* ---------------------------------------------------------------------
	 * Submission
	 * ------------------------------------------------------------------ */

	/**
	 * Fail validation when a field mapped to a required intake field is empty.
	 *
	 * Without this an administrator who forgets to mark a Gravity Forms field
	 * required would leave orders stranded in "Awaiting medical intake" with no
	 * explanation to the customer.
	 *
	 * File upload fields are not checked here — Gravity Forms handles those
	 * through its own required-field logic.
	 *
	 * @param array<string,mixed> $result Validation result.
	 * @return array<string,mixed>
	 */
	public function validate_submission( $result ) {
		if ( ! is_array( $result ) || empty( $result['form']['fields'] ) ) {
			return $result;
		}

		// Gravity Forms invokes gform_validation for each Next click. Its own
		// validator correctly checks only the source page, whereas our medical
		// and order requirements apply to the complete assessment. Running them
		// early invalidates fields the visitor has not reached and interrupts (or
		// appears to skip) multi-page navigation.
		$form_id = (int) ( $result['form']['id'] ?? 0 );

		if ( ! $this->is_final_form_submission( $form_id ) ) {
			return $result;
		}

		$map      = $this->settings->gf_field_map();
		$required = $this->fields->required_ids();
		$enabled  = $this->fields->enabled();

		if ( array() === $required ) {
			return $result;
		}

		foreach ( $result['form']['fields'] as $field ) {
			$field_id = (string) ( $field->id ?? '' );

			if ( '' === $field_id || in_array( (string) ( $field->type ?? '' ), array( 'fileupload', 'post_image' ), true ) ) {
				continue;
			}

			foreach ( $required as $intake_id ) {
				$mapped = (string) ( $map[ $intake_id ] ?? '' );

				// A mapping may target a composite input such as "5.3".
				if ( '' === $mapped || $field_id !== strtok( $mapped, '.' ) ) {
					continue;
				}

				if ( '' !== $this->posted_value( $mapped ) ) {
					continue;
				}

				$this->mark_field_invalid( $result, $field, sprintf(
					/* translators: %s: medical intake field label. */
					__( 'This is required before your consultation can be reviewed (%s).', 'woocommerce-emedical-integration' ),
					(string) ( $enabled[ $intake_id ]['label'] ?? $intake_id )
				) );

				break;
			}
		}

		// Pre-order assessments must include the core customer details needed to
		// create a valid WooCommerce order. This is checked here, before an entry
		// becomes an incomplete pending order.
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Gravity Forms verified its submission nonce.
		$is_preorder = $this->settings->gf_preorder_enabled() && ! empty( $_POST[ self::PREORDER_PRODUCT_FIELD ] );

		if ( $is_preorder ) {
			foreach ( array( 'last_name', 'email', 'address_1', 'city', 'postcode' ) as $key ) {
				$mapped = (string) ( $map[ 'order.' . $key ] ?? '' );

				if ( '' !== $mapped && '' !== $this->posted_value( $mapped ) ) {
					continue;
				}

				foreach ( $result['form']['fields'] as $field ) {
					if ( (string) ( $field->id ?? '' ) !== strtok( $mapped, '.' ) ) {
						continue;
					}

					$this->mark_field_invalid( $result, $field, sprintf( __( 'Please provide your %s so we can create your order.', 'woocommerce-emedical-integration' ), self::order_fields()[ $key ] ) );
					break;
				}
			}
		}

		return $result;
	}

	/**
	 * Mark a field invalid and make its page the page Gravity Forms displays.
	 *
	 * Custom validation runs during the final submit, so Gravity Forms otherwise
	 * remains on the last page even when the invalid field belongs to an earlier
	 * page. That hides the useful field-level message behind its generic notice.
	 *
	 * @param array<string,mixed> $result  Validation result.
	 * @param object              $field   Gravity Forms field.
	 * @param string              $message Customer-facing validation message.
	 */
	private function mark_field_invalid( array &$result, $field, string $message ): void {
		$result['is_valid']        = false;
		$field->failed_validation  = true;
		$field->validation_message = $message;

		$field_page   = absint( $field->pageNumber ?? 0 );
		$current_page = absint( $result['failed_validation_page'] ?? 0 );

		if ( $field_page > 0 && ( $current_page <= 0 || $field_page < $current_page ) ) {
			$result['failed_validation_page'] = $field_page;
		}
	}

	/**
	 * Whether Gravity Forms is processing the final submit rather than Next.
	 *
	 * A multi-page Next request posts a positive target page number; the final
	 * submit posts zero. Single-page forms omit the value and are final too.
	 */
	private function is_final_form_submission( int $form_id ): bool {
		if ( $form_id <= 0 ) {
			return false;
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Gravity Forms verified its submission nonce.
		$target = isset( $_POST[ 'gform_target_page_number_' . $form_id ] ) ? absint( wp_unslash( $_POST[ 'gform_target_page_number_' . $form_id ] ) ) : 0;

		return 0 === $target;
	}

	/**
	 * Map a submitted entry onto the order's medical intake.
	 *
	 * @param array<string,mixed> $entry Gravity Forms entry.
	 * @param array<string,mixed> $form  Form object.
	 */
	public function handle_submission( $entry, $form ): void {
		if ( ! is_array( $entry ) || ! is_array( $form ) ) {
			return;
		}

		// Authorisation is re-checked from scratch: order key plus per-order
		// token, both compared in constant time, exactly as the intake page does.
		$order = $this->intake->resolve_request_order();

		if ( is_wp_error( $order ) ) {
			$this->logger->warning(
				sprintf( 'Gravity Forms entry %s was rejected: the order context is missing or unauthorised.', (string) ( $entry['id'] ?? '?' ) )
			);
			return;
		}

		if ( ! $order instanceof WC_Order ) {
			$checkout = $this->prepare_checkout( $entry, $form );

			if ( is_wp_error( $checkout ) ) {
				$this->creation_errors[ (int) ( $entry['id'] ?? 0 ) ] = Redactor::message( $checkout->get_error_message() );
				$this->logger->warning( sprintf( 'Gravity Forms checkout preparation failed: %s', $checkout->get_error_code() ) );
				return;
			}

			$this->checkout_redirects[ (int) ( $entry['id'] ?? 0 ) ] = $checkout;
			return;
		}

		$data = $this->map_entry( $entry, $form, $order );

		$missing = $this->intake->store_intake(
			$order,
			$data,
			__( 'Customer completed the medical intake form (Gravity Forms).', 'woocommerce-emedical-integration' )
		);

		$this->logger->info(
			sprintf(
				'Order #%d: Gravity Forms entry %s mapped to medical intake (%d required field(s) outstanding).',
				$order->get_id(),
				(string) ( $entry['id'] ?? '?' ),
				count( $missing )
			)
		);

		if ( array() === $missing && 'yes' === $this->settings->get( 'gf_delete_entry', 'no' ) ) {
			$this->delete_entry( $entry );
		}
	}

	/**
	 * Put the selected treatment and mapped assessment data into WooCommerce's
	 * customer session, then let the normal checkout create the order.
	 *
	 * @param array<string,mixed> $entry Entry.
	 * @param array<string,mixed> $form Form.
	 * @return string|\WP_Error Checkout URL on success.
	 */
	private function prepare_checkout( array $entry, array $form ) {
		if ( ! $this->settings->gf_preorder_enabled() || ! function_exists( 'WC' ) ) {
			return new \WP_Error( 'EMED_CHECKOUT_UNAVAILABLE', __( 'Checkout is not available. Please reload the page and try again.', 'woocommerce-emedical-integration' ) );
		}

		// Gravity Forms processes a normal form post early in the request. On
		// some sites WooCommerce has not loaded the customer cart yet, so load it
		// explicitly before saving the intake session or adding the treatment.
		if ( ( ! WC()->cart || ! WC()->session ) && function_exists( 'wc_load_cart' ) ) {
			wc_load_cart();
		}

		if ( ! WC()->cart || ! WC()->session ) {
			return new \WP_Error( 'EMED_CHECKOUT_UNAVAILABLE', __( 'Checkout is not available. Please reload the page and try again.', 'woocommerce-emedical-integration' ) );
		}

		$product_id = absint( $this->settings->get( 'gf_checkout_product_id', 0 ) );
		if ( $product_id <= 0 ) {
			// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Gravity Forms verified its submission nonce.
			$product_id = isset( $_POST[ self::PREORDER_PRODUCT_FIELD ] ) ? absint( wp_unslash( $_POST[ self::PREORDER_PRODUCT_FIELD ] ) ) : 0;
		}
		$product    = $product_id > 0 ? wc_get_product( $product_id ) : null;

		if ( ! $product instanceof \WC_Product || ! ( new Product_Mapping() )->is_enabled( $product ) ) {
			return new \WP_Error( 'EMED_CHECKOUT_PRODUCT', __( 'This treatment is not available for checkout.', 'woocommerce-emedical-integration' ) );
		}

		$price = $this->gravity_plan_price( $entry, $form );
		if ( is_wp_error( $price ) ) {
			return $price;
		}

		$data    = $this->map_entry( $entry, $form );
		$missing = $this->intake->store_session_intake( $data );

		if ( array() !== $missing ) {
			return new \WP_Error(
				'EMED_CHECKOUT_INTAKE',
				sprintf(
					/* translators: %s: comma-separated required intake field labels. */
					__( 'Please complete the required medical information before checkout: %s', 'woocommerce-emedical-integration' ),
					implode( ', ', $missing )
				)
			);
		}

		$cart_data = array(
			'_wc_emed_gf_price' => $price,
			'_wc_emed_gf_plan'  => $this->gravity_plan_label( $entry, $form ),
		);

		if ( false === WC()->cart->add_to_cart( $product->get_id(), 1, 0, array(), $cart_data ) ) {
			return new \WP_Error( 'EMED_CHECKOUT_CART', __( 'The treatment could not be added to your cart. Please try again.', 'woocommerce-emedical-integration' ) );
		}

		$address = $this->map_order_address( $entry );
		if ( WC()->customer ) {
			foreach ( $address as $key => $value ) {
				$setter = 'set_billing_' . $key;
				if ( method_exists( WC()->customer, $setter ) ) {
					WC()->customer->$setter( $value );
				}
			}
			WC()->customer->save();
		}

		return wc_get_checkout_url();
	}

	/** @param array<string,mixed> $entry @param array<string,mixed> $form @return float|\WP_Error */
	private function gravity_plan_price( array $entry, array $form ) {
		foreach ( array( '59', '61' ) as $field_id ) {
			$value = isset( $entry[ $field_id ] ) ? (string) $entry[ $field_id ] : '';
			if ( '' === $value ) {
				continue;
			}

			foreach ( $form['fields'] as $field ) {
				if ( (string) ( $field->id ?? '' ) !== $field_id ) {
					continue;
				}
				foreach ( (array) ( $field->choices ?? array() ) as $choice ) {
					if ( $value === (string) ( $choice['value'] ?? '' ) && is_numeric( $value ) && (float) $value > 0 ) {
						return (float) $value;
					}
				}
			}
		}

		return new \WP_Error( 'EMED_CHECKOUT_PLAN', __( 'Please select a valid treatment plan before checkout.', 'woocommerce-emedical-integration' ) );
	}

	/** @param array<string,mixed> $entry @param array<string,mixed> $form */
	private function gravity_plan_label( array $entry, array $form ): string {
		foreach ( array( '59', '61' ) as $field_id ) {
			$value = isset( $entry[ $field_id ] ) ? (string) $entry[ $field_id ] : '';
			if ( '' === $value ) { continue; }
			foreach ( $form['fields'] as $field ) {
				if ( (string) ( $field->id ?? '' ) !== $field_id ) { continue; }
				foreach ( (array) ( $field->choices ?? array() ) as $choice ) {
					if ( $value === (string) ( $choice['value'] ?? '' ) ) { return sanitize_text_field( (string) ( $choice['text'] ?? '' ) ); }
				}
			}
		}
		return '';
	}

	/** @param \WC_Cart $cart */
	public function apply_gravity_plan_price( $cart ): void {
		if ( ! $cart instanceof \WC_Cart || ( is_admin() && ! wp_doing_ajax() ) ) { return; }
		foreach ( $cart->get_cart() as $item ) {
			if ( isset( $item['_wc_emed_gf_price'], $item['data'] ) && $item['data'] instanceof \WC_Product ) {
				$item['data']->set_price( (float) $item['_wc_emed_gf_price'] );
			}
		}
	}

	/** @param array<int,array<string,string>> $data @param array<string,mixed> $cart_item */
	public function render_gravity_plan_in_cart( $data, $cart_item ): array {
		if ( ! empty( $cart_item['_wc_emed_gf_plan'] ) ) {
			$data[] = array( 'name' => __( 'Selected plan', 'woocommerce-emedical-integration' ), 'value' => esc_html( (string) $cart_item['_wc_emed_gf_plan'] ) );
		}
		return $data;
	}

	/**
	 * Create a pending WooCommerce order for a form launched from an eligible
	 * product. The product id is supplied by our own rendered form, then
	 * re-validated server side so a request can never create an arbitrary order.
	 *
	 * @param array<string,mixed> $entry Entry.
	 * @param array<string,mixed> $form Form.
	 * @return WC_Order|\WP_Error
	 */
	private function create_preorder( array $entry, array $form ) {
		if ( ! $this->settings->gf_preorder_enabled() ) {
			return new \WP_Error( 'EMED_PREORDER_DISABLED', __( 'Medical assessment order creation is not enabled.', 'woocommerce-emedical-integration' ) );
		}

		// Gravity Forms has already verified its form nonce before this hook.
		// phpcs:ignore WordPress.Security.NonceVerification.Missing
		$product_id = isset( $_POST[ self::PREORDER_PRODUCT_FIELD ] ) ? absint( wp_unslash( $_POST[ self::PREORDER_PRODUCT_FIELD ] ) ) : 0;
		$product    = $product_id > 0 ? wc_get_product( $product_id ) : null;

		if ( ! $product instanceof \WC_Product || ! ( new Product_Mapping() )->is_enabled( $product ) ) {
			return new \WP_Error( 'EMED_PREORDER_PRODUCT', __( 'This treatment is not available for a medical assessment.', 'woocommerce-emedical-integration' ) );
		}

		$order = wc_create_order( array( 'created_via' => 'emedical-intake' ) );

		if ( is_wp_error( $order ) || ! $order instanceof WC_Order ) {
			return is_wp_error( $order ) ? $order : new \WP_Error( 'EMED_PREORDER_CREATE', __( 'The order could not be created. Please try again.', 'woocommerce-emedical-integration' ) );
		}

		$order->add_product( $product, 1 );
		$address = $this->map_order_address( $entry );
		$order->set_address( $address, 'billing' );
		$order->set_address( $address, 'shipping' );
		$order->calculate_totals();
		$order->add_order_note( __( 'Order created from the medical assessment form.', 'woocommerce-emedical-integration' ) );
		$order->save();

		return $order;
	}

	/** @param array<string,mixed> $entry @return array<string,string> */
	private function map_order_address( array $entry ): array {
		$map     = $this->settings->gf_field_map();
		$address = array();

		foreach ( self::order_fields() as $key => $label ) {
			$gf_id = (string) ( $map[ 'order.' . $key ] ?? '' );
			$value = '' !== $gf_id && isset( $entry[ $gf_id ] ) ? $entry[ $gf_id ] : '';
			$value = is_array( $value ) ? implode( ', ', array_map( 'strval', $value ) ) : (string) $value;
			$address[ $key ] = sanitize_text_field( $value );
		}

		if ( '' === $address['country'] ) {
			$base               = wc_get_base_location();
			$address['country'] = isset( $base['country'] ) ? (string) $base['country'] : '';
		}

		return $address;
	}

	/** @return array<string,string> WooCommerce address key => UI label. */
	private static function order_fields(): array {
		return array(
			'first_name' => __( 'First name', 'woocommerce-emedical-integration' ),
			'last_name'  => __( 'Last name', 'woocommerce-emedical-integration' ),
			'email'      => __( 'Email address', 'woocommerce-emedical-integration' ),
			'phone'      => __( 'Phone', 'woocommerce-emedical-integration' ),
			'address_1'  => __( 'Address line 1', 'woocommerce-emedical-integration' ),
			'address_2'  => __( 'Address line 2', 'woocommerce-emedical-integration' ),
			'city'       => __( 'City', 'woocommerce-emedical-integration' ),
			'state'      => __( 'State / region', 'woocommerce-emedical-integration' ),
			'postcode'   => __( 'Postcode', 'woocommerce-emedical-integration' ),
			'country'    => __( 'Country code', 'woocommerce-emedical-integration' ),
		);
	}

	/**
	 * Replace Gravity Forms' generic confirmation after a pre-order was made.
	 */
	public function preorder_confirmation( $confirmation, $form, $entry, $ajax = false ) {
		unset( $form, $ajax );
		$entry_id = is_array( $entry ) ? (int) ( $entry['id'] ?? 0 ) : 0;

		if ( isset( $this->creation_errors[ $entry_id ] ) ) {
			return '<div class="wc-emed-preorder-result wc-emed-preorder-result--error">' . esc_html( $this->creation_errors[ $entry_id ] ) . '</div>';
		}

		if ( ! isset( $this->created_orders[ $entry_id ] ) ) {
			return isset( $this->checkout_redirects[ $entry_id ] ) ? array( 'redirect' => $this->checkout_redirects[ $entry_id ] ) : $confirmation;
		}

		$order = wc_get_order( $this->created_orders[ $entry_id ] );

		if ( ! $order instanceof WC_Order ) {
			return $confirmation;
		}

		// Gravity Forms processes normal postback submissions before page output
		// starts. Its documented redirect response therefore sends the browser
		// directly to the secure WooCommerce order-payment URL.
		return array( 'redirect' => $order->get_checkout_payment_url() );
	}

	/**
	 * Convert a Gravity Forms entry into the plugin's intake array.
	 *
	 * @param array<string,mixed> $entry Entry.
	 * @param array<string,mixed> $form  Form.
	 * @param WC_Order            $order Order.
	 * @return array<string,mixed>
	 */
	public function map_entry( array $entry, array $form, $order = null ): array {
		$map    = $this->settings->gf_field_map();
		$data   = $order instanceof WC_Order ? $this->intake->order_data( $order ) : array();
		$fields = $this->index_fields( $form );

		foreach ( $this->fields->enabled() as $intake_id => $definition ) {
			$type = (string) $definition['type'];

			// The questionnaire is mapped one Gravity Forms field per question
			// ("questionnaire.0", "questionnaire.1", …) rather than as a single
			// field, so it is resolved before the single-field lookup below.
			if ( Intake_Fields::TYPE_QUESTIONS === $type ) {
				$data[ $intake_id ] = $this->map_questionnaire( $entry, $map );
				continue;
			}

			$gf_id = (string) ( $map[ $intake_id ] ?? '' );

			if ( '' === $gf_id ) {
				continue;
			}

			$field = $fields[ strtok( $gf_id, '.' ) ] ?? null;
			$raw   = $entry[ $gf_id ] ?? '';

			switch ( $type ) {
				case Intake_Fields::TYPE_CONSENT:
					$data[ $intake_id ] = self::to_bool( $raw );
					break;

				case Intake_Fields::TYPE_DATE:
					$date = self::normalise_date( (string) $raw, $field );

					if ( '' !== $date ) {
						$data[ $intake_id ] = $date;
					}
					break;

				case Intake_Fields::TYPE_IMAGE:
					$stored = $this->adopt_files( $raw, $definition, $order, false );

					if ( array() !== $stored ) {
						$data[ $intake_id ] = $stored[0];
					}
					break;

				case Intake_Fields::TYPE_FILES:
					$stored = $this->adopt_files( $raw, $definition, $order, true );

					if ( array() !== $stored ) {
						$existing           = isset( $data[ $intake_id ] ) && is_array( $data[ $intake_id ] ) ? $data[ $intake_id ] : array();
						$data[ $intake_id ] = array_slice( array_merge( $existing, $stored ), 0, 10 );
					}
					break;

				default:
					$value = is_array( $raw ) ? implode( ', ', array_filter( array_map( 'strval', $raw ) ) ) : (string) $raw;
					$value = sanitize_textarea_field( $value );

					if ( '' !== $value ) {
						$data[ $intake_id ] = $value;
					}
					break;
			}
		}

		/**
		 * Filter the intake data produced from a Gravity Forms entry.
		 *
		 * The entry contains protected health information — never log it.
		 *
		 * @param array    $data  Intake data keyed by intake field id.
		 * @param array    $entry Gravity Forms entry.
		 * @param array    $form  Form object.
		 * @param WC_Order $order Order.
		 */
		$filtered = apply_filters( 'wc_emed_gf_intake_data', $data, $entry, $form, $order );

		return is_array( $filtered ) ? $filtered : $data;
	}

	/**
	 * Questionnaire answers, taken from `questionnaire.{index}` mappings.
	 *
	 * @param array<string,mixed>  $entry Entry.
	 * @param array<string,string> $map   Field map.
	 * @return array<int,string>
	 */
	private function map_questionnaire( array $entry, array $map ): array {
		$answers = array();

		foreach ( array_keys( $this->fields->questions() ) as $index ) {
			$gf_id = (string) ( $map[ 'questionnaire.' . $index ] ?? '' );

			if ( '' === $gf_id ) {
				$answers[ $index ] = '';
				continue;
			}

			$value             = $entry[ $gf_id ] ?? '';
			$value             = is_array( $value ) ? implode( ', ', array_map( 'strval', $value ) ) : (string) $value;
			$answers[ $index ] = sanitize_textarea_field( $value );
		}

		return $answers;
	}

	/* ---------------------------------------------------------------------
	 * Uploads
	 * ------------------------------------------------------------------ */

	/**
	 * Move entry uploads into the plugin's protected store.
	 *
	 * @param mixed               $raw        Entry value (URL or JSON array of URLs).
	 * @param array<string,mixed> $definition Intake field definition.
	 * @param WC_Order            $order      Order.
	 * @param bool                $multiple   Whether many files are expected.
	 * @return array<int,array<string,mixed>>
	 */
	private function adopt_files( $raw, array $definition, WC_Order $order, bool $multiple ): array {
		if ( 'yes' !== $this->settings->get( 'gf_adopt_uploads', 'yes' ) ) {
			return array();
		}

		$urls = self::upload_urls( $raw );

		if ( array() === $urls ) {
			return array();
		}

		if ( ! $multiple ) {
			$urls = array_slice( $urls, 0, 1 );
		}

		$mimes = isset( $definition['mimes'] ) && is_array( $definition['mimes'] )
			? array_map( 'strval', $definition['mimes'] )
			: array( 'image/jpeg', 'image/png', 'application/pdf' );

		$stored = array();

		foreach ( $urls as $url ) {
			$path = self::url_to_path( $url );

			if ( '' === $path ) {
				$this->logger->warning( sprintf( 'Order #%d: a Gravity Forms upload could not be located on disk.', $order->get_id() ) );
				continue;
			}

			$result = $this->files->adopt( $path, basename( $path ), $mimes, true );

			if ( is_wp_error( $result ) ) {
				$this->logger->warning(
					sprintf( 'Order #%d: a Gravity Forms upload was rejected (%s).', $order->get_id(), $result->get_error_code() )
				);
				continue;
			}

			$stored[] = $result;
		}

		if ( array() !== $stored ) {
			$this->logger->info(
				sprintf( 'Order #%d: %d Gravity Forms upload(s) moved into protected storage.', $order->get_id(), count( $stored ) )
			);
		}

		return $stored;
	}

	/**
	 * Normalise an entry upload value into a list of URLs.
	 *
	 * @param mixed $raw Entry value.
	 * @return string[]
	 */
	public static function upload_urls( $raw ): array {
		if ( is_array( $raw ) ) {
			$list = $raw;
		} else {
			$value = trim( (string) $raw );

			if ( '' === $value ) {
				return array();
			}

			$decoded = json_decode( $value, true );
			$list    = ( JSON_ERROR_NONE === json_last_error() && is_array( $decoded ) ) ? $decoded : array( $value );
		}

		$urls = array();

		foreach ( $list as $item ) {
			$item = is_scalar( $item ) ? trim( (string) $item ) : '';

			if ( '' !== $item ) {
				$urls[] = $item;
			}
		}

		return $urls;
	}

	/**
	 * Resolve an uploads-directory URL to an absolute path.
	 *
	 * Returns an empty string for anything outside the uploads directory, so a
	 * crafted entry value cannot point the file store at an arbitrary file.
	 *
	 * @param string $url URL.
	 */
	public static function url_to_path( string $url ): string {
		$uploads = wp_get_upload_dir();

		if ( ! empty( $uploads['error'] ) || empty( $uploads['baseurl'] ) || empty( $uploads['basedir'] ) ) {
			return '';
		}

		$baseurl = (string) $uploads['baseurl'];
		$basedir = (string) $uploads['basedir'];

		// Compare scheme-insensitively: the stored URL may not match the current one.
		$normalised = preg_replace( '#^https?://#i', '', $url );
		$normalised = is_string( $normalised ) ? $normalised : '';
		$base       = preg_replace( '#^https?://#i', '', $baseurl );
		$base       = is_string( $base ) ? $base : '';

		if ( '' === $base || 0 !== strpos( $normalised, $base ) ) {
			return '';
		}

		$relative = ltrim( substr( $normalised, strlen( $base ) ), '/' );

		if ( '' === $relative || false !== strpos( $relative, '..' ) ) {
			return '';
		}

		$path = trailingslashit( $basedir ) . $relative;
		$real = realpath( $path );
		$root = realpath( $basedir );

		if ( false === $real || false === $root || 0 !== strpos( $real, $root ) ) {
			return '';
		}

		return $real;
	}

	/* ---------------------------------------------------------------------
	 * Data minimisation
	 * ------------------------------------------------------------------ */

	/**
	 * Abort Gravity Forms notifications for the mapped form.
	 *
	 * The default admin notification sends {all_fields}, which on a medical
	 * intake form means emailing conditions, medications and allergies in
	 * plaintext.
	 *
	 * @param array<string,mixed> $email         Email arguments.
	 * @param string              $message_format Format.
	 * @param array<string,mixed> $notification  Notification.
	 * @param array<string,mixed> $entry         Entry.
	 * @return array<string,mixed>
	 */
	public function suppress_email( $email, $message_format = '', $notification = array(), $entry = array() ) {
		unset( $message_format, $notification );

		if ( ! is_array( $email ) || ! $this->entry_belongs_to_form( $entry ) ) {
			return $email;
		}

		$email['abort_email'] = true;

		return $email;
	}

	/**
	 * Belt-and-braces companion to suppress_email().
	 *
	 * @param bool                $disabled     Current state.
	 * @param array<string,mixed> $notification Notification.
	 * @param array<string,mixed> $form         Form.
	 * @param array<string,mixed> $entry        Entry.
	 * @return bool
	 */
	public function disable_notification( $disabled, $notification = array(), $form = array(), $entry = array() ) {
		unset( $notification );

		if ( is_array( $form ) && (int) ( $form['id'] ?? 0 ) === $this->settings->gf_form_id() ) {
			return true;
		}

		return $this->entry_belongs_to_form( $entry ) ? true : $disabled;
	}

	/**
	 * Whether an entry belongs to the mapped form.
	 *
	 * @param mixed $entry Entry.
	 */
	private function entry_belongs_to_form( $entry ): bool {
		return is_array( $entry ) && (int) ( $entry['form_id'] ?? 0 ) === $this->settings->gf_form_id();
	}

	/**
	 * Delete an entry once its answers live on the order.
	 *
	 * @param array<string,mixed> $entry Entry.
	 */
	private function delete_entry( array $entry ): void {
		$entry_id = (int) ( $entry['id'] ?? 0 );

		if ( $entry_id <= 0 || ! method_exists( '\GFAPI', 'delete_entry' ) ) {
			return;
		}

		$result = \GFAPI::delete_entry( $entry_id );

		if ( is_wp_error( $result ) ) {
			$this->logger->warning( sprintf( 'Gravity Forms entry %d could not be deleted after transfer.', $entry_id ) );
			return;
		}

		$this->logger->info( sprintf( 'Gravity Forms entry %d deleted after transfer to the order.', $entry_id ) );
	}

	/* ---------------------------------------------------------------------
	 * Value helpers
	 * ------------------------------------------------------------------ */

	/**
	 * Interpret a Gravity Forms value as a consent boolean.
	 *
	 * Checkbox and consent fields store "1", the choice label, or an empty
	 * string. Only an explicit negative or an empty value is false.
	 *
	 * @param mixed $value Value.
	 */
	public static function to_bool( $value ): bool {
		if ( is_bool( $value ) ) {
			return $value;
		}

		if ( is_array( $value ) ) {
			foreach ( $value as $item ) {
				if ( self::to_bool( $item ) ) {
					return true;
				}
			}

			return false;
		}

		$value = strtolower( trim( (string) $value ) );

		if ( '' === $value ) {
			return false;
		}

		return ! in_array( $value, array( '0', 'no', 'false', 'off', 'unchecked' ), true );
	}

	/**
	 * Convert a Gravity Forms date value into the Y-m-d the plugin stores.
	 *
	 * The field's own dateFormat setting decides the order of the parts, so a
	 * dmy form does not silently become an mdy date.
	 *
	 * @param string     $value Raw value.
	 * @param mixed|null $field Gravity Forms field object, when known.
	 */
	public static function normalise_date( string $value, $field = null ): string {
		$value = trim( $value );

		if ( '' === $value ) {
			return '';
		}

		// Gravity Forms normally stores dates as yyyy-mm-dd already.
		if ( 1 === preg_match( '/^(\d{4})-(\d{2})-(\d{2})$/', $value ) ) {
			return Validator::is_valid_dob( $value ) ? $value : '';
		}

		$parts = preg_split( '#[/\-.]#', $value );

		if ( ! is_array( $parts ) || 3 !== count( $parts ) ) {
			return '';
		}

		$parts  = array_map( 'intval', $parts );
		$format = 'mdy';

		if ( is_object( $field ) && ! empty( $field->dateFormat ) ) { // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- Gravity Forms property name.
			$format = strtolower( substr( (string) $field->dateFormat, 0, 3 ) ); // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase
		}

		switch ( $format ) {
			case 'dmy':
				list( $day, $month, $year ) = $parts;
				break;
			case 'ymd':
				list( $year, $month, $day ) = $parts;
				break;
			default:
				list( $month, $day, $year ) = $parts;
				break;
		}

		if ( $year < 100 ) {
			return '';
		}

		$formatted = sprintf( '%04d-%02d-%02d', $year, $month, $day );

		return Validator::is_valid_dob( $formatted ) ? $formatted : '';
	}

	/**
	 * The posted value for a Gravity Forms input id.
	 *
	 * @param string $input_id Field or input id, e.g. "5" or "5.3".
	 */
	private function posted_value( string $input_id ): string {
		$key = 'input_' . str_replace( '.', '_', $input_id );

		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Gravity Forms validates its own submission nonce.
		if ( ! isset( $_POST[ $key ] ) ) {
			return '';
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Missing
		$value = wp_unslash( $_POST[ $key ] );

		if ( is_array( $value ) ) {
			$value = implode( ' ', array_map( 'strval', $value ) );
		}

		return trim( sanitize_textarea_field( (string) $value ) );
	}

	/**
	 * Index a form's fields by id.
	 *
	 * @param array<string,mixed> $form Form.
	 * @return array<string,mixed>
	 */
	private function index_fields( array $form ): array {
		$indexed = array();

		foreach ( (array) ( $form['fields'] ?? array() ) as $field ) {
			if ( is_object( $field ) && isset( $field->id ) ) {
				$indexed[ (string) $field->id ] = $field;
			}
		}

		return $indexed;
	}

	/* ---------------------------------------------------------------------
	 * Settings section
	 * ------------------------------------------------------------------ */

	/**
	 * Register the settings section.
	 *
	 * @param array<string,string> $sections Sections.
	 * @return array<string,string>
	 */
	public function register_section( $sections ) {
		if ( ! is_array( $sections ) ) {
			return $sections;
		}

		$reordered = array();

		foreach ( $sections as $id => $label ) {
			$reordered[ $id ] = $label;

			if ( 'intake' === $id ) {
				$reordered[ self::SECTION ] = __( 'Gravity Forms', 'woocommerce-emedical-integration' );
			}
		}

		if ( ! isset( $reordered[ self::SECTION ] ) ) {
			$reordered[ self::SECTION ] = __( 'Gravity Forms', 'woocommerce-emedical-integration' );
		}

		return $reordered;
	}

	/**
	 * Render the settings section.
	 *
	 * @param string $section Section id.
	 */
	public function render_section( $section ): void {
		if ( self::SECTION !== $section || ! current_user_can( 'manage_woocommerce' ) ) {
			return;
		}

		echo '<h2>' . esc_html__( 'Gravity Forms intake', 'woocommerce-emedical-integration' ) . '</h2>';

		if ( ! self::is_available() ) {
			echo '<p>' . esc_html__( 'Gravity Forms is not active on this site. Install and activate it to use a Gravity Form as the medical intake form; until then the plugin\'s built-in intake form is used.', 'woocommerce-emedical-integration' ) . '</p>';
			return;
		}

		echo '<p>' . esc_html__( 'Use a Gravity Form as the medical intake form. It is rendered on the same secure, token-protected intake page, and its answers are written into the order exactly as the built-in form\'s are.', 'woocommerce-emedical-integration' ) . '</p>';
		echo '<p><strong>' . esc_html__( 'Gravity Forms retains and surfaces submissions by design. Keep the two data-minimisation options below switched on unless you have a specific reason not to.', 'woocommerce-emedical-integration' ) . '</strong></p>';

		// GFAPI::get_forms() returns active forms only by default. Inactive ones
		// are listed too, flagged — otherwise deactivating a form would make the
		// saved selection silently vanish from this dropdown.
		$active   = \GFAPI::get_forms( true );
		$inactive = \GFAPI::get_forms( false );
		$forms    = array_merge( is_array( $active ) ? $active : array(), is_array( $inactive ) ? $inactive : array() );
		$form_id  = $this->settings->gf_form_id();

		echo '<table class="form-table" role="presentation">';

		printf(
			'<tr valign="top"><th scope="row" class="titledesc">%1$s</th><td class="forminp"><fieldset>'
			. '<label><input type="checkbox" name="wc_emed[gf_enabled]" value="yes" %2$s /> %3$s</label>'
			. '<p class="description">%4$s</p></fieldset></td></tr>',
			esc_html__( 'Use Gravity Forms', 'woocommerce-emedical-integration' ),
			checked( 'yes', (string) $this->settings->get( 'gf_enabled', 'no' ), false ),
			esc_html__( 'Replace the built-in intake form with the Gravity Form selected below.', 'woocommerce-emedical-integration' ),
			esc_html__( 'If the form is missing or Gravity Forms is deactivated, the built-in form is used automatically.', 'woocommerce-emedical-integration' )
		);

		printf(
			'<tr valign="top"><th scope="row" class="titledesc">%1$s</th><td class="forminp"><fieldset>'
			. '<label><input type="checkbox" name="wc_emed[gf_preorder_enabled]" value="yes" %2$s /> %3$s</label>'
			. '<p class="description">%4$s</p></fieldset></td></tr>',
			esc_html__( 'Start assessment before checkout', 'woocommerce-emedical-integration' ),
			checked( 'yes', (string) $this->settings->get( 'gf_preorder_enabled', 'no' ), false ),
			esc_html__( 'Show a private medical-assessment modal on eMedical-enabled product pages.', 'woocommerce-emedical-integration' ),
			esc_html__( 'The form creates a pending WooCommerce order, then takes the customer to payment. Map the customer details below before enabling.', 'woocommerce-emedical-integration' )
		);

		echo '<tr valign="top"><th scope="row" class="titledesc"><label for="wc_emed_gf_form_id">' . esc_html__( 'Intake form', 'woocommerce-emedical-integration' ) . '</label></th><td class="forminp">';
		echo '<select id="wc_emed_gf_form_id" name="wc_emed[gf_form_id]">';
		printf( '<option value="0">%s</option>', esc_html__( '— Select a form —', 'woocommerce-emedical-integration' ) );

		foreach ( (array) $forms as $form ) {
			$title = (string) ( $form['title'] ?? '' );

			if ( empty( $form['is_active'] ) ) {
				$title .= ' ' . __( '(inactive — will not render)', 'woocommerce-emedical-integration' );
			}

			printf(
				'<option value="%1$s" %2$s>%3$s</option>',
				esc_attr( (string) ( $form['id'] ?? 0 ) ),
				selected( $form_id, (int) ( $form['id'] ?? 0 ), false ),
				esc_html( $title )
			);
		}

		echo '</select>';
		echo '<p class="description">' . esc_html__( 'Save after changing the form to load its fields into the mapping table below.', 'woocommerce-emedical-integration' ) . '</p>';
		echo '</td></tr>';

		printf(
			'<tr valign="top"><th scope="row" class="titledesc">%1$s</th><td class="forminp"><fieldset>'
			. '<label><input type="checkbox" name="wc_emed[gf_adopt_uploads]" value="yes" %2$s /> %3$s</label>'
			. '<p class="description">%4$s</p></fieldset></td></tr>',
			esc_html__( 'Move uploads to protected storage', 'woocommerce-emedical-integration' ),
			checked( 'yes', (string) $this->settings->get( 'gf_adopt_uploads', 'yes' ), false ),
			esc_html__( 'Move files out of the Gravity Forms upload folder into this plugin\'s protected store.', 'woocommerce-emedical-integration' ),
			esc_html__( 'Strongly recommended. Gravity Forms uploads live under wp-content/uploads/gravity_forms, which is protected by path obscurity rather than by a deny rule. Photo ID and clinical images should not rest there.', 'woocommerce-emedical-integration' )
		);

		printf(
			'<tr valign="top"><th scope="row" class="titledesc">%1$s</th><td class="forminp"><fieldset>'
			. '<label><input type="checkbox" name="wc_emed[gf_suppress_notifications]" value="yes" %2$s /> %3$s</label>'
			. '<p class="description">%4$s</p></fieldset></td></tr>',
			esc_html__( 'Suppress form notifications', 'woocommerce-emedical-integration' ),
			checked( 'yes', (string) $this->settings->get( 'gf_suppress_notifications', 'yes' ), false ),
			esc_html__( 'Block all Gravity Forms notifications for this form.', 'woocommerce-emedical-integration' ),
			esc_html__( 'Strongly recommended. The default admin notification sends {all_fields}, which would email the patient\'s conditions, medications and allergies in plaintext.', 'woocommerce-emedical-integration' )
		);

		printf(
			'<tr valign="top"><th scope="row" class="titledesc">%1$s</th><td class="forminp"><fieldset>'
			. '<label><input type="checkbox" name="wc_emed[gf_delete_entry]" value="yes" %2$s /> %3$s</label>'
			. '<p class="description">%4$s</p></fieldset></td></tr>',
			esc_html__( 'Delete the entry after transfer', 'woocommerce-emedical-integration' ),
			checked( 'yes', (string) $this->settings->get( 'gf_delete_entry', 'no' ), false ),
			esc_html__( 'Remove the Gravity Forms entry once its answers are stored on the order.', 'woocommerce-emedical-integration' ),
			esc_html__( 'Off by default because it also removes the Gravity Forms audit trail. Turning it on keeps medical answers in one place instead of two.', 'woocommerce-emedical-integration' )
		);

		echo '</table>';

		$this->render_mapping_table( $form_id );
	}

	/**
	 * Render the intake field => Gravity Forms field mapping table.
	 *
	 * @param int $form_id Selected form id.
	 */
	private function render_mapping_table( int $form_id ): void {
		echo '<h3>' . esc_html__( 'Field mapping', 'woocommerce-emedical-integration' ) . '</h3>';

		if ( $form_id <= 0 ) {
			echo '<p>' . esc_html__( 'Select a form and save to map its fields.', 'woocommerce-emedical-integration' ) . '</p>';
			return;
		}

		$form = \GFAPI::get_form( $form_id );

		if ( ! $form ) {
			echo '<p>' . esc_html__( 'The selected form no longer exists.', 'woocommerce-emedical-integration' ) . '</p>';
			return;
		}

		$choices = $this->field_choices( $form );
		$map     = $this->settings->gf_field_map();
		$enabled = $this->fields->enabled();

		if ( array() === $enabled ) {
			echo '<p>' . esc_html__( 'No medical intake fields are enabled. Enable some on the Medical intake tab first.', 'woocommerce-emedical-integration' ) . '</p>';
			return;
		}

		echo '<p class="description">' . esc_html__( 'Only enabled intake fields are listed. An unmapped field is simply not collected from this form.', 'woocommerce-emedical-integration' ) . '</p>';

		echo '<table class="widefat striped wc-emed-fields-table"><thead><tr>';
		echo '<th>' . esc_html__( 'Medical intake field', 'woocommerce-emedical-integration' ) . '</th>';
		echo '<th>' . esc_html__( 'eMedical field', 'woocommerce-emedical-integration' ) . '</th>';
		echo '<th>' . esc_html__( 'Required', 'woocommerce-emedical-integration' ) . '</th>';
		echo '<th>' . esc_html__( 'Gravity Forms field', 'woocommerce-emedical-integration' ) . '</th>';
		echo '</tr></thead><tbody>';

		foreach ( $enabled as $intake_id => $definition ) {
			if ( Intake_Fields::TYPE_QUESTIONS === (string) $definition['type'] ) {
				continue;
			}

			$this->mapping_row(
				(string) $intake_id,
				(string) $definition['label'],
				(string) ( $definition['payload'] ?? '' ),
				! empty( $definition['required'] ),
				$choices,
				$map
			);
		}

		echo '<tr><td colspan="4"><strong>' . esc_html__( 'Order and contact details', 'woocommerce-emedical-integration' ) . '</strong><br /><span class="description">' . esc_html__( 'Required to create the WooCommerce order from the assessment. Map at least last name, email, address line 1, city and postcode.', 'woocommerce-emedical-integration' ) . '</span></td></tr>';

		foreach ( self::order_fields() as $key => $label ) {
			$this->mapping_row( 'order.' . $key, $label, 'WooCommerce billing / shipping', in_array( $key, array( 'last_name', 'email', 'address_1', 'city', 'postcode' ), true ), $choices, $map );
		}

		// The questionnaire maps one Gravity Forms field per configured question.
		if ( isset( $enabled['questionnaire'] ) ) {
			foreach ( $this->fields->questions() as $index => $question ) {
				$this->mapping_row(
					'questionnaire.' . $index,
					sprintf(
						/* translators: 1: question number, 2: question text. */
						__( 'Question %1$d: %2$s', 'woocommerce-emedical-integration' ),
						(int) $index + 1,
						$question
					),
					'Questionnaire',
					! empty( $enabled['questionnaire']['required'] ),
					$choices,
					$map
				);
			}
		}

		echo '</tbody></table>';
	}

	/**
	 * Render one mapping row.
	 *
	 * @param string               $intake_id Intake field id.
	 * @param string               $label     Label.
	 * @param string               $payload   eMedical field name.
	 * @param bool                 $required  Whether the field is required.
	 * @param array<string,string> $choices   Gravity Forms field choices.
	 * @param array<string,string> $map       Current map.
	 */
	private function mapping_row( string $intake_id, string $label, string $payload, bool $required, array $choices, array $map ): void {
		$current = (string) ( $map[ $intake_id ] ?? '' );

		echo '<tr>';
		echo '<td><strong>' . esc_html( $label ) . '</strong></td>';
		echo '<td><code>' . esc_html( $payload ) . '</code></td>';
		echo '<td>' . ( $required ? esc_html__( 'Yes', 'woocommerce-emedical-integration' ) : '&mdash;' ) . '</td>';
		echo '<td>';

		printf( '<select name="wc_emed[gf_field_map][%s]">', esc_attr( $intake_id ) );
		printf( '<option value="">%s</option>', esc_html__( '— Not collected —', 'woocommerce-emedical-integration' ) );

		foreach ( $choices as $value => $choice_label ) {
			printf(
				'<option value="%1$s" %2$s>%3$s</option>',
				esc_attr( (string) $value ),
				selected( $current, (string) $value, false ),
				esc_html( (string) $choice_label )
			);
		}

		echo '</select></td></tr>';
	}

	/**
	 * Selectable Gravity Forms fields and inputs, flattened.
	 *
	 * @param array<string,mixed> $form Form.
	 * @return array<string,string>
	 */
	private function field_choices( array $form ): array {
		$choices = array();
		$skip    = array( 'html', 'section', 'page', 'captcha', 'honeypot', 'submit' );

		foreach ( (array) ( $form['fields'] ?? array() ) as $field ) {
			if ( ! is_object( $field ) || ! isset( $field->id ) ) {
				continue;
			}

			$type = (string) ( $field->type ?? '' );

			if ( in_array( $type, $skip, true ) ) {
				continue;
			}

			$label = (string) ( $field->label ?? ( '#' . $field->id ) );

			$choices[ (string) $field->id ] = sprintf( '%s (#%s, %s)', $label, $field->id, $type );

			// Composite fields such as name, address and consent expose inputs.
			if ( empty( $field->inputs ) || ! is_array( $field->inputs ) ) {
				continue;
			}

			foreach ( $field->inputs as $input ) {
				if ( ! is_array( $input ) || empty( $input['id'] ) ) {
					continue;
				}

				if ( ! empty( $input['isHidden'] ) ) { // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- Gravity Forms key.
					continue;
				}

				$choices[ (string) $input['id'] ] = sprintf(
					'— %s › %s (#%s)',
					$label,
					(string) ( $input['label'] ?? '' ),
					(string) $input['id']
				);
			}
		}

		return $choices;
	}

	/**
	 * Sanitise and store this section's settings.
	 *
	 * @param array<string,mixed> $values  Values about to be stored.
	 * @param string              $section Current section.
	 * @param array<string,mixed> $raw     Raw posted values.
	 * @return array<string,mixed>
	 */
	public function save_section( $values, $section, $raw ) {
		if ( self::SECTION !== $section || ! is_array( $values ) ) {
			return $values;
		}

		$raw = is_array( $raw ) ? $raw : array();

		foreach ( array( 'gf_enabled', 'gf_preorder_enabled', 'gf_adopt_uploads', 'gf_suppress_notifications', 'gf_delete_entry' ) as $flag ) {
			$values[ $flag ] = isset( $raw[ $flag ] ) && 'yes' === $raw[ $flag ] ? 'yes' : 'no';
		}

		$values['gf_form_id'] = isset( $raw['gf_form_id'] ) ? max( 0, (int) $raw['gf_form_id'] ) : 0;

		$posted = isset( $raw['gf_field_map'] ) && is_array( $raw['gf_field_map'] ) ? $raw['gf_field_map'] : array();
		$map    = array();

		foreach ( $posted as $intake_id => $gf_id ) {
			$intake_id = sanitize_text_field( (string) $intake_id );
			$gf_id     = trim( sanitize_text_field( (string) $gf_id ) );

			// Gravity Forms ids are numeric, optionally with an input suffix.
			if ( '' === $gf_id || 1 !== preg_match( '/^\d+(\.\d+)?$/', $gf_id ) ) {
				continue;
			}

			if ( 1 !== preg_match( '/^[a-z0-9_.]+$/i', $intake_id ) ) {
				continue;
			}

			$map[ $intake_id ] = $gf_id;
		}

		$values['gf_field_map'] = $map;

		return $values;
	}
}
