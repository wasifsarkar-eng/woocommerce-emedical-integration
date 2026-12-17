<?php
/**
 * Service container and hook wiring.
 *
 * The only class that knows about every other class. Services are constructed
 * once, in dependency order, and each registers its own hooks.
 *
 * @package WCEMed
 */

declare( strict_types=1 );

namespace WCEMed;

use WCEMed\Admin\Admin;
use WCEMed\Admin\Bulk_Actions;
use WCEMed\Admin\Order_Ui;
use WCEMed\Admin\Product_Data;
use WCEMed\Admin\Settings_Page;

defined( 'ABSPATH' ) || exit;

/**
 * Plugin.
 */
final class Plugin {

	/**
	 * Singleton instance.
	 *
	 * @var Plugin|null
	 */
	private static $instance = null;

	/**
	 * Constructed services.
	 *
	 * @var array<string,object>
	 */
	private $services = array();

	/**
	 * Whether boot() has already run.
	 *
	 * @var bool
	 */
	private $booted = false;

	/**
	 * Private constructor — use instance().
	 */
	private function __construct() {}

	/**
	 * Container accessor.
	 */
	public static function instance(): Plugin {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}

		return self::$instance;
	}

	/**
	 * Build the object graph and register hooks.
	 */
	public function boot(): void {
		if ( $this->booted ) {
			return;
		}

		$this->booted = true;

		add_action( 'init', array( $this, 'load_textdomain' ), 0 );

		Install::maybe_upgrade();

		$settings = new Settings();
		$logger   = new Logger( $settings );

		$api       = new Api_Client( $settings, $logger );
		$files     = new File_Store( $settings, $logger );
		$fields    = new Intake_Fields( $settings );
		$mapping   = new Product_Mapping();
		$patient   = new Patient();
		$builder   = new Payload_Builder( $settings, $mapping, $patient, $fields, $files );
		$validator = new Validator( $settings, $mapping, $fields );

		$events    = new Webhook_Store();
		$lookup    = new Order_Lookup();
		$scheduler = new Scheduler( $settings, $logger );
		$status    = new Status_Sync( $settings, $events, $lookup, $logger );

		$orders = new Order_Service( $settings, $api, $builder, $validator, $mapping, $scheduler, $status, $files, $logger );
		$intake = new Intake( $settings, $fields, $validator, $files, $mapping, $logger );

		// Resolve the two deliberate cycles by late binding.
		$scheduler->set_services( $orders, $status, $events, $lookup );
		$intake->set_order_service( $orders );

		$webhooks = new Webhook_Controller( $settings, $events, $scheduler, $logger );
		$privacy  = new Privacy( $settings, $fields, $files );
		$emails   = new Emails( $intake );
		$gravity  = new Gravity_Forms( $settings, $intake, $fields, $files, $logger );

		$this->services = array(
			'settings'  => $settings,
			'logger'    => $logger,
			'api'       => $api,
			'files'     => $files,
			'fields'    => $fields,
			'mapping'   => $mapping,
			'patient'   => $patient,
			'builder'   => $builder,
			'validator' => $validator,
			'events'    => $events,
			'lookup'    => $lookup,
			'scheduler' => $scheduler,
			'status'    => $status,
			'orders'    => $orders,
			'intake'    => $intake,
			'webhooks'  => $webhooks,
			'privacy'   => $privacy,
			'emails'    => $emails,
			'gravity'   => $gravity,
		);

		$orders->register_hooks();
		$scheduler->register_hooks();
		$intake->register_hooks();
		$webhooks->register_hooks();
		$privacy->register_hooks();
		$emails->register_hooks();
		$gravity->register_hooks();

		if ( is_admin() ) {
			$this->boot_admin();
		}

		/**
		 * Fires once every eMedical integration service is wired up.
		 *
		 * @param Plugin $plugin Container.
		 */
		do_action( 'wc_emed_loaded', $this );
	}

	/**
	 * Admin-only services.
	 */
	private function boot_admin(): void {
		$admin = new Admin(
			$this->settings(),
			$this->api(),
			$this->orders(),
			$this->logger()
		);

		$settings_page = new Settings_Page(
			$this->settings(),
			$this->fields(),
			$this->intake(),
			$this->events()
		);

		$product_data = new Product_Data( $this->settings() );

		$order_ui = new Order_Ui(
			$this->settings(),
			$this->mapping(),
			$this->validator(),
			$this->intake()
		);

		$bulk = new Bulk_Actions( $this->settings(), $this->scheduler(), $this->mapping() );

		$admin->register_hooks();
		$settings_page->register_hooks();
		$product_data->register_hooks();
		$order_ui->register_hooks();
		$bulk->register_hooks();

		$this->services['admin']         = $admin;
		$this->services['settings_page'] = $settings_page;
		$this->services['product_data']  = $product_data;
		$this->services['order_ui']      = $order_ui;
		$this->services['bulk']          = $bulk;
	}

	/**
	 * Load translations.
	 */
	public function load_textdomain(): void {
		load_plugin_textdomain(
			'woocommerce-emedical-integration',
			false,
			dirname( WC_EMED_PLUGIN_BASENAME ) . '/languages'
		);
	}

	/**
	 * Fetch a service by key.
	 *
	 * @param string $key Service key.
	 * @return object|null
	 */
	public function get( string $key ) {
		return $this->services[ $key ] ?? null;
	}

	/**
	 * Settings service.
	 */
	public function settings(): Settings {
		return $this->services['settings'];
	}

	/**
	 * Logger service.
	 */
	public function logger(): Logger {
		return $this->services['logger'];
	}

	/**
	 * API client.
	 */
	public function api(): Api_Client {
		return $this->services['api'];
	}

	/**
	 * Intake field registry.
	 */
	public function fields(): Intake_Fields {
		return $this->services['fields'];
	}

	/**
	 * Product mapping.
	 */
	public function mapping(): Product_Mapping {
		return $this->services['mapping'];
	}

	/**
	 * Validator.
	 */
	public function validator(): Validator {
		return $this->services['validator'];
	}

	/**
	 * Webhook event store.
	 */
	public function events(): Webhook_Store {
		return $this->services['events'];
	}

	/**
	 * Scheduler.
	 */
	public function scheduler(): Scheduler {
		return $this->services['scheduler'];
	}

	/**
	 * Order service.
	 */
	public function orders(): Order_Service {
		return $this->services['orders'];
	}

	/**
	 * Intake service.
	 */
	public function intake(): Intake {
		return $this->services['intake'];
	}

	/**
	 * Status sync service.
	 */
	public function status_sync(): Status_Sync {
		return $this->services['status'];
	}
}
