<?php
/**
 * Reads and writes the global settings and product configuration through public WordPress/WooCommerce APIs.
 *
 * @package VariantStudio
 */

namespace MakeOnce\VariantStudio\Config;

defined( 'ABSPATH' ) || exit;

/**
 * Storage of Variation Tiles configuration.
 */
final class Store {

	/**
	 * Option with global settings (array, see Schema::default_settings()).
	 */
	public const OPTION = 'variant_studio_settings';

	/**
	 * Protected product meta key (leading underscore: hidden from the custom fields box and not exposed to REST).
	 */
	public const META_KEY = '_variant_studio_config';

	/**
	 * Option with the swatch type of global attributes: attribute ID => button|color|image (ADR-021).
	 * Our own option: the attribute_type column of WooCommerce is left to other plugins.
	 */
	public const TYPES_OPTION = 'variant_studio_attribute_types';

	/**
	 * Protected term meta key with the swatch of a global attribute value: array( color?: #hex, image?: ID ) (ADR-021).
	 */
	public const TERM_META_KEY = '_variant_studio_swatch';

	/**
	 * Swatch types of global attributes.
	 *
	 * @return array<int,string> Attribute ID => button|color|image.
	 */
	public static function attribute_types(): array {
		return Schema::load_attribute_types( get_option( self::TYPES_OPTION, array() ) );
	}

	/**
	 * Swatch type set on a global attribute taxonomy, '' when none or not a global attribute.
	 *
	 * @param string $taxonomy Attribute taxonomy (pa_*).
	 * @return string
	 */
	public static function taxonomy_type( string $taxonomy ): string {
		if ( ! function_exists( 'wc_attribute_taxonomy_id_by_name' ) || ! taxonomy_is_product_attribute( $taxonomy ) ) {
			return '';
		}
		$id = (int) wc_attribute_taxonomy_id_by_name( $taxonomy );
		return self::attribute_types()[ $id ] ?? '';
	}

	/**
	 * Swatch of one global attribute value after the variant_studio_term_swatch filter, normalized.
	 *
	 * @param \WP_Term $term Term of a pa_* taxonomy.
	 * @return array{color?: string, image?: int}
	 */
	public static function term_swatch( \WP_Term $term ): array {
		$swatch = Schema::load_term_swatch( get_term_meta( $term->term_id, self::TERM_META_KEY, true ) );

		/**
		 * Filters the swatch of a global attribute value before it is used (ADR-021).
		 * Value: array( 'color' => '#rrggbb', 'image' => attachment ID ), both optional. The result is validated again.
		 *
		 * @param array    $swatch Swatch data.
		 * @param \WP_Term $term   Attribute term.
		 */
		return Schema::load_term_swatch( apply_filters( 'variant_studio_term_swatch', $swatch, $term ) ); // Must equal Hooks::TERM_SWATCH.
	}

	/**
	 * Swatches of global attribute values keyed by term slug; term meta is loaded in one query.
	 *
	 * @param \WP_Term[] $terms Terms.
	 * @return array<string, array{color?: string, image?: int}>
	 */
	public static function term_swatches( array $terms ): array {
		$terms = array_slice( array_values( array_filter( $terms, static fn( $t ) => $t instanceof \WP_Term ) ), 0, Schema::MAX_TERMS );
		if ( array() === $terms ) {
			return array();
		}
		update_termmeta_cache( array_map( static fn( \WP_Term $t ) => (int) $t->term_id, $terms ) );
		$out = array();
		foreach ( $terms as $term ) {
			$swatch = self::term_swatch( $term );
			if ( array() !== $swatch ) {
				$out[ $term->slug ] = $swatch;
			}
		}
		return $out;
	}

	/**
	 * Sanitizes every value of a posted form (the field names are checked against an allowlist by the schema).
	 *
	 * @param mixed $raw Unslashed posted value.
	 * @return mixed
	 */
	public static function clean_input( $raw ) {
		return map_deep( $raw, 'sanitize_text_field' );
	}

	/**
	 * Cleans validation errors before they are kept or shown: the field name may be one a visitor made up.
	 *
	 * @param array<mixed> $errors Errors as returned by the schema.
	 * @return list<array{code: string, field: string}>
	 */
	public static function clean_errors( array $errors ): array {
		$out = array();
		foreach ( $errors as $error ) {
			if ( is_array( $error ) && is_string( $error['code'] ?? null ) && is_string( $error['field'] ?? null ) ) {
				$out[] = array(
					'code'  => sanitize_key( $error['code'] ),
					'field' => sanitize_text_field( $error['field'] ),
				);
			}
		}

		return $out;
	}

	/**
	 * Schema with WordPress sanitizers.
	 *
	 * @return Schema
	 */
	public static function schema(): Schema {
		return new Schema(
			'sanitize_text_field',
			static function ( int $id ): bool {
				return wp_attachment_is_image( $id );
			},
			array_keys( self::styles() ),
			array_keys( self::tile_styles() )
		);
	}

	/**
	 * Tile style registry after the variant_studio_tile_styles filter, validated (TileStyles::sanitize_registry()).
	 *
	 * @return array<string, array{label: string}>
	 */
	public static function tile_styles(): array {
		$builtin = TileStyles::builtin();

		$builtin['minimal']['label'] = __( 'Minimal', 'makeonce-variation-tiles' );
		$builtin['modern']['label']  = __( 'Modern', 'makeonce-variation-tiles' );
		$builtin['classic']['label'] = __( 'Classic', 'makeonce-variation-tiles' );

		/**
		 * Filters the tile styles (ADR-023).
		 * Each style: id (a-z, 0-9, _ and -, up to 40 characters) => array( 'label' => string, up to 60 characters ).
		 * The tile gets the CSS class "variant-studio-tile--{id}"; an added style brings its own stylesheet.
		 * Other keys are dropped, invalid styles are ignored and "minimal" is always present.
		 *
		 * @param array $styles Styles keyed by ID.
		 */
		$styles = apply_filters( 'variant_studio_tile_styles', $builtin ); // Must equal Hooks::TILE_STYLES.

		return TileStyles::sanitize_registry( $styles, $builtin['minimal']['label'] );
	}

	/**
	 * Style preset registry after the variant_studio_styles filter, validated (Styles::sanitize_registry()).
	 *
	 * @return array<string, array{label: string, tokens: array<string, int|string>}>
	 */
	public static function styles(): array {
		$builtin = Styles::builtin();

		$builtin['minimal']['label'] = __( 'Minimal', 'makeonce-variation-tiles' );
		$builtin['modern']['label']  = __( 'Modern', 'makeonce-variation-tiles' );

		/**
		 * Filters the swatch style presets.
		 * Each preset: id (a-z, 0-9, _ and -) => array( 'label' => string, 'tokens' => array ).
		 * Tokens: size, radius, gap, border_width (integers in px, limited ranges) and
		 * border_color, text_color, background, selected_color (#hex). Invalid presets are ignored.
		 *
		 * @param array $presets Presets keyed by ID.
		 */
		$presets = apply_filters( 'variant_studio_styles', $builtin ); // Must equal Hooks::STYLES.

		return Styles::sanitize_registry( $presets, $builtin['minimal']['label'] );
	}

	/**
	 * Global settings merged with the defaults.
	 *
	 * @return array<string,mixed>
	 */
	public static function settings(): array {
		return Schema::load_settings( get_option( self::OPTION, array() ) );
	}

	/**
	 * Product configuration (defaults when missing or unreadable).
	 *
	 * @param \WC_Product $product Product.
	 * @return array<string,mixed>
	 */
	public static function product( \WC_Product $product ): array {
		return Schema::load_product( $product->get_meta( self::META_KEY, true, 'edit' ) );
	}

	/**
	 * Variation attributes of a product with display data.
	 *
	 * @param \WC_Product $product Product.
	 * @return array<string, array{name: string, terms: array<string,string>}> Attribute key => label and term key => term name.
	 */
	public static function product_attributes( \WC_Product $product ): array {
		$out = array();
		foreach ( $product->get_attributes( 'edit' ) as $key => $attribute ) {
			if ( ! $attribute instanceof \WC_Product_Attribute || ! $attribute->get_variation() ) {
				continue;
			}
			$terms = array();
			if ( $attribute->is_taxonomy() ) {
				// Read-only lookup: WC_Product_Attribute::get_terms() inserts missing named terms (a write on a GET).
				foreach ( $attribute->get_options() as $option ) {
					$term = is_int( $option ) ? get_term( $option, $attribute->get_name() ) : get_term_by( 'name', (string) $option, $attribute->get_name() );
					if ( $term instanceof \WP_Term ) {
						$terms[ $term->slug ] = $term->name;
					}
				}
				$name = wc_attribute_label( $attribute->get_name(), $product );
			} else {
				foreach ( $attribute->get_options() as $option ) {
					$terms[ self::local_key( (string) $option ) ] = (string) $option;
				}
				$name = $attribute->get_name();
			}
			$out[ (string) $key ] = array(
				'name'  => (string) $name,
				'terms' => $terms,
			);
		}
		return $out;
	}

	/**
	 * Configuration key of a local (custom) attribute value.
	 *
	 * Built from the exact value, so values that share a slug ("A B" and "A-B") keep separate
	 * settings. A hash keeps the key short and safe in form field names. Not used for security.
	 *
	 * @param string $value Exact option value, as in the variation select.
	 * @return string 32 lowercase hex characters.
	 */
	public static function local_key( string $value ): string {
		return md5( $value );
	}

	/**
	 * Allowlist for Schema::validate_product().
	 *
	 * @param \WC_Product $product Product.
	 * @return array<string, array<string>>
	 */
	public static function allowed( \WC_Product $product ): array {
		$allowed = array();
		foreach ( self::product_attributes( $product ) as $key => $attribute ) {
			$allowed[ $key ] = array_map( 'strval', array_keys( $attribute['terms'] ) );
		}
		return $allowed;
	}
}
