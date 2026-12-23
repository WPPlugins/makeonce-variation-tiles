<?php
/**
 * Pure decisions for the front-end swatches (no WordPress calls, unit tested).
 *
 * @package VariantStudio
 */

namespace MakeOnce\VariantStudio\Frontend;

use MakeOnce\VariantStudio\Config\Schema;

defined( 'ABSPATH' ) || exit;

/**
 * Re-validates stored configuration at render time (F06) and resolves what to render.
 */
final class Resolver {

	/**
	 * Whether Variation Tiles renders swatches for a product.
	 *
	 * Order: product mode, then global switch; with another swatches plugin active and
	 * coexistence "defer", nothing is rendered (ADR-012).
	 *
	 * @param array<string,mixed> $settings  Global settings (Schema::load_settings()).
	 * @param array<string,mixed> $config    Product configuration (Schema::load_product()).
	 * @param string[]            $conflicts Names of active conflicting plugins.
	 * @return bool
	 */
	public static function should_render( array $settings, array $config, array $conflicts ): bool {
		$mode = $config['mode'] ?? Schema::MODE_INHERIT;
		if ( Schema::MODE_DISABLED === $mode ) {
			return false;
		}
		if ( Schema::MODE_ENABLED !== $mode && true !== self::flag( $settings['enabled'] ?? null ) ) {
			return false;
		}
		if ( array() !== $conflicts && Schema::COEXIST_VARIANT_STUDIO !== ( $settings['coexistence'] ?? null ) ) {
			return false;
		}
		return true;
	}

	/**
	 * Display of a product that Variation Tiles renders (should_render() is true): product choice, then the global
	 * choice; a product with more than Schema::MAX_TILE_VARIATIONS variations always gets swatches (E11).
	 * Unknown values (old or corrupted data) fall back to the tile, the default display (ADR-022 p. 6).
	 *
	 * @param array<string,mixed> $settings   Global settings.
	 * @param array<string,mixed> $config     Product configuration.
	 * @param int                 $variations Number of variations of the product.
	 * @return string Schema::DISPLAY_TILE or Schema::DISPLAY_SWATCHES.
	 */
	public static function display( array $settings, array $config, int $variations ): string {
		$allowed = array( Schema::DISPLAY_TILE, Schema::DISPLAY_SWATCHES );
		$display = $config['display'] ?? Schema::DISPLAY_INHERIT;
		if ( ! is_string( $display ) || ! in_array( $display, $allowed, true ) ) {
			$display = $settings['display'] ?? Schema::DISPLAY_TILE;
			if ( ! is_string( $display ) || ! in_array( $display, $allowed, true ) ) {
				$display = Schema::DISPLAY_TILE;
			}
		}
		if ( Schema::DISPLAY_TILE === $display && $variations > Schema::MAX_TILE_VARIATIONS ) {
			return Schema::DISPLAY_SWATCHES;
		}
		return $display;
	}

	/**
	 * Order of the tile choices: attributes that change the variation photo (usually the color) go last,
	 * so the customer picks the plain ones (size) first and then sees photos. Otherwise the order is kept.
	 *
	 * @param list<array<string,mixed>> $attributes Tile attributes ('name' = variation attribute field).
	 * @param list<array<string,mixed>> $variations Tile variations ('attributes' and 'image' as attachment ID).
	 * @return list<array<string,mixed>>
	 */
	public static function photos_last( array $attributes, array $variations ): array {
		$plain  = array();
		$photos = array();
		foreach ( $attributes as $attribute ) {
			if ( self::changes_photo( (string) $attribute['name'], $variations ) ) {
				$photos[] = $attribute;
			} else {
				$plain[] = $attribute;
			}
		}
		return array_merge( $plain, $photos );
	}

	/**
	 * Whether two variations differing only in this attribute have different photos. An "Any" value of another
	 * attribute ('') is compatible with every value of it.
	 *
	 * @param string                    $name       Variation attribute field.
	 * @param list<array<string,mixed>> $variations Tile variations (up to Schema::MAX_TILE_VARIATIONS).
	 * @return bool
	 */
	private static function changes_photo( string $name, array $variations ): bool {
		$list  = array_values( $variations );
		$count = count( $list );
		for ( $i = 1; $i < $count; $i++ ) {
			for ( $j = 0; $j < $i; $j++ ) {
				$one = $list[ $i ]['attributes'];
				$two = $list[ $j ]['attributes'];
				// 0 = the product photo, which differs from any own photo.
				if ( (int) $list[ $i ]['image'] !== (int) $list[ $j ]['image']
					&& (string) ( $one[ $name ] ?? '' ) !== (string) ( $two[ $name ] ?? '' )
					&& self::compatible( $one, $two, $name ) ) {
					return true;
				}
			}
		}
		return false;
	}

	/**
	 * Whether two variations can have the same values of all attributes except one.
	 *
	 * @param array<string,string> $one    Values of the first variation.
	 * @param array<string,string> $two    Values of the second variation.
	 * @param string               $except Attribute left out.
	 * @return bool
	 */
	private static function compatible( array $one, array $two, string $except ): bool {
		foreach ( $one as $key => $value ) {
			$other = (string) ( $two[ $key ] ?? '' );
			if ( $key !== $except && '' !== (string) $value && '' !== $other && (string) $value !== $other ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * Swatch type of one attribute: product setting, then the type set on the global attribute (ADR-021),
	 * otherwise the global default.
	 *
	 * @param array<string,mixed> $settings    Global settings.
	 * @param array<string,mixed> $config      Product configuration.
	 * @param string              $key         Attribute key (as in WC_Product::get_attributes()).
	 * @param string              $shared_type Type set on the global attribute, '' when none (local attributes).
	 * @return string One of button, color, image.
	 */
	public static function attribute_type( array $settings, array $config, string $key, string $shared_type = '' ): string {
		$types = array( Schema::TYPE_BUTTON, Schema::TYPE_COLOR, Schema::TYPE_IMAGE );
		$attr  = self::attribute_config( $config, $key );
		$type  = $attr['type'] ?? Schema::TYPE_INHERIT;
		if ( is_string( $type ) && in_array( $type, $types, true ) ) {
			return $type;
		}
		if ( in_array( $shared_type, $types, true ) ) {
			return $shared_type;
		}
		$default = $settings['default_type'] ?? null;
		return is_string( $default ) && in_array( $default, $types, true ) ? $default : Schema::TYPE_BUTTON;
	}

	/**
	 * Whether nothing was chosen for an attribute, neither in the product nor on the global attribute.
	 *
	 * @param array<string,mixed> $config      Product configuration.
	 * @param string              $key         Attribute key.
	 * @param string              $shared_type Type set on the global attribute, empty when none.
	 * @return bool
	 */
	public static function inherits_type( array $config, string $key, string $shared_type = '' ): bool {
		$types = array( Schema::TYPE_BUTTON, Schema::TYPE_COLOR, Schema::TYPE_IMAGE );

		return ! in_array( self::attribute_config( $config, $key )['type'] ?? null, $types, true ) && ! in_array( $shared_type, $types, true );
	}

	/**
	 * The photo of each value of one attribute, taken from the photos of the variations.
	 *
	 * Strict is for showing photos without being asked: every value must have exactly one photo of its own, so
	 * that sizes sharing the photos of colors stay text buttons; a variation with "Any" value counts for every
	 * value, as it can be the one bought. Otherwise the first photo of a value is taken.
	 *
	 * @param list<array{value: string, image: int}> $variations Value of the attribute and own photo of each variation.
	 * @param string[]                               $values     Values offered in the form.
	 * @param bool                                   $strict     Whether the photos must tell the values apart.
	 * @return array<string,int> Value => attachment ID; empty when strict and the photos do not fit.
	 */
	public static function variation_photos( array $variations, array $values, bool $strict ): array {
		$found = array();
		$any   = array();
		foreach ( $variations as $variation ) {
			if ( '' !== $variation['value'] ) {
				$found[ $variation['value'] ][ $variation['image'] ] = true;
			} elseif ( $strict ) {
				$any[ $variation['image'] ] = true;
			}
		}
		$photos = array();
		foreach ( $values as $value ) {
			$ids = array_keys( ( $found[ $value ] ?? array() ) + $any );
			if ( $strict && ( 1 !== count( $ids ) || $ids[0] < 1 || in_array( $ids[0], $photos, true ) ) ) {
				return array();
			}
			$ids = array_values( array_filter( $ids ) );
			if ( array() !== $ids ) {
				$photos[ $value ] = $ids[0];
			}
		}

		return $photos;
	}

	/**
	 * Builds swatch items in the order of the given options.
	 *
	 * Each field (color, image) comes from the product override, then from the global attribute value
	 * (ADR-021), otherwise the item is a text button. The label comes only from the product or the option name.
	 *
	 * @param list<array{value: string, key: string, name: string}> $options  Options as rendered by WooCommerce.
	 * @param array<string,mixed>                                   $config   Product configuration.
	 * @param string                                                $attr_key Attribute key.
	 * @param string                                                $type     Attribute type (button, color, image).
	 * @param callable                                              $is_image Callback( int ): bool – attachment is an image.
	 * @param array<string,mixed>                                   $shared   Option key => swatch of the global attribute value.
	 * @return list<array{value: string, label: string, type: string, color: string, image: int}>
	 */
	public static function items( array $options, array $config, string $attr_key, string $type, callable $is_image, array $shared = array() ): array {
		$attr  = self::attribute_config( $config, $attr_key );
		$terms = is_array( $attr['terms'] ?? null ) ? $attr['terms'] : array();
		$items = array();
		foreach ( $options as $option ) {
			$override = $terms[ $option['key'] ] ?? array();
			$override = is_array( $override ) ? $override : array();
			$value    = $shared[ $option['key'] ] ?? array();
			$value    = is_array( $value ) ? $value : array();
			$label    = self::label( $override['label'] ?? null, $option['name'] );

			$item = array(
				'value' => $option['value'],
				'label' => $label,
				'type'  => Schema::TYPE_BUTTON,
				'color' => '',
				'image' => 0,
			);
			if ( Schema::TYPE_COLOR === $type ) {
				$color = self::color( $override['color'] ?? null ) ?? self::color( $value['color'] ?? null );
				if ( null !== $color ) {
					$item['type']  = Schema::TYPE_COLOR;
					$item['color'] = $color;
				}
			} elseif ( Schema::TYPE_IMAGE === $type ) {
				foreach ( array( $override['image'] ?? null, $value['image'] ?? null ) as $candidate ) {
					$id = self::positive_int( $candidate );
					if ( $id > 0 && call_user_func( $is_image, $id ) ) {
						$item['type']  = Schema::TYPE_IMAGE;
						$item['image'] = $id;
						break;
					}
				}
			}
			$items[] = $item;
		}
		return $items;
	}

	/**
	 * Valid-looking image IDs configured for one attribute (for cache priming; still checked per item).
	 *
	 * @param array<string,mixed> $config   Product configuration.
	 * @param string              $attr_key Attribute key.
	 * @param array<string,mixed> $shared   Option key => swatch of the global attribute value.
	 * @return list<int>
	 */
	public static function image_ids( array $config, string $attr_key, array $shared = array() ): array {
		$terms = self::attribute_config( $config, $attr_key )['terms'] ?? null;
		$terms = is_array( $terms ) ? array_slice( $terms, 0, Schema::MAX_TERMS ) : array();
		$ids   = array();
		foreach ( array_merge( array_values( $terms ), array_values( array_slice( $shared, 0, Schema::MAX_TERMS ) ) ) as $term ) {
			$id = is_array( $term ) ? self::positive_int( $term['image'] ?? null ) : 0;
			if ( $id > 0 ) {
				$ids[ $id ] = $id;
			}
		}
		return array_values( $ids );
	}

	/**
	 * Configuration of one attribute or an empty array.
	 *
	 * @param array<string,mixed> $config Product configuration.
	 * @param string              $key    Attribute key.
	 * @return array<string,mixed>
	 */
	private static function attribute_config( array $config, string $key ): array {
		$attributes = is_array( $config['attributes'] ?? null ) ? $config['attributes'] : array();
		$attr       = $attributes[ $key ] ?? array();
		return is_array( $attr ) ? $attr : array();
	}

	/**
	 * Override label when it is a valid short string, otherwise the WooCommerce name.
	 *
	 * @param mixed  $label    Stored label.
	 * @param string $fallback WooCommerce option name.
	 * @return string
	 */
	private static function label( $label, string $fallback ): string {
		if ( ! is_string( $label ) ) {
			return $fallback;
		}
		$label  = trim( $label );
		$length = function_exists( 'mb_strlen' ) ? mb_strlen( $label, 'UTF-8' ) : strlen( $label );
		return '' === $label || $length > Schema::MAX_LABEL_LENGTH ? $fallback : $label;
	}

	/**
	 * Normalized #hex from stored data or null.
	 *
	 * @param mixed $value Raw value.
	 * @return string|null
	 */
	private static function color( $value ): ?string {
		return is_string( $value ) ? Schema::normalize_hex( $value ) : null;
	}

	/**
	 * Strict positive integer from an int or a digit string, else 0.
	 *
	 * @param mixed $value Raw value.
	 * @return int
	 */
	private static function positive_int( $value ): int {
		if ( is_int( $value ) ) {
			return max( 0, $value );
		}
		if ( is_string( $value ) && ctype_digit( $value ) && strlen( $value ) <= 18 ) {
			return (int) $value;
		}
		return 0;
	}

	/**
	 * Boolean flag from stored data: bool or 0/1, anything else is null.
	 *
	 * @param mixed $value Raw value.
	 * @return bool|null
	 */
	private static function flag( $value ): ?bool {
		if ( is_bool( $value ) ) {
			return $value;
		}
		if ( in_array( $value, array( 0, 1, '0', '1' ), true ) ) {
			return (bool) (int) $value;
		}
		return null;
	}
}
