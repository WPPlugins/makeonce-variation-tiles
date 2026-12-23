<?php
/**
 * Global settings screen: WooCommerce > Variation Tiles.
 *
 * @package VariantStudio
 */

namespace MakeOnce\VariantStudio\Admin;

use MakeOnce\VariantStudio\Config\Schema;
use MakeOnce\VariantStudio\Config\Store;
use MakeOnce\VariantStudio\Config\Styles;
use MakeOnce\VariantStudio\Config\TileStyles;

defined( 'ABSPATH' ) || exit;

/**
 * Settings API page with all-or-nothing validation.
 */
final class SettingsPage {

	private const GROUP      = 'variant_studio';
	private const CAPABILITY = 'manage_woocommerce';

	/**
	 * Registers admin hooks.
	 *
	 * @return void
	 */
	public static function register(): void {
		add_action( 'admin_menu', array( self::class, 'add_menu' ), 60 );
		add_action( 'admin_init', array( self::class, 'register_setting' ) );
		add_filter( 'option_page_capability_' . self::GROUP, array( self::class, 'capability' ) );
	}

	/**
	 * Capability required to save the option group through options.php.
	 *
	 * @return string
	 */
	public static function capability(): string {
		return self::CAPABILITY;
	}

	/**
	 * Adds the submenu.
	 *
	 * @return void
	 */
	public static function add_menu(): void {
		add_submenu_page(
			'woocommerce',
			__( 'Variation Tiles', 'makeonce-variation-tiles' ),
			__( 'Variation Tiles', 'makeonce-variation-tiles' ),
			self::CAPABILITY,
			Screen::SLUG,
			array( Screen::class, 'render' )
		);
	}

	/**
	 * Registers the option (not exposed to REST).
	 *
	 * @return void
	 */
	public static function register_setting(): void {
		register_setting(
			self::GROUP,
			Store::OPTION,
			array(
				'type'              => 'array',
				'sanitize_callback' => array( self::class, 'sanitize' ),
				'default'           => Schema::default_settings(),
				'show_in_rest'      => false,
			)
		);
	}

	/**
	 * Validates the whole settings array; on any error keeps the previous value.
	 *
	 * @param mixed $input Submitted value.
	 * @return array<string,mixed>
	 */
	public static function sanitize( $input ): array {
		$result = Store::schema()->validate_settings( $input );
		if ( array() === $result['errors'] ) {
			return $result['value'];
		}
		foreach ( array_slice( $result['errors'], 0, 10 ) as $error ) {
			add_settings_error( Store::OPTION, 'variant_studio_' . $error['code'], esc_html( Messages::for_error( $error ) ) ); // settings_errors() prints messages as HTML; the field name comes from the request.
		}
		add_settings_error( Store::OPTION, 'variant_studio_not_saved', esc_html__( 'Settings were not saved. The previous configuration is kept.', 'makeonce-variation-tiles' ) );
		return Store::settings();
	}

	/**
	 * Sections of the page, extensible through the variant_studio_settings_sections filter.
	 *
	 * @return array<string, array{title: string, callback: callable}>
	 */
	public static function sections(): array {
		$defaults = array(
			'general' => array(
				'title'    => __( 'Swatches', 'makeonce-variation-tiles' ),
				'callback' => array( self::class, 'render_general' ),
			),
		);

		/**
		 * Filters the sections of the WooCommerce > Variation Tiles screen.
		 * Each section: array( 'title' => string, 'callback' => callable() ). Extensions register and save their own options.
		 *
		 * @param array $sections Sections keyed by ID.
		 */
		$sections = apply_filters( 'variant_studio_settings_sections', $defaults ); // Must equal Hooks::SETTINGS_SECTIONS.

		return ProductPanel::valid_sections( $sections );
	}

	/**
	 * Settings tab of the Variation Tiles screen (the screen checks the capability).
	 *
	 * @return void
	 */
	public static function render_sections(): void {
		settings_errors( Store::OPTION );
		foreach ( self::sections() as $id => $section ) {
			echo '<div class="variant-studio-card variant-studio-settings-section variant-studio-settings-' . esc_attr( sanitize_html_class( $id ) ) . '">';
			echo '<h2>' . esc_html( $section['title'] ) . '</h2>';
			call_user_func( $section['callback'] );
			echo '</div>';
		}
	}

	/**
	 * Main form.
	 *
	 * @return void
	 */
	public static function render_general(): void {
		$settings = Store::settings();
		$name     = Store::OPTION;

		echo '<form method="post" action="options.php">';
		settings_fields( self::GROUP );
		echo '<table class="form-table" role="presentation"><tbody>';

		echo '<tr><th scope="row">' . esc_html__( 'Enable Variation Tiles', 'makeonce-variation-tiles' ) . '</th><td><label>';
		echo '<input type="checkbox" name="' . esc_attr( $name . '[enabled]' ) . '" value="1"' . checked( (bool) $settings['enabled'], true, false ) . '> ';
		echo esc_html__( 'Use Variation Tiles on variable products by default', 'makeonce-variation-tiles' ) . '</label>';
		echo '<p class="description">' . esc_html__( 'Off: the native WooCommerce variation form.', 'makeonce-variation-tiles' ) . '</p></td></tr>';

		self::render_tile_rows( $settings, $name );

		$types = array(
			Schema::TYPE_BUTTON => __( 'Text button', 'makeonce-variation-tiles' ),
			Schema::TYPE_COLOR  => __( 'Color', 'makeonce-variation-tiles' ),
			Schema::TYPE_IMAGE  => __( 'Image', 'makeonce-variation-tiles' ),
		);
		echo '<tr><th scope="row"><label for="variant-studio-default-type">' . esc_html__( 'Default swatch type', 'makeonce-variation-tiles' ) . '</label></th><td>';
		echo '<select id="variant-studio-default-type" name="' . esc_attr( $name . '[default_type]' ) . '">';
		foreach ( $types as $value => $label ) {
			echo '<option value="' . esc_attr( $value ) . '"' . selected( $settings['default_type'], $value, false ) . '>' . esc_html( $label ) . '</option>';
		}
		echo '</select>';
		echo '<p class="description">' . esc_html__( 'With "Text button", an attribute whose values each have their own variation photo shows these photos automatically.', 'makeonce-variation-tiles' ) . '</p></td></tr>';

		$coexist = array(
			Schema::COEXIST_DEFER          => __( 'Do not show Variation Tiles swatches while another swatches plugin is active', 'makeonce-variation-tiles' ),
			Schema::COEXIST_VARIANT_STUDIO => __( 'Show Variation Tiles swatches (deactivate the other plugin if both appear)', 'makeonce-variation-tiles' ),
		);
		echo '<tr><th scope="row"><label for="variant-studio-coexistence">' . esc_html__( 'Other swatches plugins', 'makeonce-variation-tiles' ) . '</label></th><td>';
		echo '<select id="variant-studio-coexistence" name="' . esc_attr( $name . '[coexistence]' ) . '">';
		foreach ( $coexist as $value => $label ) {
			echo '<option value="' . esc_attr( $value ) . '"' . selected( $settings['coexistence'], $value, false ) . '>' . esc_html( $label ) . '</option>';
		}
		echo '</select></td></tr>';

		echo '<tr><th scope="row"><label for="variant-studio-style">' . esc_html__( 'Swatch style', 'makeonce-variation-tiles' ) . '</label></th><td>';
		$registry = Store::styles();
		$current  = Styles::resolve( $settings, array(), $registry ); // A preset removed by a filter shows (and saves) the style really used.
		echo '<select id="variant-studio-style" name="' . esc_attr( $name . '[style]' ) . '" data-variant-studio-style-select>';
		foreach ( $registry as $value => $preset ) {
			echo '<option value="' . esc_attr( (string) $value ) . '"' . selected( $current, (string) $value, false ) . '>' . esc_html( $preset['label'] ) . '</option>';
		}
		echo '</select>';
		StylePreview::render( 'variant-studio-style', $current, $current, (string) $settings['accent'] );
		echo '</td></tr>';

		echo '<tr><th scope="row"><label for="variant-studio-accent">' . esc_html__( 'Selection color', 'makeonce-variation-tiles' ) . '</label></th><td>';
		echo '<input type="text" id="variant-studio-accent" class="small-text" maxlength="7" pattern="#([0-9a-fA-F]{3}|[0-9a-fA-F]{6})" placeholder="#2271b1" name="' . esc_attr( $name . '[accent]' ) . '" value="' . esc_attr( (string) $settings['accent'] ) . '" data-variant-studio-accent="variant-studio-style">';
		echo '<p class="description">' . esc_html__( 'Optional hex color of the selected swatch and of the tile frame. Leave empty to use the style color.', 'makeonce-variation-tiles' ) . '</p>';
		echo '</td></tr>';

		echo '<tr><th scope="row">' . esc_html__( 'Data on uninstall', 'makeonce-variation-tiles' ) . '</th><td><label>';
		echo '<input type="checkbox" name="' . esc_attr( $name . '[delete_data]' ) . '" value="1"' . checked( true === $settings['delete_data'], true, false ) . '> ';
		echo esc_html__( 'Delete Variation Tiles data when the plugin is deleted', 'makeonce-variation-tiles' ) . '</label>';
		echo '<p class="description">' . esc_html__( 'Removes these settings and the swatch settings of all products. Products, variations, attributes and images are not changed. Off by default: data is kept.', 'makeonce-variation-tiles' ) . '</p>';
		echo '</td></tr>';

		echo '</tbody></table>';
		submit_button();
		echo '</form>';
	}

	/**
	 * Rows of the tile with pieces (ADR-022/023): display, tile style, add to cart button.
	 *
	 * @param array<string,mixed> $settings Settings.
	 * @param string              $name     Option name.
	 * @return void
	 */
	private static function render_tile_rows( array $settings, string $name ): void {
		$displays = array(
			Schema::DISPLAY_TILE     => array( __( 'Tile with pieces', 'makeonce-variation-tiles' ), __( 'Number of pieces and a variant choice for each piece, list with photos.', 'makeonce-variation-tiles' ) ),
			Schema::DISPLAY_SWATCHES => array( __( 'Swatches', 'makeonce-variation-tiles' ), __( 'Buttons, colors or images next to the attribute fields.', 'makeonce-variation-tiles' ) ),
		);
		$current  = in_array( $settings['display'] ?? '', array_keys( $displays ), true ) ? $settings['display'] : Schema::DISPLAY_TILE;
		echo '<tr><th scope="row">' . esc_html__( 'Variant choice display', 'makeonce-variation-tiles' ) . '</th><td>';
		echo '<fieldset class="variant-studio-choice-cards" aria-describedby="variant-studio-display-desc"><legend class="screen-reader-text">' . esc_html__( 'Variant choice display', 'makeonce-variation-tiles' ) . '</legend>';
		foreach ( $displays as $value => $texts ) {
			echo '<label class="variant-studio-choice-card"><input type="radio" name="' . esc_attr( $name . '[display]' ) . '" value="' . esc_attr( $value ) . '"' . checked( $current, $value, false ) . '> ';
			echo '<strong>' . esc_html( $texts[0] ) . '</strong>';
			if ( Schema::DISPLAY_TILE === $value ) {
				echo ' ' . esc_html__( '(default)', 'makeonce-variation-tiles' );
			}
			echo '<span class="variant-studio-choice-card__desc">' . esc_html( $texts[1] ) . '</span></label>';
		}
		/* translators: %d: maximum number of variations shown in the tile. */
		echo '</fieldset><p class="description" id="variant-studio-display-desc">' . esc_html( sprintf( __( 'Products with more than %d variations always show swatches.', 'makeonce-variation-tiles' ), Schema::MAX_TILE_VARIATIONS ) ) . '</p></td></tr>';

		$registry = Store::tile_styles();
		$style    = TileStyles::resolve( $settings, array(), $registry ); // A style removed by a filter shows (and saves) the style really used.
		echo '<tr><th scope="row">' . esc_html__( 'Tile style', 'makeonce-variation-tiles' ) . '</th><td>';
		echo '<fieldset class="variant-studio-choice-cards" aria-describedby="variant-studio-tile-style-desc"><legend class="screen-reader-text">' . esc_html__( 'Tile style', 'makeonce-variation-tiles' ) . '</legend>';
		foreach ( $registry as $value => $preset ) {
			echo '<label class="variant-studio-choice-card"><input type="radio" name="' . esc_attr( $name . '[tile_style]' ) . '" value="' . esc_attr( (string) $value ) . '"' . checked( $style, (string) $value, false ) . '> ';
			echo '<strong>' . esc_html( $preset['label'] ) . '</strong>';
			echo '<span class="variant-studio-tile-mini variant-studio-tile-mini--' . esc_attr( sanitize_html_class( (string) $value ) ) . '" aria-hidden="true"><span class="variant-studio-tile-mini__t"><span></span><span></span><i></i></span></span></label>';
		}
		echo '</fieldset><p class="description" id="variant-studio-tile-style-desc">' . esc_html__( 'Used by the tile with pieces.', 'makeonce-variation-tiles' ) . '</p></td></tr>';
		Preview::render_settings_row( __( 'More tile styles', 'makeonce-variation-tiles' ), __( 'Bold, Soft and more tile styles.', 'makeonce-variation-tiles' ) );

		$buttons = array(
			Schema::BUTTON_THEME  => __( 'Like the theme', 'makeonce-variation-tiles' ),
			Schema::BUTTON_ACCENT => __( 'In the selection color', 'makeonce-variation-tiles' ),
		);
		$button  = Schema::BUTTON_ACCENT === ( $settings['button'] ?? '' ) ? Schema::BUTTON_ACCENT : Schema::BUTTON_THEME;
		echo '<tr><th scope="row">' . esc_html__( 'Add to cart button', 'makeonce-variation-tiles' ) . '</th><td><fieldset aria-describedby="variant-studio-button-desc"><legend class="screen-reader-text">' . esc_html__( 'Add to cart button', 'makeonce-variation-tiles' ) . '</legend>';
		foreach ( $buttons as $value => $label ) {
			echo '<label class="variant-studio-button-choice"><input type="radio" name="' . esc_attr( $name . '[button]' ) . '" value="' . esc_attr( $value ) . '"' . checked( $button, $value, false ) . '> ' . esc_html( $label ) . '</label>';
		}
		echo '</fieldset><p class="description" id="variant-studio-button-desc">' . esc_html__( 'Used by the tile with pieces.', 'makeonce-variation-tiles' ) . '</p></td></tr>';
	}
}
