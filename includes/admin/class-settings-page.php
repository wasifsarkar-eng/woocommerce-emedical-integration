<?php
/**
 * WooCommerce → Settings → eMedical.
 *
 * Rendered with native WordPress admin markup inside the WooCommerce settings
 * form, so it saves with WooCommerce's own nonce and Save button.
 *
 * @package WCEMed
 */

declare( strict_types=1 );

namespace WCEMed\Admin;

use WCEMed\Intake;
use WCEMed\Intake_Fields;
use WCEMed\Settings;
use WCEMed\Status_Sync;
use WCEMed\Webhook_Store;

defined( 'ABSPATH' ) || exit;

/**
 * Settings_Page.
 */
class Settings_Page {

	public const TAB = 'emedical';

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
	 * Intake service.
	 *
	 * @var Intake
	 */
	private $intake;

	/**
	 * Webhook store.
	 *
	 * @var Webhook_Store
	 */
	private $events;

	/**
	 * Constructor.
	 *
	 * @param Settings      $settings Settings.
	 * @param Intake_Fields $fields   Intake fields.
	 * @param Intake        $intake   Intake service.
	 * @param Webhook_Store $events   Event store.
	 */
	public function __construct( Settings $settings, Intake_Fields $fields, Intake $intake, Webhook_Store $events ) {
		$this->settings = $settings;
		$this->fields   = $fields;
		$this->intake   = $intake;
		$this->events   = $events;
	}

	/**
	 * Register hooks.
	 */
	public function register_hooks(): void {
		add_filter( 'woocommerce_settings_tabs_array', array( $this, 'add_tab' ), 60 );
		add_action( 'woocommerce_settings_tabs_' . self::TAB, array( $this, 'render' ) );
		add_action( 'woocommerce_sections_' . self::TAB, array( $this, 'render_sections' ) );
		add_action( 'woocommerce_settings_save_' . self::TAB, array( $this, 'save' ) );
	}

	/**
	 * Add the settings tab.
	 *
	 * @param array<string,string> $tabs Tabs.
	 * @return array<string,string>
	 */
	public function add_tab( $tabs ) {
		$tabs[ self::TAB ] = __( 'eMedical', 'woocommerce-emedical-integration' );

		return $tabs;
	}

	/**
	 * Section definitions.
	 *
	 * @return array<string,string>
	 */
	private function sections(): array {
		$sections = array(
			''           => __( 'Connection', 'woocommerce-emedical-integration' ),
			'workflow'   => __( 'Workflow', 'woocommerce-emedical-integration' ),
			'intake'     => __( 'Medical intake', 'woocommerce-emedical-integration' ),
			'status'     => __( 'Status mapping', 'woocommerce-emedical-integration' ),
			'webhooks'   => __( 'Webhooks', 'woocommerce-emedical-integration' ),
			'prescriber' => __( 'Prescriber', 'woocommerce-emedical-integration' ),
			'data'       => __( 'Data & privacy', 'woocommerce-emedical-integration' ),
		);

		/**
		 * Register an extra section on the eMedical settings tab.
		 *
		 * Used by the optional Gravity Forms bridge, which hides its own section
		 * when Gravity Forms is not active.
		 *
		 * @param array<string,string> $sections Section id => label.
		 */
		$sections = apply_filters( 'wc_emed_settings_sections', $sections );

		return is_array( $sections ) ? $sections : array();
	}

	/**
	 * Currently selected section.
	 */
	private function current_section(): string {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only navigation state.
		return isset( $_GET['section'] ) ? sanitize_key( wp_unslash( $_GET['section'] ) ) : '';
	}

	/**
	 * Section navigation.
	 */
	public function render_sections(): void {
		$current = $this->current_section();

		echo '<ul class="subsubsub">';

		$links = array();

		foreach ( $this->sections() as $id => $label ) {
			$url = admin_url( 'admin.php?page=wc-settings&tab=' . self::TAB . ( '' !== $id ? '&section=' . $id : '' ) );

			$links[] = sprintf(
				'<li><a href="%s" class="%s">%s</a></li>',
				esc_url( $url ),
				$current === $id ? 'current' : '',
				esc_html( $label )
			);
		}

		echo wp_kses_post( implode( ' | ', $links ) );
		echo '</ul><br class="clear" />';
	}

	/**
	 * Render the current section.
	 */
	public function render(): void {
		if ( ! current_user_can( Admin::CAPABILITY ) ) {
			return;
		}

		switch ( $this->current_section() ) {
			case 'workflow':
				$this->render_workflow();
				break;
			case 'intake':
				$this->render_intake();
				break;
			case 'status':
				$this->render_status();
				break;
			case 'webhooks':
				$this->render_webhooks();
				break;
			case 'prescriber':
				$this->render_prescriber();
				break;
			case 'data':
				$this->render_data();
				break;
			case '':
				$this->render_connection();
				break;
			default:
				/**
				 * Render a section registered through wc_emed_settings_sections.
				 *
				 * @param string $section Section id.
				 */
				do_action( 'wc_emed_settings_render_section', $this->current_section() );
				break;
		}
	}

	/* ---------------------------------------------------------------------
	 * Sections
	 * ------------------------------------------------------------------ */

	/**
	 * Connection settings and the ping test.
	 */
	private function render_connection(): void {
		echo '<h2>' . esc_html__( 'eMedical Health connection', 'woocommerce-emedical-integration' ) . '</h2>';
		echo '<p>' . esc_html__( 'Credentials are issued by the eMedical team. They are stored with autoloading disabled and are never sent to the browser.', 'woocommerce-emedical-integration' ) . '</p>';

		echo '<table class="form-table" role="presentation">';

		$this->checkbox_row( 'enabled', __( 'Enable integration', 'woocommerce-emedical-integration' ), __( 'Send eligible paid orders to eMedical Health.', 'woocommerce-emedical-integration' ) );

		$this->text_row(
			'api_base_url',
			__( 'API base URL', 'woocommerce-emedical-integration' ),
			__( 'Defaults to https://emedical.health/api/public. Override with the WC_EMED_API_BASE_URL constant for staging.', 'woocommerce-emedical-integration' ),
			'regular-text code'
		);

		$this->text_row( 'api_username', __( 'API username', 'woocommerce-emedical-integration' ), '' );
		$this->secret_row( 'api_password', __( 'API password', 'woocommerce-emedical-integration' ), __( 'Leave blank to keep the stored password.', 'woocommerce-emedical-integration' ) );
		$this->text_row(
			'clinic_name',
			__( 'Customer / clinic name', 'woocommerce-emedical-integration' ),
			__( 'The plugin Base64-encodes this into the required Customer header. Enter the plain name, not the encoded value.', 'woocommerce-emedical-integration' )
		);

		$this->select_row(
			'integration_mode',
			__( 'Integration mode', 'woocommerce-emedical-integration' ),
			array(
				Settings::MODE_MOCT     => __( 'MOCT Consultation — an eMedical prescriber reviews the request', 'woocommerce-emedical-integration' ),
				Settings::MODE_EXTERNAL => __( 'External Prescription — your clinic already holds a signed prescription', 'woocommerce-emedical-integration' ),
			),
			__( 'External Prescription mode requires authorised prescriber credentials on the Prescriber tab.', 'woocommerce-emedical-integration' )
		);

		$this->checkbox_row(
			'test_mode',
			__( 'Test mode', 'woocommerce-emedical-integration' ),
			__( 'Send the patient first name as "Test", as eMedical documents for non-production submissions.', 'woocommerce-emedical-integration' )
		);

		$this->checkbox_row(
			'test_submit_unpaid',
			__( 'Test: submit unpaid orders immediately', 'woocommerce-emedical-integration' ),
			__( 'Only active while Test mode is enabled. Lets a pending test order be sent to eMedical so the full automation can be verified without taking payment. This still sends a real API request.', 'woocommerce-emedical-integration' )
		);

		$this->checkbox_row(
			'debug_logging',
			__( 'Debug logging', 'woocommerce-emedical-integration' ),
			__( 'Write verbose entries to the wc-emedical log. Secrets and medical data are redacted even in debug mode.', 'woocommerce-emedical-integration' )
		);

		$this->number_row( 'request_timeout', __( 'Request timeout (seconds)', 'woocommerce-emedical-integration' ), '', 5, 60 );

		echo '<tr valign="top"><th scope="row" class="titledesc">' . esc_html__( 'Connection test', 'woocommerce-emedical-integration' ) . '</th><td class="forminp">';
		printf(
			'<button type="button" class="button" id="wc-emed-test-connection">%s</button> <span id="wc-emed-test-result" class="wc-emed-test-result"></span>',
			esc_html__( 'Test eMedical Connection', 'woocommerce-emedical-integration' )
		);
		echo '<p class="description">' . esc_html__( 'Calls GET /ping on the server. Save your credentials first. The API password is never displayed.', 'woocommerce-emedical-integration' ) . '</p>';
		echo '</td></tr>';

		echo '</table>';

		$log_url = admin_url( 'admin.php?page=wc-status&tab=logs' );

		printf(
			'<p class="description">%s <a href="%s">%s</a></p>',
			esc_html__( 'Integration activity is written to the WooCommerce log source "wc-emedical".', 'woocommerce-emedical-integration' ),
			esc_url( $log_url ),
			esc_html__( 'View logs', 'woocommerce-emedical-integration' )
		);
	}

	/**
	 * Submission triggers, workflow and retries.
	 */
	private function render_workflow(): void {
		echo '<h2>' . esc_html__( 'Submission workflow', 'woocommerce-emedical-integration' ) . '</h2>';
		echo '<p>' . esc_html__( 'Submissions always run in the background through Action Scheduler. Checkout never waits for eMedical.', 'woocommerce-emedical-integration' ) . '</p>';

		echo '<table class="form-table" role="presentation">';

		$triggers = array(
			'payment_complete' => __( 'Payment complete', 'woocommerce-emedical-integration' ),
			'processing'       => __( 'Order status changes to Processing', 'woocommerce-emedical-integration' ),
			'completed'        => __( 'Order status changes to Completed', 'woocommerce-emedical-integration' ),
			'on-hold'          => __( 'Order status changes to On hold (for gateways that treat it as paid)', 'woocommerce-emedical-integration' ),
		);

		$selected = $this->settings->get( 'submission_triggers', array() );
		$selected = is_array( $selected ) ? $selected : array();

		echo '<tr valign="top"><th scope="row" class="titledesc">' . esc_html__( 'Submission triggers', 'woocommerce-emedical-integration' ) . '</th><td class="forminp"><fieldset>';

		foreach ( $triggers as $value => $label ) {
			printf(
				'<label><input type="checkbox" name="wc_emed[submission_triggers][]" value="%1$s" %2$s /> %3$s</label><br />',
				esc_attr( $value ),
				checked( in_array( $value, $selected, true ), true, false ),
				esc_html( $label )
			);
		}

		echo '<p class="description">' . esc_html__( 'All triggers pass through one idempotent service, so enabling several cannot create duplicate consultations.', 'woocommerce-emedical-integration' ) . '</p>';
		echo '</fieldset></td></tr>';

		$this->select_row(
			'intake_workflow',
			__( 'Intake workflow', 'woocommerce-emedical-integration' ),
			array(
				Settings::WORKFLOW_POST_PAYMENT => __( 'After payment — customer completes intake from a secure link (recommended)', 'woocommerce-emedical-integration' ),
				Settings::WORKFLOW_PRE_CHECKOUT => __( 'Before checkout — customer must complete intake before paying', 'woocommerce-emedical-integration' ),
			),
			__( 'Either way, an order with incomplete intake is held as "Awaiting medical intake" and never sent as a partial consultation.', 'woocommerce-emedical-integration' )
		);

		$this->number_row( 'retry_count', __( 'Maximum attempts', 'woocommerce-emedical-integration' ), __( 'Applies only to transient failures such as timeouts, HTTP 429 and HTTP 5xx. Authentication and validation failures are never retried.', 'woocommerce-emedical-integration' ), 1, 20 );

		$this->select_row(
			'auto_cancel',
			__( 'Automatic cancellation', 'woocommerce-emedical-integration' ),
			array(
				'no'        => __( 'Never cancel automatically (recommended)', 'woocommerce-emedical-integration' ),
				'cancelled' => __( 'When the WooCommerce order is cancelled', 'woocommerce-emedical-integration' ),
				'refunded'  => __( 'When the WooCommerce order is refunded', 'woocommerce-emedical-integration' ),
				'both'      => __( 'When the order is cancelled or refunded', 'woocommerce-emedical-integration' ),
			),
			__( 'eMedical refuses to cancel visits that are already approved, shipped or picked up. Those refusals are recorded on the order for staff to follow up manually.', 'woocommerce-emedical-integration' )
		);

		echo '</table>';

		echo '<h2>' . esc_html__( 'Reconciliation', 'woocommerce-emedical-integration' ) . '</h2>';
		echo '<p>' . esc_html__( 'Webhooks are the primary update mechanism. Reconciliation is an optional safety net for missed deliveries and is off by default.', 'woocommerce-emedical-integration' ) . '</p>';

		echo '<table class="form-table" role="presentation">';
		$this->checkbox_row( 'reconcile_enabled', __( 'Enable reconciliation', 'woocommerce-emedical-integration' ), __( 'Hourly sweep that refreshes only sent orders that have had no update for the period below.', 'woocommerce-emedical-integration' ) );
		$this->number_row( 'reconcile_stale_hours', __( 'Consider stale after (hours)', 'woocommerce-emedical-integration' ), '', 1, 720 );
		$this->number_row( 'reconcile_batch', __( 'Maximum orders per sweep', 'woocommerce-emedical-integration' ), __( 'Requests are spread out to stay well within the documented limit of 60 requests per minute.', 'woocommerce-emedical-integration' ), 1, 50 );
		echo '</table>';
	}

	/**
	 * Intake field configuration.
	 */
	private function render_intake(): void {
		echo '<h2>' . esc_html__( 'Medical intake fields', 'woocommerce-emedical-integration' ) . '</h2>';
		echo '<p>' . esc_html__( 'Enable only the information your clinic actually needs. Disabled fields are never collected, stored or transmitted.', 'woocommerce-emedical-integration' ) . '</p>';

		$config = $this->fields->config();

		echo '<table class="widefat striped wc-emed-fields-table"><thead><tr>';
		echo '<th>' . esc_html__( 'Field', 'woocommerce-emedical-integration' ) . '</th>';
		echo '<th>' . esc_html__( 'eMedical field', 'woocommerce-emedical-integration' ) . '</th>';
		echo '<th>' . esc_html__( 'Enabled', 'woocommerce-emedical-integration' ) . '</th>';
		echo '<th>' . esc_html__( 'Required', 'woocommerce-emedical-integration' ) . '</th>';
		echo '</tr></thead><tbody>';

		foreach ( $this->fields->definitions() as $id => $definition ) {
			$enabled  = isset( $config[ $id ]['enabled'] ) && 'yes' === $config[ $id ]['enabled'];
			$required = isset( $config[ $id ]['required'] ) && 'yes' === $config[ $id ]['required'];

			printf(
				'<tr><td><strong>%1$s</strong></td><td><code>%2$s</code></td>'
				. '<td><input type="checkbox" name="wc_emed[intake_fields][%3$s][enabled]" value="yes" %4$s /></td>'
				. '<td><input type="checkbox" name="wc_emed[intake_fields][%3$s][required]" value="yes" %5$s /></td></tr>',
				esc_html( (string) $definition['label'] ),
				esc_html( isset( $definition['payload'] ) ? (string) $definition['payload'] : '' ),
				esc_attr( (string) $id ),
				checked( $enabled, true, false ),
				checked( $required, true, false )
			);
		}

		echo '</tbody></table>';

		echo '<table class="form-table" role="presentation">';

		$questions = $this->fields->questions();

		echo '<tr valign="top"><th scope="row" class="titledesc">' . esc_html__( 'Questionnaire questions', 'woocommerce-emedical-integration' ) . '</th><td class="forminp">';
		printf(
			'<textarea name="wc_emed[questionnaire]" rows="8" cols="60" class="large-text code">%s</textarea>',
			esc_textarea( implode( "\n", $questions ) )
		);
		echo '<p class="description">' . esc_html__( 'One question per line. Sent to eMedical as the documented Q1/A1, Q2/A2 questionnaire object. Leave empty to hide the questionnaire.', 'woocommerce-emedical-integration' ) . '</p>';
		echo '</td></tr>';

		$pages = get_pages( array( 'number' => 200 ) );
		$page_options = array( 0 => __( '— Select a page —', 'woocommerce-emedical-integration' ) );

		foreach ( $pages as $page ) {
			$page_options[ (string) $page->ID ] = $page->post_title;
		}

		$this->select_row(
			'intake_page_id',
			__( 'Medical intake page', 'woocommerce-emedical-integration' ),
			$page_options,
			sprintf(
				/* translators: %s: shortcode. */
				__( 'The page containing the %s shortcode. One was created automatically on activation.', 'woocommerce-emedical-integration' ),
				'[' . Intake::SHORTCODE . ']'
			)
		);

		echo '<tr valign="top"><th scope="row" class="titledesc">' . esc_html__( 'Intake introduction', 'woocommerce-emedical-integration' ) . '</th><td class="forminp">';
		printf(
			'<textarea name="wc_emed[intake_notice]" rows="4" cols="60" class="large-text">%s</textarea>',
			esc_textarea( (string) $this->settings->get( 'intake_notice', '' ) )
		);
		echo '<p class="description">' . esc_html__( 'Optional text shown above the intake form.', 'woocommerce-emedical-integration' ) . '</p>';
		echo '</td></tr>';

		$this->number_row( 'max_file_size_mb', __( 'Maximum upload size (MB)', 'woocommerce-emedical-integration' ), '', 1, 64 );
		$this->number_row( 'max_payload_mb', __( 'Maximum API payload size (MB)', 'woocommerce-emedical-integration' ), __( 'eMedical does not publish a request size limit, so the plugin enforces its own rather than guessing.', 'woocommerce-emedical-integration' ), 1, 100 );

		echo '</table>';
	}

	/**
	 * eMedical status → WooCommerce status mapping.
	 */
	private function render_status(): void {
		echo '<h2>' . esc_html__( 'Status mapping', 'woocommerce-emedical-integration' ) . '</h2>';
		echo '<p>' . esc_html__( 'By default an eMedical status only updates eMedical metadata and never changes the WooCommerce order status. Map a status only when you are certain you want that behaviour.', 'woocommerce-emedical-integration' ) . '</p>';
		echo '<p><strong>' . esc_html__( 'An approved consultation is not a fulfilled order. Do not map "Approved by Prescriber" to Completed unless your fulfilment process genuinely ends there.', 'woocommerce-emedical-integration' ) . '</strong></p>';

		$map      = $this->settings->status_map();
		$statuses = wc_get_order_statuses();

		echo '<table class="widefat striped"><thead><tr>';
		echo '<th>' . esc_html__( 'eMedical status', 'woocommerce-emedical-integration' ) . '</th>';
		echo '<th>' . esc_html__( 'WooCommerce order status', 'woocommerce-emedical-integration' ) . '</th>';
		echo '</tr></thead><tbody>';

		foreach ( Status_Sync::known_statuses() as $emed_status ) {
			$current = '';

			foreach ( $map as $key => $value ) {
				if ( 0 === strcasecmp( (string) $key, $emed_status ) ) {
					$current = (string) $value;
					break;
				}
			}

			echo '<tr><td>' . esc_html( $emed_status ) . '</td><td>';
			printf( '<select name="wc_emed[status_map][%s]">', esc_attr( $emed_status ) );
			printf( '<option value="">%s</option>', esc_html__( 'No change (recommended)', 'woocommerce-emedical-integration' ) );

			foreach ( $statuses as $slug => $label ) {
				printf(
					'<option value="%1$s" %2$s>%3$s</option>',
					esc_attr( $slug ),
					selected( $current, $slug, false ),
					esc_html( $label )
				);
			}

			echo '</select></td></tr>';
		}

		echo '</tbody></table>';
		echo '<p class="description">' . esc_html__( 'Statuses eMedical adds in future are handled safely: an unmapped status updates metadata only.', 'woocommerce-emedical-integration' ) . '</p>';
	}

	/**
	 * Webhook configuration and recent deliveries.
	 */
	private function render_webhooks(): void {
		echo '<h2>' . esc_html__( 'Webhooks', 'woocommerce-emedical-integration' ) . '</h2>';

		$url       = $this->settings->webhook_url();
		$is_https  = 0 === strpos( $url, 'https://' );

		echo '<table class="form-table" role="presentation">';

		echo '<tr valign="top"><th scope="row" class="titledesc">' . esc_html__( 'Webhook URL', 'woocommerce-emedical-integration' ) . '</th><td class="forminp">';
		printf(
			'<input type="text" class="large-text code" readonly onfocus="this.select();" value="%s" />',
			esc_attr( $url )
		);

		if ( ! $is_https ) {
			echo '<p class="description" style="color:#b32d2e;">' . esc_html__( 'This URL is not HTTPS. eMedical only delivers to HTTPS endpoints.', 'woocommerce-emedical-integration' ) . '</p>';
		}

		echo '<p class="description">' . esc_html__( 'Register this exact URL in the eMedical API Portal.', 'woocommerce-emedical-integration' ) . '</p>';
		echo '</td></tr>';

		$this->secret_row(
			'webhook_secret',
			__( 'Webhook signing secret', 'woocommerce-emedical-integration' ),
			__( 'Shown once by eMedical when the webhook is created. Leave blank to keep the stored secret. Can also be set with the WC_EMED_WEBHOOK_SECRET constant.', 'woocommerce-emedical-integration' )
		);

		echo '</table>';

		echo '<h3>' . esc_html__( 'How to register this webhook', 'woocommerce-emedical-integration' ) . '</h3>';
		echo '<ol class="wc-emed-steps">';
		echo '<li>' . esc_html__( 'Open the eMedical API Portal.', 'woocommerce-emedical-integration' ) . '</li>';
		echo '<li>' . esc_html__( 'Go to Webhooks and choose Add Webhook.', 'woocommerce-emedical-integration' ) . '</li>';
		echo '<li>' . esc_html__( 'Paste the HTTPS webhook URL shown above.', 'woocommerce-emedical-integration' ) . '</li>';
		echo '<li>' . esc_html__( 'Subscribe to the events you need: moct.visit.created, moct.visit.status_changed, moct.script.status_changed, moct.script.tracking_added, and — if you use Prescription Only — moct.prescription.signed, moct.prescription.held and moct.prescription.released.', 'woocommerce-emedical-integration' ) . '</li>';
		echo '<li>' . esc_html__( 'Copy the signing secret eMedical displays. It is shown only once.', 'woocommerce-emedical-integration' ) . '</li>';
		echo '<li>' . esc_html__( 'Paste it into the Webhook signing secret field above and save.', 'woocommerce-emedical-integration' ) . '</li>';
		echo '<li>' . esc_html__( 'Use the portal\'s test webhook feature to send a delivery.', 'woocommerce-emedical-integration' ) . '</li>';
		echo '<li>' . esc_html__( 'Confirm the delivery appears in the table below with the status "received" or "processed". A signature failure is logged and never appears here.', 'woocommerce-emedical-integration' ) . '</li>';
		echo '</ol>';

		$recent = $this->events->recent( 15 );

		echo '<h3>' . esc_html__( 'Recent webhook deliveries', 'woocommerce-emedical-integration' ) . '</h3>';

		if ( array() === $recent ) {
			echo '<p>' . esc_html__( 'No webhook deliveries recorded yet.', 'woocommerce-emedical-integration' ) . '</p>';
			return;
		}

		echo '<table class="widefat striped"><thead><tr>';
		echo '<th>' . esc_html__( 'Received', 'woocommerce-emedical-integration' ) . '</th>';
		echo '<th>' . esc_html__( 'Event', 'woocommerce-emedical-integration' ) . '</th>';
		echo '<th>' . esc_html__( 'Visit ID', 'woocommerce-emedical-integration' ) . '</th>';
		echo '<th>' . esc_html__( 'Order', 'woocommerce-emedical-integration' ) . '</th>';
		echo '<th>' . esc_html__( 'Status', 'woocommerce-emedical-integration' ) . '</th>';
		echo '<th>' . esc_html__( 'Note', 'woocommerce-emedical-integration' ) . '</th>';
		echo '</tr></thead><tbody>';

		foreach ( $recent as $row ) {
			$order_id = (int) $row['order_id'];
			$order    = $order_id > 0 ? wc_get_order( $order_id ) : null;

			echo '<tr>';
			echo '<td>' . esc_html( (string) $row['received_at'] ) . '</td>';
			echo '<td><code>' . esc_html( (string) $row['event_type'] ) . '</code></td>';
			echo '<td>' . esc_html( (string) $row['visit_id'] ) . '</td>';
			echo '<td>';

			if ( $order ) {
				printf(
					'<a href="%s">#%s</a>',
					esc_url( $order->get_edit_order_url() ),
					esc_html( (string) $order->get_order_number() )
				);
			} else {
				echo '&mdash;';
			}

			echo '</td>';
			echo '<td>' . esc_html( (string) $row['status'] ) . '</td>';
			echo '<td>' . esc_html( (string) $row['message'] ) . '</td>';
			echo '</tr>';
		}

		echo '</tbody></table>';
		echo '<p class="description">' . esc_html__( 'Webhook payloads are never stored. Only the delivery metadata shown here is retained.', 'woocommerce-emedical-integration' ) . '</p>';
	}

	/**
	 * Prescriber credentials for External Prescription mode.
	 */
	private function render_prescriber(): void {
		echo '<h2>' . esc_html__( 'Authorised prescriber', 'woocommerce-emedical-integration' ) . '</h2>';
		echo '<p>' . esc_html__( 'Used only in External Prescription mode, where your clinic already holds a signed prescription. These values must come from your authorised prescriber. The plugin will never generate an NPI, DEA number or signature.', 'woocommerce-emedical-integration' ) . '</p>';

		$prescriber = $this->settings->prescriber();

		$rows = array(
			'first_name'  => __( 'First name', 'woocommerce-emedical-integration' ),
			'middle_name' => __( 'Middle name', 'woocommerce-emedical-integration' ),
			'last_name'   => __( 'Last name', 'woocommerce-emedical-integration' ),
			'phone'       => __( 'Phone', 'woocommerce-emedical-integration' ),
			'address'     => __( 'Address', 'woocommerce-emedical-integration' ),
			'city'        => __( 'City', 'woocommerce-emedical-integration' ),
			'state'       => __( 'State', 'woocommerce-emedical-integration' ),
			'zip'         => __( 'ZIP', 'woocommerce-emedical-integration' ),
			'npi'         => __( 'NPI (10 digits)', 'woocommerce-emedical-integration' ),
			'dea'         => __( 'DEA (required for controlled substances)', 'woocommerce-emedical-integration' ),
		);

		echo '<table class="form-table" role="presentation">';

		foreach ( $rows as $key => $label ) {
			printf(
				'<tr valign="top"><th scope="row" class="titledesc"><label for="wc_emed_prescriber_%1$s">%2$s</label></th><td class="forminp">'
				. '<input type="text" id="wc_emed_prescriber_%1$s" name="wc_emed[prescriber][%1$s]" value="%3$s" class="regular-text" /></td></tr>',
				esc_attr( $key ),
				esc_html( $label ),
				esc_attr( (string) $prescriber[ $key ] )
			);
		}

		printf(
			'<tr valign="top"><th scope="row" class="titledesc">%1$s</th><td class="forminp">'
			. '<input type="text" name="wc_emed[prescriber][signature_jpg]" value="%2$s" class="regular-text code" />'
			. '<p class="description">%3$s</p></td></tr>',
			esc_html__( 'Signature image', 'woocommerce-emedical-integration' ),
			esc_attr( (string) $prescriber['signature_jpg'] ),
			esc_html__( 'Relative path of the prescriber signature inside the protected upload directory (wp-content/uploads/wc-emed-secure). Place the file there manually so it is never publicly reachable.', 'woocommerce-emedical-integration' )
		);

		echo '</table>';
	}

	/**
	 * Retention and uninstall behaviour.
	 */
	private function render_data(): void {
		echo '<h2>' . esc_html__( 'Data retention and privacy', 'woocommerce-emedical-integration' ) . '</h2>';
		echo '<p>' . esc_html__( 'This plugin minimises how much medical data is stored, but it does not make a site HIPAA compliant. Hosting, encryption, access control, backups and business associate agreements remain your responsibility.', 'woocommerce-emedical-integration' ) . '</p>';

		echo '<table class="form-table" role="presentation">';

		$this->checkbox_row(
			'delete_uploads_after_send',
			__( 'Delete uploads after transmission', 'woocommerce-emedical-integration' ),
			__( 'Remove ID photos, body photos and attachments from this site once eMedical has accepted them. Recommended.', 'woocommerce-emedical-integration' )
		);

		$this->checkbox_row(
			'retain_signed_rx',
			__( 'Retain signed prescriptions', 'woocommerce-emedical-integration' ),
			__( 'Keep signed prescription PDFs returned for Prescription Only visits in protected storage. Off by default.', 'woocommerce-emedical-integration' )
		);

		$this->number_row( 'event_retention_days', __( 'Webhook record retention (days)', 'woocommerce-emedical-integration' ), __( 'Only delivery metadata is retained; payloads are never stored.', 'woocommerce-emedical-integration' ), 1, 3650 );

		$this->checkbox_row(
			'retention_lock',
			__( 'Retention lock', 'woocommerce-emedical-integration' ),
			__( 'Refuse WordPress personal-data erasure requests for eMedical records. Enable this where clinical or legal retention obligations apply.', 'woocommerce-emedical-integration' )
		);

		$this->checkbox_row(
			'uninstall_remove_data',
			__( 'Remove all plugin data on uninstall', 'woocommerce-emedical-integration' ),
			__( 'Off by default. When on, deleting the plugin removes its settings, its tables and its stored uploads. WooCommerce orders are never deleted.', 'woocommerce-emedical-integration' )
		);

		echo '</table>';

		echo '<p class="description">' . esc_html__( 'Uploaded documents are stored outside the media library in wp-content/uploads/wc-emed-secure with directory guards. Confirm your web server honours them — see the plugin README for how to test.', 'woocommerce-emedical-integration' ) . '</p>';
	}

	/* ---------------------------------------------------------------------
	 * Saving
	 * ------------------------------------------------------------------ */

	/**
	 * Persist the posted section.
	 *
	 * WooCommerce verifies its own "woocommerce-settings" nonce before this
	 * runs; the capability check is repeated here.
	 */
	public function save(): void {
		if ( ! current_user_can( Admin::CAPABILITY ) ) {
			return;
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- WC_Admin_Settings::save() verifies the woocommerce-settings nonce first.
		$raw = isset( $_POST['wc_emed'] ) && is_array( $_POST['wc_emed'] ) ? wp_unslash( $_POST['wc_emed'] ) : array();

		$values  = array();
		$section = $this->current_section();

		$checkbox_fields = array(
			''         => array( 'enabled', 'test_mode', 'test_submit_unpaid', 'debug_logging' ),
			'workflow' => array( 'reconcile_enabled' ),
			'data'     => array( 'delete_uploads_after_send', 'retain_signed_rx', 'retention_lock', 'uninstall_remove_data' ),
		);

		foreach ( ( $checkbox_fields[ $section ] ?? array() ) as $field ) {
			$values[ $field ] = isset( $raw[ $field ] ) && 'yes' === $raw[ $field ] ? 'yes' : 'no';
		}

		$text_fields = array( 'api_username', 'clinic_name', 'intake_notice' );

		foreach ( $text_fields as $field ) {
			if ( isset( $raw[ $field ] ) ) {
				$values[ $field ] = 'intake_notice' === $field
					? sanitize_textarea_field( (string) $raw[ $field ] )
					: sanitize_text_field( (string) $raw[ $field ] );
			}
		}

		if ( isset( $raw['api_base_url'] ) ) {
			$url                    = esc_url_raw( trim( (string) $raw['api_base_url'] ) );
			$values['api_base_url'] = '' !== $url ? untrailingslashit( $url ) : Settings::DEFAULT_BASE_URL;
		}

		// Blank secret fields keep the stored value rather than clearing it.
		foreach ( array( 'api_password', 'webhook_secret' ) as $secret ) {
			if ( isset( $raw[ $secret ] ) && '' !== trim( (string) $raw[ $secret ] ) ) {
				$values[ $secret ] = trim( (string) $raw[ $secret ] );
			}
		}

		if ( isset( $raw['integration_mode'] ) ) {
			$values['integration_mode'] = Settings::MODE_EXTERNAL === $raw['integration_mode'] ? Settings::MODE_EXTERNAL : Settings::MODE_MOCT;
		}

		if ( isset( $raw['intake_workflow'] ) ) {
			$values['intake_workflow'] = Settings::WORKFLOW_PRE_CHECKOUT === $raw['intake_workflow'] ? Settings::WORKFLOW_PRE_CHECKOUT : Settings::WORKFLOW_POST_PAYMENT;
		}

		if ( isset( $raw['auto_cancel'] ) ) {
			$allowed              = array( 'no', 'cancelled', 'refunded', 'both' );
			$values['auto_cancel'] = in_array( (string) $raw['auto_cancel'], $allowed, true ) ? (string) $raw['auto_cancel'] : 'no';
		}

		$numbers = array(
			'request_timeout'       => array( 5, 60 ),
			'retry_count'           => array( 1, 20 ),
			'reconcile_stale_hours' => array( 1, 720 ),
			'reconcile_batch'       => array( 1, 50 ),
			'max_file_size_mb'      => array( 1, 64 ),
			'max_payload_mb'        => array( 1, 100 ),
			'event_retention_days'  => array( 1, 3650 ),
			'intake_page_id'        => array( 0, PHP_INT_MAX ),
		);

		foreach ( $numbers as $field => $bounds ) {
			if ( isset( $raw[ $field ] ) ) {
				$values[ $field ] = max( $bounds[0], min( $bounds[1], (int) $raw[ $field ] ) );
			}
		}

		if ( 'workflow' === $section ) {
			$allowed  = array( 'payment_complete', 'processing', 'completed', 'on-hold' );
			$posted   = isset( $raw['submission_triggers'] ) && is_array( $raw['submission_triggers'] ) ? $raw['submission_triggers'] : array();
			$triggers = array();

			foreach ( $posted as $trigger ) {
				$trigger = sanitize_text_field( (string) $trigger );

				if ( in_array( $trigger, $allowed, true ) ) {
					$triggers[] = $trigger;
				}
			}

			$values['submission_triggers'] = $triggers;
		}

		if ( 'intake' === $section ) {
			$posted = isset( $raw['intake_fields'] ) && is_array( $raw['intake_fields'] ) ? $raw['intake_fields'] : array();
			$config = array();

			foreach ( array_keys( $this->fields->definitions() ) as $id ) {
				$config[ $id ] = array(
					'enabled'  => isset( $posted[ $id ]['enabled'] ) && 'yes' === $posted[ $id ]['enabled'] ? 'yes' : 'no',
					'required' => isset( $posted[ $id ]['required'] ) && 'yes' === $posted[ $id ]['required'] ? 'yes' : 'no',
				);
			}

			$values['intake_fields'] = $config;

			$questions = isset( $raw['questionnaire'] ) ? (string) $raw['questionnaire'] : '';
			$lines     = preg_split( '/\r\n|\r|\n/', $questions );
			$clean     = array();

			foreach ( is_array( $lines ) ? $lines : array() as $line ) {
				$line = sanitize_text_field( trim( $line ) );

				if ( '' !== $line ) {
					$clean[] = $line;
				}
			}

			$values['questionnaire'] = array_slice( $clean, 0, 50 );
		}

		if ( 'status' === $section ) {
			$posted = isset( $raw['status_map'] ) && is_array( $raw['status_map'] ) ? $raw['status_map'] : array();
			$map    = array();
			$valid  = array_keys( wc_get_order_statuses() );

			foreach ( $posted as $emed_status => $wc_status ) {
				$wc_status = sanitize_text_field( (string) $wc_status );

				if ( '' !== $wc_status && in_array( $wc_status, $valid, true ) ) {
					$map[ sanitize_text_field( (string) $emed_status ) ] = $wc_status;
				}
			}

			$values['status_map'] = $map;
		}

		if ( 'prescriber' === $section ) {
			$posted     = isset( $raw['prescriber'] ) && is_array( $raw['prescriber'] ) ? $raw['prescriber'] : array();
			$prescriber = array();

			foreach ( array_keys( Settings::defaults()['prescriber'] ) as $key ) {
				$prescriber[ $key ] = isset( $posted[ $key ] ) ? sanitize_text_field( (string) $posted[ $key ] ) : '';
			}

			$values['prescriber'] = $prescriber;
		}

		/**
		 * Contribute sanitised values for a section registered through
		 * wc_emed_settings_sections.
		 *
		 * The raw array has already been unslashed but not sanitised — a
		 * listener must sanitise everything it takes from it.
		 *
		 * @param array  $values  Values about to be stored.
		 * @param string $section Current section id.
		 * @param array  $raw     Raw posted wc_emed array.
		 */
		$values = apply_filters( 'wc_emed_settings_save_section', $values, $section, $raw );

		$this->settings->update( is_array( $values ) ? $values : array() );
	}

	/* ---------------------------------------------------------------------
	 * Field renderers
	 * ------------------------------------------------------------------ */

	/**
	 * Render a text input row.
	 *
	 * @param string $key         Setting key.
	 * @param string $label       Label.
	 * @param string $description Description.
	 * @param string $class       Input class.
	 */
	private function text_row( string $key, string $label, string $description, string $class = 'regular-text' ): void {
		$constant = $this->settings->is_constant_defined( $key );

		printf(
			'<tr valign="top"><th scope="row" class="titledesc"><label for="wc_emed_%1$s">%2$s</label></th><td class="forminp">'
			. '<input type="text" id="wc_emed_%1$s" name="wc_emed[%1$s]" value="%3$s" class="%4$s" %5$s />',
			esc_attr( $key ),
			esc_html( $label ),
			esc_attr( (string) $this->settings->get( $key, '' ) ),
			esc_attr( $class ),
			$constant ? 'disabled' : ''
		);

		$this->description( $description, $constant );

		echo '</td></tr>';
	}

	/**
	 * Render a write-only secret row. The stored value is never sent to the browser.
	 *
	 * @param string $key         Setting key.
	 * @param string $label       Label.
	 * @param string $description Description.
	 */
	private function secret_row( string $key, string $label, string $description ): void {
		$constant = $this->settings->is_constant_defined( $key );
		$stored   = '' !== (string) $this->settings->get( $key, '' );

		printf(
			'<tr valign="top"><th scope="row" class="titledesc"><label for="wc_emed_%1$s">%2$s</label></th><td class="forminp">'
			. '<input type="password" id="wc_emed_%1$s" name="wc_emed[%1$s]" value="" autocomplete="new-password" class="regular-text" placeholder="%3$s" %4$s />',
			esc_attr( $key ),
			esc_html( $label ),
			esc_attr( $stored ? __( '•••••••• (saved)', 'woocommerce-emedical-integration' ) : __( 'Not set', 'woocommerce-emedical-integration' ) ),
			$constant ? 'disabled' : ''
		);

		$this->description( $description, $constant );

		echo '</td></tr>';
	}

	/**
	 * Render a checkbox row.
	 *
	 * @param string $key   Setting key.
	 * @param string $label Label.
	 * @param string $text  Checkbox text.
	 */
	private function checkbox_row( string $key, string $label, string $text ): void {
		printf(
			'<tr valign="top"><th scope="row" class="titledesc">%1$s</th><td class="forminp"><fieldset>'
			. '<label for="wc_emed_%2$s"><input type="checkbox" id="wc_emed_%2$s" name="wc_emed[%2$s]" value="yes" %3$s /> %4$s</label>'
			. '</fieldset></td></tr>',
			esc_html( $label ),
			esc_attr( $key ),
			checked( 'yes', (string) $this->settings->get( $key, 'no' ), false ),
			esc_html( $text )
		);
	}

	/**
	 * Render a select row.
	 *
	 * @param string               $key         Setting key.
	 * @param string               $label       Label.
	 * @param array<string,string> $options     Options.
	 * @param string               $description Description.
	 */
	private function select_row( string $key, string $label, array $options, string $description = '' ): void {
		$current = (string) $this->settings->get( $key, '' );

		printf(
			'<tr valign="top"><th scope="row" class="titledesc"><label for="wc_emed_%1$s">%2$s</label></th><td class="forminp">'
			. '<select id="wc_emed_%1$s" name="wc_emed[%1$s]">',
			esc_attr( $key ),
			esc_html( $label )
		);

		foreach ( $options as $value => $text ) {
			printf(
				'<option value="%1$s" %2$s>%3$s</option>',
				esc_attr( (string) $value ),
				selected( $current, (string) $value, false ),
				esc_html( (string) $text )
			);
		}

		echo '</select>';

		$this->description( $description, false );

		echo '</td></tr>';
	}

	/**
	 * Render a number row.
	 *
	 * @param string $key         Setting key.
	 * @param string $label       Label.
	 * @param string $description Description.
	 * @param int    $min         Minimum.
	 * @param int    $max         Maximum.
	 */
	private function number_row( string $key, string $label, string $description, int $min, int $max ): void {
		printf(
			'<tr valign="top"><th scope="row" class="titledesc"><label for="wc_emed_%1$s">%2$s</label></th><td class="forminp">'
			. '<input type="number" id="wc_emed_%1$s" name="wc_emed[%1$s]" value="%3$s" min="%4$d" max="%5$d" step="1" class="small-text" />',
			esc_attr( $key ),
			esc_html( $label ),
			esc_attr( (string) $this->settings->get( $key, $min ) ),
			(int) $min,
			(int) $max
		);

		$this->description( $description, false );

		echo '</td></tr>';
	}

	/**
	 * Render a field description, noting constant overrides.
	 *
	 * @param string $description Description.
	 * @param bool   $constant    Whether a constant overrides the field.
	 */
	private function description( string $description, bool $constant ): void {
		if ( $constant ) {
			echo '<p class="description">' . esc_html__( 'This value is set by a constant in wp-config.php and cannot be edited here.', 'woocommerce-emedical-integration' ) . '</p>';
			return;
		}

		if ( '' !== $description ) {
			echo '<p class="description">' . esc_html( $description ) . '</p>';
		}
	}
}
