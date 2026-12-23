<?php
/**
 * Detection of other variation swatches plugins (ADR-012, pure logic).
 *
 * @package VariantStudio
 */

namespace MakeOnce\VariantStudio\Config;

defined( 'ABSPATH' ) || exit;

/**
 * Finds active plugins that also render variation swatches.
 */
final class Compatibility {

	/**
	 * Known plugin basenames mapped to display names.
	 */
	private const KNOWN = array(
		'woo-variation-swatches/woo-variation-swatches.php' => 'Variation Swatches for WooCommerce',
		'woo-variation-swatches-pro/woo-variation-swatches-pro.php' => 'Variation Swatches for WooCommerce (paid)',
		'variation-swatches-woo/variation-swatches-woo.php' => 'Variation Swatches for WooCommerce (CartFlows)',
		'woocommerce-variation-swatches-and-photos/woocommerce-variation-swatches-and-photos.php' => 'WooCommerce Variation Swatches and Photos',
	);

	/**
	 * Returns display names of active conflicting plugins.
	 *
	 * @param array<mixed> $active_plugins      Values of the active_plugins option.
	 * @param array<mixed> $network_plugins     Keys of the active_sitewide_plugins option.
	 * @return list<string>
	 */
	public static function detect( array $active_plugins, array $network_plugins = array() ): array {
		$active = array_merge( $active_plugins, $network_plugins );
		$found  = array();
		foreach ( self::KNOWN as $basename => $name ) {
			if ( in_array( $basename, $active, true ) ) {
				$found[] = $name;
			}
		}
		return $found;
	}

	/**
	 * Detects conflicting plugins in the current WordPress install.
	 *
	 * @return list<string>
	 */
	public static function detect_current(): array {
		$active  = get_option( 'active_plugins', array() );
		$network = is_multisite() ? get_site_option( 'active_sitewide_plugins', array() ) : array();
		return self::detect(
			is_array( $active ) ? $active : array(),
			is_array( $network ) ? array_keys( $network ) : array()
		);
	}
}
