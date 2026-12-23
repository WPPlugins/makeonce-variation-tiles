<?php
/**
 * Public extension points of the plugin (names are a public contract, see docs).
 *
 * @package VariantStudio
 */

namespace MakeOnce\VariantStudio;

defined( 'ABSPATH' ) || exit;

/**
 * Names of public actions and filters. Changing a name is a breaking change.
 */
final class Hooks {

	/**
	 * Action: fired once after the plugin has booted. Argument: Plugin instance.
	 */
	public const LOADED = 'variant_studio_loaded';

	/**
	 * Filter: registry of swatch style presets. Value: array of id => array( 'label' => string, 'tokens' => array ).
	 * Tokens are validated (Config\Styles); invalid presets are ignored, "minimal" is always present.
	 */
	public const STYLES = 'variant_studio_styles';

	/**
	 * Filter: registry of tile styles. Value: array of id ([a-z0-9_-], up to 40) => array( 'label' => string ).
	 * Display only: a style is a CSS class "variant-studio-tile--{id}", its stylesheet comes from the plugin that adds it.
	 * Invalid entries are ignored, "minimal" is always present. ADR-023.
	 */
	public const TILE_STYLES = 'variant_studio_tile_styles';

	/**
	 * Filter: items of one tile "Add to cart" operation, before validation. Value: list of array( 'variation_id' => int,
	 * 'quantity' => int, 'attributes' => array( 'attribute_*' => string ) ); second argument: WC_Product_Variable.
	 * The result is validated like posted items (variation of the product, purchasable, stock, attributes, at most
	 * 50 items, 9 999 per item); any other key or type refuses the whole operation. No prices, no cart item data. ADR-026.
	 */
	public const CART_ITEMS = 'variant_studio_cart_items';

	/**
	 * Filter: sections of the product data tab. Value: array of id => array( 'title' => string, 'callback' => callable( WC_Product, array ) ).
	 */
	public const PRODUCT_TAB_SECTIONS = 'variant_studio_product_tab_sections';

	/**
	 * Filter: sections of the WooCommerce > Variation Tiles screen. Value: array of id => array( 'title' => string, 'callback' => callable() ).
	 */
	public const SETTINGS_SECTIONS = 'variant_studio_settings_sections';

	/**
	 * Filter: tabs of the WooCommerce > Variation Tiles screen. Value: array of id ([a-z0-9_-]) => array( 'label' => string,
	 * 'callback' => callable() ). Invalid tabs are ignored; an empty result falls back to the defaults. ADR-020.
	 */
	public const ADMIN_TABS = 'variant_studio_admin_tabs';

	/**
	 * Filter: whether the static Pro preview is shown (Pro features tab, PRO rows, product tab row). Value: bool,
	 * default true; only false hides it. Display only, enables no feature. ADR-020.
	 */
	public const SHOW_PRO_PREVIEW = 'variant_studio_show_pro_preview';

	/**
	 * Filter: whether to load the swatches CSS/JS on the current page. Value: bool (default: true only on a variable
	 * product page that renders swatches; true when a product form with swatches renders elsewhere, e.g. a shortcode).
	 * Return true on pages that open product forms later (quick view, AJAX); false keeps the assets off.
	 */
	public const ENQUEUE_ASSETS = 'variant_studio_enqueue_assets'; // ADR-016.

	/**
	 * Filter: whether the assets of both displays (tile and swatches) load once the filter above allows loading.
	 * Value: bool (default: true only when the page did not load any by itself). Return true on a product page with a
	 * quick view of a product that uses the other display.
	 */
	public const ENQUEUE_BOTH_ASSETS = 'variant_studio_enqueue_both_assets'; // ADR-029.

	/**
	 * Filter: swatch of a global attribute value. Value: array( 'color' => '#rrggbb', 'image' => attachment ID ), both
	 * optional; second argument: WP_Term. The result is validated again; a product override still wins. ADR-021.
	 */
	public const TERM_SWATCH = 'variant_studio_term_swatch';

	/**
	 * Action (planned, not implemented yet): renders extra content in the product purchase area.
	 */
	public const PURCHASE_AREA = 'variant_studio_purchase_area';
}
