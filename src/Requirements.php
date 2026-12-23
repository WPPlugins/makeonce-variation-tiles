<?php
/**
 * Runtime requirements check (pure logic, testable without WordPress).
 *
 * @package VariantStudio
 */

namespace MakeOnce\VariantStudio;

defined( 'ABSPATH' ) || exit;

/**
 * Compares environment versions with the plugin minimums.
 */
final class Requirements {

	public const ERROR_WP_VERSION = 'wp_version';
	public const ERROR_WC_MISSING = 'wc_missing';
	public const ERROR_WC_VERSION = 'wc_version';

	/**
	 * Returns the list of unmet requirements (empty when everything is fine).
	 *
	 * @param string      $wp_version Current WordPress version.
	 * @param string|null $wc_version Current WooCommerce version or null when WooCommerce is not loaded.
	 * @param string      $min_wp     Minimum WordPress version.
	 * @param string      $min_wc     Minimum WooCommerce version.
	 * @return string[] Error codes (self::ERROR_*).
	 */
	public static function check( string $wp_version, ?string $wc_version, string $min_wp, string $min_wc ): array {
		$errors = array();
		if ( version_compare( $wp_version, $min_wp, '<' ) ) {
			$errors[] = self::ERROR_WP_VERSION;
		}
		if ( null === $wc_version || '' === $wc_version ) {
			$errors[] = self::ERROR_WC_MISSING;
		} elseif ( version_compare( $wc_version, $min_wc, '<' ) ) {
			$errors[] = self::ERROR_WC_VERSION;
		}
		return $errors;
	}
}
