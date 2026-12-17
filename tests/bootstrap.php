<?php
/**
 * Minimal WordPress/WooCommerce stub layer so the unit tests run with plain PHP.
 *
 *     php tests/run-tests.php
 *
 * No WordPress install, Composer package or network access is required, and no
 * real patient data is ever used. External HTTP is intercepted through the same
 * `wc_emed_request_args` filter the plugin documents for mocking.
 *
 * @package WCEMed
 */

declare( strict_types=1 );

define( 'ABSPATH', __DIR__ . '/' );
define( 'WC_EMED_VERSION', '1.1.14' );
define( 'WC_EMED_PLUGIN_DIR', dirname( __DIR__ ) . '/' );
define( 'WC_EMED_PLUGIN_URL', 'https://example.test/wp-content/plugins/woocommerce-emedical-integration/' );
define( 'WC_EMED_PLUGIN_BASENAME', 'woocommerce-emedical-integration/woocommerce-emedical-integration.php' );

define( 'MINUTE_IN_SECONDS', 60 );
define( 'HOUR_IN_SECONDS', 3600 );
define( 'DAY_IN_SECONDS', 86400 );
define( 'MB_IN_BYTES', 1048576 );

/* -------------------------------------------------------------------------
 * Hook system
 * ---------------------------------------------------------------------- */

$GLOBALS['wc_emed_test_hooks']    = array();
$GLOBALS['wc_emed_test_options']  = array();
$GLOBALS['wc_emed_test_requests'] = array();
$GLOBALS['wc_emed_test_response'] = array(
	'code' => 200,
	'body' => '{}',
);

/**
 * Register a filter/action callback.
 *
 * @param string   $hook     Hook name.
 * @param callable $callback Callback.
 * @param int      $priority Priority.
 * @param int      $args     Accepted args.
 */
function add_filter( $hook, $callback, $priority = 10, $args = 1 ) {
	$GLOBALS['wc_emed_test_hooks'][ $hook ][] = array(
		'callback' => $callback,
		'priority' => $priority,
		'args'     => $args,
	);

	return true;
}

/**
 * Register an action callback.
 *
 * @param string   $hook     Hook name.
 * @param callable $callback Callback.
 * @param int      $priority Priority.
 * @param int      $args     Accepted args.
 */
function add_action( $hook, $callback, $priority = 10, $args = 1 ) {
	return add_filter( $hook, $callback, $priority, $args );
}

/**
 * Apply registered filters.
 *
 * @param string $hook  Hook name.
 * @param mixed  $value Value.
 * @param mixed  ...$rest Extra args.
 */
function apply_filters( $hook, $value, ...$rest ) {
	if ( empty( $GLOBALS['wc_emed_test_hooks'][ $hook ] ) ) {
		return $value;
	}

	$callbacks = $GLOBALS['wc_emed_test_hooks'][ $hook ];
	usort( $callbacks, static fn( $a, $b ) => $a['priority'] <=> $b['priority'] );

	foreach ( $callbacks as $entry ) {
		$args  = array_merge( array( $value ), $rest );
		$args  = array_slice( $args, 0, max( 1, (int) $entry['args'] ) );
		$value = call_user_func_array( $entry['callback'], $args );
	}

	return $value;
}

/**
 * Fire an action.
 *
 * @param string $hook Hook name.
 * @param mixed  ...$args Args.
 */
function do_action( $hook, ...$args ) {
	if ( empty( $GLOBALS['wc_emed_test_hooks'][ $hook ] ) ) {
		return;
	}

	foreach ( $GLOBALS['wc_emed_test_hooks'][ $hook ] as $entry ) {
		call_user_func_array( $entry['callback'], array_slice( $args, 0, max( 1, (int) $entry['args'] ) ) );
	}
}

/**
 * Remove every callback registered for a hook.
 *
 * @param string $hook Hook name.
 */
function wc_emed_test_reset_hook( $hook ) {
	unset( $GLOBALS['wc_emed_test_hooks'][ $hook ] );
}

/* -------------------------------------------------------------------------
 * Errors
 * ---------------------------------------------------------------------- */

/**
 * Stub of WP_Error.
 */
class WP_Error {

	/**
	 * Error code.
	 *
	 * @var string
	 */
	private $code;

	/**
	 * Message.
	 *
	 * @var string
	 */
	private $message;

	/**
	 * Data.
	 *
	 * @var mixed
	 */
	private $data;

	/**
	 * Constructor.
	 *
	 * @param string $code    Code.
	 * @param string $message Message.
	 * @param mixed  $data    Data.
	 */
	public function __construct( $code = '', $message = '', $data = null ) {
		$this->code    = (string) $code;
		$this->message = (string) $message;
		$this->data    = $data;
	}

	/**
	 * Code.
	 */
	public function get_error_code() {
		return $this->code;
	}

	/**
	 * Message.
	 */
	public function get_error_message() {
		return $this->message;
	}

	/**
	 * Data.
	 */
	public function get_error_data() {
		return $this->data;
	}
}

/**
 * Whether a value is a WP_Error.
 *
 * @param mixed $thing Value.
 */
function is_wp_error( $thing ) {
	return $thing instanceof WP_Error;
}

/* -------------------------------------------------------------------------
 * Options, time, escaping, sanitising
 * ---------------------------------------------------------------------- */

/**
 * Read an option.
 *
 * @param string $name    Name.
 * @param mixed  $default Default.
 */
function get_option( $name, $default = false ) {
	return array_key_exists( $name, $GLOBALS['wc_emed_test_options'] ) ? $GLOBALS['wc_emed_test_options'][ $name ] : $default;
}

/**
 * Write an option.
 *
 * @param string $name     Name.
 * @param mixed  $value    Value.
 * @param string $autoload Autoload flag (ignored).
 */
function update_option( $name, $value, $autoload = 'yes' ) {
	$GLOBALS['wc_emed_test_options'][ $name ] = $value;

	return true;
}

/**
 * Add an option if absent.
 *
 * @param string $name       Name.
 * @param mixed  $value      Value.
 * @param string $deprecated Unused.
 * @param string $autoload   Autoload flag.
 */
function add_option( $name, $value, $deprecated = '', $autoload = 'yes' ) {
	if ( array_key_exists( $name, $GLOBALS['wc_emed_test_options'] ) ) {
		return false;
	}

	return update_option( $name, $value, $autoload );
}

/**
 * Transient read.
 *
 * @param string $key Key.
 */
function get_transient( $key ) {
	return get_option( '_transient_' . $key, false );
}

/**
 * Transient write.
 *
 * @param string $key   Key.
 * @param mixed  $value Value.
 * @param int    $ttl   TTL (ignored).
 */
function set_transient( $key, $value, $ttl = 0 ) {
	return update_option( '_transient_' . $key, $value );
}

/**
 * Transient delete.
 *
 * @param string $key Key.
 */
function delete_transient( $key ) {
	unset( $GLOBALS['wc_emed_test_options'][ '_transient_' . $key ] );

	return true;
}

/**
 * Current time.
 *
 * @param string $type Format.
 * @param bool   $gmt  Whether GMT.
 */
function current_time( $type = 'mysql', $gmt = false ) {
	return 'timestamp' === $type ? time() : gmdate( 'Y-m-d H:i:s' );
}

/**
 * JSON encode.
 *
 * @param mixed $data  Data.
 * @param int   $flags Flags.
 */
function wp_json_encode( $data, $flags = 0 ) {
	return json_encode( $data, (int) $flags ); // phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode
}

/**
 * Translate.
 *
 * @param string $text   Text.
 * @param string $domain Domain.
 */
function __( $text, $domain = 'default' ) { // phpcs:ignore Universal.NamingConventions.NoReservedKeywordParameterNames
	return $text;
}

/**
 * Translate and escape.
 *
 * @param string $text   Text.
 * @param string $domain Domain.
 */
function esc_html__( $text, $domain = 'default' ) {
	return $text;
}

/**
 * Escape HTML.
 *
 * @param string $text Text.
 */
function esc_html( $text ) {
	return htmlspecialchars( (string) $text, ENT_QUOTES );
}

/**
 * Escape an attribute.
 *
 * @param string $text Text.
 */
function esc_attr( $text ) {
	return htmlspecialchars( (string) $text, ENT_QUOTES );
}

/**
 * Escape a URL.
 *
 * @param string $url URL.
 */
function esc_url_raw( $url ) {
	return filter_var( (string) $url, FILTER_SANITIZE_URL );
}

/**
 * Strip tags.
 *
 * @param string $text Text.
 */
function wp_strip_all_tags( $text ) {
	return strip_tags( (string) $text ); // phpcs:ignore WordPress.WP.AlternativeFunctions.strip_tags_strip_tags
}

/**
 * Sanitise a single-line string.
 *
 * @param string $text Text.
 */
function sanitize_text_field( $text ) {
	return trim( preg_replace( '/[\r\n\t]+/', ' ', wp_strip_all_tags( (string) $text ) ) );
}

/**
 * Sanitise a multi-line string.
 *
 * @param string $text Text.
 */
function sanitize_textarea_field( $text ) {
	return trim( wp_strip_all_tags( (string) $text ) );
}

/**
 * Sanitise a key.
 *
 * @param string $key Key.
 */
function sanitize_key( $key ) {
	return strtolower( preg_replace( '/[^a-z0-9_\-]/i', '', (string) $key ) );
}

/**
 * Sanitise a file name.
 *
 * @param string $name Name.
 */
function sanitize_file_name( $name ) {
	return preg_replace( '/[^A-Za-z0-9._-]/', '-', (string) $name );
}

/**
 * Add a trailing slash.
 *
 * @param string $value Value.
 */
function trailingslashit( $value ) {
	return rtrim( (string) $value, '/\\' ) . '/';
}

/**
 * Remove a trailing slash.
 *
 * @param string $value Value.
 */
function untrailingslashit( $value ) {
	return rtrim( (string) $value, '/\\' );
}

/**
 * Number format.
 *
 * @param float $number   Number.
 * @param int   $decimals Decimals.
 */
function number_format_i18n( $number, $decimals = 0 ) {
	return number_format( (float) $number, (int) $decimals );
}

/**
 * Email validation.
 *
 * @param string $email Email.
 */
function is_email( $email ) {
	return (bool) filter_var( (string) $email, FILTER_VALIDATE_EMAIL );
}

/**
 * UUID v4.
 */
function wp_generate_uuid4() {
	return sprintf(
		'%04x%04x-%04x-%04x-%04x-%04x%04x%04x',
		wp_rand( 0, 0xffff ),
		wp_rand( 0, 0xffff ),
		wp_rand( 0, 0xffff ),
		wp_rand( 0, 0x0fff ) | 0x4000,
		wp_rand( 0, 0x3fff ) | 0x8000,
		wp_rand( 0, 0xffff ),
		wp_rand( 0, 0xffff ),
		wp_rand( 0, 0xffff )
	);
}

/**
 * Random integer.
 *
 * @param int $min Minimum.
 * @param int $max Maximum.
 */
function wp_rand( $min = 0, $max = 0 ) {
	return random_int( (int) $min, (int) $max );
}

/**
 * Password generator.
 *
 * @param int  $length        Length.
 * @param bool $special_chars Unused.
 * @param bool $extra         Unused.
 */
function wp_generate_password( $length = 12, $special_chars = true, $extra = false ) {
	return substr( bin2hex( random_bytes( (int) ceil( $length / 2 ) ) ), 0, (int) $length );
}

/**
 * Site home URL.
 *
 * @param string $path Path.
 */
function home_url( $path = '' ) {
	return 'https://example.test' . $path;
}

/**
 * REST URL.
 *
 * @param string $path Path.
 */
function rest_url( $path = '' ) {
	return 'https://example.test/wp-json/' . ltrim( (string) $path, '/' );
}

/**
 * Upload directory.
 */
function wp_get_upload_dir() {
	return array(
		'basedir' => sys_get_temp_dir() . '/wc-emed-tests',
		'baseurl' => 'https://example.test/uploads',
		'error'   => false,
	);
}

/**
 * Recursive mkdir.
 *
 * @param string $dir Directory.
 */
function wp_mkdir_p( $dir ) {
	return is_dir( $dir ) || mkdir( $dir, 0777, true );
}

/**
 * Capability check (tests always run as an administrator).
 *
 * @param string $capability Capability.
 */
function current_user_can( $capability ) {
	return true;
}

/**
 * Current user id.
 */
function get_current_user_id() {
	return 0;
}

/**
 * Object cache delete no-op.
 *
 * @param string $key   Key.
 * @param string $group Group.
 */
function wp_cache_delete( $key, $group = '' ) {
	return true;
}

/**
 * WooCommerce logger stub.
 */
function wc_get_logger() {
	return null;
}

/**
 * WooCommerce order statuses.
 */
function wc_get_order_statuses() {
	return array(
		'wc-pending'    => 'Pending payment',
		'wc-processing' => 'Processing',
		'wc-on-hold'    => 'On hold',
		'wc-completed'  => 'Completed',
		'wc-cancelled'  => 'Cancelled',
		'wc-refunded'   => 'Refunded',
		'wc-failed'     => 'Failed',
	);
}

/* -------------------------------------------------------------------------
 * HTTP transport stub
 * ---------------------------------------------------------------------- */

/**
 * Record the request and return the canned response.
 *
 * @param string $url  URL.
 * @param array  $args Args.
 */
function wp_remote_request( $url, $args = array() ) {
	$GLOBALS['wc_emed_test_requests'][] = array(
		'url'  => $url,
		'args' => $args,
	);

	$canned = $GLOBALS['wc_emed_test_response'];

	if ( $canned instanceof WP_Error ) {
		return $canned;
	}

	return array(
		'response' => array( 'code' => (int) $canned['code'] ),
		'body'     => (string) $canned['body'],
		'headers'  => isset( $canned['headers'] ) ? $canned['headers'] : array(),
	);
}

/**
 * Response code accessor.
 *
 * @param array $response Response.
 */
function wp_remote_retrieve_response_code( $response ) {
	return isset( $response['response']['code'] ) ? (int) $response['response']['code'] : 0;
}

/**
 * Body accessor.
 *
 * @param array $response Response.
 */
function wp_remote_retrieve_body( $response ) {
	return isset( $response['body'] ) ? (string) $response['body'] : '';
}

/**
 * Header accessor.
 *
 * @param array  $response Response.
 * @param string $header   Header name.
 */
function wp_remote_retrieve_header( $response, $header ) {
	return isset( $response['headers'][ $header ] ) ? $response['headers'][ $header ] : '';
}

/* -------------------------------------------------------------------------
 * WooCommerce object stubs
 * ---------------------------------------------------------------------- */

$GLOBALS['wc_emed_test_products'] = array();

/**
 * Product lookup.
 *
 * @param int $id Product id.
 */
function wc_get_product( $id ) {
	return $GLOBALS['wc_emed_test_products'][ (int) $id ] ?? null;
}

/**
 * Minimal product stub.
 */
class WC_Product {

	/**
	 * Product id.
	 *
	 * @var int
	 */
	private $id;

	/**
	 * Product type.
	 *
	 * @var string
	 */
	private $type;

	/**
	 * Parent id.
	 *
	 * @var int
	 */
	private $parent_id;

	/**
	 * Name.
	 *
	 * @var string
	 */
	private $name;

	/**
	 * Meta.
	 *
	 * @var array<string,mixed>
	 */
	private $meta;

	/**
	 * Constructor.
	 *
	 * @param int    $id        Id.
	 * @param string $name      Name.
	 * @param array  $meta      Meta.
	 * @param string $type      Type.
	 * @param int    $parent_id Parent id.
	 */
	public function __construct( $id, $name = '', $meta = array(), $type = 'simple', $parent_id = 0 ) {
		$this->id        = (int) $id;
		$this->name      = (string) $name;
		$this->meta      = (array) $meta;
		$this->type      = (string) $type;
		$this->parent_id = (int) $parent_id;

		$GLOBALS['wc_emed_test_products'][ $this->id ] = $this;
	}

	/**
	 * Id.
	 */
	public function get_id() {
		return $this->id;
	}

	/**
	 * Name.
	 */
	public function get_name() {
		return $this->name;
	}

	/**
	 * Parent id.
	 */
	public function get_parent_id() {
		return $this->parent_id;
	}

	/**
	 * Type check.
	 *
	 * @param string $type Type.
	 */
	public function is_type( $type ) {
		return $this->type === $type;
	}

	/**
	 * Meta read.
	 *
	 * @param string $key    Key.
	 * @param bool   $single Single.
	 */
	public function get_meta( $key, $single = true ) {
		return $this->meta[ $key ] ?? '';
	}

	/**
	 * Meta write.
	 *
	 * @param string $key   Key.
	 * @param mixed  $value Value.
	 */
	public function update_meta_data( $key, $value ) {
		$this->meta[ $key ] = $value;
	}
}

/**
 * Minimal order line-item stub.
 */
class WC_Order_Item_Product {

	/**
	 * Product.
	 *
	 * @var WC_Product|null
	 */
	private $product;

	/**
	 * Quantity.
	 *
	 * @var int
	 */
	private $quantity;

	/**
	 * Constructor.
	 *
	 * @param WC_Product|null $product  Product.
	 * @param int             $quantity Quantity.
	 */
	public function __construct( $product = null, $quantity = 1 ) {
		$this->product  = $product;
		$this->quantity = (int) $quantity;
	}

	/**
	 * Product.
	 */
	public function get_product() {
		return $this->product;
	}

	/**
	 * Quantity.
	 */
	public function get_quantity() {
		return $this->quantity;
	}

	/**
	 * Name.
	 */
	public function get_name() {
		return $this->product ? $this->product->get_name() : '';
	}
}

/**
 * Minimal order stub exercising the CRUD surface the plugin uses.
 */
class WC_Order {

	/**
	 * Order id.
	 *
	 * @var int
	 */
	private $id;

	/**
	 * Meta store.
	 *
	 * @var array<string,mixed>
	 */
	public $meta = array();

	/**
	 * Order data.
	 *
	 * @var array<string,mixed>
	 */
	public $data = array();

	/**
	 * Line items.
	 *
	 * @var WC_Order_Item_Product[]
	 */
	public $items = array();

	/**
	 * Order notes recorded during a test.
	 *
	 * @var string[]
	 */
	public $notes = array();

	/**
	 * Paid flag.
	 *
	 * @var bool
	 */
	public $paid = true;

	/**
	 * Times save() was called.
	 *
	 * @var int
	 */
	public $saves = 0;

	/**
	 * Constructor.
	 *
	 * @param int   $id   Id.
	 * @param array $data Order data.
	 */
	public function __construct( $id = 1, $data = array() ) {
		$this->id   = (int) $id;
		$this->data = array_merge(
			array(
				'billing_first_name' => 'Jane',
				'billing_last_name'  => 'Doe',
				'billing_email'      => 'jane@example.test',
				'billing_phone'      => '305-555-0100',
				'billing_address_1'  => '123 Main Street',
				'billing_address_2'  => 'Apt 4',
				'billing_city'       => 'Miami',
				'billing_state'      => 'FL',
				'billing_postcode'   => '33128',
				'shipping_first_name' => '',
				'shipping_last_name' => '',
				'shipping_address_1' => '',
				'shipping_address_2' => '',
				'shipping_city'      => '',
				'shipping_state'     => '',
				'shipping_postcode'  => '',
				'shipping_phone'     => '',
				'customer_id'        => 0,
				'order_key'          => 'wc_order_testkey',
			),
			$data
		);
	}

	/**
	 * Id.
	 */
	public function get_id() {
		return $this->id;
	}

	/**
	 * Order number.
	 */
	public function get_order_number() {
		return (string) $this->id;
	}

	/**
	 * Order key.
	 */
	public function get_order_key() {
		return (string) $this->data['order_key'];
	}

	/**
	 * Customer id.
	 */
	public function get_customer_id() {
		return (int) $this->data['customer_id'];
	}

	/**
	 * Paid check.
	 */
	public function is_paid() {
		return (bool) $this->paid;
	}

	/**
	 * Items.
	 */
	public function get_items( $types = 'line_item' ) {
		return $this->items;
	}

	/**
	 * Meta read.
	 *
	 * @param string $key    Key.
	 * @param bool   $single Single.
	 */
	public function get_meta( $key, $single = true ) {
		return $this->meta[ $key ] ?? '';
	}

	/**
	 * Meta write.
	 *
	 * @param string $key   Key.
	 * @param mixed  $value Value.
	 */
	public function update_meta_data( $key, $value ) {
		$this->meta[ $key ] = $value;
	}

	/**
	 * Meta delete.
	 *
	 * @param string $key Key.
	 */
	public function delete_meta_data( $key ) {
		unset( $this->meta[ $key ] );
	}

	/**
	 * Note.
	 *
	 * @param string $note Note text.
	 */
	public function add_order_note( $note ) {
		$this->notes[] = (string) $note;
	}

	/**
	 * Save.
	 */
	public function save() {
		++$this->saves;

		return $this->id;
	}

	/**
	 * Status check.
	 *
	 * @param string $status Status.
	 */
	public function has_status( $status ) {
		return false;
	}

	/**
	 * Magic getter for billing/shipping accessors.
	 *
	 * @param string $name Method name.
	 * @param array  $args Args.
	 */
	public function __call( $name, $args ) {
		if ( 0 === strpos( $name, 'get_' ) ) {
			$key = substr( $name, 4 );

			return $this->data[ $key ] ?? '';
		}

		return '';
	}
}

$GLOBALS['wc_emed_test_orders'] = array();

/**
 * Order lookup.
 *
 * @param int $id Order id.
 */
function wc_get_order( $id ) {
	return $GLOBALS['wc_emed_test_orders'][ (int) $id ] ?? false;
}

/* -------------------------------------------------------------------------
 * Load the plugin classes under test
 * ---------------------------------------------------------------------- */

require_once WC_EMED_PLUGIN_DIR . 'includes/class-redactor.php';
require_once WC_EMED_PLUGIN_DIR . 'includes/class-install.php';
require_once WC_EMED_PLUGIN_DIR . 'includes/class-intake-fields.php';
require_once WC_EMED_PLUGIN_DIR . 'includes/class-webhook-controller.php';
require_once WC_EMED_PLUGIN_DIR . 'includes/class-settings.php';
require_once WC_EMED_PLUGIN_DIR . 'includes/class-logger.php';
require_once WC_EMED_PLUGIN_DIR . 'includes/class-api-client.php';
require_once WC_EMED_PLUGIN_DIR . 'includes/class-order-meta.php';
require_once WC_EMED_PLUGIN_DIR . 'includes/class-product-mapping.php';
require_once WC_EMED_PLUGIN_DIR . 'includes/class-patient.php';
require_once WC_EMED_PLUGIN_DIR . 'includes/class-file-store.php';
require_once WC_EMED_PLUGIN_DIR . 'includes/class-payload-builder.php';
require_once WC_EMED_PLUGIN_DIR . 'includes/class-validator.php';
require_once WC_EMED_PLUGIN_DIR . 'includes/class-webhook-signature.php';
require_once WC_EMED_PLUGIN_DIR . 'includes/class-intake.php';
require_once WC_EMED_PLUGIN_DIR . 'includes/class-gravity-forms.php';
