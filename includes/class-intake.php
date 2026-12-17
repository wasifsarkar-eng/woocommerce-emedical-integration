<?php
/**
 * Secure medical intake.
 *
 * Deliberately lives on its own page rather than inside the checkout form: that
 * keeps the plugin fully compatible with both the classic checkout and the
 * Cart/Checkout Blocks (Store API), which cannot safely host file uploads or
 * conditional medical questionnaires.
 *
 * @package WCEMed
 */

declare( strict_types=1 );

namespace WCEMed;

use WC_Order;
use WP_Error;

defined( 'ABSPATH' ) || exit;

/**
 * Intake.
 */
class Intake {

	public const SHORTCODE    = 'wc_emed_medical_intake';
	public const SESSION_KEY  = 'wc_emed_intake';
	public const NONCE_ACTION = 'wc_emed_intake_submit';
	public const NOTICE_KEY   = 'wc_emed_intake_notice';

	/**
	 * Settings.
	 *
	 * @var Settings
	 */
	private $settings;

	/**
	 * Field registry.
	 *
	 * @var Intake_Fields
	 */
	private $fields;

	/**
	 * Validator.
	 *
	 * @var Validator
	 */
	private $validator;

	/**
	 * File store.
	 *
	 * @var File_Store
	 */
	private $files;

	/**
	 * Product mapping.
	 *
	 * @var Product_Mapping
	 */
	private $mapping;

	/**
	 * Order service.
	 *
	 * @var Order_Service|null
	 */
	private $orders = null;

	/**
	 * Logger.
	 *
	 * @var Logger
	 */
	private $logger;

	/**
	 * Messages queued for the current render.
	 *
	 * @var array<int,array{type:string,text:string}>
	 */
	private $notices = array();

	/**
	 * Constructor.
	 *
	 * @param Settings        $settings  Settings.
	 * @param Intake_Fields   $fields    Field registry.
	 * @param Validator       $validator Validator.
	 * @param File_Store      $files     File store.
	 * @param Product_Mapping $mapping   Product mapping.
	 * @param Logger          $logger    Logger.
	 */
	public function __construct( Settings $settings, Intake_Fields $fields, Validator $validator, File_Store $files, Product_Mapping $mapping, Logger $logger ) {
		$this->settings  = $settings;
		$this->fields    = $fields;
		$this->validator = $validator;
		$this->files     = $files;
		$this->mapping   = $mapping;
		$this->logger    = $logger;
	}

	/**
	 * Late-bind the order service.
	 *
	 * @param Order_Service $orders Order service.
	 */
	public function set_order_service( Order_Service $orders ): void {
		$this->orders = $orders;
	}

	/**
	 * Register hooks.
	 */
	public function register_hooks(): void {
		add_shortcode( self::SHORTCODE, array( $this, 'render_shortcode' ) );

		add_action( 'template_redirect', array( $this, 'maybe_handle_submission' ), 5 );
		add_action( 'template_redirect', array( $this, 'maybe_require_intake_before_checkout' ), 20 );

		// Carry a pre-checkout intake onto the order, for both checkout stacks.
		add_action( 'woocommerce_checkout_order_processed', array( $this, 'attach_session_intake' ), 20, 3 );
		add_action( 'woocommerce_store_api_checkout_order_processed', array( $this, 'attach_session_intake_blocks' ), 20, 1 );

		// Customer-facing prompts.
		add_action( 'woocommerce_thankyou', array( $this, 'render_order_notice' ), 20, 1 );
		add_action( 'woocommerce_view_order', array( $this, 'render_order_notice' ), 20, 1 );

		add_action( 'wc_emed_awaiting_intake', array( $this, 'on_awaiting_intake' ), 10, 1 );

		add_action( 'wp_enqueue_scripts', array( $this, 'enqueue_assets' ) );
	}

	/* ---------------------------------------------------------------------
	 * URLs, tokens and access control
	 * ------------------------------------------------------------------ */

	/**
	 * Ensure an order has an intake access token, returning it.
	 *
	 * @param WC_Order $order Order.
	 */
	public function ensure_token( WC_Order $order ): string {
		$token = (string) $order->get_meta( Order_Meta::INTAKE_TOKEN, true );

		if ( '' !== $token ) {
			return $token;
		}

		$token = bin2hex( random_bytes( 32 ) );
		$order->update_meta_data( Order_Meta::INTAKE_TOKEN, $token );
		$order->save();

		return $token;
	}

	/**
	 * The page holding the intake shortcode.
	 */
	public function page_id(): int {
		return (int) $this->settings->get( 'intake_page_id', 0 );
	}

	/**
	 * Base URL of the intake page, falling back to the site home.
	 */
	public function page_url(): string {
		$page_id = $this->page_id();
		$url     = $page_id > 0 ? get_permalink( $page_id ) : '';

		return is_string( $url ) && '' !== $url ? $url : home_url( '/' );
	}

	/**
	 * Secure intake URL for an order.
	 *
	 * @param WC_Order $order Order.
	 */
	public function order_url( WC_Order $order ): string {
		return add_query_arg(
			array(
				'wc_emed_order' => $order->get_id(),
				'key'           => $order->get_order_key(),
				'token'         => $this->ensure_token( $order ),
			),
			$this->page_url()
		);
	}

	/**
	 * Resolve and authorise the order referenced by the current request.
	 *
	 * @return WC_Order|WP_Error|null Null when the request is not order-scoped.
	 */
	public function resolve_request_order() {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- Read-only resolution; the token below is the authorisation.
		$order_id = isset( $_REQUEST['wc_emed_order'] ) ? absint( wp_unslash( $_REQUEST['wc_emed_order'] ) ) : 0;
		$key      = isset( $_REQUEST['key'] ) ? sanitize_text_field( wp_unslash( $_REQUEST['key'] ) ) : '';
		$token    = isset( $_REQUEST['token'] ) ? sanitize_text_field( wp_unslash( $_REQUEST['token'] ) ) : '';
		// phpcs:enable WordPress.Security.NonceVerification.Recommended

		if ( $order_id <= 0 ) {
			return null;
		}

		$order = wc_get_order( $order_id );

		if ( ! $order instanceof WC_Order ) {
			return new WP_Error( 'EMED_INTAKE_FORBIDDEN', __( 'That medical information link is not valid.', 'woocommerce-emedical-integration' ) );
		}

		$stored_token = (string) $order->get_meta( Order_Meta::INTAKE_TOKEN, true );

		$key_ok   = '' !== $key && hash_equals( (string) $order->get_order_key(), $key );
		$token_ok = '' !== $stored_token && '' !== $token && hash_equals( $stored_token, $token );

		if ( ! $key_ok || ! $token_ok ) {
			$this->logger->warning( sprintf( 'Rejected intake access attempt for order #%d.', $order_id ) );
			return new WP_Error( 'EMED_INTAKE_FORBIDDEN', __( 'That medical information link is not valid or has expired.', 'woocommerce-emedical-integration' ) );
		}

		// A logged-in visitor may only open their own order, so a shared or
		// leaked link cannot be used from another customer's session.
		$customer_id = (int) $order->get_customer_id();
		$current     = get_current_user_id();

		if ( $current > 0 && $customer_id > 0 && $current !== $customer_id && ! current_user_can( 'manage_woocommerce' ) ) {
			return new WP_Error( 'EMED_INTAKE_FORBIDDEN', __( 'That medical information link belongs to a different account.', 'woocommerce-emedical-integration' ) );
		}

		return $order;
	}

	/* ---------------------------------------------------------------------
	 * Rendering
	 * ------------------------------------------------------------------ */

	/**
	 * Front-end assets, loaded only on the intake page.
	 */
	public function enqueue_assets(): void {
		$page_id = $this->page_id();

		if ( ( $page_id <= 0 || ! is_page( $page_id ) ) && ! is_product() ) {
			return;
		}

		wp_enqueue_style(
			'wc-emed-intake',
			WC_EMED_PLUGIN_URL . 'public/css/intake.css',
			array(),
			WC_EMED_VERSION
		);

		wp_enqueue_script(
			'wc-emed-intake',
			WC_EMED_PLUGIN_URL . 'public/js/intake.js',
			array(),
			WC_EMED_VERSION,
			true
		);
	}

	/**
	 * Shortcode output.
	 *
	 * @param array<string,mixed>|string $atts Shortcode attributes.
	 */
	public function render_shortcode( $atts = array() ): string {
		unset( $atts );

		$order  = $this->resolve_request_order();
		$notices = $this->notices;

		if ( is_wp_error( $order ) ) {
			return $this->wrap_notice( 'error', $order->get_error_message() );
		}

		if ( ! $this->fields->has_enabled_fields() ) {
			return $this->wrap_notice( 'info', __( 'No medical information is required at this time.', 'woocommerce-emedical-integration' ) );
		}

		$is_order_scoped = $order instanceof WC_Order;

		if ( ! $is_order_scoped && Settings::WORKFLOW_PRE_CHECKOUT !== $this->settings->workflow() ) {
			return $this->wrap_notice(
				'info',
				__( 'Open the medical information form using the secure link on your order confirmation or in your order email.', 'woocommerce-emedical-integration' )
			);
		}

		if ( $is_order_scoped && 'yes' === (string) $order->get_meta( Order_Meta::INTAKE_COMPLETE, true ) ) {
			$notices[] = array(
				'type' => 'success',
				'text' => __( 'Your medical information has been submitted. You can update it below if anything has changed.', 'woocommerce-emedical-integration' ),
			);
		}

		$values = $is_order_scoped ? $this->order_data( $order ) : $this->session_data();

		/**
		 * Replace the built-in intake form with alternative markup.
		 *
		 * Returning a string short-circuits the default template. The Gravity
		 * Forms bridge uses this to render a mapped form in place of the
		 * plugin's own, keeping the same secure, token-protected page.
		 *
		 * @param string|null   $output  Replacement markup, or null for the default form.
		 * @param WC_Order|null $order   Order the intake belongs to, if any.
		 * @param array         $values  Stored intake values.
		 * @param array         $notices Queued notices.
		 */
		$replacement = apply_filters( 'wc_emed_intake_form_output', null, $is_order_scoped ? $order : null, $values, $notices );

		if ( is_string( $replacement ) && '' !== $replacement ) {
			return $replacement;
		}

		$template = wc_locate_template(
			'wc-emed/medical-intake.php',
			'',
			WC_EMED_PLUGIN_DIR . 'templates/'
		);

		if ( ! is_readable( $template ) ) {
			$template = WC_EMED_PLUGIN_DIR . 'templates/medical-intake.php';
		}

		$args = array(
			'fields'      => $this->fields->enabled(),
			'questions'   => $this->fields->questions(),
			'values'      => $values,
			'order'       => $is_order_scoped ? $order : null,
			'notices'     => $notices,
			'intro'       => (string) $this->settings->get( 'intake_notice', '' ),
			'nonce_field' => wp_nonce_field( self::NONCE_ACTION, '_wc_emed_nonce', true, false ),
			'form_action' => $this->current_url(),
			'intake'      => $this,
		);

		ob_start();
		// The template only reads from $args; it never executes user input.
		load_template( $template, false, $args );

		return (string) ob_get_clean();
	}

	/**
	 * Add the "complete your medical information" prompt to order pages.
	 *
	 * @param int $order_id Order id.
	 */
	public function render_order_notice( $order_id ): void {
		$order = wc_get_order( (int) $order_id );

		if ( ! $order instanceof WC_Order ) {
			return;
		}

		if ( ! $this->mapping->order_has_eligible_items( $order ) || ! $this->fields->has_enabled_fields() ) {
			return;
		}

		$complete = 'yes' === (string) $order->get_meta( Order_Meta::INTAKE_COMPLETE, true );

		if ( $complete ) {
			printf(
				'<div class="wc-emed-order-notice wc-emed-order-notice--done"><p>%s</p></div>',
				esc_html__( 'Your medical information has been submitted for review.', 'woocommerce-emedical-integration' )
			);

			return;
		}

		printf(
			'<div class="wc-emed-order-notice"><p>%s</p><p><a class="button" href="%s">%s</a></p></div>',
			esc_html__( 'We need some medical information before a prescriber can review your order.', 'woocommerce-emedical-integration' ),
			esc_url( $this->order_url( $order ) ),
			esc_html__( 'Complete medical intake', 'woocommerce-emedical-integration' )
		);
	}

	/* ---------------------------------------------------------------------
	 * Submission handling
	 * ------------------------------------------------------------------ */

	/**
	 * Handle an intake form POST.
	 */
	public function maybe_handle_submission(): void {
		if ( ! isset( $_POST['wc_emed_intake_submit'] ) ) {
			return;
		}

		if ( ! isset( $_POST['_wc_emed_nonce'] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['_wc_emed_nonce'] ) ), self::NONCE_ACTION ) ) {
			$this->notices[] = array(
				'type' => 'error',
				'text' => __( 'Your session expired. Please try again.', 'woocommerce-emedical-integration' ),
			);
			return;
		}

		$order = $this->resolve_request_order();

		if ( is_wp_error( $order ) ) {
			$this->notices[] = array(
				'type' => 'error',
				'text' => $order->get_error_message(),
			);
			return;
		}

		$existing = $order instanceof WC_Order ? $this->order_data( $order ) : $this->session_data();
		$result   = $this->collect( $existing );

		if ( is_wp_error( $result ) ) {
			$this->notices[] = array(
				'type' => 'error',
				'text' => $result->get_error_message(),
			);
			return;
		}

		$data = $result;

		if ( $order instanceof WC_Order ) {
			$this->save_to_order( $order, $data );
			return;
		}

		$this->save_to_session( $data );

		$missing = $this->missing_required( $data );

		if ( array() !== $missing ) {
			$this->notices[] = array(
				'type' => 'error',
				'text' => sprintf(
					/* translators: %s: comma-separated field labels. */
					__( 'Please complete: %s', 'woocommerce-emedical-integration' ),
					implode( ', ', $missing )
				),
			);
			return;
		}

		// Pre-checkout flow: send the customer on to checkout.
		wp_safe_redirect( wc_get_checkout_url() );
		exit;
	}

	/**
	 * Persist intake onto an order and, when complete, resume submission.
	 *
	 * @param WC_Order            $order Order.
	 * @param array<string,mixed> $data  Collected data.
	 */
	private function save_to_order( WC_Order $order, array $data ): void {
		$missing = $this->store_intake( $order, $data, __( 'Customer completed the medical intake form.', 'woocommerce-emedical-integration' ) );

		if ( array() !== $missing ) {
			$this->notices[] = array(
				'type' => 'error',
				'text' => sprintf(
					/* translators: %s: comma-separated field labels. */
					__( 'Your information was saved, but these are still required: %s', 'woocommerce-emedical-integration' ),
					implode( ', ', $missing )
				),
			);
			return;
		}

		$this->notices[] = array(
			'type' => 'success',
			'text' => __( 'Thank you. Your medical information has been submitted for review.', 'woocommerce-emedical-integration' ),
		);
	}

	/**
	 * Persist intake data onto an order and, when it is complete, queue the
	 * eMedical submission.
	 *
	 * This is the single entry point any intake source uses — the built-in
	 * form, the Gravity Forms bridge, or custom code — so validation, the order
	 * note, the completion action and the submission trigger all behave
	 * identically no matter where the answers came from.
	 *
	 * @param WC_Order            $order Order.
	 * @param array<string,mixed> $data  Intake data keyed by intake field id.
	 * @param string              $note  Order note to add when the intake completes.
	 * @return string[] Labels of required fields that are still missing.
	 */
	public function store_intake( WC_Order $order, array $data, string $note = '' ): array {
		$missing = $this->missing_required( $data );

		$order->update_meta_data( Order_Meta::INTAKE, $data );
		$order->update_meta_data( Order_Meta::INTAKE_DATE, current_time( 'mysql', true ) );
		$order->update_meta_data( Order_Meta::INTAKE_COMPLETE, array() === $missing ? 'yes' : 'no' );
		$order->save();

		if ( array() !== $missing ) {
			$this->logger->info(
				sprintf( 'Order #%d: intake saved but still incomplete (%d required field(s) outstanding).', $order->get_id(), count( $missing ) )
			);

			return $missing;
		}

		if ( '' === $note ) {
			$note = __( 'Customer completed the medical intake form.', 'woocommerce-emedical-integration' );
		}

		$order->add_order_note( $note );
		$order->save();

		$this->logger->info( sprintf( 'Order #%d: medical intake completed.', $order->get_id() ) );

		/**
		 * Fires when an order's medical intake becomes complete.
		 *
		 * @param WC_Order $order Order.
		 */
		do_action( 'wc_emed_intake_completed', $order );

		if ( $this->orders ) {
			$this->orders->on_intake_completed( $order->get_id() );
		}

		return array();
	}

	/**
	 * Read and validate the posted fields.
	 *
	 * @param array<string,mixed> $existing Previously stored values.
	 * @return array<string,mixed>|WP_Error
	 */
	private function collect( array $existing ) {
		$data = $existing;

		foreach ( $this->fields->enabled() as $id => $definition ) {
			$type  = (string) $definition['type'];
			$input = 'wc_emed_' . $id;

			switch ( $type ) {
				case Intake_Fields::TYPE_CONSENT:
					// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Nonce verified by the caller.
					$data[ $id ] = isset( $_POST[ $input ] ) && '1' === sanitize_text_field( wp_unslash( $_POST[ $input ] ) );
					break;

				case Intake_Fields::TYPE_SELECT:
					// phpcs:ignore WordPress.Security.NonceVerification.Missing
					$value   = isset( $_POST[ $input ] ) ? sanitize_text_field( wp_unslash( $_POST[ $input ] ) ) : '';
					$options = isset( $definition['options'] ) && is_array( $definition['options'] ) ? array_keys( $definition['options'] ) : array();

					$data[ $id ] = in_array( $value, $options, true ) ? $value : '';
					break;

				case Intake_Fields::TYPE_DATE:
					// phpcs:ignore WordPress.Security.NonceVerification.Missing
					$value = isset( $_POST[ $input ] ) ? sanitize_text_field( wp_unslash( $_POST[ $input ] ) ) : '';

					if ( '' !== $value && ! Validator::is_valid_dob( $value ) ) {
						return new WP_Error( 'EMED_INTAKE_DOB', __( 'Please enter a valid date of birth.', 'woocommerce-emedical-integration' ) );
					}

					$data[ $id ] = $value;
					break;

				case Intake_Fields::TYPE_TEXTAREA:
					// phpcs:ignore WordPress.Security.NonceVerification.Missing
					$value       = isset( $_POST[ $input ] ) ? sanitize_textarea_field( wp_unslash( $_POST[ $input ] ) ) : '';
					$data[ $id ] = $this->truncate( $value, 2000 );
					break;

				case Intake_Fields::TYPE_QUESTIONS:
					$answers   = array();
					// phpcs:ignore WordPress.Security.NonceVerification.Missing
					$posted    = isset( $_POST[ $input ] ) && is_array( $_POST[ $input ] ) ? wp_unslash( $_POST[ $input ] ) : array();
					$questions = $this->fields->questions();

					foreach ( array_keys( $questions ) as $index ) {
						$answer = isset( $posted[ $index ] ) ? sanitize_textarea_field( (string) $posted[ $index ] ) : '';
						$answers[ $index ] = $this->truncate( $answer, 1000 );
					}

					$data[ $id ] = $answers;
					break;

				case Intake_Fields::TYPE_IMAGE:
					$stored = $this->handle_upload( $input, $definition, false );

					if ( is_wp_error( $stored ) ) {
						return $stored;
					}

					if ( null !== $stored ) {
						if ( isset( $data[ $id ]['path'] ) && is_string( $data[ $id ]['path'] ) ) {
							$this->files->delete( $data[ $id ]['path'] );
						}

						$data[ $id ] = $stored;
					}
					break;

				case Intake_Fields::TYPE_FILES:
					$stored = $this->handle_upload( $input, $definition, true );

					if ( is_wp_error( $stored ) ) {
						return $stored;
					}

					if ( is_array( $stored ) && array() !== $stored ) {
						$current     = isset( $data[ $id ] ) && is_array( $data[ $id ] ) ? $data[ $id ] : array();
						$data[ $id ] = array_slice( array_merge( $current, $stored ), 0, 10 );
					}
					break;

				default:
					// phpcs:ignore WordPress.Security.NonceVerification.Missing
					$value       = isset( $_POST[ $input ] ) ? sanitize_text_field( wp_unslash( $_POST[ $input ] ) ) : '';
					$data[ $id ] = $this->truncate( $value, 255 );
					break;
			}
		}

		return $data;
	}

	/**
	 * Validate and store an uploaded file (or files).
	 *
	 * @param string               $input      Input name.
	 * @param array<string,mixed>  $definition Field definition.
	 * @param bool                 $multiple   Whether the input accepts many files.
	 * @return array<string,mixed>|array<int,array<string,mixed>>|null|WP_Error
	 */
	private function handle_upload( string $input, array $definition, bool $multiple ) {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Nonce verified by the caller.
		if ( ! isset( $_FILES[ $input ] ) ) {
			return $multiple ? array() : null;
		}

		$mimes = isset( $definition['mimes'] ) && is_array( $definition['mimes'] )
			? array_map( 'strval', $definition['mimes'] )
			: array( 'image/jpeg', 'image/png', 'application/pdf' );

		// $_FILES is validated inside File_Store::store(); no sanitising helper
		// exists for the superglobal itself.
		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized, WordPress.Security.NonceVerification.Missing
		$raw = $_FILES[ $input ];

		if ( ! $multiple ) {
			if ( ! isset( $raw['error'] ) || UPLOAD_ERR_NO_FILE === (int) $raw['error'] ) {
				return null;
			}

			return $this->files->store( (array) $raw, $mimes );
		}

		$stored = array();
		$names  = isset( $raw['name'] ) && is_array( $raw['name'] ) ? $raw['name'] : array();

		foreach ( array_keys( $names ) as $index ) {
			$entry = array(
				'name'     => $raw['name'][ $index ] ?? '',
				'type'     => $raw['type'][ $index ] ?? '',
				'tmp_name' => $raw['tmp_name'][ $index ] ?? '',
				'error'    => $raw['error'][ $index ] ?? UPLOAD_ERR_NO_FILE,
				'size'     => $raw['size'][ $index ] ?? 0,
			);

			if ( UPLOAD_ERR_NO_FILE === (int) $entry['error'] ) {
				continue;
			}

			$result = $this->files->store( $entry, $mimes );

			if ( is_wp_error( $result ) ) {
				return $result;
			}

			$stored[] = $result;
		}

		return $stored;
	}

	/**
	 * Labels of enabled+required fields that are still empty.
	 *
	 * @param array<string,mixed> $data Collected data.
	 * @return string[]
	 */
	public function missing_required( array $data ): array {
		$missing = array();

		foreach ( $this->fields->enabled() as $id => $definition ) {
			if ( empty( $definition['required'] ) ) {
				continue;
			}

			if ( ! $this->validator->has_value( $definition, $data[ $id ] ?? null ) ) {
				$missing[] = (string) $definition['label'];
			}
		}

		return $missing;
	}

	/* ---------------------------------------------------------------------
	 * Workflow B — intake before checkout
	 * ------------------------------------------------------------------ */

	/**
	 * Redirect a customer from checkout to the intake page when the cart holds
	 * an eMedical treatment and the pre-checkout workflow is active.
	 *
	 * A page-level redirect works identically for the classic checkout and for
	 * the Checkout Block, and adds nothing to either form.
	 */
	public function maybe_require_intake_before_checkout(): void {
		if ( Settings::WORKFLOW_PRE_CHECKOUT !== $this->settings->workflow() || ! $this->settings->is_enabled() ) {
			return;
		}

		if ( ! function_exists( 'is_checkout' ) || ! is_checkout() || is_wc_endpoint_url( 'order-received' ) || is_wc_endpoint_url( 'order-pay' ) ) {
			return;
		}

		if ( ! $this->fields->has_enabled_fields() || ! $this->mapping->cart_has_eligible_items() ) {
			return;
		}

		if ( array() === $this->missing_required( $this->session_data() ) ) {
			return;
		}

		$page_id = $this->page_id();

		if ( $page_id <= 0 || is_page( $page_id ) ) {
			return;
		}

		wc_add_notice(
			__( 'Please complete your medical information before checking out.', 'woocommerce-emedical-integration' ),
			'notice'
		);

		wp_safe_redirect( $this->page_url() );
		exit;
	}

	/**
	 * Copy a session intake onto a newly created classic-checkout order.
	 *
	 * @param int                 $order_id Order id.
	 * @param array<string,mixed> $posted   Posted data (unused).
	 * @param WC_Order|null       $order    Order object.
	 */
	public function attach_session_intake( $order_id, $posted = array(), $order = null ): void {
		unset( $posted );

		if ( ! $order instanceof WC_Order ) {
			$order = wc_get_order( (int) $order_id );
		}

		if ( $order instanceof WC_Order ) {
			$this->transfer_session_intake( $order );
		}
	}

	/**
	 * Copy a session intake onto a Store API (Checkout Block) order.
	 *
	 * @param WC_Order $order Order.
	 */
	public function attach_session_intake_blocks( $order ): void {
		if ( $order instanceof WC_Order ) {
			$this->transfer_session_intake( $order );
		}
	}

	/**
	 * Move intake data from the WooCommerce session onto an order.
	 *
	 * @param WC_Order $order Order.
	 */
	private function transfer_session_intake( WC_Order $order ): void {
		if ( Settings::WORKFLOW_PRE_CHECKOUT !== $this->settings->workflow() ) {
			return;
		}

		$data = $this->session_data();

		if ( array() === $data ) {
			return;
		}

		$order->update_meta_data( Order_Meta::INTAKE, $data );
		$order->update_meta_data( Order_Meta::INTAKE_DATE, current_time( 'mysql', true ) );
		$order->update_meta_data( Order_Meta::INTAKE_COMPLETE, array() === $this->missing_required( $data ) ? 'yes' : 'no' );
		$order->save();

		$this->clear_session();
	}

	/* ---------------------------------------------------------------------
	 * Storage helpers
	 * ------------------------------------------------------------------ */

	/**
	 * Intake data stored on an order.
	 *
	 * @param WC_Order $order Order.
	 * @return array<string,mixed>
	 */
	public function order_data( WC_Order $order ): array {
		$data = $order->get_meta( Order_Meta::INTAKE, true );

		return is_array( $data ) ? $data : array();
	}

	/**
	 * Intake data held in the WooCommerce session.
	 *
	 * @return array<string,mixed>
	 */
	public function session_data(): array {
		if ( ! function_exists( 'WC' ) || ! WC()->session ) {
			return array();
		}

		$data = WC()->session->get( self::SESSION_KEY );

		return is_array( $data ) ? $data : array();
	}

	/**
	 * Save a completed third-party intake for transfer to the next checkout
	 * order. Used by the Gravity Forms pre-checkout bridge.
	 *
	 * @param array<string,mixed> $data Medical intake data.
	 * @return string[] Missing required field labels.
	 */
	public function store_session_intake( array $data ): array {
		$this->save_to_session( $data );

		return $this->missing_required( $data );
	}

	/**
	 * Store intake data in the WooCommerce session.
	 *
	 * @param array<string,mixed> $data Data.
	 */
	private function save_to_session( array $data ): void {
		if ( ! function_exists( 'WC' ) || ! WC()->session ) {
			return;
		}

		WC()->session->set( self::SESSION_KEY, $data );
	}

	/**
	 * Drop the session copy once it lives on an order.
	 */
	private function clear_session(): void {
		if ( function_exists( 'WC' ) && WC()->session ) {
			WC()->session->set( self::SESSION_KEY, null );
		}
	}

	/**
	 * Fire the "medical information required" notification.
	 *
	 * @param WC_Order $order Order.
	 */
	public function on_awaiting_intake( $order ): void {
		if ( $order instanceof WC_Order ) {
			$this->ensure_token( $order );
			do_action( 'wc_emed_notify_intake_required', $order->get_id(), $order );
		}
	}

	/* ---------------------------------------------------------------------
	 * Small helpers
	 * ------------------------------------------------------------------ */

	/**
	 * Current URL, preserving the order/key/token query args.
	 */
	private function current_url(): string {
		$order = $this->resolve_request_order();

		if ( $order instanceof WC_Order ) {
			return $this->order_url( $order );
		}

		return $this->page_url();
	}

	/**
	 * Truncate a string to a maximum length, multibyte-safe.
	 *
	 * @param string $value  Value.
	 * @param int    $length Maximum characters.
	 */
	private function truncate( string $value, int $length ): string {
		if ( function_exists( 'mb_substr' ) ) {
			return mb_substr( $value, 0, $length );
		}

		return substr( $value, 0, $length );
	}

	/**
	 * Render a standalone notice block.
	 *
	 * @param string $type Notice type.
	 * @param string $text Message.
	 */
	private function wrap_notice( string $type, string $text ): string {
		return sprintf(
			'<div class="wc-emed-notice wc-emed-notice--%1$s">%2$s</div>',
			esc_attr( $type ),
			esc_html( $text )
		);
	}
}
