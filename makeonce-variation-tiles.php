<?php
/**
 * Plugin Name:       MakeOnce Variation Tiles and Swatches for WooCommerce
 * Description:       A tile with pieces to choose a variant for each piece, or variation swatches, for WooCommerce variable products.
 * Version:           1.0.0
 * Requires at least: 7.1
 * Requires PHP:      8.1
 * Requires Plugins:  woocommerce
 * Author:            MakeOnce
 * Author URI:        https://makeonce.pl/
 * License:           GPLv2 or later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       makeonce-variation-tiles
 * Domain Path:       /languages
 * WC requires at least: 11.1
 * WC tested up to:   11.3
 *
 * @package VariantStudio
 */

// This file must stay parseable on old PHP versions so that the requirements notice can be shown.
defined( 'ABSPATH' ) || exit;

define( 'VARIANT_STUDIO_VERSION', '1.0.0' );
define( 'VARIANT_STUDIO_FILE', __FILE__ );
define( 'VARIANT_STUDIO_DIR', plugin_dir_path( __FILE__ ) );
define( 'VARIANT_STUDIO_MIN_PHP', '8.1' );
define( 'VARIANT_STUDIO_MIN_WP', '7.1' );
define( 'VARIANT_STUDIO_MIN_WC', '11.1' );

if ( version_compare( PHP_VERSION, VARIANT_STUDIO_MIN_PHP, '<' ) ) {
	add_action( 'admin_notices', 'variant_studio_php_notice' );
	return;
}

/**
 * Admin notice for an unsupported PHP version.
 *
 * @return void
 */
function variant_studio_php_notice() {
	if ( ! current_user_can( 'activate_plugins' ) ) {
		return;
	}
	printf(
		'<div class="notice notice-error"><p>%s</p></div>',
		esc_html(
			sprintf(
				/* translators: 1: required PHP version, 2: current PHP version. */
				__( 'Variation Tiles requires PHP %1$s or newer. Your server runs PHP %2$s. The plugin is not running.', 'makeonce-variation-tiles' ),
				VARIANT_STUDIO_MIN_PHP,
				PHP_VERSION
			)
		)
	);
}

require_once VARIANT_STUDIO_DIR . 'src/Autoloader.php';
\MakeOnce\VariantStudio\Autoloader::register( VARIANT_STUDIO_DIR . 'src/' );

add_action( 'before_woocommerce_init', array( \MakeOnce\VariantStudio\Plugin::class, 'declare_compatibility' ) );
add_action( 'plugins_loaded', array( \MakeOnce\VariantStudio\Plugin::class, 'boot' ), 20 );
