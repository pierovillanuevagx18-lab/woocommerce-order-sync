<?php
/**
 * Plugin Name:       Order Sync for WooCommerce
 * Description:       Sends each paid order to an external API, in the background, signed and without duplicates.
 * Version:           1.0.0
 * Requires at least: 6.6
 * Requires PHP:      8.1
 * Requires Plugins:  woocommerce
 * Author:            Gian Piero Villanueva
 * License:           MIT
 * Text Domain:       order-sync
 *
 * @package OrderSync
 */

declare( strict_types=1 );

namespace OrderSync;

defined( 'ABSPATH' ) || exit;

require_once __DIR__ . '/includes/class-client.php';
require_once __DIR__ . '/includes/class-sync.php';
require_once __DIR__ . '/includes/class-settings.php';

// Orders are only read and written through WooCommerce, never through post functions.
add_action(
	'before_woocommerce_init',
	static function (): void {
		\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'custom_order_tables', __FILE__ );
	}
);

add_action(
	'plugins_loaded',
	static function (): void {
		if ( ! class_exists( 'WooCommerce' ) ) {
			return;
		}
		( new Sync( new Client() ) )->register();
		( new Settings() )->register();
	}
);
