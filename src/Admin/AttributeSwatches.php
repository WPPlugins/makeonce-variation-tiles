<?php
/**
 * Swatches set once on global attributes (Products > Attributes) and their values (ADR-021).
 *
 * Saves only when its own nonce is in the request: other screens, REST, imports and quick edit change nothing.
 * Writes only its own option (variant_studio_attribute_types) and term meta (_variant_studio_swatch).
 *
 * @package VariantStudio
 */

namespace MakeOnce\VariantStudio\Admin;

use MakeOnce\VariantStudio\Config\Schema;
use MakeOnce\VariantStudio\Config\Store;

defined( 'ABSPATH' ) || exit;

/**
 * Fields on the attribute screens and on attribute value (term) screens.
 */
final class AttributeSwatches {

	private const ATTR_NONCE_FIELD  = 'variant_studio_attribute_nonce';
	private const ATTR_NONCE_ACTION = 'variant_studio_save_attribute';
	private const TERM_NONCE_FIELD  = 'variant_studio_term_nonce';
	private const TERM_NONCE_ACTION = 'variant_studio_save_term';
	private const TYPE_INPUT        = 'variant_studio_attribute_type';
	private const TERM_INPUT        = 'variant_studio_swatch';
	private const ERRORS_KEY        = 'variant_studio_term_errors_';
	private const COLUMN            = 'variant_studio_swatch';

	/**
	 * Registers admin hooks.
	 *
	 * @return void
	 */
	public static function register(): void {
		add_action( 'woocommerce_after_add_attribute_fields', array( self::class, 'render_add_attribute' ) );
		add_action( 'woocommerce_after_edit_attribute_fields', array( self::class, 'render_edit_attribute' ) );
		add_action( 'woocommerce_attribute_added', array( self::class, 'save_attribute' ) );
		add_action( 'woocommerce_attribute_updated', array( self::class, 'save_attribute' ) );
		add_action( 'woocommerce_attribute_deleted', array( self::class, 'forget_attribute' ) );
		add_action( 'admin_init', array( self::class, 'register_term_hooks' ) );
		add_filter( 'pre_insert_term', array( self::class, 'check_new_term' ), 10, 2 );
		add_action( 'created_term', array( self::class, 'save_term' ), 10, 3 );
		add_action( 'edited_term', array( self::class, 'save_term' ), 10, 3 );
		add_action( 'admin_notices', array( self::class, 'errors_notice' ) );
		add_action( 'admin_enqueue_scripts', array( self::class, 'enqueue' ) );
	}

	/**
	 * Adds the form fields and the list column to every global attribute taxonomy.
	 *
	 * @return void
	 */
	public static function register_term_hooks(): void {
		if ( ! function_exists( 'wc_get_attribute_taxonomy_names' ) ) {
			return;
		}
		foreach ( wc_get_attribute_taxonomy_names() as $taxonomy ) {
			add_action( $taxonomy . '_add_form_fields', array( self::class, 'render_add_term' ) );
			add_action( $taxonomy . '_edit_form_fields', array( self::class, 'render_edit_term' ) );
			add_filter( 'manage_edit-' . $taxonomy . '_columns', array( self::class, 'add_column' ) );
			add_filter( 'manage_' . $taxonomy . '_custom_column', array( self::class, 'render_column' ), 10, 3 );
		}
	}

	/**
	 * Swatch type choices for an attribute.
	 *
	 * @return array<string,string>
	 */
	private static function type_choices(): array {
		$labels  = array(
			Schema::TYPE_BUTTON => __( 'Text button', 'makeonce-variation-tiles' ),
			Schema::TYPE_COLOR  => __( 'Color', 'makeonce-variation-tiles' ),
			Schema::TYPE_IMAGE  => __( 'Image', 'makeonce-variation-tiles' ),
		);
		$default = Store::settings()['default_type'];
		return array(
			/* translators: %s: swatch type of the plugin settings, e.g. "Text button". */
			Schema::TYPE_INHERIT => sprintf( __( 'Use plugin default (%s)', 'makeonce-variation-tiles' ), $labels[ $default ] ?? $labels[ Schema::TYPE_BUTTON ] ),
		) + $labels;
	}

	/**
	 * Select with the swatch type of an attribute.
	 *
	 * @param string $current Current value.
	 * @return void
	 */
	private static function type_select( string $current ): void {
		wp_nonce_field( self::ATTR_NONCE_ACTION, self::ATTR_NONCE_FIELD, false );
		echo '<select name="' . esc_attr( self::TYPE_INPUT ) . '" id="' . esc_attr( self::TYPE_INPUT ) . '">';
		foreach ( self::type_choices() as $value => $label ) {
			echo '<option value="' . esc_attr( $value ) . '"' . selected( $current, $value, false ) . '>' . esc_html( $label ) . '</option>';
		}
		echo '</select>';
		echo '<p class="description">' . esc_html__( 'How the values of this attribute look on product pages. A product can still use its own type. Set colors and images in "Configure terms".', 'makeonce-variation-tiles' ) . '</p>';
	}

	/**
	 * Field on the "Add new attribute" form.
	 *
	 * @return void
	 */
	public static function render_add_attribute(): void {
		echo '<div class="form-field"><label for="' . esc_attr( self::TYPE_INPUT ) . '">' . esc_html__( 'Variation Tiles swatch type', 'makeonce-variation-tiles' ) . '</label>';
		self::type_select( Schema::TYPE_INHERIT );
		echo '</div>';
	}

	/**
	 * Field on the "Edit attribute" form.
	 *
	 * @return void
	 */
	public static function render_edit_attribute(): void {
		// Display only: the attribute ID selects which saved value is shown; saving checks a nonce.
		$id      = isset( $_GET['edit'] ) ? absint( $_GET['edit'] ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$current = Store::attribute_types()[ $id ] ?? Schema::TYPE_INHERIT;
		echo '<tr class="form-field"><th scope="row" valign="top"><label for="' . esc_attr( self::TYPE_INPUT ) . '">' . esc_html__( 'Variation Tiles swatch type', 'makeonce-variation-tiles' ) . '</label></th><td>';
		self::type_select( $current );
		echo '</td></tr>';
	}

	/**
	 * Saves the swatch type after WooCommerce added or updated an attribute from its admin form.
	 *
	 * @param mixed $attribute_id Attribute ID.
	 * @return void
	 */
	public static function save_attribute( $attribute_id ): void {
		$id = is_numeric( $attribute_id ) ? (int) $attribute_id : 0;
		if ( $id <= 0 || ! isset( $_POST[ self::ATTR_NONCE_FIELD ], $_POST[ self::TYPE_INPUT ] ) ) {
			return; // Not our form (REST, import, other plugins): change nothing.
		}
		$nonce = sanitize_text_field( wp_unslash( $_POST[ self::ATTR_NONCE_FIELD ] ) );
		if ( ! wp_verify_nonce( $nonce, self::ATTR_NONCE_ACTION ) || ! current_user_can( 'manage_product_terms' ) ) { // phpcs:ignore WordPress.WP.Capabilities.Unknown -- WooCommerce capability of the Attributes screen.
			return;
		}
		$type = Schema::validate_attribute_type( wp_unslash( $_POST[ self::TYPE_INPUT ] ) ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Checked against an allowlist.
		if ( null === $type ) {
			return; // Invalid value: keep the previous one.
		}
		$types = Store::attribute_types();
		if ( Schema::TYPE_INHERIT === $type ) {
			unset( $types[ $id ] );
		} elseif ( isset( $types[ $id ] ) || count( $types ) < Schema::MAX_ATTRIBUTE_TYPES ) {
			$types[ $id ] = $type;
		} else {
			return; // Map is full: refuse instead of storing an entry that would be ignored on read.
		}
		self::store_types( $types );
	}

	/**
	 * Removes our entry of an attribute WooCommerce has deleted (nothing else is touched).
	 *
	 * @param mixed $attribute_id Attribute ID.
	 * @return void
	 */
	public static function forget_attribute( $attribute_id ): void {
		$id    = is_numeric( $attribute_id ) ? (int) $attribute_id : 0;
		$types = Store::attribute_types();
		if ( isset( $types[ $id ] ) ) {
			unset( $types[ $id ] );
			self::store_types( $types );
		}
	}

	/**
	 * Writes the type map; an empty map is stored as an empty array (the option is removed only on opt-in uninstall).
	 *
	 * @param array<int,string> $types Types.
	 * @return void
	 */
	private static function store_types( array $types ): void {
		if ( Schema::load_attribute_types( get_option( Store::TYPES_OPTION, array() ) ) === $types ) {
			return;
		}
		update_option( Store::TYPES_OPTION, $types );
	}

	/**
	 * Fields on the "Add new" term form.
	 *
	 * @param mixed $taxonomy Taxonomy.
	 * @return void
	 */
	public static function render_add_term( $taxonomy ): void {
		unset( $taxonomy );
		wp_nonce_field( self::TERM_NONCE_ACTION, self::TERM_NONCE_FIELD, false );
		echo '<div class="form-field"><label for="variant-studio-swatch-color">' . esc_html__( 'Swatch color', 'makeonce-variation-tiles' ) . '</label>';
		self::color_input( '' );
		echo '</div><div class="form-field"><label for="variant-studio-swatch-image">' . esc_html__( 'Swatch image', 'makeonce-variation-tiles' ) . '</label>';
		self::image_input( 0 );
		self::term_help();
		echo '</div>';
	}

	/**
	 * Fields on the term edit form.
	 *
	 * @param mixed $term Term being edited.
	 * @return void
	 */
	public static function render_edit_term( $term ): void {
		if ( ! $term instanceof \WP_Term ) {
			return;
		}
		$swatch = Schema::load_term_swatch( get_term_meta( $term->term_id, Store::TERM_META_KEY, true ) );
		echo '<tr class="form-field"><th scope="row"><label for="variant-studio-swatch-color">' . esc_html__( 'Swatch color', 'makeonce-variation-tiles' ) . '</label></th><td>';
		wp_nonce_field( self::TERM_NONCE_ACTION, self::TERM_NONCE_FIELD, false );
		self::color_input( $swatch['color'] ?? '' );
		echo '</td></tr><tr class="form-field"><th scope="row"><label for="variant-studio-swatch-image">' . esc_html__( 'Swatch image', 'makeonce-variation-tiles' ) . '</label></th><td>';
		self::image_input( $swatch['image'] ?? 0 );
		self::term_help();
		echo '</td></tr>';
	}

	/**
	 * Color input (#hex; the color picker is added by the admin script when available).
	 *
	 * @param string $value Current value.
	 * @return void
	 */
	private static function color_input( string $value ): void {
		echo '<input type="text" id="variant-studio-swatch-color" class="variant-studio-color" data-variant-studio-color="1" maxlength="7" pattern="#([0-9a-fA-F]{3}|[0-9a-fA-F]{6})" placeholder="#000000" name="' . esc_attr( self::TERM_INPUT . '[color]' ) . '" value="' . esc_attr( $value ) . '">';
	}

	/**
	 * Image ID input with thumbnail and media button.
	 *
	 * @param int $image_id Current image ID.
	 * @return void
	 */
	private static function image_input( int $image_id ): void {
		$input_id = 'variant-studio-swatch-image';
		echo '<span class="variant-studio-image-thumb" data-variant-studio-thumb="' . esc_attr( $input_id ) . '">';
		if ( $image_id > 0 ) {
			echo wp_get_attachment_image( $image_id, array( 32, 32 ), false, array( 'alt' => '' ) );
		}
		echo '</span> <input type="number" min="1" step="1" class="small-text" id="' . esc_attr( $input_id ) . '" name="' . esc_attr( self::TERM_INPUT . '[image]' ) . '" value="' . esc_attr( $image_id > 0 ? (string) $image_id : '' ) . '">';
		if ( current_user_can( 'upload_files' ) ) {
			echo ' <button type="button" class="button" data-variant-studio-media="' . esc_attr( $input_id ) . '" hidden>' . esc_html__( 'Choose image', 'makeonce-variation-tiles' ) . '</button>';
		}
	}

	/**
	 * Help text under the term fields.
	 *
	 * @return void
	 */
	private static function term_help(): void {
		echo '<p class="description">' . esc_html__( 'Used on every product with this value, unless the product sets its own. The color is used when the swatch type is "Color", the image when it is "Image". Leave empty to keep the standard button.', 'makeonce-variation-tiles' ) . '</p>';
	}

	/**
	 * Raw swatch input of our form after its nonce and the capability were checked, or null when not our request.
	 *
	 * @param string $capability Capability (or meta capability) to check.
	 * @param int    $object_id  Object ID for a meta capability, 0 for a primitive one.
	 * @return mixed|null
	 */
	private static function term_input( string $capability, int $object_id = 0 ) {
		if ( ! isset( $_POST[ self::TERM_NONCE_FIELD ], $_POST[ self::TERM_INPUT ] ) ) {
			return null; // Quick edit, REST, import or another plugin: our data stays as it is.
		}
		$nonce   = sanitize_text_field( wp_unslash( $_POST[ self::TERM_NONCE_FIELD ] ) );
		$allowed = $object_id > 0 ? current_user_can( $capability, $object_id ) : current_user_can( $capability ); // phpcs:ignore WordPress.WP.Capabilities.Undetermined -- Capability of the attribute taxonomy.
		if ( ! wp_verify_nonce( $nonce, self::TERM_NONCE_ACTION ) || ! $allowed ) {
			return null;
		}
		// Values are sanitized here, the fields are then validated one by one against an allowlist.
		return Store::clean_input( wp_unslash( $_POST[ self::TERM_INPUT ] ) ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Sanitized by Store::clean_input().
	}

	/**
	 * Refuses to create a term from the "Add new" form when its swatch is invalid, so the error shows in the form.
	 *
	 * @param mixed $term     Term name or an earlier error.
	 * @param mixed $taxonomy Taxonomy.
	 * @return mixed The term or a WP_Error.
	 */
	public static function check_new_term( $term, $taxonomy ) {
		if ( is_wp_error( $term ) || ! is_string( $taxonomy ) || ! taxonomy_is_product_attribute( $taxonomy ) ) {
			return $term;
		}
		$tax   = get_taxonomy( $taxonomy );
		$input = $tax ? self::term_input( (string) $tax->cap->edit_terms ) : null;
		if ( null === $input ) {
			return $term;
		}
		$errors = Store::clean_errors( Store::schema()->validate_term_swatch( $input )['errors'] );
		if ( array() === $errors ) {
			return $term;
		}
		$texts = array();
		foreach ( array_slice( $errors, 0, 5 ) as $error ) {
			$texts[] = esc_html( Messages::for_error( $error ) ); // The AJAX term form prints this as HTML.
		}
		return new \WP_Error( 'variant_studio_invalid_swatch', __( 'The swatch is not valid, so the value was not added.', 'makeonce-variation-tiles' ) . ' ' . implode( ' ', $texts ) );
	}

	/**
	 * Saves the term swatch when our fields were in the form. All or nothing: an invalid field keeps the stored value.
	 *
	 * @param mixed $term_id  Term ID.
	 * @param mixed $tt_id    Term taxonomy ID.
	 * @param mixed $taxonomy Taxonomy.
	 * @return void
	 */
	public static function save_term( $term_id, $tt_id, $taxonomy ): void {
		unset( $tt_id );
		$term_id = is_numeric( $term_id ) ? (int) $term_id : 0;
		if ( $term_id <= 0 || ! is_string( $taxonomy ) || ! taxonomy_is_product_attribute( $taxonomy ) ) {
			return;
		}
		$input = self::term_input( 'edit_term', $term_id );
		if ( null === $input ) {
			return;
		}
		$result = Store::schema()->validate_term_swatch( $input );
		if ( array() !== $result['errors'] ) {
			set_transient( self::ERRORS_KEY . get_current_user_id(), array_slice( Store::clean_errors( $result['errors'] ), 0, 5 ), 5 * MINUTE_IN_SECONDS );
			return;
		}
		if ( array() === $result['value'] ) {
			delete_term_meta( $term_id, Store::TERM_META_KEY ); // Fields emptied in our form: only our own key.
		} else {
			update_term_meta( $term_id, Store::TERM_META_KEY, $result['value'] );
		}
	}

	/**
	 * Validation errors after saving a term (shown on the next attribute value screen).
	 *
	 * @return void
	 */
	public static function errors_notice(): void {
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		if ( ! $screen || ! is_string( $screen->taxonomy ) || ! taxonomy_is_product_attribute( $screen->taxonomy ) ) {
			return;
		}
		$key    = self::ERRORS_KEY . get_current_user_id();
		$errors = get_transient( $key );
		if ( ! is_array( $errors ) ) {
			return;
		}
		delete_transient( $key );
		echo '<div class="notice notice-error is-dismissible"><p>' . esc_html__( 'The swatch was not saved. The previous swatch is kept.', 'makeonce-variation-tiles' ) . '</p><ul>';
		foreach ( $errors as $error ) {
			if ( is_array( $error ) && isset( $error['code'], $error['field'] ) ) {
				echo '<li>' . esc_html(
					Messages::for_error(
						array(
							'code'  => (string) $error['code'],
							'field' => (string) $error['field'],
						)
					)
				) . '</li>';
			}
		}
		echo '</ul></div>';
	}

	/**
	 * Adds the swatch column after the checkbox column.
	 *
	 * @param mixed $columns Columns.
	 * @return mixed
	 */
	public static function add_column( $columns ) {
		if ( ! is_array( $columns ) ) {
			return $columns;
		}
		$out = array();
		foreach ( $columns as $key => $label ) {
			$out[ $key ] = $label;
			if ( 'cb' === $key ) {
				$out[ self::COLUMN ] = __( 'Swatch', 'makeonce-variation-tiles' );
			}
		}
		if ( ! isset( $out[ self::COLUMN ] ) ) {
			$out = array( self::COLUMN => __( 'Swatch', 'makeonce-variation-tiles' ) ) + $out;
		}
		return $out;
	}

	/**
	 * Swatch preview in the term list.
	 *
	 * @param mixed $content Column content.
	 * @param mixed $column  Column name.
	 * @param mixed $term_id Term ID.
	 * @return mixed
	 */
	public static function render_column( $content, $column, $term_id ) {
		if ( self::COLUMN !== $column ) {
			return $content;
		}
		$swatch = Schema::load_term_swatch( get_term_meta( (int) $term_id, Store::TERM_META_KEY, true ) );
		$html   = '';
		if ( isset( $swatch['color'] ) ) {
			$html .= '<span class="variant-studio-term-color" style="background-color:' . esc_attr( $swatch['color'] ) . '" title="' . esc_attr( $swatch['color'] ) . '"></span>';
		}
		if ( isset( $swatch['image'] ) && wp_attachment_is_image( $swatch['image'] ) ) {
			$html .= wp_get_attachment_image( $swatch['image'], array( 28, 28 ), false, array( 'alt' => '' ) );
		}
		return '' === $html ? '<span aria-hidden="true">&mdash;</span><span class="screen-reader-text">' . esc_html__( 'Not set', 'makeonce-variation-tiles' ) . '</span>' : $html;
	}

	/**
	 * Admin assets on the attribute value screens.
	 *
	 * @return void
	 */
	public static function enqueue(): void {
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		if ( ! $screen || ! in_array( $screen->base, array( 'edit-tags', 'term' ), true ) || ! is_string( $screen->taxonomy ) || ! taxonomy_is_product_attribute( $screen->taxonomy ) ) {
			return;
		}
		wp_enqueue_style( StylePreview::HANDLE, plugins_url( 'assets/css/admin.css', VARIANT_STUDIO_FILE ), array( 'wp-color-picker' ), VARIANT_STUDIO_VERSION );
		$deps = array( 'jquery', 'wp-color-picker' );
		if ( current_user_can( 'upload_files' ) ) {
			wp_enqueue_media();
			$deps[] = 'media-editor';
		}
		wp_enqueue_script( StylePreview::HANDLE, plugins_url( 'assets/js/admin.js', VARIANT_STUDIO_FILE ), $deps, VARIANT_STUDIO_VERSION, array( 'in_footer' => true ) );
		wp_localize_script(
			StylePreview::HANDLE,
			'variantStudioAdmin',
			array(
				'mediaTitle'  => __( 'Choose swatch image', 'makeonce-variation-tiles' ),
				'mediaButton' => __( 'Use this image', 'makeonce-variation-tiles' ),
			)
		);
	}
}
