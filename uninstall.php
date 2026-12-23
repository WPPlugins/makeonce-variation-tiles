<?php
/**
 * Uninstall: data is kept unless the "Delete data on uninstall" setting is on (opt-in, off by default).
 *
 * Removes only Variation Tiles data: the options variant_studio_settings and variant_studio_attribute_types, the product
 * meta _variant_studio_config and the term meta _variant_studio_swatch.
 * Products, variations, attributes, terms and images are never touched. Short-lived admin notice transients
 * (5 minutes) are left to expire.
 *
 * @package VariantStudio
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

require_once __DIR__ . '/src/Autoloader.php';
\MakeOnce\VariantStudio\Autoloader::register( __DIR__ . '/src/' );

/**
 * Deletes Variation Tiles data of the current site when its settings ask for it.
 *
 * @return void
 */
function variant_studio_uninstall_site(): void {
	$option = \MakeOnce\VariantStudio\Config\Store::OPTION;
	if ( ! \MakeOnce\VariantStudio\Config\Schema::wants_data_deleted( get_option( $option ) ) ) {
		return;
	}
	delete_post_meta_by_key( \MakeOnce\VariantStudio\Config\Store::META_KEY );
	delete_metadata( 'term', 0, \MakeOnce\VariantStudio\Config\Store::TERM_META_KEY, '', true ); // Swatches of attribute values (ADR-021).
	delete_option( \MakeOnce\VariantStudio\Config\Store::TYPES_OPTION );
	delete_option( $option );
}

if ( is_multisite() ) {
	// The setting is per site: each site decides for itself.
	foreach ( get_sites(
		array(
			'fields' => 'ids',
			'number' => 0,
		)
	) as $variant_studio_site_id ) {
		switch_to_blog( (int) $variant_studio_site_id );
		variant_studio_uninstall_site();
		restore_current_blog();
	}
} else {
	variant_studio_uninstall_site();
}
