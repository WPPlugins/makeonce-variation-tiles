<?php
/**
 * Front-end swatches on top of the native WooCommerce variations form.
 *
 * The native select stays in the markup and remains the source of truth: without JavaScript
 * the customer buys through the select, with JavaScript the swatches drive the select and
 * WooCommerce does matching, availability, price, image and reset as usual.
 *
 * @package VariantStudio
 */

namespace MakeOnce\VariantStudio\Frontend;

use MakeOnce\VariantStudio\Config\Compatibility;
use MakeOnce\VariantStudio\Config\Schema;
use MakeOnce\VariantStudio\Config\Store;
use MakeOnce\VariantStudio\Config\Styles;

defined( 'ABSPATH' ) || exit;

/**
 * Renders swatches next to WooCommerce attribute selects.
 */
final class Swatches {

	public const HANDLE = 'variant-studio-swatches';

	// Most variations whose photos are read for the swatches.
	private const MAX_PHOTO_VARIATIONS = 200;

	/**
	 * Visible variations of a product, loaded once per request for all its attributes.
	 *
	 * @var array<int,list<\WC_Product>>
	 */
	private static array $photo_rows = array();

	/**
	 * Per-request cache: product ID => render decision.
	 *
	 * @var array<int,bool>
	 */
	private static array $decisions = array();

	/**
	 * Per-request cache: product ID => display (Schema::DISPLAY_TILE or Schema::DISPLAY_SWATCHES).
	 *
	 * @var array<int,string>
	 */
	private static array $displays = array();

	/**
	 * Cached settings for the request.
	 *
	 * @var array<string,mixed>|null
	 */
	private static ?array $settings = null;

	/**
	 * Cached names of active conflicting plugins.
	 *
	 * @var list<string>|null
	 */
	private static ?array $conflicts = null;

	/**
	 * Validated style registry for the request.
	 *
	 * @var array<string, array{label: string, tokens: array<string, int|string>}>|null
	 */
	private static ?array $styles = null;

	/**
	 * Product the tile assets were loaded for by default (0: forced by a filter or not loaded).
	 *
	 * @var int
	 */
	private static int $tile_for = 0;

	/**
	 * See $tile_for.
	 *
	 * @return int
	 */
	public static function tile_loaded_for(): int {
		return self::$tile_for;
	}

	/**
	 * Hooks the front end.
	 *
	 * @return void
	 */
	public static function register(): void {
		add_action( 'wp_enqueue_scripts', array( self::class, 'enqueue' ) );
		add_filter( 'woocommerce_dropdown_variation_attribute_options_html', array( self::class, 'render' ), 10, 2 );
		// Public filter of "Variation Swatches for WooCommerce": keep its output off where Variation Tiles renders (ADR-012).
		add_filter( 'default_woo_variation_swatches_single_product_dropdown_html', array( self::class, 'yield_other_plugin' ), 10, 2 );
	}

	/**
	 * Registers assets and enqueues them on a variable product page that renders swatches.
	 *
	 * @return void
	 */
	public static function enqueue(): void {
		self::register_assets();

		$load    = false;
		$display = Schema::DISPLAY_SWATCHES;
		if ( function_exists( 'is_product' ) && is_product() ) {
			$product = wc_get_product( get_queried_object_id() );
			$load    = $product instanceof \WC_Product && self::renders_for( $product );
			if ( $load ) {
				$display = self::display_for( $product );
			}
		}

		/**
		 * Filters whether the swatches assets load on this page (e.g. true on a shop page with a quick view).
		 * Without the assets, swatches stay hidden and the native select works.
		 *
		 * @param bool $load Default decision.
		 */
		if ( true === apply_filters( 'variant_studio_enqueue_assets', $load ) ) { // Must equal Hooks::ENQUEUE_ASSETS.
			/**
			 * Filters whether the assets of both displays load. Default: only when the page did not load any by itself
			 * (forced by the filter above, e.g. quick view on a shop page: the display of later forms is unknown).
			 * Return true on a product page with a quick view of a product that uses the other display.
			 *
			 * @param bool $both Default decision.
			 */
			$both = true === apply_filters( 'variant_studio_enqueue_both_assets', ! $load ); // Must equal Hooks::ENQUEUE_BOTH_ASSETS.
			// A product with a minimum or a step keeps the native form: no tile assets for it.
			if ( $both ) {
				Tile::enqueue();
			} elseif ( Schema::DISPLAY_TILE === $display && isset( $product ) && $product instanceof \WC_Product && null !== Tile::quantity_max( $product ) && ! Tile::refused( $product->get_id() ) ) {
				self::$tile_for = $product->get_id();
				Tile::enqueue();
			}
			if ( $both || Schema::DISPLAY_TILE !== $display ) {
				wp_enqueue_style( self::HANDLE );
				wp_enqueue_script( self::HANDLE );
			}
		}
	}

	/**
	 * Registers the swatches assets (a second call changes nothing).
	 *
	 * @return void
	 */
	public static function register_assets(): void {
		wp_register_style( self::HANDLE, plugins_url( 'assets/css/swatches.css', VARIANT_STUDIO_FILE ), array(), VARIANT_STUDIO_VERSION );
		wp_register_script(
			self::HANDLE,
			plugins_url( 'assets/js/swatches.js', VARIANT_STUDIO_FILE ),
			array( 'jquery', 'wc-add-to-cart-variation' ),
			VARIANT_STUDIO_VERSION,
			array( 'in_footer' => true )
		);
	}

	/**
	 * Filter callback: appends swatches after the native select.
	 *
	 * @param mixed $html Select HTML from WooCommerce.
	 * @param mixed $args Arguments of wc_dropdown_variation_attribute_options().
	 * @return mixed
	 */
	public static function render( $html, $args ) {
		if ( ! is_string( $html ) || ! is_array( $args ) ) {
			return $html;
		}
		$product   = $args['product'] ?? null;
		$attribute = $args['attribute'] ?? '';
		if ( ! $product instanceof \WC_Product || ! is_string( $attribute ) || '' === $attribute || ! self::renders_for( $product ) ) {
			return $html;
		}
		if ( Schema::DISPLAY_SWATCHES !== self::display_for( $product ) ) {
			return $html; // The tile (Tile::render()) drives the native selects.
		}

		$attr_key = self::attribute_key( $product, $attribute );
		if ( null === $attr_key ) {
			return $html;
		}

		$terms   = array();
		$options = self::options( $product, $attribute, $args['options'] ?? null, $terms );
		if ( array() === $options ) {
			return $html;
		}

		$settings = self::settings();
		$config   = Store::product( $product );
		$shared   = array() === $terms ? array() : Store::term_swatches( $terms ); // Global attribute values only (ADR-021).
		$type     = Resolver::attribute_type( $settings, $config, $attr_key, Store::taxonomy_type( $attribute ) );
		// Photos the store already has on its variations are used without setting anything here: an image swatch
		// takes them when no other image is set, and an attribute nobody chose a type for shows them when they tell
		// its values apart.
		$automatic = Schema::TYPE_BUTTON === $type && Resolver::inherits_type( $config, $attr_key, Store::taxonomy_type( $attribute ) );
		if ( $automatic || Schema::TYPE_IMAGE === $type ) {
			$photos = Resolver::variation_photos( self::variation_rows( $product, $attribute ), array_column( $options, 'value' ), $automatic );
			foreach ( $options as $option ) {
				if ( isset( $photos[ $option['value'] ] ) && empty( $shared[ $option['key'] ]['image'] ) ) {
					$shared[ $option['key'] ]['image'] = $photos[ $option['value'] ];
				}
			}
			if ( $automatic && array() !== $photos ) {
				$type = Schema::TYPE_IMAGE;
			}
		}
		if ( 'image' === $type ) {
			self::prime_images( $config, $attr_key, $shared );
		}
		$items = Resolver::items(
			$options,
			$config,
			$attr_key,
			$type,
			static function ( int $id ): bool {
				return wp_attachment_is_image( $id );
			},
			$shared
		);

		$name = is_string( $args['name'] ?? null ) && '' !== $args['name'] ? $args['name'] : wc_variation_attribute_name( $attribute );

		// Product forms outside the single product page (shortcodes, also in block themes, which render the content
		// before wp_enqueue_scripts): the assets are enqueued here unless the filter says no.
		if ( ! wp_script_is( self::HANDLE, 'enqueued' ) && true === apply_filters( 'variant_studio_enqueue_assets', true ) ) { // Must equal Hooks::ENQUEUE_ASSETS.
			self::register_assets();
			wp_enqueue_style( self::HANDLE );
			wp_enqueue_script( self::HANDLE );
		}

		return $html . self::markup( $items, $type, $name, wc_attribute_label( $attribute, $product ), self::style( $settings, $config ) );
	}

	/**
	 * Filter callback for the other swatches plugin: true makes it return the native select untouched.
	 *
	 * @param mixed $use_default Current value.
	 * @param mixed $args        Dropdown arguments.
	 * @return mixed
	 */
	public static function yield_other_plugin( $use_default, $args ) {
		$product = is_array( $args ) ? ( $args['product'] ?? null ) : null;
		if ( $product instanceof \WC_Product && self::renders_for( $product ) ) {
			return true;
		}
		return $use_default;
	}

	/**
	 * Render decision for a product, cached per request.
	 *
	 * @param \WC_Product $product Product.
	 * @return bool
	 */
	public static function renders_for( \WC_Product $product ): bool {
		$id = $product->get_id();
		if ( ! isset( self::$decisions[ $id ] ) ) {
			self::$decisions[ $id ] = $product->is_type( 'variable' )
				&& Resolver::should_render( self::settings(), Store::product( $product ), self::conflicts() );
		}
		return self::$decisions[ $id ];
	}

	/**
	 * Display of a product that renders (renders_for() is true), cached per request (Resolver::display()).
	 *
	 * @param \WC_Product $product Product.
	 * @return string Schema::DISPLAY_TILE or Schema::DISPLAY_SWATCHES.
	 */
	public static function display_for( \WC_Product $product ): string {
		$id = $product->get_id();
		if ( ! isset( self::$displays[ $id ] ) ) {
			self::$displays[ $id ] = Resolver::display( self::settings(), Store::product( $product ), count( $product->get_children() ) );
		}
		return self::$displays[ $id ];
	}

	/**
	 * Resets the per-request caches (tests, long-running processes).
	 *
	 * @return void
	 */
	public static function reset(): void {
		self::$decisions  = array();
		self::$displays   = array();
		self::$settings   = null;
		self::$conflicts  = null;
		self::$styles     = null;
		self::$photo_rows = array();
	}

	/**
	 * Preset ID and inline CSS custom properties for a product.
	 *
	 * @param array<string,mixed> $settings Global settings.
	 * @param array<string,mixed> $config   Product configuration.
	 * @return array{id: string, css: string}
	 */
	private static function style( array $settings, array $config ): array {
		if ( null === self::$styles ) {
			self::$styles = Store::styles();
		}
		$id     = Styles::resolve( $settings, $config, self::$styles );
		$accent = is_string( $settings['accent'] ?? null ) ? $settings['accent'] : '';
		return array(
			'id'  => $id,
			'css' => Styles::css_vars( self::$styles[ $id ]['tokens'], $accent ),
		);
	}

	/**
	 * Global settings for the request.
	 *
	 * @return array<string,mixed>
	 */
	public static function settings(): array {
		if ( null === self::$settings ) {
			self::$settings = Store::settings();
		}
		return self::$settings;
	}

	/**
	 * Active conflicting plugins for the request.
	 *
	 * @return list<string>
	 */
	private static function conflicts(): array {
		if ( null === self::$conflicts ) {
			self::$conflicts = Compatibility::detect_current();
		}
		return self::$conflicts;
	}

	/**
	 * Loads configured image attachments of one attribute in one query (bounded by Schema::MAX_TERMS).
	 *
	 * @param array<string,mixed> $config   Product configuration.
	 * @param string              $attr_key Attribute key.
	 * @param array<string,mixed> $shared   Swatches of global attribute values.
	 * @return void
	 */
	private static function prime_images( array $config, string $attr_key, array $shared ): void {
		$ids = Resolver::image_ids( $config, $attr_key, $shared );
		if ( array() !== $ids ) {
			_prime_post_caches( $ids, false, true );
		}
	}

	/**
	 * Value of one attribute and own photo of every visible variation.
	 *
	 * @param \WC_Product $product   Variable product.
	 * @param string      $attribute Attribute name from the dropdown arguments.
	 * @return list<array{value: string, image: int}> Empty for a product with very many variations.
	 */
	private static function variation_rows( \WC_Product $product, string $attribute ): array {
		$id = $product->get_id();
		if ( ! isset( self::$photo_rows[ $id ] ) ) {
			$ids = $product instanceof \WC_Product_Variable ? $product->get_visible_children() : array();
			// Loading hundreds of variations would slow the page down: such a product sets its images by hand.
			$ids = count( $ids ) > self::MAX_PHOTO_VARIATIONS ? array() : $ids;
			_prime_post_caches( $ids, true, true );
			self::$photo_rows[ $id ] = array_values( array_filter( array_map( 'wc_get_product', $ids ) ) );
		}
		$rows = array();
		foreach ( self::$photo_rows[ $id ] as $variation ) {
			$values = $variation->get_attributes();
			$rows[] = array(
				'value' => (string) ( $values[ sanitize_title( $attribute ) ] ?? '' ),
				'image' => (int) $variation->get_image_id( 'edit' ),
			);
		}

		return $rows;
	}

	/**
	 * Key of a variation attribute in WC_Product::get_attributes(), matched by name (no guessing by label).
	 *
	 * @param \WC_Product $product   Product.
	 * @param string      $attribute Attribute name from the dropdown arguments.
	 * @return string|null
	 */
	private static function attribute_key( \WC_Product $product, string $attribute ): ?string {
		foreach ( $product->get_attributes() as $key => $attr ) {
			if ( $attr instanceof \WC_Product_Attribute && $attr->get_variation() && $attr->get_name() === $attribute ) {
				return (string) $key;
			}
		}
		return null;
	}

	/**
	 * Options in the same order and with the same values as the native select (also used by the tile).
	 *
	 * @param \WC_Product $product   Product.
	 * @param string      $attribute Attribute name.
	 * @param mixed       $given     Options passed to the dropdown, if any.
	 * @param array       $found     Receives the WP_Term objects of the options (global attributes only).
	 * @return list<array{value: string, key: string, name: string}>
	 */
	public static function options( \WC_Product $product, string $attribute, $given, array &$found ): array {
		if ( is_array( $given ) && array() !== $given ) {
			$values = $given;
		} else {
			$all    = $product->get_variation_attributes();
			$values = is_array( $all[ $attribute ] ?? null ) ? $all[ $attribute ] : array();
		}
		$values = array_values( array_map( 'strval', array_filter( $values, 'is_scalar' ) ) );
		$out    = array();

		if ( taxonomy_exists( $attribute ) ) {
			$terms = wc_get_product_terms( $product->get_id(), $attribute, array( 'fields' => 'all' ) );
			foreach ( $terms as $term ) {
				if ( $term instanceof \WP_Term && in_array( $term->slug, $values, true ) ) {
					$found[] = $term;
					$out[]   = array(
						'value' => $term->slug,
						'key'   => $term->slug,
						'name'  => (string) apply_filters( 'woocommerce_variation_option_name', $term->name, $term, $attribute, $product ), // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Core WooCommerce filter, same label as the select.
					);
				}
			}
			return $out;
		}

		foreach ( $values as $value ) {
			$out[] = array(
				'value' => $value,
				'key'   => Store::local_key( $value ),
				'name'  => (string) apply_filters( 'woocommerce_variation_option_name', $value, null, $attribute, $product ), // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Core WooCommerce filter, same label as the select.
			);
		}
		return $out;
	}

	/**
	 * Swatch group markup. Hidden until the script takes over the select (no-JS fallback = native select).
	 *
	 * @param list<array{value: string, label: string, type: string, color: string, image: int}> $items Items.
	 * @param string                                                                             $type  Attribute type.
	 * @param string                                                                             $name  Select name.
	 * @param string                                                                             $label Attribute label.
	 * @param array{id: string, css: string}                                                     $style Preset ID and CSS custom properties.
	 * @return string
	 */
	private static function markup( array $items, string $type, string $name, string $label, array $style ): string {
		$html = sprintf(
			'<div class="variant-studio-swatches variant-studio-swatches--%1$s variant-studio-style--%4$s" style="%5$s" role="group" aria-label="%2$s" data-variant-studio-select="%3$s" hidden>',
			esc_attr( $type ),
			esc_attr( $label ),
			esc_attr( $name ),
			esc_attr( sanitize_html_class( $style['id'] ) ),
			esc_attr( $style['css'] )
		);
		foreach ( $items as $item ) {
			$inner = '';
			if ( 'color' === $item['type'] ) {
				$inner = sprintf( '<span class="variant-studio-swatch__color" style="background-color:%s" aria-hidden="true"></span>', esc_attr( $item['color'] ) );
			} elseif ( 'image' === $item['type'] ) {
				$inner = wp_get_attachment_image(
					$item['image'],
					'thumbnail',
					false,
					array(
						'class'       => 'variant-studio-swatch__image',
						'alt'         => '',
						'aria-hidden' => 'true',
						'loading'     => 'lazy',
						'decoding'    => 'async',
					)
				);
			}
			$html .= sprintf(
				'<button type="button" class="variant-studio-swatch variant-studio-swatch--%1$s" data-value="%2$s" aria-pressed="false" title="%3$s">%4$s<span class="variant-studio-swatch__label">%5$s</span></button>',
				esc_attr( '' === $inner ? 'button' : $item['type'] ),
				esc_attr( $item['value'] ),
				esc_attr( $item['label'] ),
				$inner,
				esc_html( $item['label'] )
			);
		}
		return $html . '</div>';
	}
}
