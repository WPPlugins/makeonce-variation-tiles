<?php
/**
 * Front-end tile with pieces (ADR-022): one choice of the variation for every piece.
 *
 * Progressive enhancement on top of the native WooCommerce variations form. The tile markup is hidden
 * until the script takes over; without JavaScript the customer buys through the native selects, quantity
 * and button (E14). The tile has no named form fields, so the native form posts exactly what it posted before.
 * The tile sends no prices anywhere: prices in its data are display values for the summary only (E2).
 *
 * @package VariantStudio
 */

namespace MakeOnce\VariantStudio\Frontend;

use MakeOnce\VariantStudio\Config\Schema;
use MakeOnce\VariantStudio\Config\Store;
use MakeOnce\VariantStudio\Config\TileStyles;

defined( 'ABSPATH' ) || exit;

/**
 * Renders the tile inside the variations form.
 */
final class Tile {

	public const HANDLE = 'variant-studio-tile';

	/**
	 * Technical limit of pieces of one variation (ADR-022 p. 10).
	 */
	public const MAX_PER_VARIATION = 9999;

	/**
	 * What the data of the native form said about a variation (filled while WooCommerce builds it, before the tile).
	 *
	 * @var array<int,array{gone:bool,off:bool,min:float,max:float}>
	 */
	private static array $form = array();

	/**
	 * Products whose form got no tile in this request, and whether any tile was printed.
	 *
	 * @var array<int,bool>
	 */
	private static array $refused = array();

	/**
	 * Whether any tile was printed in this request.
	 *
	 * @var bool
	 */
	private static bool $printed = false;

	/**
	 * Hooks the front end.
	 *
	 * @return void
	 */
	public static function register(): void {
		add_action( 'wp_enqueue_scripts', array( self::class, 'register_assets' ), 9 );
		add_action( 'woocommerce_after_variations_table', array( self::class, 'render' ) );
		add_filter( 'woocommerce_available_variation', array( self::class, 'note_form_data' ), PHP_INT_MAX, 3 );
	}

	/**
	 * Filter callback (changes nothing): remembers the limits other plugins put into the data of the native form.
	 *
	 * @param mixed $data      Data of one variation, false when a plugin removes it from the form.
	 * @param mixed $product   Product.
	 * @param mixed $variation Variation.
	 * @return mixed
	 */
	public static function note_form_data( $data, $product = null, $variation = null ) {
		if ( $variation instanceof \WC_Product_Variation ) {
			$values                             = is_array( $data ) ? $data : array();
			self::$form[ $variation->get_id() ] = array(
				'gone' => ! is_array( $data ),
				'off'  => ! is_array( $data ) || empty( $values['is_purchasable'] ?? true ) || empty( $values['is_in_stock'] ?? true ) || empty( $values['variation_is_active'] ?? true ) || empty( $values['variation_is_visible'] ?? true ),
				'min'  => is_numeric( $values['min_qty'] ?? null ) ? (float) $values['min_qty'] : 1.0,
				'max'  => is_numeric( $values['max_qty'] ?? null ) ? (float) $values['max_qty'] : 0.0,
			);
		}
		return $data;
	}

	/**
	 * Whether anything but the tile filters the data of the native form.
	 *
	 * @return bool
	 */
	private static function form_data_filtered(): bool {
		global $wp_filter;
		$hook      = $wp_filter['woocommerce_available_variation'] ?? null;
		$callbacks = $hook instanceof \WP_Hook ? $hook->callbacks : array();
		return array_sum( array_map( 'count', $callbacks ) ) > 1;
	}

	/**
	 * Registers the tile assets (enqueued by Swatches::enqueue() or by render()).
	 *
	 * @return void
	 */
	public static function register_assets(): void {
		wp_register_style( self::HANDLE, plugins_url( 'assets/css/tile.css', VARIANT_STUDIO_FILE ), array(), VARIANT_STUDIO_VERSION );
		wp_register_script(
			self::HANDLE,
			plugins_url( 'assets/js/tile.js', VARIANT_STUDIO_FILE ),
			array( 'jquery', 'wc-add-to-cart-variation', 'wp-i18n' ),
			VARIANT_STUDIO_VERSION,
			array( 'in_footer' => true )
		);
		wp_set_script_translations( self::HANDLE, 'makeonce-variation-tiles', dirname( VARIANT_STUDIO_FILE ) . '/languages' );
	}

	/**
	 * Enqueues the tile assets.
	 *
	 * @return void
	 */
	public static function enqueue(): void {
		if ( ! wp_script_is( self::HANDLE, 'registered' ) ) {
			self::register_assets();
		}
		wp_enqueue_style( self::HANDLE );
		wp_enqueue_script( self::HANDLE );
	}

	/**
	 * Action callback: prints the tile after the attributes table of a variable product.
	 *
	 * @return void
	 */
	public static function render(): void {
		global $product;
		if ( ! $product instanceof \WC_Product_Variable || ! Swatches::renders_for( $product ) || Schema::DISPLAY_TILE !== Swatches::display_for( $product ) ) {
			return;
		}
		$data = self::data( $product );
		if ( null === $data ) {
			// Nothing to choose: the native form stays as it is, without the tile assets when the page loaded them
			// only for this product. A style already printed in the head stays.
			self::$refused[ $product->get_id() ] = true;
			if ( ! self::$printed && Swatches::tile_loaded_for() === $product->get_id() ) {
				wp_dequeue_script( self::HANDLE );
				wp_dequeue_style( self::HANDLE );
			}
			return;
		}
		self::$printed = true;

		// Product forms outside the single product page (shortcodes, also in block themes, which render the content
		// before wp_enqueue_scripts): the assets are enqueued here unless the filter says no.
		if ( ! wp_script_is( self::HANDLE, 'enqueued' ) && true === apply_filters( 'variant_studio_enqueue_assets', true ) ) { // Must equal Hooks::ENQUEUE_ASSETS.
			self::enqueue();
		}

		echo self::markup( $product, $data ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped in markup().
	}

	/**
	 * Whether the form of this product was already rendered without a tile (block themes render the content first).
	 *
	 * @param int $product_id Product ID.
	 * @return bool
	 */
	public static function refused( int $product_id ): bool {
		return isset( self::$refused[ $product_id ] );
	}

	/**
	 * Data of the tile: attributes with options (same values as the native selects) and available variations.
	 * Null when the tile cannot be used (no attributes or no available variation).
	 *
	 * @param \WC_Product_Variable $product Product.
	 * @return array<string,mixed>|null
	 */
	public static function data( \WC_Product_Variable $product ): ?array {
		$attributes = array();
		if ( count( $product->get_variation_attributes() ) > Cart::MAX_ATTRIBUTES ) {
			return null; // The server would refuse the list: the native form stays.
		}
		foreach ( $product->get_variation_attributes() as $attribute => $values ) {
			$attribute = (string) $attribute;
			$found     = array();
			$options   = Swatches::options( $product, $attribute, is_array( $values ) ? $values : array(), $found );
			if ( array() === $options ) {
				return null;
			}
			$list = array();
			foreach ( $options as $option ) {
				$list[] = array(
					'value' => $option['value'],
					'name'  => $option['name'],
				);
			}
			$attributes[] = array(
				'name'    => wc_variation_attribute_name( $attribute ),
				'label'   => wc_attribute_label( $attribute, $product ),
				'options' => $list,
			);
		}
		if ( array() === $attributes ) {
			return null;
		}

		// A minimum or a step of the quantity (another plugin): the tile cannot keep to it, the native form stays.
		if ( null === self::quantity_max( $product ) ) {
			return null;
		}

		$available = array();
		foreach ( $product->get_available_variations( 'objects' ) as $variation ) {
			if ( $variation instanceof \WC_Product_Variation && $variation->variation_is_visible() ) {
				$available[ $variation->get_id() ] = $variation;
			}
		}
		// With many variations WooCommerce matches on the server, against every published variation - also hidden
		// ones (out of stock, no price). The tile has to see them too, or it would pick a different variation.
		$ids = array_keys( $available );
		if ( self::matches_on_server( $product ) ) {
			// The server matcher never returns a variation without any saved attribute value (e.g. a broken import).
			$keys = array_map( 'wc_variation_attribute_name', array_map( 'strval', array_keys( $product->get_variation_attributes() ) ) );
			$ids  = array_filter(
				$product->get_children(),
				static fn( $id ) => array() !== array_filter( $keys, static fn( $key ) => metadata_exists( 'post', $id, $key ) )
			);
		}

		// Many variations: WooCommerce builds the form data only per AJAX request. When another plugin filters it, build
		// it here too, so its limits are known before the tile is offered.
		$server = self::matches_on_server( $product );
		$ask    = $server && self::form_data_filtered();

		$variations = array();
		$images     = array();
		foreach ( $ids as $id ) {
			$variation = $available[ $id ] ?? null;
			if ( $ask && null !== $variation ) {
				$product->get_available_variation( $variation ); // Recorded by note_form_data().
			}
			// Removed from the inline form by a filter: WooCommerce does not match against it, so neither may the tile.
			if ( ! $server && ! empty( self::$form[ $id ]['gone'] ) ) {
				continue;
			}
			if ( null === $variation ) {
				$hidden = wc_get_product( $id );
				if ( $hidden instanceof \WC_Product_Variation && 'publish' === $hidden->get_status() ) {
					$variations[] = array(
						'id'         => $hidden->get_id(),
						'attributes' => array_map( 'strval', $hidden->get_variation_attributes() ),
						'image'      => 0,
						'price'      => 0.0,
						'regular'    => 0.0,
						'max'        => 0,
						'off'        => true,
					);
				}
				continue;
			}
			$max  = self::quantity_max( $variation );
			$seen = self::$form[ $id ] ?? null;
			if ( null === $max || ( null !== $seen && $seen['min'] > 1 ) ) {
				return null;
			}
			if ( null !== $seen && $seen['max'] > 0 ) {
				$max = min( $max, (int) $seen['max'] );
			}
			// Unavailable ones stay in the list: WooCommerce takes the first variation matching the values, so must the tile.
			$off   = $max < 1 || ! $variation->is_purchasable() || ! $variation->is_in_stock() || ! empty( $seen['off'] );
			$image = (int) $variation->get_image_id( 'edit' ); // Own image only; the parent image is the main image already.
			if ( $image > 0 ) {
				$images[] = $image;
			}
			$variations[] = array(
				'id'         => $variation->get_id(),
				'attributes' => array_map( 'strval', $variation->get_variation_attributes() ),
				'image'      => $image,
				'price'      => (float) wc_get_price_to_display( $variation ),
				'regular'    => (float) wc_get_price_to_display( $variation, array( 'price' => $variation->get_regular_price() ) ),
				'max'        => $variation->is_sold_individually() ? 1 : $max,
				'off'        => $off,
			);
		}
		if ( ! in_array( false, array_column( $variations, 'off' ), true ) ) {
			return null;
		}

		$attributes = Resolver::photos_last( $attributes, $variations ); // Needs image IDs, so before the URLs.

		if ( array() !== $images ) {
			// Variations without their own photo show the product photo, so the choice still looks complete.
			$fallback = (int) $product->get_image_id();
			foreach ( $variations as &$variation ) {
				$variation['image'] = $variation['image'] > 0 ? $variation['image'] : $fallback;
			}
			unset( $variation );
			$images[] = $fallback;
			_prime_post_caches( array_values( array_unique( array_filter( $images ) ) ), false, true );
		}
		foreach ( $variations as &$variation ) {
			$src                = $variation['image'] > 0 ? wp_get_attachment_image_src( $variation['image'], 'woocommerce_thumbnail' ) : false;
			$variation['image'] = is_array( $src ) && is_string( $src[0] ?? null ) ? esc_url_raw( $src[0] ) : '';
		}
		unset( $variation );

		return array(
			'attributes' => $attributes,
			'variations' => $variations,
		);
	}

	/**
	 * Whether the native form of this product asks the server for the matching variation (same rule as WooCommerce).
	 *
	 * @param \WC_Product_Variable $product Product.
	 * @return bool
	 */
	public static function matches_on_server( \WC_Product_Variable $product ): bool {
		return count( $product->get_children() ) > apply_filters( 'woocommerce_ajax_variation_threshold', 30, $product ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Core WooCommerce filter.
	}

	/**
	 * Most pieces of a product the cart accepts, with the limits of the quantity field and of the Store API (the
	 * cart and checkout blocks change quantities that break them). Null when there is a minimum above 1 or a step
	 * other than 1: the tile does not support those, the native form does.
	 *
	 * @param \WC_Product $product Product or variation.
	 * @return int|null
	 */
	public static function quantity_max( \WC_Product $product ): ?int {
		$args = wc_get_quantity_input_args( array(), $product );
		// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Core WooCommerce Store API filters.
		$min  = apply_filters( 'woocommerce_store_api_product_quantity_minimum', $args['min_value'], $product, null );
		$step = apply_filters( 'woocommerce_store_api_product_quantity_multiple_of', $args['step'], $product, null );
		// The field and the Store API are checked separately: either of them is enough to leave the native form.
		if ( ! is_numeric( $min ) || ! is_numeric( $step ) || ! is_numeric( $args['step'] ) || max( (float) $min, (float) $args['min_value'] ) > 1 || 1.0 !== (float) $step || 1.0 !== (float) $args['step'] ) {
			return null;
		}
		$field = is_numeric( $args['max_value'] ) && $args['max_value'] > 0 ? min( (int) $args['max_value'], self::MAX_PER_VARIATION ) : self::MAX_PER_VARIATION;
		// Same order as the Store API; the lower of the two limits wins.
		$max = apply_filters( 'woocommerce_store_api_product_quantity_limit', $field, $product, null );
		$max = apply_filters( 'woocommerce_store_api_product_quantity_maximum', $max, $product, null );
		// phpcs:enable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound
		return is_numeric( $max ) && $max > 0 ? min( (int) $max, $field ) : $field;
	}

	/**
	 * Tile markup. Hidden until the script takes over (no-JS fallback = native form).
	 *
	 * @param \WC_Product_Variable $product Product.
	 * @param array<string,mixed>  $data    Data from data().
	 * @return string
	 */
	private static function markup( \WC_Product_Variable $product, array $data ): string {
		$settings = Swatches::settings();
		$config   = Store::product( $product );
		$style    = TileStyles::resolve( $settings, $config, Store::tile_styles() );
		$accent   = is_string( $settings['accent'] ?? null ) ? $settings['accent'] : '';
		$button   = Schema::BUTTON_ACCENT === ( $settings['button'] ?? '' ) ? 'variant-studio-tile__cta--accent' : 'variant-studio-tile__cta--theme';

		$data['format'] = array(
			'decimals'  => wc_get_price_decimals(),
			'decimal'   => wc_get_price_decimal_separator(),
			'thousand'  => wc_get_price_thousand_separator(),
			'pattern'   => get_woocommerce_price_format(),
			'symbol'    => html_entity_decode( get_woocommerce_currency_symbol(), ENT_QUOTES, 'UTF-8' ),
			'trim_zero' => (bool) apply_filters( 'woocommerce_price_trim_zeros', false ), // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Core WooCommerce filter, same price format as wc_price().
		);
		$data['text']   = array(
			'add'     => $product->single_add_to_cart_text(),
			'choose'  => __( 'Choose an option', 'makeonce-variation-tiles' ),
			/* translators: %s: attribute label, e.g. "Size". */
			'first'   => __( 'Choose %s first', 'makeonce-variation-tiles' ),
			'missing' => __( 'Choose a variant for each piece.', 'makeonce-variation-tiles' ),
			'ready'   => __( 'Each piece goes to the cart in the chosen variant.', 'makeonce-variation-tiles' ),
			/* translators: %d: most different variants in one click (50). */
			'many'    => __( 'You can add up to %d different variants at once.', 'makeonce-variation-tiles' ),
			'error'   => __( 'This variant cannot be added right now. Please try again.', 'makeonce-variation-tiles' ),
			/* translators: %s: price. */
			'from'    => __( 'from %s', 'makeonce-variation-tiles' ),
			/* translators: %d: piece number. */
			'remove'  => __( 'Remove piece %d', 'makeonce-variation-tiles' ),
			'one'     => __( 'Price of one piece', 'makeonce-variation-tiles' ),
			/* translators: %s: attribute label, e.g. "Color". Title of the bottom sheet on phones. */
			'sheet'   => __( 'Choose %s', 'makeonce-variation-tiles' ),
			/* translators: %s: attribute label of the previous step, e.g. "Size". */
			'back'    => __( 'Back to %s', 'makeonce-variation-tiles' ),
			'close'   => __( 'Close', 'makeonce-variation-tiles' ),
		);

		$json = wp_json_encode( $data, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE );
		if ( ! is_string( $json ) ) {
			return '';
		}

		$html  = sprintf(
			'<div class="variant-studio-tile-wrap %1$s" style="%2$s" data-variant-studio-tile="%3$s" hidden>',
			esc_attr( TileStyles::css_class( $style ) ),
			esc_attr( TileStyles::css_vars( $accent ) ),
			esc_attr( $json )
		);
		$html .= '<p class="variant-studio-tile__title">' . esc_html__( 'Choose variants and number of pieces', 'makeonce-variation-tiles' ) . '</p>';
		$html .= '<div class="variant-studio-tile" role="group" aria-label="' . esc_attr__( 'Pieces', 'makeonce-variation-tiles' ) . '">';
		$html .= '<div class="variant-studio-tile__head"><div class="variant-studio-tile__count">';
		$html .= '<span class="variant-studio-tile__qty-label" aria-live="polite"></span>';
		$html .= '<span class="variant-studio-tile__stepper">';
		$html .= '<button type="button" class="variant-studio-tile__minus" aria-label="' . esc_attr__( 'Fewer pieces', 'makeonce-variation-tiles' ) . '">&minus;</button>';
		$html .= '<span class="variant-studio-tile__qty">1</span>';
		$html .= '<button type="button" class="variant-studio-tile__plus" aria-label="' . esc_attr__( 'More pieces', 'makeonce-variation-tiles' ) . '">+</button>';
		$html .= '</span><small class="variant-studio-tile__sub"></small></div>';
		$html .= '<div class="variant-studio-tile__price"><del class="variant-studio-tile__regular"></del><b class="variant-studio-tile__sum"></b></div></div>';
		$html .= '<p class="variant-studio-tile__hint">' . esc_html__( 'Choose a variant for each piece', 'makeonce-variation-tiles' ) . '</p>';
		$html .= '<div class="variant-studio-tile__rows"></div>';
		$html .= '<button type="button" class="variant-studio-tile__more">' . esc_html__( '+ Choose another piece', 'makeonce-variation-tiles' ) . '</button>';
		$html .= '</div>';
		$html .= '<button type="button" class="variant-studio-tile__cta button alt wp-element-button ' . esc_attr( $button ) . '" disabled>' . esc_html( $product->single_add_to_cart_text() ) . '</button>';
		$html .= '<p class="variant-studio-tile__msg" aria-live="polite"></p>';
		return $html . '</div>';
	}
}
