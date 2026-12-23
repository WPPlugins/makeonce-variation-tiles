<?php
/**
 * Static style preview and admin assets for the Variation Tiles screens.
 *
 * @package VariantStudio
 */

namespace MakeOnce\VariantStudio\Admin;

use MakeOnce\VariantStudio\Config\Store;
use MakeOnce\VariantStudio\Config\Styles;
use MakeOnce\VariantStudio\Frontend\Swatches;

defined( 'ABSPATH' ) || exit;

/**
 * Preview markup has no form fields: it only shows saved or selected tokens and is never submitted.
 */
final class StylePreview {

	public const HANDLE = 'variant-studio-admin';

	/**
	 * Registers admin hooks.
	 *
	 * @return void
	 */
	public static function register(): void {
		add_action( 'admin_enqueue_scripts', array( self::class, 'enqueue' ) );
	}

	/**
	 * Loads assets only on the product edit screen and on WooCommerce > Variation Tiles.
	 *
	 * @param mixed $hook_suffix Current admin page.
	 * @return void
	 */
	public static function enqueue( $hook_suffix ): void {
		$screen     = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		$is_product = $screen && 'product' === $screen->id;
		$is_page    = is_string( $hook_suffix ) && 'woocommerce_page_variant-studio' === $hook_suffix;
		if ( ! $is_product && ! $is_page ) {
			return;
		}
		wp_enqueue_style( Swatches::HANDLE, plugins_url( 'assets/css/swatches.css', VARIANT_STUDIO_FILE ), array(), VARIANT_STUDIO_VERSION );
		wp_enqueue_style( self::HANDLE, plugins_url( 'assets/css/admin.css', VARIANT_STUDIO_FILE ), array( Swatches::HANDLE ), VARIANT_STUDIO_VERSION );
		$deps = array();
		if ( $is_product && current_user_can( 'upload_files' ) ) {
			wp_enqueue_media();
			$deps[] = 'media-editor';
		}
		wp_enqueue_script( self::HANDLE, plugins_url( 'assets/js/admin.js', VARIANT_STUDIO_FILE ), $deps, VARIANT_STUDIO_VERSION, array( 'in_footer' => true ) );
		wp_localize_script(
			self::HANDLE,
			'variantStudioAdmin',
			array(
				'mediaTitle'  => __( 'Choose swatch image', 'makeonce-variation-tiles' ),
				'mediaButton' => __( 'Use this image', 'makeonce-variation-tiles' ),
			)
		);
	}

	/**
	 * Renders one static preview per preset; the script shows the one matching the select.
	 *
	 * @param string $select_id ID of the style select the preview follows.
	 * @param string $current   Preset in effect now (shown without JavaScript).
	 * @param string $inherit   Preset used when the select is set to "inherit".
	 * @param string $accent    Saved accent color or empty string.
	 * @return void
	 */
	public static function render( string $select_id, string $current, string $inherit, string $accent ): void {
		echo '<div class="variant-studio-style-previews" data-variant-studio-previews="' . esc_attr( $select_id ) . '" data-variant-studio-inherit="' . esc_attr( $inherit ) . '" aria-hidden="true">';
		foreach ( Store::styles() as $id => $preset ) {
			$id = (string) $id;
			printf(
				'<div class="variant-studio-swatches variant-studio-style--%1$s" style="%2$s" data-variant-studio-preview="%3$s" data-variant-studio-base="%4$s"%5$s>',
				esc_attr( sanitize_html_class( $id ) ),
				esc_attr( Styles::css_vars( $preset['tokens'], $accent ) ),
				esc_attr( $id ),
				esc_attr( (string) $preset['tokens']['selected_color'] ),
				$id === $current ? '' : ' hidden'
			);
			echo '<span class="variant-studio-swatch variant-studio-swatch--button is-selected"><span class="variant-studio-swatch__label">S</span></span>';
			echo '<span class="variant-studio-swatch variant-studio-swatch--button"><span class="variant-studio-swatch__label">M</span></span>';
			echo '<span class="variant-studio-swatch variant-studio-swatch--button is-unavailable"><span class="variant-studio-swatch__label">L</span></span>';
			echo '<span class="variant-studio-swatch variant-studio-swatch--color"><span class="variant-studio-swatch__color variant-studio-sample-navy"></span><span class="variant-studio-swatch__label">' . esc_html__( 'Navy', 'makeonce-variation-tiles' ) . '</span></span>';
			echo '</div>';
		}
		echo '<p class="description">' . esc_html__( 'Preview only. Changes are applied after saving.', 'makeonce-variation-tiles' ) . '</p>';
		echo '</div>';
	}
}
