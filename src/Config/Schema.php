<?php
/**
 * Versioned configuration schema with server-side validation (pure logic, no WordPress calls).
 *
 * @package VariantStudio
 */

namespace MakeOnce\VariantStudio\Config;

defined( 'ABSPATH' ) || exit;

/**
 * Validates global settings and per-product configuration.
 *
 * Validation is all-or-nothing: when any error is found the caller must keep the last valid value.
 */
final class Schema {

	public const VERSION = 1;

	public const MODE_INHERIT  = 'inherit';
	public const MODE_ENABLED  = 'enabled';
	public const MODE_DISABLED = 'disabled';

	public const TYPE_INHERIT = 'inherit';
	public const TYPE_BUTTON  = 'button';
	public const TYPE_COLOR   = 'color';
	public const TYPE_IMAGE   = 'image';

	public const COEXIST_DEFER          = 'defer';
	public const COEXIST_VARIANT_STUDIO = 'variant_studio';

	public const STYLE_INHERIT = 'inherit';

	/**
	 * Display of a variable product while Variation Tiles is on (ADR-022, ADR-023). Native WooCommerce
	 * stays the existing switch: global "enabled" off or product mode "disabled".
	 */
	public const DISPLAY_INHERIT  = 'inherit';
	public const DISPLAY_TILE     = 'tile';
	public const DISPLAY_SWATCHES = 'swatches';

	/**
	 * Add to cart button of the tile: theme button classes, or the theme button in the accent color.
	 */
	public const BUTTON_THEME  = 'theme';
	public const BUTTON_ACCENT = 'accent';

	/**
	 * Products with more variations show swatches instead of the tile (ADR-022 p. 11, E11).
	 */
	public const MAX_TILE_VARIATIONS = 100;

	public const MAX_LABEL_LENGTH = 60;
	public const MAX_ATTRIBUTES   = 30;
	public const MAX_TERMS        = 200;

	/**
	 * Upper bound of the global attribute type map (ADR-021).
	 */
	public const MAX_ATTRIBUTE_TYPES = 500;

	/**
	 * Sanitizes a plain text value (sanitize_text_field in WordPress).
	 *
	 * @var callable(string):string
	 */
	private $text_sanitizer;

	/**
	 * Tells whether an attachment ID is an existing image.
	 *
	 * @var callable(int):bool
	 */
	private $is_image;

	/**
	 * Registered style preset IDs.
	 *
	 * @var list<string>
	 */
	private array $style_ids;

	/**
	 * Registered tile style IDs.
	 *
	 * @var list<string>
	 */
	private array $tile_style_ids;

	/**
	 * Constructor.
	 *
	 * @param callable(string):string $text_sanitizer Plain text sanitizer.
	 * @param callable(int):bool      $is_image       Image attachment check.
	 * @param string[]                $style_ids      Registered style preset IDs.
	 * @param string[]|null           $tile_style_ids Registered tile style IDs; null = built-in tile styles.
	 */
	public function __construct( callable $text_sanitizer, callable $is_image, array $style_ids = array( Styles::DEFAULT_PRESET ), ?array $tile_style_ids = null ) {
		$this->text_sanitizer = $text_sanitizer;
		$this->is_image       = $is_image;
		$this->style_ids      = array_values( array_map( 'strval', $style_ids ) );
		$this->tile_style_ids = array_values( array_map( 'strval', $tile_style_ids ?? array_keys( TileStyles::builtin() ) ) );
	}

	/**
	 * Default global settings.
	 *
	 * @return array<string,mixed>
	 */
	public static function default_settings(): array {
		return array(
			'version'      => self::VERSION,
			'enabled'      => true,
			'default_type' => self::TYPE_BUTTON,
			'coexistence'  => self::COEXIST_DEFER,
			'style'        => Styles::DEFAULT_PRESET,
			'accent'       => '',
			'delete_data'  => false,
			'display'      => self::DISPLAY_TILE,
			'tile_style'   => TileStyles::DEFAULT_PRESET,
			'button'       => self::BUTTON_THEME,
		);
	}

	/**
	 * Default product configuration.
	 *
	 * @return array<string,mixed>
	 */
	public static function default_product(): array {
		return array(
			'version'    => self::VERSION,
			'mode'       => self::MODE_INHERIT,
			'style'      => self::STYLE_INHERIT,
			'attributes' => array(),
			'display'    => self::DISPLAY_INHERIT,
			'tile_style' => self::STYLE_INHERIT,
		);
	}

	/**
	 * Validates raw global settings input.
	 *
	 * @param mixed $input Raw input (already unslashed).
	 * @return array{value: array<string,mixed>, errors: list<array{code: string, field: string}>}
	 */
	public function validate_settings( $input ): array {
		$errors = array();
		$value  = self::default_settings();

		if ( ! is_array( $input ) ) {
			return array(
				'value'  => $value,
				'errors' => array( self::error( 'invalid_structure', '' ) ),
			);
		}

		foreach ( array_keys( $input ) as $key ) {
			if ( ! in_array( $key, array( 'version', 'enabled', 'default_type', 'coexistence', 'style', 'accent', 'delete_data', 'display', 'tile_style', 'button' ), true ) ) {
				$errors[] = self::error( 'unknown_field', (string) $key );
			}
		}

		$value['enabled']     = isset( $input['enabled'] ) && in_array( $input['enabled'], array( '1', 1, true, 'yes' ), true );
		$value['delete_data'] = isset( $input['delete_data'] ) && in_array( $input['delete_data'], array( '1', 1, true, 'yes' ), true );

		$type = $input['default_type'] ?? self::TYPE_BUTTON;
		if ( ! is_string( $type ) || ! in_array( $type, array( self::TYPE_BUTTON, self::TYPE_COLOR, self::TYPE_IMAGE ), true ) ) {
			$errors[] = self::error( 'invalid_type', 'default_type' );
		} else {
			$value['default_type'] = $type;
		}

		$coexist = $input['coexistence'] ?? self::COEXIST_DEFER;
		if ( ! is_string( $coexist ) || ! in_array( $coexist, array( self::COEXIST_DEFER, self::COEXIST_VARIANT_STUDIO ), true ) ) {
			$errors[] = self::error( 'invalid_choice', 'coexistence' );
		} else {
			$value['coexistence'] = $coexist;
		}

		$style = $input['style'] ?? Styles::DEFAULT_PRESET;
		if ( ! is_string( $style ) || ! in_array( $style, $this->style_ids, true ) ) {
			$errors[] = self::error( 'invalid_choice', 'style' );
		} else {
			$value['style'] = $style;
		}

		$accent = $input['accent'] ?? '';
		$accent = is_string( $accent ) ? trim( $accent ) : null;
		if ( '' !== $accent ) {
			$hex = null === $accent ? null : self::normalize_hex( $accent );
			if ( null === $hex ) {
				$errors[] = self::error( 'invalid_color', 'accent' );
			} else {
				$value['accent'] = $hex;
			}
		}

		$display = $input['display'] ?? self::DISPLAY_TILE;
		if ( ! is_string( $display ) || ! in_array( $display, array( self::DISPLAY_TILE, self::DISPLAY_SWATCHES ), true ) ) {
			$errors[] = self::error( 'invalid_choice', 'display' );
		} else {
			$value['display'] = $display;
		}

		$tile_style = $input['tile_style'] ?? TileStyles::DEFAULT_PRESET;
		if ( ! is_string( $tile_style ) || ! in_array( $tile_style, $this->tile_style_ids, true ) ) {
			$errors[] = self::error( 'invalid_choice', 'tile_style' );
		} else {
			$value['tile_style'] = $tile_style;
		}

		$button = $input['button'] ?? self::BUTTON_THEME;
		if ( ! is_string( $button ) || ! in_array( $button, array( self::BUTTON_THEME, self::BUTTON_ACCENT ), true ) ) {
			$errors[] = self::error( 'invalid_choice', 'button' );
		} else {
			$value['button'] = $button;
		}

		return array(
			'value'  => $value,
			'errors' => $errors,
		);
	}

	/**
	 * Validates raw product configuration against the attributes the product really has.
	 *
	 * @param mixed                       $input   Raw input (already unslashed).
	 * Entries for attributes or values the product no longer has (stale form after "Save attributes", ADR-019) are
	 * skipped and counted, never stored; every other error still rejects the whole configuration.
	 *
	 * @param array<string,array<string>> $allowed Allowed attribute keys mapped to allowed term keys.
	 * @return array{value: array<string,mixed>, errors: list<array{code: string, field: string}>, skipped: int}
	 */
	public function validate_product( $input, array $allowed ): array {
		$errors  = array();
		$skipped = 0;
		$value   = self::default_product();

		if ( ! is_array( $input ) ) {
			return array(
				'value'   => $value,
				'errors'  => array( self::error( 'invalid_structure', '' ) ),
				'skipped' => 0,
			);
		}

		foreach ( array_keys( $input ) as $key ) {
			if ( ! in_array( $key, array( 'mode', 'style', 'attributes', 'display', 'tile_style' ), true ) ) {
				$errors[] = self::error( 'unknown_field', (string) $key );
			}
		}

		$mode = $input['mode'] ?? self::MODE_INHERIT;
		if ( ! is_string( $mode ) || ! in_array( $mode, array( self::MODE_INHERIT, self::MODE_ENABLED, self::MODE_DISABLED ), true ) ) {
			$errors[] = self::error( 'invalid_choice', 'mode' );
		} else {
			$value['mode'] = $mode;
		}

		$style = $input['style'] ?? self::STYLE_INHERIT;
		if ( ! is_string( $style ) || ( self::STYLE_INHERIT !== $style && ! in_array( $style, $this->style_ids, true ) ) ) {
			$errors[] = self::error( 'invalid_choice', 'style' );
		} else {
			$value['style'] = $style;
		}

		$display = $input['display'] ?? self::DISPLAY_INHERIT;
		if ( ! is_string( $display ) || ! in_array( $display, self::product_displays(), true ) ) {
			$errors[] = self::error( 'invalid_choice', 'display' );
		} else {
			$value['display'] = $display;
		}

		$tile_style = $input['tile_style'] ?? self::STYLE_INHERIT;
		if ( ! is_string( $tile_style ) || ( self::STYLE_INHERIT !== $tile_style && ! in_array( $tile_style, $this->tile_style_ids, true ) ) ) {
			$errors[] = self::error( 'invalid_choice', 'tile_style' );
		} else {
			$value['tile_style'] = $tile_style;
		}

		$attributes = $input['attributes'] ?? array();
		if ( ! is_array( $attributes ) ) {
			$errors[]   = self::error( 'invalid_structure', 'attributes' );
			$attributes = array();
		} elseif ( count( $attributes ) > max( self::MAX_ATTRIBUTES, count( $allowed ) ) + self::MAX_ATTRIBUTES ) {
			// The bound follows the product's real attributes, so a large product can still be saved; the extra
			// MAX_ATTRIBUTES leaves room for stale entries that are skipped (ADR-019) while keeping a hard limit.
			$errors[]   = self::error( 'too_many', 'attributes' );
			$attributes = array();
		}

		foreach ( $attributes as $attr_key => $attr ) {
			$attr_key = (string) $attr_key;
			if ( ! array_key_exists( $attr_key, $allowed ) ) {
				++$skipped; // Attribute removed from the product: drop its entry instead of rejecting everything.
				continue;
			}
			$result   = $this->validate_attribute( $attr, $allowed[ $attr_key ], $attr_key );
			$errors   = array_merge( $errors, $result['errors'] );
			$skipped += $result['skipped'];
			if ( null !== $result['value'] ) {
				$value['attributes'][ $attr_key ] = $result['value'];
			}
		}

		return array(
			'value'   => $value,
			'errors'  => $errors,
			'skipped' => $skipped,
		);
	}

	/**
	 * Validates one attribute block. Returns null value when nothing differs from the defaults.
	 *
	 * @param mixed         $attr      Raw attribute input.
	 * @param array<string> $terms     Allowed term keys.
	 * @param string        $attr_key  Attribute key (for error context).
	 * @return array{value: array<string,mixed>|null, errors: list<array{code: string, field: string}>, skipped: int}
	 */
	private function validate_attribute( $attr, array $terms, string $attr_key ): array {
		$errors  = array();
		$skipped = 0;
		if ( ! is_array( $attr ) ) {
			return array(
				'value'   => null,
				'errors'  => array( self::error( 'invalid_structure', $attr_key ) ),
				'skipped' => 0,
			);
		}

		foreach ( array_keys( $attr ) as $key ) {
			if ( ! in_array( $key, array( 'type', 'terms' ), true ) ) {
				$errors[] = self::error( 'unknown_field', $attr_key . '.' . $key );
			}
		}

		$type = $attr['type'] ?? self::TYPE_INHERIT;
		if ( ! is_string( $type ) || ! in_array( $type, array( self::TYPE_INHERIT, self::TYPE_BUTTON, self::TYPE_COLOR, self::TYPE_IMAGE ), true ) ) {
			$errors[] = self::error( 'invalid_type', $attr_key );
			$type     = self::TYPE_INHERIT;
		}

		$raw_terms = $attr['terms'] ?? array();
		$out_terms = array();
		if ( ! is_array( $raw_terms ) || count( $raw_terms ) > max( self::MAX_TERMS, count( $terms ) ) + self::MAX_TERMS ) { // Room for skipped stale values (ADR-019).
			$errors[]  = self::error( 'invalid_structure', $attr_key . '.terms' );
			$raw_terms = array();
		}

		foreach ( $raw_terms as $term_key => $term ) {
			$term_key = (string) $term_key;
			$field    = $attr_key . '.' . $term_key;
			if ( ! in_array( $term_key, $terms, true ) ) {
				++$skipped; // Value removed or renamed: drop its entry instead of rejecting everything.
				continue;
			}
			$result = $this->validate_term( $term, $field );
			$errors = array_merge( $errors, $result['errors'] );
			if ( array() !== $result['value'] ) {
				$out_terms[ $term_key ] = $result['value'];
			}
		}

		if ( self::TYPE_INHERIT === $type && array() === $out_terms ) {
			return array(
				'value'   => null,
				'errors'  => $errors,
				'skipped' => $skipped,
			);
		}

		return array(
			'value'   => array(
				'type'  => $type,
				'terms' => $out_terms,
			),
			'errors'  => $errors,
			'skipped' => $skipped,
		);
	}

	/**
	 * Validates one term override (label, color, image). Empty fields are dropped.
	 *
	 * @param mixed  $term  Raw term input.
	 * @param string $field Field path for errors.
	 * @return array{value: array<string,mixed>, errors: list<array{code: string, field: string}>}
	 */
	private function validate_term( $term, string $field ): array {
		$errors = array();
		$value  = array();
		if ( ! is_array( $term ) ) {
			return array(
				'value'  => array(),
				'errors' => array( self::error( 'invalid_structure', $field ) ),
			);
		}

		foreach ( $term as $key => $raw ) {
			if ( ! in_array( $key, array( 'label', 'color', 'image' ), true ) ) {
				$errors[] = self::error( 'unknown_field', $field . '.' . $key );
				continue;
			}
			if ( ! is_scalar( $raw ) ) {
				$errors[] = self::error( 'invalid_structure', $field . '.' . $key );
				continue;
			}
			$raw = trim( (string) $raw );
			if ( '' === $raw ) {
				continue;
			}

			if ( 'label' === $key ) {
				$label = trim( (string) call_user_func( $this->text_sanitizer, $raw ) );
				if ( self::length( $label ) > self::MAX_LABEL_LENGTH ) {
					$errors[] = self::error( 'too_long', $field . '.label' );
				} elseif ( '' !== $label ) {
					$value['label'] = $label;
				}
			} elseif ( 'color' === $key ) {
				$color = self::normalize_hex( $raw );
				if ( null === $color ) {
					$errors[] = self::error( 'invalid_color', $field . '.color' );
				} else {
					$value['color'] = $color;
				}
			} else {
				$id = ctype_digit( $raw ) && strlen( $raw ) <= 18 ? (int) $raw : 0;
				if ( $id <= 0 || ! call_user_func( $this->is_image, $id ) ) {
					$errors[] = self::error( 'invalid_image', $field . '.image' );
				} else {
					$value['image'] = $id;
				}
			}
		}

		return array(
			'value'  => $value,
			'errors' => $errors,
		);
	}

	/**
	 * Validates the swatch fields of a global attribute value (color, image; no label, ADR-021).
	 * Same rules as a product override (validate_term). Empty fields are dropped; an empty value means "not set".
	 *
	 * @param mixed $input Raw input (already unslashed): array( 'color' => string, 'image' => string ).
	 * @return array{value: array<string,mixed>, errors: list<array{code: string, field: string}>}
	 */
	public function validate_term_swatch( $input ): array {
		if ( ! is_array( $input ) ) {
			return array(
				'value'  => array(),
				'errors' => array( self::error( 'invalid_structure', '' ) ),
			);
		}
		$errors = array();
		foreach ( array_keys( $input ) as $key ) {
			if ( ! in_array( $key, array( 'color', 'image' ), true ) ) {
				$errors[] = self::error( 'unknown_field', (string) $key );
				unset( $input[ $key ] );
			}
		}
		$result = $this->validate_term( $input, '' );
		foreach ( $result['errors'] as $error ) {
			$errors[] = self::error( $error['code'], ltrim( $error['field'], '.' ) );
		}
		return array(
			'value'  => $result['value'],
			'errors' => $errors,
		);
	}

	/**
	 * Swatch type chosen for a global attribute: inherit (= no entry), button, color or image; null when invalid.
	 *
	 * @param mixed $input Raw input.
	 * @return string|null
	 */
	public static function validate_attribute_type( $input ): ?string {
		$types = array( self::TYPE_INHERIT, self::TYPE_BUTTON, self::TYPE_COLOR, self::TYPE_IMAGE );
		return is_string( $input ) && in_array( $input, $types, true ) ? $input : null;
	}

	/**
	 * Normalizes the stored map of global attribute types (attribute ID => button|color|image).
	 * Invalid entries are ignored; the map is bounded.
	 *
	 * @param mixed $stored Stored option value.
	 * @return array<int,string>
	 */
	public static function load_attribute_types( $stored ): array {
		if ( ! is_array( $stored ) ) {
			return array();
		}
		$out = array();
		foreach ( array_slice( $stored, 0, self::MAX_ATTRIBUTE_TYPES, true ) as $id => $type ) {
			if ( is_int( $id ) && $id > 0 && in_array( $type, array( self::TYPE_BUTTON, self::TYPE_COLOR, self::TYPE_IMAGE ), true ) ) {
				$out[ $id ] = $type;
			}
		}
		return $out;
	}

	/**
	 * Normalizes stored swatch data of a global attribute value (re-validated at render, F06).
	 * The image ID is only shape-checked here; the caller checks that it is still an image.
	 *
	 * @param mixed $stored Stored term meta value.
	 * @return array{color?: string, image?: int}
	 */
	public static function load_term_swatch( $stored ): array {
		if ( ! is_array( $stored ) ) {
			return array();
		}
		$out = array();
		if ( is_string( $stored['color'] ?? null ) ) {
			$color = self::normalize_hex( $stored['color'] );
			if ( null !== $color ) {
				$out['color'] = $color;
			}
		}
		$image = $stored['image'] ?? null;
		if ( is_int( $image ) && $image > 0 ) {
			$out['image'] = $image;
		} elseif ( is_string( $image ) && ctype_digit( $image ) && strlen( $image ) <= 18 && (int) $image > 0 ) {
			$out['image'] = (int) $image;
		}
		return $out;
	}

	/**
	 * Normalizes #rgb or #rrggbb to lowercase #rrggbb; null when invalid.
	 *
	 * @param string $color Raw color.
	 * @return string|null
	 */
	public static function normalize_hex( string $color ): ?string {
		if ( ! preg_match( '/^#([0-9a-fA-F]{3}|[0-9a-fA-F]{6})$/D', $color, $m ) ) {
			return null;
		}
		$hex = strtolower( $m[1] );
		if ( 3 === strlen( $hex ) ) {
			$hex = $hex[0] . $hex[0] . $hex[1] . $hex[1] . $hex[2] . $hex[2];
		}
		return '#' . $hex;
	}

	/**
	 * Normalizes stored data (possibly from an older or corrupted version) into the current shape.
	 * Invalid stored data falls back to the defaults instead of breaking the admin screen.
	 *
	 * @param mixed $stored Stored value.
	 * @return array<string,mixed>
	 */
	public static function load_product( $stored ): array {
		$defaults = self::default_product();
		if ( ! is_array( $stored ) || ( $stored['version'] ?? null ) !== self::VERSION ) {
			return $defaults;
		}
		$mode       = $stored['mode'] ?? '';
		$style      = $stored['style'] ?? '';
		$display    = $stored['display'] ?? '';
		$tile_style = $stored['tile_style'] ?? '';
		return array(
			'version'    => self::VERSION,
			'mode'       => in_array( $mode, array( self::MODE_INHERIT, self::MODE_ENABLED, self::MODE_DISABLED ), true ) ? $mode : self::MODE_INHERIT,
			'style'      => is_string( $style ) && Styles::is_valid_id( $style ) ? $style : self::STYLE_INHERIT,
			'attributes' => is_array( $stored['attributes'] ?? null ) ? $stored['attributes'] : array(),
			'display'    => in_array( $display, self::product_displays(), true ) ? $display : self::DISPLAY_INHERIT,
			'tile_style' => is_string( $tile_style ) && Styles::is_valid_id( $tile_style ) ? $tile_style : self::STYLE_INHERIT,
		);
	}

	/**
	 * Display choices of a product.
	 *
	 * @return list<string>
	 */
	public static function product_displays(): array {
		return array( self::DISPLAY_INHERIT, self::DISPLAY_TILE, self::DISPLAY_SWATCHES );
	}

	/**
	 * Merges stored global settings with the defaults.
	 *
	 * @param mixed $stored Stored value.
	 * @return array<string,mixed>
	 */
	public static function load_settings( $stored ): array {
		$defaults = self::default_settings();
		if ( ! is_array( $stored ) || ( $stored['version'] ?? null ) !== self::VERSION ) {
			return $defaults;
		}
		$value = array_merge( $defaults, array_intersect_key( $stored, $defaults ) );
		foreach ( array( 'enabled', 'delete_data' ) as $flag ) {
			if ( ! is_bool( $value[ $flag ] ) ) {
				$value[ $flag ] = $defaults[ $flag ]; // Malformed stored flag: admin screen and storefront use the same default.
			}
		}
		foreach ( $defaults as $key => $default ) {
			if ( is_string( $default ) && ! is_string( $value[ $key ] ) ) {
				$value[ $key ] = $default; // Malformed stored text field (e.g. an array) must never reach array keys or output.
			}
		}
		$choices = array(
			'display' => array( self::DISPLAY_TILE, self::DISPLAY_SWATCHES ),
			'button'  => array( self::BUTTON_THEME, self::BUTTON_ACCENT ),
		);
		foreach ( $choices as $key => $allowed ) {
			if ( ! in_array( $value[ $key ], $allowed, true ) ) {
				$value[ $key ] = $defaults[ $key ]; // Unknown stored choice: same default on the admin screen and the storefront.
			}
		}
		if ( ! Styles::is_valid_id( $value['tile_style'] ) ) {
			$value['tile_style'] = $defaults['tile_style']; // Registry membership is checked at render (TileStyles::resolve()).
		}
		return $value;
	}

	/**
	 * Whether stored settings ask to delete plugin data on uninstall. Only an exact boolean true counts.
	 *
	 * @param mixed $stored Stored option value.
	 * @return bool
	 */
	public static function wants_data_deleted( $stored ): bool {
		return is_array( $stored ) && ( $stored['version'] ?? null ) === self::VERSION && true === ( $stored['delete_data'] ?? null );
	}

	/**
	 * Character length (multibyte aware when mbstring is available).
	 *
	 * @param string $text Text.
	 * @return int
	 */
	private static function length( string $text ): int {
		return function_exists( 'mb_strlen' ) ? mb_strlen( $text, 'UTF-8' ) : strlen( $text );
	}

	/**
	 * Builds an error entry.
	 *
	 * @param string $code  Error code.
	 * @param string $field Field path.
	 * @return array{code: string, field: string}
	 */
	private static function error( string $code, string $field ): array {
		return array(
			'code'  => $code,
			'field' => $field,
		);
	}
}
