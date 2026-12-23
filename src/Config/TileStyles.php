<?php
/**
 * Style registry of the quantity tile (pure logic, no WordPress calls). ADR-022, ADR-023.
 *
 * A tile style is a name only: the look comes from the plugin stylesheet, selected by a CSS class
 * built from the validated style ID. The only value printed into inline CSS is the accent color,
 * normalized to #rrggbb. Nothing from the database or from filters is output as free-form CSS.
 *
 * @package VariantStudio
 */

namespace MakeOnce\VariantStudio\Config;

defined( 'ABSPATH' ) || exit;

/**
 * Tile style registry, resolution and safe CSS output.
 */
final class TileStyles {

	public const DEFAULT_PRESET = 'minimal';
	public const MAX_PRESETS    = 20;
	public const MAX_LABEL      = 60;

	/**
	 * Accent used when the global accent setting is empty (frame color of the accepted mockup).
	 */
	public const DEFAULT_ACCENT = '#c8a98a';

	/**
	 * CSS class prefix; the style ID is appended.
	 */
	public const CLASS_PREFIX = 'variant-studio-tile--';

	/**
	 * Built-in styles (labels are translated by the caller).
	 *
	 * @return array<string, array{label: string}>
	 */
	public static function builtin(): array {
		return array(
			'minimal' => array( 'label' => 'Minimal' ),
			'modern'  => array( 'label' => 'Modern' ),
			'classic' => array( 'label' => 'Classic' ),
		);
	}

	/**
	 * Validates a registry (e.g. after the variant_studio_tile_styles filter). Invalid entries are dropped,
	 * only the label is kept, and the default style is always present and first, so stored settings never
	 * point to nothing.
	 *
	 * @param mixed  $presets       Raw registry: id => array( 'label' => string ).
	 * @param string $default_label Translated label of the default style, used when the filter removed or broke it.
	 * @return array<string, array{label: string}>
	 */
	public static function sanitize_registry( $presets, string $default_label = '' ): array {
		$default = self::builtin()[ self::DEFAULT_PRESET ];
		if ( '' !== $default_label ) {
			$default['label'] = $default_label;
		}
		$out = array();
		if ( is_array( $presets ) ) {
			foreach ( $presets as $id => $preset ) {
				$id = (string) $id;
				if ( self::DEFAULT_PRESET !== $id && count( $out ) - ( isset( $out[ self::DEFAULT_PRESET ] ) ? 1 : 0 ) >= self::MAX_PRESETS - 1 ) {
					continue; // Full: only the default style is still looked for (Codex 06E-06).
				}
				if ( ! Styles::is_valid_id( $id ) || Schema::STYLE_INHERIT === $id || ! is_array( $preset ) || ! is_string( $preset['label'] ?? null ) ) {
					continue;
				}
				$label = trim( $preset['label'] );
				if ( '' === $label || self::length( $label ) > self::MAX_LABEL ) {
					continue;
				}
				$out[ $id ] = array( 'label' => $label );
			}
		}
		$first = $out[ self::DEFAULT_PRESET ] ?? $default;
		unset( $out[ self::DEFAULT_PRESET ] );
		return array( self::DEFAULT_PRESET => $first ) + array_slice( $out, 0, self::MAX_PRESETS - 1, true );
	}

	/**
	 * Effective tile style ID: product choice, then global choice, then the default; unknown IDs fall back.
	 *
	 * @param array<string,mixed>  $settings Global settings.
	 * @param array<string,mixed>  $config   Product configuration.
	 * @param array<string, mixed> $registry Validated registry.
	 * @return string
	 */
	public static function resolve( array $settings, array $config, array $registry ): string {
		$product = $config['tile_style'] ?? Schema::STYLE_INHERIT;
		if ( is_string( $product ) && Schema::STYLE_INHERIT !== $product && isset( $registry[ $product ] ) ) {
			return $product;
		}
		$global = $settings['tile_style'] ?? '';
		if ( is_string( $global ) && isset( $registry[ $global ] ) ) {
			return $global;
		}
		return self::DEFAULT_PRESET;
	}

	/**
	 * CSS class of a style; the default class for an invalid ID.
	 *
	 * @param string $id Style ID.
	 * @return string
	 */
	public static function css_class( string $id ): string {
		return self::CLASS_PREFIX . ( Styles::is_valid_id( $id ) ? $id : self::DEFAULT_PRESET );
	}

	/**
	 * Inline CSS custom property with the accent color. Output contains only a normalized hex color.
	 *
	 * @param string $accent Accent from settings (#rgb/#rrggbb) or empty string for the default.
	 * @return string
	 */
	public static function css_vars( string $accent ): string {
		return '--variant-studio-accent:' . self::accent( $accent );
	}

	/**
	 * Normalized accent color; the default for an empty or invalid value.
	 *
	 * @param string $accent Raw accent.
	 * @return string
	 */
	public static function accent( string $accent ): string {
		return Schema::normalize_hex( trim( $accent ) ) ?? self::DEFAULT_ACCENT;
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
}
