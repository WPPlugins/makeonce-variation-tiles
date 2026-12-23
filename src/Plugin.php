<?php
/**
 * Plugin bootstrap.
 *
 * @package VariantStudio
 */

namespace MakeOnce\VariantStudio;

defined( 'ABSPATH' ) || exit;

/**
 * Boots the plugin when the environment meets the requirements.
 */
final class Plugin {

	/**
	 * Booted instance.
	 *
	 * @var Plugin|null
	 */
	private static ?Plugin $instance = null;

	/**
	 * Unmet requirement codes collected at boot.
	 *
	 * @var string[]
	 */
	private static array $errors = array();

	/**
	 * Entry point on plugins_loaded. Never throws and never fatals when WooCommerce is missing.
	 *
	 * @return void
	 */
	public static function boot(): void {
		if ( null !== self::$instance ) {
			return;
		}

		$wc_version   = defined( 'WC_VERSION' ) && class_exists( 'WooCommerce', false ) ? (string) WC_VERSION : null;
		self::$errors = Requirements::check(
			(string) get_bloginfo( 'version' ),
			$wc_version,
			VARIANT_STUDIO_MIN_WP,
			VARIANT_STUDIO_MIN_WC
		);

		if ( array() !== self::$errors ) {
			add_action( 'admin_notices', array( self::class, 'requirements_notice' ) );
			return;
		}

		self::$instance = new self();

		if ( is_admin() ) {
			Admin\SettingsPage::register();
			Admin\ProductPanel::register();
			Admin\AttributeSwatches::register();
			Admin\StylePreview::register();
		}
		if ( ! is_admin() || wp_doing_ajax() ) {
			Frontend\Swatches::register();
			Frontend\Tile::register();
			Frontend\Cart::register();
		}

		/**
		 * Fires once after Variation Tiles has booted.
		 *
		 * @param Plugin $plugin Plugin instance.
		 */
		do_action( 'variant_studio_loaded', self::$instance ); // Must equal Hooks::LOADED.
	}

	/**
	 * Declares WooCommerce feature compatibility. Variation Tiles never reads or writes orders or checkout; it adds
	 * items to the cart only through the standard WooCommerce cart API in Frontend\Cart (tile, ADR-026).
	 *
	 * @return void
	 */
	public static function declare_compatibility(): void {
		if ( ! class_exists( \Automattic\WooCommerce\Utilities\FeaturesUtil::class ) ) {
			return;
		}
		\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'custom_order_tables', VARIANT_STUDIO_FILE, true );
		\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'cart_checkout_blocks', VARIANT_STUDIO_FILE, true );
	}

	/**
	 * Returns the booted instance or null when requirements are not met.
	 *
	 * @return Plugin|null
	 */
	public static function instance(): ?Plugin {
		return self::$instance;
	}

	/**
	 * Plugin version.
	 *
	 * @return string
	 */
	public function version(): string {
		return VARIANT_STUDIO_VERSION;
	}

	/**
	 * Admin notice listing unmet requirements. Shown only to users who manage plugins.
	 *
	 * @return void
	 */
	public static function requirements_notice(): void {
		if ( ! current_user_can( 'activate_plugins' ) ) {
			return;
		}

		$messages = array();
		foreach ( self::$errors as $code ) {
			switch ( $code ) {
				case Requirements::ERROR_WC_MISSING:
					$messages[] = __( 'Variation Tiles requires WooCommerce. Install and activate WooCommerce to use it.', 'makeonce-variation-tiles' );
					break;
				case Requirements::ERROR_WC_VERSION:
					/* translators: %s: minimum WooCommerce version. */
					$messages[] = sprintf( __( 'Variation Tiles requires WooCommerce %s or newer.', 'makeonce-variation-tiles' ), VARIANT_STUDIO_MIN_WC );
					break;
				case Requirements::ERROR_WP_VERSION:
					/* translators: %s: minimum WordPress version. */
					$messages[] = sprintf( __( 'Variation Tiles requires WordPress %s or newer.', 'makeonce-variation-tiles' ), VARIANT_STUDIO_MIN_WP );
					break;
			}
		}

		foreach ( $messages as $message ) {
			printf( '<div class="notice notice-error"><p>%s</p></div>', esc_html( $message ) );
		}
	}
}
