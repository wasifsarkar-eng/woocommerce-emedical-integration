<?php
/**
 * Typed accessor over the plugin settings option.
 *
 * The option is stored with autoload disabled. Secrets may instead be supplied
 * by wp-config.php constants, which take precedence and are never written to
 * the database.
 *
 * @package WCEMed
 */

declare( strict_types=1 );

namespace WCEMed;

defined( 'ABSPATH' ) || exit;

/**
 * Settings.
 */
class Settings {

	public const OPTION = 'wc_emed_settings';

	public const MODE_MOCT     = 'moct';
	public const MODE_EXTERNAL = 'external';

	public const WORKFLOW_POST_PAYMENT = 'post_payment';
	public const WORKFLOW_PRE_CHECKOUT = 'pre_checkout';

	public const DEFAULT_BASE_URL = 'https://emedical.health/api/public';

	/**
	 * Cached settings array.
	 *
	 * @var array<string,mixed>|null
	 */
	private $cache = null;

	/**
	 * Default settings. Conservative by design: nothing is auto-mapped, nothing
	 * is auto-cancelled, and reconciliation is off.
	 *
	 * @return array<string,mixed>
	 */
	public static function defaults(): array {
		return array(
			'enabled'                   => 'no',
			'api_base_url'              => self::DEFAULT_BASE_URL,
			'api_username'              => '',
			'api_password'              => '',
			'clinic_name'               => '',
			'integration_mode'          => self::MODE_MOCT,
			'test_mode'                 => 'no',
			'test_submit_unpaid'        => 'no',
			'debug_logging'             => 'no',
			'request_timeout'           => 30,

			'webhook_secret'            => '',

			'submission_triggers'       => array( 'payment_complete', 'processing', 'completed' ),
			'intake_workflow'           => self::WORKFLOW_POST_PAYMENT,
			'retry_count'               => 5,

			'status_map'                => array(),
			'auto_cancel'               => 'no',

			'reconcile_enabled'         => 'no',
			'reconcile_stale_hours'     => 24,
			'reconcile_batch'           => 20,

			'delete_uploads_after_send' => 'yes',
			'retain_signed_rx'          => 'no',
			'event_retention_days'      => 90,
			'retention_lock'            => 'no',
			'uninstall_remove_data'     => 'no',

			'max_file_size_mb'          => 8,
			'max_payload_mb'            => 20,

			'intake_fields'             => Intake_Fields::default_config(),
			'questionnaire'             => array(),
			'intake_page_id'            => 0,
			'intake_notice'             => '',

			/* Optional Gravity Forms intake bridge. */
			'gf_enabled'                => 'no',
			'gf_preorder_enabled'       => 'no',
			'gf_form_id'                => 0,
			'gf_field_map'              => array(),
			'gf_suppress_notifications' => 'yes',
			'gf_adopt_uploads'          => 'yes',
			'gf_delete_entry'           => 'no',

			'prescriber'                => array(
				'first_name'    => '',
				'middle_name'   => '',
				'last_name'     => '',
				'phone'         => '',
				'address'       => '',
				'city'          => '',
				'state'         => '',
				'zip'           => '',
				'npi'           => '',
				'dea'           => '',
				'signature_jpg' => '',
			),
		);
	}

	/**
	 * All settings, merged over defaults.
	 *
	 * @return array<string,mixed>
	 */
	public function all(): array {
		if ( null === $this->cache ) {
			$stored      = get_option( self::OPTION, array() );
			$stored      = is_array( $stored ) ? $stored : array();
			$this->cache = array_merge( self::defaults(), $stored );
		}

		return $this->cache;
	}

	/**
	 * Read one setting.
	 *
	 * @param string $key     Key.
	 * @param mixed  $default Fallback.
	 * @return mixed
	 */
	public function get( string $key, $default = null ) {
		$all = $this->all();
		return array_key_exists( $key, $all ) ? $all[ $key ] : $default;
	}

	/**
	 * Persist a full settings array (already sanitised by the settings page).
	 *
	 * @param array<string,mixed> $values Values.
	 */
	public function update( array $values ): void {
		$merged = array_merge( $this->all(), $values );
		update_option( self::OPTION, $merged, 'no' );
		$this->cache = $merged;
	}

	/**
	 * Reset the in-request cache (used by tests and after an external update).
	 */
	public function flush(): void {
		$this->cache = null;
	}

	/* ---------------------------------------------------------------------
	 * Credentials
	 * ------------------------------------------------------------------ */

	/**
	 * API base URL without a trailing slash.
	 */
	public function base_url(): string {
		$url = defined( 'WC_EMED_API_BASE_URL' ) ? (string) constant( 'WC_EMED_API_BASE_URL' ) : (string) $this->get( 'api_base_url', self::DEFAULT_BASE_URL );
		$url = trim( $url );

		if ( '' === $url ) {
			$url = self::DEFAULT_BASE_URL;
		}

		/** This filter is documented in docs/architecture.md */
		$url = (string) apply_filters( 'wc_emed_api_base_url', $url );

		return untrailingslashit( $url );
	}

	/**
	 * API username.
	 */
	public function username(): string {
		if ( defined( 'WC_EMED_API_USERNAME' ) ) {
			return (string) constant( 'WC_EMED_API_USERNAME' );
		}
		return (string) $this->get( 'api_username', '' );
	}

	/**
	 * API password.
	 */
	public function password(): string {
		if ( defined( 'WC_EMED_API_PASSWORD' ) ) {
			return (string) constant( 'WC_EMED_API_PASSWORD' );
		}
		return (string) $this->get( 'api_password', '' );
	}

	/**
	 * Clinic / customer name (raw, not Base64).
	 */
	public function clinic_name(): string {
		if ( defined( 'WC_EMED_CLINIC_NAME' ) ) {
			return (string) constant( 'WC_EMED_CLINIC_NAME' );
		}
		return (string) $this->get( 'clinic_name', '' );
	}

	/**
	 * Webhook signing secret.
	 */
	public function webhook_secret(): string {
		if ( defined( 'WC_EMED_WEBHOOK_SECRET' ) ) {
			return (string) constant( 'WC_EMED_WEBHOOK_SECRET' );
		}
		return (string) $this->get( 'webhook_secret', '' );
	}

	/**
	 * True when a secret is supplied by a constant (so the UI can say so).
	 *
	 * @param string $which One of api_password, webhook_secret, api_username, clinic_name, api_base_url.
	 */
	public function is_constant_defined( string $which ): bool {
		$map = array(
			'api_password'   => 'WC_EMED_API_PASSWORD',
			'webhook_secret' => 'WC_EMED_WEBHOOK_SECRET',
			'api_username'   => 'WC_EMED_API_USERNAME',
			'clinic_name'    => 'WC_EMED_CLINIC_NAME',
			'api_base_url'   => 'WC_EMED_API_BASE_URL',
		);

		return isset( $map[ $which ] ) && defined( $map[ $which ] );
	}

	/**
	 * Whether every credential needed to talk to eMed is present.
	 */
	public function has_credentials(): bool {
		return '' !== $this->username() && '' !== $this->password() && '' !== $this->clinic_name();
	}

	/* ---------------------------------------------------------------------
	 * Behaviour flags
	 * ------------------------------------------------------------------ */

	/**
	 * Master switch.
	 */
	public function is_enabled(): bool {
		return 'yes' === $this->get( 'enabled' ) && $this->has_credentials();
	}

	/**
	 * Debug logging switch.
	 */
	public function is_debug_enabled(): bool {
		return 'yes' === $this->get( 'debug_logging' );
	}

	/**
	 * Test mode forces FirstName "Test" as eMed documents for non-production data.
	 */
	public function is_test_mode(): bool {
		return 'yes' === $this->get( 'test_mode' );
	}

	/**
	 * Test-only escape hatch for an end-to-end integration check. It never
	 * applies in production mode, even when this option was accidentally left on.
	 */
	public function allows_unpaid_test_submission(): bool {
		return $this->is_test_mode() && 'yes' === $this->get( 'test_submit_unpaid', 'no' );
	}

	/**
	 * Whether the selected Gravity Form may create a pending order before payment.
	 */
	public function gf_preorder_enabled(): bool {
		return $this->gf_enabled() && 'yes' === $this->get( 'gf_preorder_enabled', 'no' );
	}

	/**
	 * Active integration mode.
	 */
	public function mode(): string {
		$mode = (string) $this->get( 'integration_mode', self::MODE_MOCT );
		return self::MODE_EXTERNAL === $mode ? self::MODE_EXTERNAL : self::MODE_MOCT;
	}

	/**
	 * Intake workflow.
	 */
	public function workflow(): string {
		$flow = (string) $this->get( 'intake_workflow', self::WORKFLOW_POST_PAYMENT );
		return self::WORKFLOW_PRE_CHECKOUT === $flow ? self::WORKFLOW_PRE_CHECKOUT : self::WORKFLOW_POST_PAYMENT;
	}

	/**
	 * Enabled submission triggers.
	 *
	 * @return string[]
	 */
	public function submission_triggers(): array {
		$triggers = $this->get( 'submission_triggers', array() );
		$triggers = is_array( $triggers ) ? array_map( 'strval', $triggers ) : array();

		/** This filter is documented in docs/architecture.md */
		$triggers = apply_filters( 'wc_emed_submission_trigger', $triggers );

		return is_array( $triggers ) ? $triggers : array();
	}

	/**
	 * Maximum submission attempts.
	 */
	public function retry_count(): int {
		$count = (int) $this->get( 'retry_count', 5 );
		$count = max( 1, min( 20, $count ) );

		/** This filter is documented in docs/architecture.md */
		return (int) apply_filters( 'wc_emed_retry_count', $count );
	}

	/**
	 * HTTP timeout in seconds.
	 */
	public function timeout(): int {
		return max( 5, min( 60, (int) $this->get( 'request_timeout', 30 ) ) );
	}

	/**
	 * eMed status -> WooCommerce status mapping. Empty values mean "no change".
	 *
	 * @return array<string,string>
	 */
	public function status_map(): array {
		$map = $this->get( 'status_map', array() );
		$map = is_array( $map ) ? $map : array();

		/** This filter is documented in docs/architecture.md */
		$map = apply_filters( 'wc_emed_status_mapping', $map );

		return is_array( $map ) ? $map : array();
	}

	/**
	 * Maximum single upload size in bytes.
	 */
	public function max_file_size(): int {
		return max( 1, (int) $this->get( 'max_file_size_mb', 8 ) ) * MB_IN_BYTES;
	}

	/**
	 * Maximum encoded payload size in bytes.
	 */
	public function max_payload_size(): int {
		return max( 1, (int) $this->get( 'max_payload_mb', 20 ) ) * MB_IN_BYTES;
	}

	/**
	 * Configured prescriber block for External Prescription mode.
	 *
	 * @return array<string,string>
	 */
	public function prescriber(): array {
		$data = $this->get( 'prescriber', array() );
		$data = is_array( $data ) ? $data : array();

		return array_merge( self::defaults()['prescriber'], array_map( 'strval', $data ) );
	}

	/**
	 * Whether the Gravity Forms intake bridge is switched on and usable.
	 *
	 * Requires Gravity Forms to be active and a form to have been chosen; the
	 * built-in intake form is used whenever either is missing.
	 */
	public function gf_enabled(): bool {
		return 'yes' === $this->get( 'gf_enabled', 'no' )
			&& $this->gf_form_id() > 0
			&& class_exists( 'GFAPI' );
	}

	/**
	 * Selected Gravity Forms form id.
	 */
	public function gf_form_id(): int {
		return max( 0, (int) $this->get( 'gf_form_id', 0 ) );
	}

	/**
	 * Intake field id => Gravity Forms field/input id.
	 *
	 * @return array<string,string>
	 */
	public function gf_field_map(): array {
		$map = $this->get( 'gf_field_map', array() );
		$map = is_array( $map ) ? $map : array();

		$clean = array();

		foreach ( $map as $intake_id => $gf_id ) {
			$gf_id = trim( (string) $gf_id );

			if ( '' !== $gf_id ) {
				$clean[ (string) $intake_id ] = $gf_id;
			}
		}

		/**
		 * Filter the Gravity Forms field mapping.
		 *
		 * @param array $clean Intake field id => GF field/input id.
		 */
		$filtered = apply_filters( 'wc_emed_gf_field_map', $clean );

		return is_array( $filtered ) ? $filtered : $clean;
	}

	/**
	 * Public webhook URL for this site.
	 */
	public function webhook_url(): string {
		return rest_url( Webhook_Controller::NAMESPACE_ . '/' . Webhook_Controller::ROUTE );
	}
}
