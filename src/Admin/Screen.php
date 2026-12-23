<?php
/**
 * WooCommerce > Variation Tiles: header with tabs (Overview, Settings, Pro features, Help).
 *
 * @package VariantStudio
 */

namespace MakeOnce\VariantStudio\Admin;

use MakeOnce\VariantStudio\Config\Compatibility;
use MakeOnce\VariantStudio\Config\Schema;
use MakeOnce\VariantStudio\Config\Store;
use MakeOnce\VariantStudio\Config\Styles;

defined( 'ABSPATH' ) || exit;

/**
 * One admin page; the tab comes from an allowlist, so the query argument only selects what to display.
 */
final class Screen {

	public const SLUG = 'variant-studio';

	private const DEFAULT_TAB = 'overview';

	/**
	 * Tabs, extensible through the variant_studio_admin_tabs filter (ADR-020).
	 *
	 * @return array<string, array{label: string, callback: callable}>
	 */
	public static function tabs(): array {
		$defaults = array(
			'overview' => array(
				'label'    => __( 'Overview', 'makeonce-variation-tiles' ),
				'callback' => array( self::class, 'render_overview' ),
			),
			'settings' => array(
				'label'    => __( 'Settings', 'makeonce-variation-tiles' ),
				'callback' => array( SettingsPage::class, 'render_sections' ),
			),
		);
		if ( Preview::enabled() ) {
			$defaults['pro'] = array(
				'label'    => __( 'Pro features', 'makeonce-variation-tiles' ),
				'callback' => array( Preview::class, 'render_tab' ),
			);
		}
		$defaults['help'] = array(
			'label'    => __( 'Help', 'makeonce-variation-tiles' ),
			'callback' => array( self::class, 'render_help' ),
		);

		/**
		 * Filters the tabs of the WooCommerce > Variation Tiles screen.
		 * Each tab: id ([a-z0-9_-]) => array( 'label' => string, 'callback' => callable() ). The page checks manage_woocommerce.
		 *
		 * @param array $tabs Tabs keyed by ID.
		 */
		$filtered = apply_filters( 'variant_studio_admin_tabs', $defaults ); // Must equal Hooks::ADMIN_TABS.

		$tabs = array();
		if ( is_array( $filtered ) ) {
			foreach ( $filtered as $id => $tab ) {
				$id = (string) $id;
				if ( 1 === preg_match( '/^[a-z0-9_-]{1,40}$/', $id ) && is_array( $tab ) && isset( $tab['label'], $tab['callback'] ) && is_string( $tab['label'] ) && is_callable( $tab['callback'] ) ) {
					$tabs[ $id ] = array(
						'label'    => $tab['label'],
						'callback' => $tab['callback'],
					);
				}
			}
		}
		return array() === $tabs ? $defaults : $tabs;
	}

	/**
	 * URL of a tab.
	 *
	 * @param string $tab Tab ID.
	 * @return string
	 */
	public static function url( string $tab ): string {
		return add_query_arg(
			array(
				'page' => self::SLUG,
				'tab'  => $tab,
			),
			admin_url( 'admin.php' )
		);
	}

	/**
	 * Current tab: the requested one when it exists, otherwise the first.
	 *
	 * @param array<string,mixed> $tabs Valid tabs.
	 * @return string
	 */
	public static function current( array $tabs ): string {
		$requested = isset( $_GET['tab'] ) && is_string( $_GET['tab'] ) ? sanitize_text_field( wp_unslash( $_GET['tab'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Only selects a view from an allowlist.
		if ( 1 === preg_match( '/^[a-z0-9_-]{1,40}$/', $requested ) && isset( $tabs[ $requested ] ) ) {
			return $requested;
		}
		return isset( $tabs[ self::DEFAULT_TAB ] ) ? self::DEFAULT_TAB : (string) array_key_first( $tabs );
	}

	/**
	 * Renders the page.
	 *
	 * @return void
	 */
	public static function render(): void {
		if ( ! current_user_can( SettingsPage::capability() ) ) {
			return;
		}
		$tabs   = self::tabs();
		$active = self::current( $tabs );

		echo '<div class="wrap variant-studio-app">';
		echo '<div class="variant-studio-top">';
		echo '<div class="variant-studio-brand">';
		echo '<svg width="40" height="40" viewBox="0 0 40 40" aria-hidden="true" focusable="false"><rect width="40" height="40" rx="10" fill="#b9a4ff"/><circle cx="13" cy="20" r="5" fill="#151515"/><rect x="21" y="15" width="10" height="10" rx="2.5" fill="none" stroke="#151515" stroke-width="2.6"/></svg>';
		echo '<span class="variant-studio-brand__text"><span class="variant-studio-brand__name">variation<span>tiles</span></span><span class="variant-studio-brand__by">by makeonce</span></span>';
		echo '</div>';
		echo '<nav class="variant-studio-tabs" aria-label="' . esc_attr__( 'Variation Tiles sections', 'makeonce-variation-tiles' ) . '">';
		foreach ( $tabs as $id => $tab ) {
			$id = (string) $id;
			echo '<a href="' . esc_url( self::url( $id ) ) . '"' . ( $id === $active ? ' class="is-active" aria-current="page"' : '' ) . '>' . esc_html( $tab['label'] );
			if ( 'pro' === $id ) {
				Preview::badge( false ); // The tab itself is a link.
			}
			echo '</a>';
		}
		echo '</nav>';
		$state = self::state();
		echo '<span class="variant-studio-top__state variant-studio-top__state--' . esc_attr( $state['class'] ) . '">' . esc_html( $state['text'] ) . '</span>';
		echo '</div>';

		echo '<div class="variant-studio-main">';
		echo '<h1 class="variant-studio-title">' . esc_html( $tabs[ $active ]['label'] ) . '</h1>';
		echo '<hr class="wp-header-end">';
		$conflicts = Compatibility::detect_current();
		if ( array() !== $conflicts ) {
			echo '<div class="notice notice-warning inline"><p>' . esc_html( ProductPanel::conflict_text( $conflicts ) ) . '</p></div>';
		}
		call_user_func( $tabs[ $active ]['callback'] );
		echo '</div></div>';
	}

	/**
	 * Swatches state shown in the header.
	 *
	 * @return array{text: string, class: string}
	 */
	public static function state(): array {
		$settings = Store::settings();
		if ( true !== $settings['enabled'] ) {
			return array(
				'text'  => __( 'Swatches off', 'makeonce-variation-tiles' ),
				'class' => 'off',
			);
		}
		if ( Schema::COEXIST_DEFER === $settings['coexistence'] && array() !== Compatibility::detect_current() ) {
			return array(
				'text'  => __( 'Paused: another swatches plugin is active', 'makeonce-variation-tiles' ),
				'class' => 'paused',
			);
		}
		return array(
			'text'  => __( 'Swatches on', 'makeonce-variation-tiles' ),
			'class' => 'on',
		);
	}

	/**
	 * Number of published variable products (one COUNT query, only on this screen).
	 *
	 * @return int
	 */
	public static function variable_count(): int {
		$query = new \WP_Query(
			array(
				'post_type'              => 'product',
				'post_status'            => 'publish',
				'posts_per_page'         => 1,
				'fields'                 => 'ids',
				'update_post_meta_cache' => false,
				'update_post_term_cache' => false,
				'tax_query'              => array( // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_tax_query -- One count on an admin screen.
					array(
						'taxonomy' => 'product_type',
						'field'    => 'slug',
						'terms'    => 'variable',
					),
				),
			)
		);
		return (int) $query->found_posts;
	}

	/**
	 * Overview tab: what the free plugin does on this store now.
	 *
	 * @return void
	 */
	public static function render_overview(): void {
		$settings = Store::settings();
		$registry = Store::styles();
		$style    = Styles::resolve( $settings, array(), $registry );
		$state    = self::state();
		$types    = array(
			Schema::TYPE_BUTTON => __( 'Text button', 'makeonce-variation-tiles' ),
			Schema::TYPE_COLOR  => __( 'Color', 'makeonce-variation-tiles' ),
			Schema::TYPE_IMAGE  => __( 'Image', 'makeonce-variation-tiles' ),
		);
		$count    = self::variable_count();

		echo '<p class="variant-studio-subtitle">' . esc_html__( 'Turn variation dropdowns into color, image and button swatches.', 'makeonce-variation-tiles' ) . '</p>';
		echo '<div class="variant-studio-grid variant-studio-grid--3">';
		echo '<div class="variant-studio-card variant-studio-card--dark"><div class="variant-studio-stat__label">' . esc_html__( 'Swatches', 'makeonce-variation-tiles' ) . '</div>';
		echo '<div class="variant-studio-stat">' . esc_html( $state['text'] ) . '</div>';
		/* translators: %s: number of variable products. */
		echo '<div class="variant-studio-stat__label">' . esc_html( sprintf( _n( '%s published variable product', '%s published variable products', $count, 'makeonce-variation-tiles' ), number_format_i18n( $count ) ) ) . '</div></div>';
		echo '<div class="variant-studio-card"><div class="variant-studio-stat__label">' . esc_html__( 'Style in use', 'makeonce-variation-tiles' ) . '</div>';
		echo '<div class="variant-studio-stat">' . esc_html( (string) ( $registry[ $style ]['label'] ?? $style ) ) . '</div></div>';
		echo '<div class="variant-studio-card"><div class="variant-studio-stat__label">' . esc_html__( 'Default swatch type', 'makeonce-variation-tiles' ) . '</div>';
		echo '<div class="variant-studio-stat">' . esc_html( $types[ $settings['default_type'] ] ?? $types[ Schema::TYPE_BUTTON ] ) . '</div></div>';
		echo '</div>';

		echo '<div class="variant-studio-grid variant-studio-grid--2">';
		echo '<div class="variant-studio-card"><h2>' . esc_html__( 'Your swatches now', 'makeonce-variation-tiles' ) . '</h2>';
		StylePreview::render( '', $style, $style, (string) $settings['accent'] );
		echo '</div>';
		echo '<div class="variant-studio-card"><h2>' . esc_html__( 'Quick start', 'makeonce-variation-tiles' ) . '</h2><ol class="variant-studio-steps">';
		echo '<li' . ( true === $settings['enabled'] ? ' class="is-done"' : '' ) . '>' . esc_html__( 'Enable swatches and choose a style in Settings.', 'makeonce-variation-tiles' ) . ' <a href="' . esc_url( self::url( 'settings' ) ) . '">' . esc_html__( 'Open Settings', 'makeonce-variation-tiles' ) . '</a></li>';
		echo '<li>' . esc_html__( 'Open a variable product and set colors, images or labels in its Variation Tiles tab.', 'makeonce-variation-tiles' ) . ' <a href="' . esc_url( admin_url( 'edit.php?post_type=product&product_type=variable' ) ) . '">' . esc_html__( 'Variable products', 'makeonce-variation-tiles' ) . '</a></li>';
		echo '<li>' . esc_html__( 'View the product in your store: swatches replace the dropdowns.', 'makeonce-variation-tiles' ) . '</li>';
		echo '</ol></div>';
		echo '</div>';

		Preview::render_teaser();
	}

	/**
	 * Help tab.
	 *
	 * @return void
	 */
	public static function render_help(): void {
		echo '<div class="variant-studio-card">';
		echo '<h2>' . esc_html__( 'Troubleshooting', 'makeonce-variation-tiles' ) . '</h2><ul class="variant-studio-list">';
		echo '<li>' . esc_html__( 'No swatches on a product: check that swatches are enabled in Settings and in the product\'s Variation Tiles tab, and that the attribute is used for variations.', 'makeonce-variation-tiles' ) . '</li>';
		echo '<li>' . esc_html__( 'Another swatches plugin is active: choose in Settings which plugin shows swatches. Variation Tiles never deactivates other plugins.', 'makeonce-variation-tiles' ) . '</li>';
		echo '<li>' . esc_html__( 'Quick view or AJAX product forms: developers can load the assets with the variant_studio_enqueue_assets filter. Without it the standard dropdown keeps working.', 'makeonce-variation-tiles' ) . '</li>';
		echo '<li>' . esc_html__( 'Settings of a product with many values are not saved: the server limit max_input_vars may be too low. Ask your host to raise it.', 'makeonce-variation-tiles' ) . '</li>';
		echo '</ul>';
		echo '<h2>' . esc_html__( 'Support', 'makeonce-variation-tiles' ) . '</h2>';
		echo '<p><a href="' . esc_url( 'https://wordpress.org/support/plugin/makeonce-variation-tiles/' ) . '" target="_blank" rel="noopener noreferrer">' . esc_html__( 'Support forum on WordPress.org', 'makeonce-variation-tiles' ) . '</a></p>';
		/* translators: 1: plugin version, 2: WooCommerce version. */
		echo '<p class="description">' . esc_html( sprintf( __( 'Variation Tiles %1$s · WooCommerce %2$s', 'makeonce-variation-tiles' ), VARIANT_STUDIO_VERSION, defined( 'WC_VERSION' ) ? (string) WC_VERSION : '-' ) ) . '</p>';
		echo '</div>';
	}
}
