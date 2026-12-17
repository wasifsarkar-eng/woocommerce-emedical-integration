<?php
/**
 * Plugin Name:       WooCommerce eMedical Health Integration
 * Plugin URI:        https://example.com/woocommerce-emedical-integration
 * Description:       Sends eligible paid WooCommerce orders and medical intake data to the eMedical Health (eMed) API, stores the returned VisitId on the order, and keeps consultation, prescription and shipping status in sync through signed webhooks.
 * Version:           1.1.14
 * Requires at least: 6.2
 * Requires PHP:      7.4
 * Author:            Muhammad Wasif
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       woocommerce-emedical-integration
 * Domain Path:       /languages
 * WC requires at least: 8.0
 * WC tested up to:   11.1
 *
 * @package WCEMed
 */

declare( strict_types=1 );

defined( 'ABSPATH' ) || exit;

define( 'WC_EMED_VERSION', '1.1.14' );
define( 'WC_EMED_PLUGIN_FILE', __FILE__ );
define( 'WC_EMED_PLUGIN_DIR', plugin_dir_path( __FILE__ ) );
define( 'WC_EMED_PLUGIN_URL', plugin_dir_url( __FILE__ ) );
define( 'WC_EMED_PLUGIN_BASENAME', plugin_basename( __FILE__ ) );

/**
 * PSR-4-ish autoloader mapped onto WordPress file naming.
 *
 * WCEMed\Api_Client        -> includes/class-api-client.php
 * WCEMed\Admin\Order_Ui    -> includes/admin/class-order-ui.php
 */
spl_autoload_register(
	static function ( $class ) {
		if ( 0 !== strpos( $class, 'WCEMed\\' ) ) {
			return;
		}

		$relative = substr( $class, strlen( 'WCEMed\\' ) );
		$parts    = explode( '\\', $relative );
		$name     = array_pop( $parts );
		$dir      = WC_EMED_PLUGIN_DIR . 'includes/';

		foreach ( $parts as $part ) {
			$dir .= strtolower( str_replace( '_', '-', $part ) ) . '/';
		}

		$file = $dir . 'class-' . strtolower( str_replace( '_', '-', $name ) ) . '.php';

		if ( is_readable( $file ) ) {
			require_once $file;
		}
	}
);

/**
 * Declare compatibility with WooCommerce features before WooCommerce boots.
 */
add_action(
	'before_woocommerce_init',
	static function () {
		if ( ! class_exists( \Automattic\WooCommerce\Utilities\FeaturesUtil::class ) ) {
			return;
		}
		\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'custom_order_tables', WC_EMED_PLUGIN_FILE, true );
		\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'cart_checkout_blocks', WC_EMED_PLUGIN_FILE, true );
	}
);

/**
 * Boot the plugin once WooCommerce is known to be present.
 */
add_action(
	'plugins_loaded',
	static function () {
		if ( ! class_exists( 'WooCommerce' ) ) {
			add_action( 'admin_notices', 'wc_emed_missing_wc_notice' );
			return;
		}

		\WCEMed\Plugin::instance()->boot();
	},
	11
);

/**
 * Admin notice shown when WooCommerce is not active.
 */
function wc_emed_missing_wc_notice(): void {
	if ( ! current_user_can( 'activate_plugins' ) ) {
		return;
	}
	printf(
		'<div class="notice notice-error"><p>%s</p></div>',
		esc_html__( 'WooCommerce eMedical Health Integration requires WooCommerce to be installed and active. The integration is idle until WooCommerce is available.', 'woocommerce-emedical-integration' )
	);
}

register_activation_hook(
	__FILE__,
	static function () {
		require_once WC_EMED_PLUGIN_DIR . 'includes/class-install.php';
		\WCEMed\Install::activate();
	}
);

register_deactivation_hook(
	__FILE__,
	static function () {
		require_once WC_EMED_PLUGIN_DIR . 'includes/class-install.php';
		\WCEMed\Install::deactivate();
	}
);
