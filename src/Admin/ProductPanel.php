<?php
/**
 * "Variation Tiles" tab in the WooCommerce product data box.
 *
 * @package VariantStudio
 */

namespace MakeOnce\VariantStudio\Admin;

use MakeOnce\VariantStudio\Config\Compatibility;
use MakeOnce\VariantStudio\Config\Schema;
use MakeOnce\VariantStudio\Config\Store;
use MakeOnce\VariantStudio\Config\Styles;
use MakeOnce\VariantStudio\Hooks;

defined( 'ABSPATH' ) || exit;

/**
 * Renders the product tab and saves its configuration.
 */
final class ProductPanel {

	private const NONCE_FIELD  = 'variant_studio_product_nonce';
	private const NONCE_ACTION = 'variant_studio_save_product_';
	private const INPUT        = 'variant_studio';
	private const PANEL_ID     = 'variant_studio_product_data';
	private const ERRORS_KEY   = 'variant_studio_errors_';
	private const SKIPPED_KEY  = 'variant_studio_skipped_';
	private const COMPLETE     = 'variant_studio_complete';

	/**
	 * Form fields outside the Variation Tiles tab assumed when warning about max_input_vars.
	 */
	private const OTHER_FIELDS = 300;

	/**
	 * Registers admin hooks.
	 *
	 * @return void
	 */
	public static function register(): void {
		add_filter( 'woocommerce_product_data_tabs', array( self::class, 'add_tab' ) );
		add_action( 'woocommerce_product_data_panels', array( self::class, 'render_panel' ) );
		add_action( 'woocommerce_admin_process_product_object', array( self::class, 'save' ) );
		add_action( 'admin_notices', array( self::class, 'errors_notice' ) );
	}

	/**
	 * Adds the tab.
	 *
	 * @param array<string,mixed> $tabs Tabs.
	 * @return array<string,mixed>
	 */
	public static function add_tab( $tabs ): array {
		$tabs                   = is_array( $tabs ) ? $tabs : array();
		$tabs['variant_studio'] = array(
			'label'    => __( 'Variation Tiles', 'makeonce-variation-tiles' ),
			'target'   => self::PANEL_ID,
			'class'    => array( 'show_if_variable' ),
			'priority' => 65,
		);
		return $tabs;
	}

	/**
	 * Sections of the tab, extensible through the variant_studio_product_tab_sections filter.
	 *
	 * @return array<string, array{title: string, callback: callable}>
	 */
	public static function sections(): array {
		$defaults = array(
			'general'    => array(
				'title'    => __( 'Swatches', 'makeonce-variation-tiles' ),
				'callback' => array( self::class, 'render_general' ),
			),
			'attributes' => array(
				'title'    => __( 'Attributes', 'makeonce-variation-tiles' ),
				'callback' => array( self::class, 'render_attributes' ),
			),
		);
		if ( Preview::enabled() ) {
			$defaults['pro_preview'] = array(
				'title'    => __( 'Bundles and promotions', 'makeonce-variation-tiles' ),
				'callback' => array( Preview::class, 'render_product' ),
			);
		}

		/**
		 * Filters the sections of the Variation Tiles product tab.
		 * Each section: array( 'title' => string, 'callback' => callable( WC_Product $product, array $config ) ).
		 * Extensions save their own fields on woocommerce_admin_process_product_object.
		 *
		 * @param array $sections Sections keyed by ID.
		 */
		$sections = apply_filters( 'variant_studio_product_tab_sections', $defaults ); // Must equal Hooks::PRODUCT_TAB_SECTIONS.

		return self::valid_sections( $sections );
	}

	/**
	 * Keeps only well formed sections.
	 *
	 * @param mixed $sections Filtered sections.
	 * @return array<string, array{title: string, callback: callable}>
	 */
	public static function valid_sections( $sections ): array {
		$out = array();
		if ( ! is_array( $sections ) ) {
			return $out;
		}
		foreach ( $sections as $id => $section ) {
			if ( is_array( $section ) && isset( $section['title'], $section['callback'] ) && is_string( $section['title'] ) && is_callable( $section['callback'] ) ) {
				$out[ (string) $id ] = array(
					'title'    => $section['title'],
					'callback' => $section['callback'],
				);
			}
		}
		return $out;
	}

	/**
	 * Renders the panel.
	 *
	 * @return void
	 */
	public static function render_panel(): void {
		$product = wc_get_product( get_the_ID() );
		if ( ! $product instanceof \WC_Product ) {
			return;
		}
		$config = Store::product( $product );

		echo '<div id="' . esc_attr( self::PANEL_ID ) . '" class="panel woocommerce_options_panel hidden">';
		wp_nonce_field( self::NONCE_ACTION . $product->get_id(), self::NONCE_FIELD );

		$conflicts = Compatibility::detect_current();
		if ( array() !== $conflicts ) {
			echo '<div class="inline notice notice-warning"><p>' . esc_html( self::conflict_text( $conflicts ) ) . '</p></div>';
		}

		foreach ( self::sections() as $id => $section ) {
			echo '<div class="options_group variant-studio-section variant-studio-section-' . esc_attr( sanitize_html_class( $id ) ) . '">';
			echo '<h4 class="variant-studio-section__title">' . esc_html( $section['title'] ) . '</h4>';
			call_user_func( $section['callback'], $product, $config );
			echo '</div>';
		}
		// Last field of the tab: if PHP drops it (max_input_vars), the save is refused instead of storing a partial configuration.
		echo '<input type="hidden" name="' . esc_attr( self::COMPLETE ) . '" value="1">';
		echo '</div>';
	}

	/**
	 * Number of inputs the tab sends for a product (mode, style, per attribute type, 3 per value).
	 *
	 * @param array<string, array{name: string, terms: array<string,string>}> $attributes Attributes.
	 * @return int
	 */
	public static function field_count( array $attributes ): int {
		$count = 5; // Mode, style, display, tile style, completeness marker.
		foreach ( $attributes as $attribute ) {
			$count += 1 + 3 * count( $attribute['terms'] );
		}
		return $count;
	}

	/**
	 * Notice text about other swatches plugins (ADR-012).
	 *
	 * @param string[] $conflicts Plugin names.
	 * @return string
	 */
	public static function conflict_text( array $conflicts ): string {
		$settings = Store::settings();
		if ( Schema::COEXIST_VARIANT_STUDIO === $settings['coexistence'] ) {
			/* translators: %s: plugin names. */
			return sprintf( __( 'Another swatches plugin is active (%s). Variation Tiles is set to show its swatches; deactivate the other plugin if both appear.', 'makeonce-variation-tiles' ), implode( ', ', $conflicts ) );
		}
		/* translators: %s: plugin names. */
		return sprintf( __( 'Another swatches plugin is active (%s). Variation Tiles will not show swatches while it is active. You can deactivate it or change this in WooCommerce > Variation Tiles.', 'makeonce-variation-tiles' ), implode( ', ', $conflicts ) );
	}

	/**
	 * General section: mode.
	 *
	 * @param \WC_Product         $product Product.
	 * @param array<string,mixed> $config  Configuration.
	 * @return void
	 */
	public static function render_general( \WC_Product $product, array $config ): void {
		$limit  = (int) ini_get( 'max_input_vars' );
		$fields = self::field_count( Store::product_attributes( $product ) );
		if ( $limit > 0 && $fields + self::OTHER_FIELDS > $limit ) {
			/* translators: 1: number of fields, 2: max_input_vars value. */
			echo '<div class="inline notice notice-warning"><p>' . esc_html( sprintf( __( 'This tab sends about %1$d fields and the server accepts %2$d in total (max_input_vars). If the form is cut off, Variation Tiles will not save and will keep the previous configuration. Ask your host to raise max_input_vars.', 'makeonce-variation-tiles' ), $fields, $limit ) ) . '</p></div>';
		}
		woocommerce_wp_select(
			array(
				'id'          => 'variant_studio_mode',
				'name'        => self::INPUT . '[mode]',
				'label'       => __( 'Swatches on this product', 'makeonce-variation-tiles' ),
				'value'       => $config['mode'],
				'options'     => array(
					Schema::MODE_INHERIT  => __( 'Use global settings', 'makeonce-variation-tiles' ),
					Schema::MODE_ENABLED  => __( 'Enabled', 'makeonce-variation-tiles' ),
					Schema::MODE_DISABLED => __( 'Disabled', 'makeonce-variation-tiles' ),
				),
				'desc_tip'    => true,
				'description' => __( 'Global settings: WooCommerce > Variation Tiles.', 'makeonce-variation-tiles' ),
			)
		);

		self::render_tile_fields( $product, $config );

		$settings = Store::settings();
		$registry = Store::styles();
		$global   = Styles::resolve( $settings, array(), $registry );
		$own      = Styles::resolve( $settings, $config, $registry );
		$options  = array( Schema::STYLE_INHERIT => __( 'Use global style', 'makeonce-variation-tiles' ) );
		foreach ( $registry as $value => $preset ) {
			$options[ (string) $value ] = $preset['label'];
		}
		woocommerce_wp_select(
			array(
				'id'                => 'variant_studio_style',
				'name'              => self::INPUT . '[style]',
				'label'             => __( 'Swatch style', 'makeonce-variation-tiles' ),
				'value'             => $config['style'],
				'options'           => $options,
				'custom_attributes' => array( 'data-variant-studio-style-select' => '1' ),
			)
		);
		echo '<div class="form-field variant-studio-style-field">';
		StylePreview::render( 'variant_studio_style', $own, $global, (string) $settings['accent'] );
		echo '</div>';
	}

	/**
	 * Tile fields of the product (ADR-023): display and tile style.
	 *
	 * @param \WC_Product         $product Product.
	 * @param array<string,mixed> $config  Configuration.
	 * @return void
	 */
	private static function render_tile_fields( \WC_Product $product, array $config ): void {
		woocommerce_wp_select(
			array(
				'id'      => 'variant_studio_display',
				'name'    => self::INPUT . '[display]',
				'label'   => __( 'Display on this product', 'makeonce-variation-tiles' ),
				'value'   => $config['display'] ?? Schema::DISPLAY_INHERIT,
				'options' => array(
					Schema::DISPLAY_INHERIT  => __( 'Use global settings', 'makeonce-variation-tiles' ),
					Schema::DISPLAY_TILE     => __( 'Tile with pieces', 'makeonce-variation-tiles' ),
					Schema::DISPLAY_SWATCHES => __( 'Swatches', 'makeonce-variation-tiles' ),
				),
			)
		);
		$count = count( $product->get_children() );
		if ( $count > Schema::MAX_TILE_VARIATIONS ) {
			/* translators: 1: number of variations, 2: maximum number of variations in the tile. */
			echo '<div class="inline notice notice-info"><p>' . esc_html( sprintf( __( 'This product has %1$d variations. Where the tile would be used, it shows swatches instead (the tile supports up to %2$d variations).', 'makeonce-variation-tiles' ), $count, Schema::MAX_TILE_VARIATIONS ) ) . '</p></div>';
		}
		$options = array( Schema::STYLE_INHERIT => __( 'Use global style', 'makeonce-variation-tiles' ) );
		foreach ( Store::tile_styles() as $value => $preset ) {
			$options[ (string) $value ] = $preset['label']; // Escaped by woocommerce_wp_select() (Codex 06E-05).
		}
		$current = $config['tile_style'] ?? Schema::STYLE_INHERIT;
		woocommerce_wp_select(
			array(
				'id'      => 'variant_studio_tile_style',
				'name'    => self::INPUT . '[tile_style]',
				'label'   => __( 'Tile style', 'makeonce-variation-tiles' ),
				'value'   => is_string( $current ) && isset( $options[ $current ] ) ? $current : Schema::STYLE_INHERIT,
				'options' => $options,
			)
		);
	}

	/**
	 * Attributes section: swatch type and optional overrides per value.
	 *
	 * @param \WC_Product         $product Product.
	 * @param array<string,mixed> $config  Configuration.
	 * @return void
	 */
	public static function render_attributes( \WC_Product $product, array $config ): void {
		$attributes = Store::product_attributes( $product );
		if ( array() === $attributes ) {
			echo '<p class="form-field">' . esc_html__( 'Add attributes used for variations and save the product to configure swatches.', 'makeonce-variation-tiles' ) . '</p>';
			return;
		}

		$types = array(
			Schema::TYPE_INHERIT => __( 'Global default', 'makeonce-variation-tiles' ),
			Schema::TYPE_BUTTON  => __( 'Text button', 'makeonce-variation-tiles' ),
			Schema::TYPE_COLOR   => __( 'Color', 'makeonce-variation-tiles' ),
			Schema::TYPE_IMAGE   => __( 'Image', 'makeonce-variation-tiles' ),
		);

		$taxonomies = self::taxonomies( $product );

		foreach ( $attributes as $key => $attribute ) {
			$saved    = is_array( $config['attributes'][ $key ] ?? null ) ? $config['attributes'][ $key ] : array();
			$base     = self::INPUT . '[attributes][' . $key . ']';
			$type     = is_string( $saved['type'] ?? null ) ? $saved['type'] : Schema::TYPE_INHERIT;
			$taxonomy = $taxonomies[ $key ] ?? '';
			$shared   = '' === $taxonomy ? array() : self::shared_swatches( $taxonomy, array_map( 'strval', array_keys( $attribute['terms'] ) ) );
			$own_type = '' === $taxonomy ? '' : Store::taxonomy_type( $taxonomy );
			$choices  = $types;
			if ( '' !== $own_type ) {
				/* translators: %s: swatch type set on the global attribute, e.g. "Color". */
				$choices[ Schema::TYPE_INHERIT ] = sprintf( __( 'Inherit (from attribute: %s)', 'makeonce-variation-tiles' ), $types[ $own_type ] );
			}

			echo '<p class="form-field"><label>' . esc_html( $attribute['name'] ) . '</label>';
			echo '<select name="' . esc_attr( $base . '[type]' ) . '">';
			foreach ( $choices as $value => $label ) {
				echo '<option value="' . esc_attr( $value ) . '"' . selected( $type, $value, false ) . '>' . esc_html( $label ) . '</option>';
			}
			echo '</select></p>';

			echo '<table class="widefat striped variant-studio-terms"><thead><tr>';
			echo '<th>' . esc_html__( 'Value', 'makeonce-variation-tiles' ) . '</th>';
			echo '<th>' . esc_html__( 'Label (optional)', 'makeonce-variation-tiles' ) . '</th>';
			echo '<th>' . esc_html__( 'Color (#hex)', 'makeonce-variation-tiles' ) . '</th>';
			echo '<th>' . esc_html__( 'Image', 'makeonce-variation-tiles' ) . '</th>';
			echo '</tr></thead><tbody>';
			foreach ( $attribute['terms'] as $term_key => $term_name ) {
				$term  = is_array( $saved['terms'][ $term_key ] ?? null ) ? $saved['terms'][ $term_key ] : array();
				$tbase = $base . '[terms][' . $term_key . ']';
				$from  = $shared[ (string) $term_key ] ?? array();
				echo '<tr><td>' . esc_html( $term_name );
				self::source_badge( $term, $from );
				echo '</td>';
				echo '<td><input type="text" maxlength="' . esc_attr( (string) Schema::MAX_LABEL_LENGTH ) . '" name="' . esc_attr( $tbase . '[label]' ) . '" value="' . esc_attr( is_string( $term['label'] ?? null ) ? $term['label'] : '' ) . '"></td>';
				echo '<td><input type="text" maxlength="7" pattern="#([0-9a-fA-F]{3}|[0-9a-fA-F]{6})" placeholder="' . esc_attr( $from['color'] ?? '#000000' ) . '" name="' . esc_attr( $tbase . '[color]' ) . '" value="' . esc_attr( is_string( $term['color'] ?? null ) ? $term['color'] : '' ) . '"></td>';
				$image_id = isset( $term['image'] ) ? (int) $term['image'] : 0;
				$input_id = 'variant-studio-image-' . md5( $tbase );
				echo '<td><span class="variant-studio-image-thumb" data-variant-studio-thumb="' . esc_attr( $input_id ) . '">';
				if ( $image_id > 0 ) {
					echo wp_get_attachment_image( $image_id, array( 32, 32 ), false, array( 'alt' => '' ) );
				}
				echo '</span> <input type="number" min="1" step="1" class="small-text" id="' . esc_attr( $input_id ) . '" name="' . esc_attr( $tbase . '[image]' ) . '" value="' . esc_attr( $image_id > 0 ? (string) $image_id : '' ) . '"' . ( isset( $from['image'] ) ? ' placeholder="' . esc_attr( (string) $from['image'] ) . '"' : '' ) . '>';
				if ( current_user_can( 'upload_files' ) ) {
					echo ' <button type="button" class="button" data-variant-studio-media="' . esc_attr( $input_id ) . '" hidden>' . esc_html__( 'Choose', 'makeonce-variation-tiles' ) . '</button>';
				}
				echo '</td></tr>';
			}
			echo '</tbody></table>';
			if ( array() !== $shared || '' !== $own_type ) {
				echo '<p class="description variant-studio-shared-note">' . esc_html__( 'Empty fields use the color or image set on the attribute value (Products > Attributes). Fill a field to use another one in this product only; clear it to use the attribute again.', 'makeonce-variation-tiles' ) . '</p>';
			}
		}
	}

	/**
	 * Attribute key => taxonomy of the product's global variation attributes.
	 *
	 * @param \WC_Product $product Product.
	 * @return array<string,string>
	 */
	private static function taxonomies( \WC_Product $product ): array {
		$out = array();
		foreach ( $product->get_attributes( 'edit' ) as $key => $attribute ) {
			if ( $attribute instanceof \WC_Product_Attribute && $attribute->get_variation() && $attribute->is_taxonomy() ) {
				$out[ (string) $key ] = $attribute->get_name();
			}
		}
		return $out;
	}

	/**
	 * Swatches set on the global attribute values (read-only hint for the editor, ADR-021).
	 *
	 * @param string   $taxonomy Attribute taxonomy.
	 * @param string[] $slugs    Term slugs used by the product.
	 * @return array<string, array{color?: string, image?: int}>
	 */
	private static function shared_swatches( string $taxonomy, array $slugs ): array {
		if ( array() === $slugs ) {
			return array();
		}
		$terms = get_terms(
			array(
				'taxonomy'   => $taxonomy,
				'slug'       => array_slice( $slugs, 0, Schema::MAX_TERMS ),
				'hide_empty' => false,
			)
		);
		return is_array( $terms ) ? Store::term_swatches( $terms ) : array();
	}

	/**
	 * Small label telling where the value's swatch comes from.
	 *
	 * @param array<string,mixed> $own  Product override of the value.
	 * @param array<string,mixed> $from Swatch of the global attribute value.
	 * @return void
	 */
	private static function source_badge( array $own, array $from ): void {
		if ( isset( $own['color'] ) || isset( $own['image'] ) ) {
			echo ' <span class="variant-studio-source variant-studio-source--own">' . esc_html__( 'Set in this product', 'makeonce-variation-tiles' ) . '</span>';
			return;
		}
		if ( array() !== $from ) {
			echo ' <span class="variant-studio-source variant-studio-source--shared">' . esc_html__( 'From attribute', 'makeonce-variation-tiles' ) . '</span>';
		}
	}

	/**
	 * Saves the tab. Runs inside WooCommerce's product save (its nonce and edit_post check already passed);
	 * verifies its own nonce and capability again and stores nothing when any field is invalid.
	 *
	 * @param \WC_Product $product Product being saved.
	 * @return void
	 */
	public static function save( $product ): void {
		if ( ! $product instanceof \WC_Product ) {
			return;
		}
		$id = $product->get_id();
		if ( ! isset( $_POST[ self::NONCE_FIELD ] ) ) {
			return; // Our panel was not in the form (quick edit, REST, other screens): change nothing.
		}
		$nonce = sanitize_text_field( wp_unslash( $_POST[ self::NONCE_FIELD ] ) );
		if ( ! wp_verify_nonce( $nonce, self::NONCE_ACTION . $id ) || ! current_user_can( 'edit_product', $id ) ) {
			return;
		}

		if ( ! isset( $_POST[ self::COMPLETE ], $_POST[ self::INPUT ] ) || '1' !== $_POST[ self::COMPLETE ] || ! is_array( $_POST[ self::INPUT ] ) ) {
			// The tab was sent without its last field: the request was cut off (max_input_vars). Store nothing.
			$error = array(
				'code'  => 'form_truncated',
				'field' => '',
			);
			set_transient( self::ERRORS_KEY . get_current_user_id() . '_' . $id, array( $error ), 5 * MINUTE_IN_SECONDS );
			return;
		}

		// Values are sanitized here, the fields are then validated one by one against an allowlist.
		$input  = Store::clean_input( isset( $_POST[ self::INPUT ] ) ? wp_unslash( $_POST[ self::INPUT ] ) : array() ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Sanitized by Store::clean_input().
		$result = Store::schema()->validate_product( $input, Store::allowed( $product ) );

		if ( array() !== $result['errors'] ) {
			set_transient( self::ERRORS_KEY . get_current_user_id() . '_' . $id, array_slice( Store::clean_errors( $result['errors'] ), 0, 20 ), 5 * MINUTE_IN_SECONDS );
			delete_transient( self::SKIPPED_KEY . get_current_user_id() . '_' . $id ); // Only the latest attempt is reported.
			return; // Keep the last valid configuration.
		}

		$product->update_meta_data( Store::META_KEY, $result['value'] );
		delete_transient( self::ERRORS_KEY . get_current_user_id() . '_' . $id ); // Only the latest attempt is reported.
		if ( $result['skipped'] > 0 ) {
			set_transient( self::SKIPPED_KEY . get_current_user_id() . '_' . $id, (int) $result['skipped'], 5 * MINUTE_IN_SECONDS );
		}
	}

	/**
	 * Shows validation errors after the redirect on the product edit screen.
	 *
	 * @return void
	 */
	public static function errors_notice(): void {
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		if ( ! $screen || 'product' !== $screen->id ) {
			return;
		}
		$id = (int) get_the_ID();
		if ( $id <= 0 || ! current_user_can( 'edit_product', $id ) ) {
			return;
		}
		$skipped_key = self::SKIPPED_KEY . get_current_user_id() . '_' . $id;
		$skipped     = get_transient( $skipped_key );
		if ( is_int( $skipped ) && $skipped > 0 ) {
			delete_transient( $skipped_key );
			/* translators: %d: number of skipped swatch entries. */
			echo '<div class="notice notice-warning is-dismissible"><p>' . esc_html( sprintf( _n( 'Variation Tiles settings were saved. %d entry was skipped because the product no longer has that attribute or value.', 'Variation Tiles settings were saved. %d entries were skipped because the product no longer has those attributes or values.', $skipped, 'makeonce-variation-tiles' ), $skipped ) ) . '</p></div>';
		}

		$key    = self::ERRORS_KEY . get_current_user_id() . '_' . $id;
		$errors = get_transient( $key );
		if ( ! is_array( $errors ) ) {
			return;
		}
		delete_transient( $key );

		echo '<div class="notice notice-error is-dismissible"><p>' . esc_html__( 'Variation Tiles settings were not saved. The previous configuration is kept.', 'makeonce-variation-tiles' ) . '</p><ul>';
		foreach ( $errors as $error ) {
			if ( is_array( $error ) && isset( $error['code'], $error['field'] ) ) {
				$entry = array(
					'code'  => (string) $error['code'],
					'field' => (string) $error['field'],
				);
				echo '<li>' . esc_html( Messages::for_error( $entry ) ) . '</li>';
			}
		}
		echo '</ul></div>';
	}
}
