<?php
/**
 * Static, non-functional preview of the paid add-on (PLAN 2.1): plain HTML and a link, no form fields at all.
 *
 * @package VariantStudio
 */

namespace MakeOnce\VariantStudio\Admin;

defined( 'ABSPATH' ) || exit;

/**
 * Renders the Pro preview only on Variation Tiles screens. It contains no input elements, so nothing can be
 * submitted or saved, and no code of Pro features: the examples are fixed text.
 */
final class Preview {

	// The page of the add-on is not live yet: with an empty address no link is printed (set it when the page opens).
	private const URL = '';

	/**
	 * Whether to show the preview. Variation Tiles Pro returns false through variant_studio_show_pro_preview (ADR-020).
	 *
	 * @return bool
	 */
	public static function enabled(): bool {
		/**
		 * Filters whether the static Pro preview is shown on Variation Tiles screens. Display only: it enables no feature.
		 *
		 * @param bool $show Default true.
		 */
		return false !== apply_filters( 'variant_studio_show_pro_preview', true ); // Must equal Hooks::SHOW_PRO_PREVIEW.
	}

	/**
	 * Link to the Pro page: a plain URL without tracking parameters.
	 *
	 * @return string
	 */
	public static function url(): string {
		return self::URL;
	}

	/**
	 * Prints the "Learn more" link.
	 *
	 * @return void
	 */
	private static function link(): void {
		if ( '' === self::url() ) {
			return;
		}
		echo ' <a class="variant-studio-pro-link" href="' . esc_url( self::url() ) . '" target="_blank" rel="noopener noreferrer" aria-label="' . esc_attr__( 'Learn more about Variation Tiles Pro (opens in a new tab)', 'makeonce-variation-tiles' ) . '">' . esc_html__( 'Learn more', 'makeonce-variation-tiles' ) . '</a>';
	}

	/**
	 * Prints the PRO badge: a link to the Pro page, or plain text where it already sits inside a link.
	 *
	 * @param bool $linked Whether the badge is a link.
	 * @return void
	 */
	public static function badge( bool $linked = true ): void {
		if ( ! $linked || '' === self::url() ) {
			echo ' <span class="variant-studio-pro-badge">' . esc_html__( 'PRO', 'makeonce-variation-tiles' ) . '</span>';
			return;
		}
		echo ' <a class="variant-studio-pro-badge" href="' . esc_url( self::url() ) . '" target="_blank" rel="noopener noreferrer" aria-label="' . esc_attr__( 'Learn more about Variation Tiles Pro (opens in a new tab)', 'makeonce-variation-tiles' ) . '">' . esc_html__( 'PRO', 'makeonce-variation-tiles' ) . '</a>';
	}

	/**
	 * One greyed-out row between the free settings (form-table). It has no input, only text.
	 *
	 * @param string $label Feature name.
	 * @param string $text  Short description.
	 * @return void
	 */
	public static function render_settings_row( string $label, string $text ): void {
		if ( ! self::enabled() ) {
			return;
		}
		echo '<tr class="variant-studio-pro-row"><th scope="row">' . esc_html( $label );
		self::badge();
		echo '</th><td><span class="variant-studio-pro-control" aria-hidden="true"><span class="variant-studio-pro-toggle"></span></span> ';
		echo '<span class="variant-studio-pro-text">' . esc_html( $text ) . '</span>';
		self::link();
		echo '</td></tr>';
	}

	/**
	 * Product tab section: one row about offer tiles.
	 *
	 * @param \WC_Product         $product Product (unused).
	 * @param array<string,mixed> $config  Configuration (unused).
	 * @return void
	 */
	public static function render_product( $product = null, $config = array() ): void {
		unset( $product, $config );
		if ( ! self::enabled() ) {
			return;
		}
		echo '<p class="form-field variant-studio-pro-row"><span class="variant-studio-pro-label">' . esc_html__( 'Offer tiles', 'makeonce-variation-tiles' );
		self::badge();
		echo '</span><span class="variant-studio-pro-control" aria-hidden="true"><span class="variant-studio-pro-toggle"></span></span> ';
		echo '<span class="variant-studio-pro-text">' . esc_html__( '1, 2, 3 or 4+ item tiles with the price per item for this product.', 'makeonce-variation-tiles' ) . '</span>';
		self::link();
		echo '</p>';
	}

	/**
	 * Small banner at the bottom of the Overview tab.
	 *
	 * @return void
	 */
	public static function render_teaser(): void {
		if ( ! self::enabled() ) {
			return;
		}
		echo '<div class="variant-studio-card variant-studio-teaser"><p>';
		self::badge();
		echo ' <strong>' . esc_html__( 'Want bigger orders?', 'makeonce-variation-tiles' ) . '</strong> ';
		echo esc_html__( 'Offer tiles, buy X get Y, quantity discounts and campaigns are available in Variation Tiles Pro, a separate plugin.', 'makeonce-variation-tiles' ) . '</p>';
		echo '<a class="button" href="' . esc_url( Screen::url( 'pro' ) ) . '">' . esc_html__( 'See Pro features', 'makeonce-variation-tiles' ) . '</a></div>';
	}

	/**
	 * Pro features tab: modules with fixed example mockups.
	 *
	 * @return void
	 */
	public static function render_tab(): void {
		if ( ! self::enabled() ) {
			return;
		}
		echo '<div class="variant-studio-hero"><div><p class="variant-studio-hero__title">' . esc_html__( 'Variation Tiles Pro', 'makeonce-variation-tiles' ) . '</p>';
		echo '<p>' . esc_html__( 'A separate add-on for this plugin. Everything below is a preview: nothing here is saved, charged or applied to your store.', 'makeonce-variation-tiles' ) . '</p></div>';
		if ( '' !== self::url() ) {
			echo '<a class="variant-studio-button variant-studio-button--accent" href="' . esc_url( self::url() ) . '" target="_blank" rel="noopener noreferrer">' . esc_html__( 'Learn more about Variation Tiles Pro', 'makeonce-variation-tiles' ) . '</a>';
		}
		echo '</div>';

		$example = '<p class="variant-studio-example">' . esc_html__( 'Example only, not live data.', 'makeonce-variation-tiles' ) . '</p>';
		$modules = array(
			array(
				__( 'Offer tiles', 'makeonce-variation-tiles' ),
				__( 'Customers pick 1, 2, 3 or 4+ items in one click, with the price per item on each tile.', 'makeonce-variation-tiles' ),
				'<div class="variant-studio-mock-tiles"><span><b>1</b>69.99</span><span class="is-selected"><b>2</b>64.99</span><span><b>3</b>59.99</span><span><b>4+</b>54.99</span></div>',
			),
			array(
				__( 'Buy X get Y', 'makeonce-variation-tiles' ),
				__( 'Offers such as buy 2, get the 3rd free, checked again in the cart.', 'makeonce-variation-tiles' ),
				'<p class="variant-studio-mock-line">' . esc_html__( 'Buy 2, get 1 free: the cheapest item is free.', 'makeonce-variation-tiles' ) . '</p>',
			),
			array(
				__( 'Campaigns', 'makeonce-variation-tiles' ),
				__( 'Schedule offers for a date range. They start and end on their own.', 'makeonce-variation-tiles' ),
				'<p class="variant-studio-mock-line"><b>' . esc_html__( 'Winter sale', 'makeonce-variation-tiles' ) . '</b> 2027-01-10 – 2027-01-17</p>',
			),
			array(
				__( 'Pricing engine', 'makeonce-variation-tiles' ),
				__( 'Quantity tiers and fixed bundle prices, calculated on the server and working with WooCommerce coupons.', 'makeonce-variation-tiles' ),
				'<p class="variant-studio-mock-line">3+ → 119.99 · 5+ → -15%</p>',
			),
			array(
				__( 'More tile styles', 'makeonce-variation-tiles' ),
				__( 'Luxury, Bold, Soft and Natural tile styles, plus your own.', 'makeonce-variation-tiles' ),
				'<div class="variant-studio-mock-tiles"><span><b>1</b>69.99</span><span class="is-selected"><b>2</b>64.99</span></div>',
			),
		);

		echo '<div class="variant-studio-grid variant-studio-grid--auto">';
		foreach ( $modules as $module ) {
			echo '<div class="variant-studio-card variant-studio-module"><h2>' . esc_html( $module[0] );
			self::badge();
			echo '</h2>';
			echo '<p>' . esc_html( $module[1] ) . '</p>';
			echo '<div class="variant-studio-mock" aria-hidden="true">' . $module[2] . $example . '</div></div>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Fixed markup with escaped text.
		}
		echo '</div>';
	}
}
