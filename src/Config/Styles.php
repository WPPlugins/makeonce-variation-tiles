<?php
/**
 * Swatch style presets as validated CSS tokens (pure logic, no WordPress calls).
 *
 * A preset is data only: a label and a fixed set of numeric or hex tokens. Nothing from the
 * database or from filters is ever output as free-form CSS; tokens are re-validated here and
 * printed as CSS custom properties built from integers and normalized hex colors.
 *
 * @package VariantStudio
 */

namespace MakeOnce\VariantStudio\Config;

defined( 'ABSPATH' ) || exit;

/**
 * Preset registry and token validation.
 */
final class Styles {

	public const DEFAULT_PRESET = 'minimal';
	public const MAX_PRESETS    = 20;

	/**
	 * Numeric tokens: name => array( min, max ) in pixels.
	 */
	private const RANGES = array(
		'size'         => array( 24, 80 ),
		'radius'       => array( 0, 40 ),
		'gap'          => array( 0, 24 ),
		'border_width' => array( 0, 4 ),
	);

	/**
	 * Color tokens (lowercase #rrggbb).
	 */
	private const COLORS = array( 'border_color', 'text_color', 'background', 'selected_color' );

	/**
	 * Built-in presets (labels are translated by the caller).
	 *
	 * @return array<string, array{label: string, tokens: array<string, int|string>}>
	 */
	public static function builtin(): array {
		return array(
			'minimal' => array(
				'label'  => 'Minimal',
				'tokens' => array(
					'size'           => 44,
					'radius'         => 6,
					'gap'            => 8,
					'border_width'   => 1,
					'border_color'   => '#c3c4c7',
					'text_color'     => '#1d2327',
					'background'     => '#ffffff',
					'selected_color' => '#1d2327',
				),
			),
			'modern'  => array(
				'label'  => 'Modern',
				'tokens' => array(
					'size'           => 48,
					'radius'         => 24,
					'gap'            => 10,
					'border_width'   => 2,
					'border_color'   => '#dcdcde',
					'text_color'     => '#1d2327',
					'background'     => '#f6f7f7',
					'selected_color' => '#2271b1',
				),
			),
		);
	}

	/**
	 * Validates a preset registry (e.g. after the variant_studio_styles filter). Invalid presets are dropped;
	 * the built-in default is always present so stored settings never point to nothing.
	 *
	 * @param mixed  $presets       Raw registry.
	 * @param string $default_label Translated label of the built-in default, used when the filter removed or broke it.
	 * @return array<string, array{label: string, tokens: array<string, int|string>}>
	 */
	public static function sanitize_registry( $presets, string $default_label = '' ): array {
		$builtin = self::builtin();
		if ( '' !== $default_label ) {
			$builtin[ self::DEFAULT_PRESET ]['label'] = $default_label;
		}
		$out = array();
		if ( is_array( $presets ) ) {
			foreach ( $presets as $id => $preset ) {
				$id = (string) $id;
				if ( ! self::is_valid_id( $id ) || Schema::STYLE_INHERIT === $id || ! is_array( $preset ) || ! is_string( $preset['label'] ?? null ) ) {
					continue;
				}
				$label = trim( $preset['label'] );
				if ( '' === $label || strlen( $label ) > 60 ) {
					continue;
				}
				$tokens = self::validate_tokens( $preset['tokens'] ?? null, $builtin[ self::DEFAULT_PRESET ]['tokens'] );
				if ( null === $tokens ) {
					continue;
				}
				$out[ $id ] = array(
					'label'  => $label,
					'tokens' => $tokens,
				);
			}
		}
		$default = $out[ self::DEFAULT_PRESET ] ?? $builtin[ self::DEFAULT_PRESET ];
		unset( $out[ self::DEFAULT_PRESET ] );
		return array( self::DEFAULT_PRESET => $default ) + array_slice( $out, 0, self::MAX_PRESETS - 1, true );
	}

	/**
	 * Validates tokens: unknown names, out-of-range numbers or invalid colors reject the whole set.
	 * Missing tokens are filled from the base set.
	 *
	 * @param mixed                     $tokens Raw tokens.
	 * @param array<string, int|string> $base   Complete valid token set used for missing names.
	 * @return array<string, int|string>|null
	 */
	public static function validate_tokens( $tokens, array $base ): ?array {
		if ( ! is_array( $tokens ) ) {
			return null;
		}
		$out = $base;
		foreach ( $tokens as $name => $raw ) {
			$name = (string) $name;
			if ( isset( self::RANGES[ $name ] ) ) {
				if ( is_int( $raw ) ) {
					$num = $raw;
				} elseif ( is_string( $raw ) && preg_match( '/^\d{1,3}$/D', $raw ) ) {
					$num = (int) $raw;
				} else {
					return null;
				}
				if ( $num < self::RANGES[ $name ][0] || $num > self::RANGES[ $name ][1] ) {
					return null;
				}
				$out[ $name ] = $num;
			} elseif ( in_array( $name, self::COLORS, true ) ) {
				$hex = is_string( $raw ) ? Schema::normalize_hex( $raw ) : null;
				if ( null === $hex ) {
					return null;
				}
				$out[ $name ] = $hex;
			} else {
				return null;
			}
		}
		return $out;
	}

	/**
	 * Preset ID format.
	 *
	 * @param string $id Preset ID.
	 * @return bool
	 */
	public static function is_valid_id( string $id ): bool {
		return 1 === preg_match( '/^[a-z0-9_-]{1,40}$/D', $id );
	}

	/**
	 * Effective preset ID: product choice, then global choice, then the default; unknown IDs fall back.
	 *
	 * @param array<string,mixed>  $settings Global settings.
	 * @param array<string,mixed>  $config   Product configuration.
	 * @param array<string, mixed> $registry Validated registry.
	 * @return string
	 */
	public static function resolve( array $settings, array $config, array $registry ): string {
		$product = $config['style'] ?? Schema::STYLE_INHERIT;
		if ( is_string( $product ) && Schema::STYLE_INHERIT !== $product && isset( $registry[ $product ] ) ) {
			return $product;
		}
		$global = $settings['style'] ?? '';
		if ( is_string( $global ) && isset( $registry[ $global ] ) ) {
			return $global;
		}
		return self::DEFAULT_PRESET;
	}

	/**
	 * Inline CSS custom properties for validated tokens, with an optional accent color override.
	 * Output contains only integers with "px" and normalized hex colors.
	 *
	 * @param array<string, int|string> $tokens Validated tokens.
	 * @param string                    $accent Optional accent (#rrggbb) or empty string.
	 * @return string
	 */
	public static function css_vars( array $tokens, string $accent = '' ): string {
		$base = self::builtin()[ self::DEFAULT_PRESET ]['tokens'];
		$safe = self::validate_tokens( $tokens, $base ) ?? $base;
		if ( '' !== $accent ) {
			$hex = Schema::normalize_hex( $accent );
			if ( null !== $hex ) {
				$safe['selected_color'] = $hex;
			}
		}
		$css = array();
		foreach ( $safe as $name => $value ) {
			$var   = '--variant-studio-' . str_replace( '_', '-', $name );
			$css[] = $var . ':' . ( isset( self::RANGES[ $name ] ) ? (int) $value . 'px' : $value );
		}
		return implode( ';', $css );
	}
}
