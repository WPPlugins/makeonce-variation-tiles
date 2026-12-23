=== MakeOnce Variation Tiles and Swatches for WooCommerce ===
Contributors: makeonce
Tags: woocommerce, variation swatches, product variations, color swatches, variable products
Requires at least: 7.1
Tested up to: 7.2
Requires PHP: 8.1
Stable tag: 1.0.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

A tile with pieces lets customers pick a variant for each piece and add them all to the cart at once. Or show button, color and image swatches.

== Description ==

Variation Tiles changes how customers choose variations of WooCommerce variable products. You choose one of two displays, for the whole store or per product.

**Tile with pieces (default)**

The customer sets the number of pieces and picks a variant for every piece, for example three lipsticks in three shades or two pairs of tights in different sizes and colors. One click on "Add to cart" adds all pieces at the price WooCommerce charges for each variation (including WooCommerce sale prices).

* On a computer: a drop-down list with variation photos and names for each piece; the chosen variation's image replaces the main product image.
* On a phone: a panel slides up from the bottom, with buttons for attributes without photos and a three-column photo grid for the last attribute.
* Two attributes (for example size and color): the second one becomes available after the first is chosen; unavailable combinations are disabled.
* Price of one piece and the total, formatted with your WooCommerce currency settings. These prices come from the product page when it was loaded (or cached); the cart always uses the current WooCommerce price.
* Three tile styles: Minimal, Modern and Classic, with an optional accent color. The add to cart button looks like your theme's button or uses the accent color.
* All or nothing: every piece is checked on the server (it belongs to the product, can be bought, is in stock and not reserved by orders at checkout or awaiting payment - also the customer's own unpaid order, because the WooCommerce cart of the block checkout counts it too - sold individually) before anything is added, then each piece goes through the add to cart checks of WooCommerce and other plugins. If the chosen variations are no longer the ones the current form would offer, or the product no longer uses the tile, the whole list of different variants is refused and the customer is asked to reload the page. If one piece fails, the cart contents and applied coupons are restored to what they were before (other actions taken by other plugins during the attempt are not undone).
* Products with more than 100 variations automatically show swatches instead.
* Products with a minimum quantity above 1 or a quantity step (usually set by another plugin) keep the native WooCommerce form. How additional quantity rules of other plugins apply depends on how those plugins implement them; if the cart would not keep the chosen quantity, different variants are not added. Pieces of one variant are added by the native WooCommerce form, so a rule that another plugin applies only inside the cart (for example a minimum per cart line) can still change their number there, just as without this plugin.

**Swatches**

* Button, color and image swatches for global and custom (product-level) attributes.
* Variation photos you already have can fill image swatches without any setting. With the "Text button" default, an attribute shows them only when every value has exactly one variation photo of its own (variations with "Any" count for every value); otherwise it keeps text buttons. An attribute set to "Image" takes the first variation photo of a value that has no image of its own. A type, color or image you set yourself comes first. Products with more than 200 visible variations do not read variation photos.
* Global default swatch type, overridable per product and per attribute.
* Optional label, color and image (from the media library) per attribute value.
* Set a color or image once on a global attribute value (Products > Attributes) and every product with that value uses it; a product can still set its own.
* Two swatch style presets (Minimal, Modern), globally or per product, and an optional global selection color, with a live preview.
* Swatches follow the availability information provided by WooCommerce. When WooCommerce loads variations via AJAX (products with many variations), unavailable combinations may only be identified after selection. The value name stays visible next to colors and images.
* Native swatch buttons with `aria-pressed` and at least 44 px touch targets.
**Both displays**

* Built on the native WooCommerce variations form. The original selects stay the source of truth, so prices, stock, images and unavailable combinations come from WooCommerce. Without JavaScript the original WooCommerce variation fields stay visible; what can be done with them depends on WooCommerce and your theme.
* Keyboard friendly controls: native buttons, visible focus, `aria-*` attributes, focus kept inside the phone panel, Esc closes it.
* Loads its CSS and JavaScript on product pages that use the tile or swatches and on pages with product forms. When a product turns out to need the native form only while its form is being printed (for example a minimum quantity on one variant), the tile script is left out, but a stylesheet already printed in the page head stays.
* Works next to another swatches plugin: by default Variation Tiles stays off while another known swatches plugin is active, to help avoid a doubled selection.

**What it does not do**

Variation Tiles never changes prices and gives no discounts. It only adds the chosen variations to the cart, the same way the WooCommerce add to cart button does; the cart, checkout and orders are handled by WooCommerce. It stores only its own settings and the settings of your products.

== Installation ==

1. Install and activate WooCommerce (11.1 or newer).
2. Upload the plugin to `/wp-content/plugins/makeonce-variation-tiles` or install it from Plugins > Add New, then activate it.
3. Go to WooCommerce > Variation Tiles > Settings to choose the variant choice display (tile with pieces or swatches), the tile style, the accent color and the default swatch type.
4. Optionally set the swatch type of a global attribute and the color or image of its values in Products > Attributes. They apply to every product that uses them.
5. Optionally open a variable product, tab "Variation Tiles" in Product data, to choose the display and tile style for that product, the swatch type per attribute and labels, colors or images per value for that product only.

== Frequently Asked Questions ==

= Does it work with my theme? =

It works with themes that use the standard WooCommerce variations form (classic single product template or the classic "Add to Cart with Options" form). If a theme or block replaces that form with its own markup, Variation Tiles adds nothing and the theme's selection stays as it is.

= How are the pieces added to the cart? =

Pieces with the same variant are added as one cart line with that quantity. Different variants are added as separate cart lines, each at the price WooCommerce charges for it, in one operation. The pieces are checked on the server first; if any piece cannot be bought (for example out of stock), the cart contents stay as they were and WooCommerce shows a message. The tile takes up to 50 pieces at once. The button is disabled after the first click. When different variants are added, the plugin remembers the recent operations in the customer's session, so sending a recent form again (for example a page reload) adds nothing twice. Requests sent at exactly the same moment, and pieces of one variant added by the WooCommerce button, are not covered by this.

= Is there a limit on the number of pieces? =

No business limit. There are technical limits on one request (the limits above and the size of the request), the stock of the variation and the maximum quantity and "Sold individually" set by WooCommerce or other plugins. A product with a minimum quantity above 1 or a quantity step shows the native WooCommerce form instead of the tile.

= Does it work with quick view popups? =

The tile and swatches need the plugin's CSS and JavaScript on the page. On a product page they load automatically. On pages where a product form appears later (quick view, AJAX) the native form is shown instead. A theme or plugin can load the assets there with the filter `variant_studio_enqueue_assets` (return `true`). On a product page that already loads them, also return `true` from `variant_studio_enqueue_both_assets` if the quick view shows a product with the other display.

= Do I have to set colors in every product? =

No. For global attributes (Products > Attributes) choose the swatch type on the attribute's edit screen and set a color or image on each value in "Configure terms". Every product with that value uses it. Values set in a product's Variation Tiles tab win for that product only; empty fields there use the attribute value. Custom attributes typed into a single product are set in that product.

= I use another variation swatches plugin. =

Nothing is imported from it and its settings are not changed. Variation Tiles keeps its own data, so both can stay installed.

By default Variation Tiles shows nothing while another known swatches plugin is active. In WooCommerce > Variation Tiles you can switch Variation Tiles on instead; deactivate the other plugin if both appear.

= Does it work with caching and minification plugins? =

The tile and swatches are rendered by the server into the product page, so cached pages show them. Adding to the cart uses a regular form post without a per-visitor token, so cached product pages keep working. If the product or the settings changed since a page was cached, adding different variants can be refused with a request to reload the page. They were tested with CSS and JavaScript minification. Until the scripts run (for example when a plugin delays JavaScript), the native form is visible and works.

= Is it compatible with High-Performance Order Storage (HPOS)? =

Yes. Variation Tiles never reads or writes orders.

= What data does it store and what happens when I delete it? =

It stores the options `variant_studio_settings` and `variant_studio_attribute_types`, the product meta `_variant_studio_config` and the attribute value (term) meta `_variant_studio_swatch`. When the tile adds different variants to the cart, up to 20 recent random operation tokens are kept in the customer's WooCommerce session to help prevent accidental duplicate submissions (not simultaneous requests, and not the standard WooCommerce add to cart of one variant). It does not store personal data, sets no cookies of its own and makes no external requests.

By default the data is kept when you delete the plugin, so you do not lose your settings when reinstalling. To remove it, check "Delete Variation Tiles data when the plugin is deleted" in WooCommerce > Variation Tiles before deleting the plugin. Products, variations, attributes, attribute values and images are never changed.

= Can developers extend it? =

Yes, with filters: `variant_studio_styles` (swatch style presets), `variant_studio_tile_styles` (tile styles; a style added this way brings its own CSS), `variant_studio_cart_items` (the list of tile pieces before validation; the result goes through the same server checks and cannot carry prices), `variant_studio_product_tab_sections`, `variant_studio_settings_sections`, `variant_studio_admin_tabs`, `variant_studio_show_pro_preview`, `variant_studio_enqueue_assets`, `variant_studio_enqueue_both_assets`, `variant_studio_term_swatch` (color or image of an attribute value), and the action `variant_studio_loaded`.

= Is there a paid version? =

MakeOnce Variation Tiles Pro is a separate add-on with offer tiles, quantity offers such as 2+1 or buy X get Y, campaigns and more tile styles. This plugin works fully on its own: none of its features require payment. A static preview of the add-on appears only on the plugin's settings screens and in its own tab in the WooCommerce product editor. It can be hidden using the `variant_studio_show_pro_preview` filter. Nothing in the preview is saved or applied to your store, and nothing is shown elsewhere in the admin or in the store front.

== Screenshots ==

1. Tile with pieces on a product page: a variant with a photo for each piece (Minimal style).
2. On a phone: the panel with variation photos slides up from the bottom.
3. Two attributes: choose the size first, then the color (Modern style).
4. Classic tile style and the button in the accent color.
5. Settings: variant choice display, tile style, accent color and swatches.
6. Button and color swatches, the other display (Modern style).

== Changelog ==

= 1.0.0 =
* Initial public release.
* Tile with pieces: a variant for each piece, a list with photos on computers and a bottom panel on phones, all pieces added to the cart at once at the WooCommerce price; three tile styles (Minimal, Modern, Classic) and an accent color.
* Swatches: button, color and image swatches set per product or once per global attribute value, two style presets.
* Coexistence with other swatches plugins.

== Upgrade Notice ==

= 1.0.0 =
Initial public release.
