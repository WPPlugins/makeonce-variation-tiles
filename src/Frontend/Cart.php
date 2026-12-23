<?php
/**
 * Adds the pieces of the tile to the cart in one operation (ADR-022, ADR-026).
 *
 * The tile posts the native variations form with a list of variation ID → quantity (and the values of "Any"
 * attributes). Nothing else from the request is trusted: no prices, no cart item data. Every item is validated
 * before anything is added (E1, E3, E9, E10); items are added with the standard WC()->cart->add_to_cart() at the
 * regular WooCommerce price (E2); when an add fails halfway, the cart session is restored to the state before the
 * operation (E4). A list sent by a form that no longer matches the settings is refused as a whole. Without JavaScript the native form posts no list and WooCommerce handles it as always (E14).
 *
 * @package VariantStudio
 */

namespace MakeOnce\VariantStudio\Frontend;

use Automattic\WooCommerce\StoreApi\Utilities\QuantityLimits;
use MakeOnce\VariantStudio\Config\Schema;

defined( 'ABSPATH' ) || exit;

/**
 * Server side of "Add to cart" for pieces in different variants.
 */
final class Cart {

	/**
	 * Name of the add-to-cart handler (woocommerce_add_to_cart_handler_{name}).
	 */
	public const HANDLER = 'variant_studio_tile';

	/**
	 * POST fields sent by the tile.
	 */
	public const FIELD_ITEMS = 'variant_studio_items';
	public const FIELD_COUNT = 'variant_studio_count';
	public const FIELD_OP    = 'variant_studio_op';

	/**
	 * Marks the native add to cart sent by the tile (one variant, several pieces).
	 */
	public const FIELD_SINGLE = 'variant_studio_single';

	/**
	 * Technical limit of different items (variation + values) in one operation (ADR-022 p. 5).
	 */
	public const MAX_ITEMS = 50;

	/**
	 * Most pieces (sum of all quantities) in one operation, the same as the rows of the tile.
	 */
	public const MAX_PIECES = 50;

	/**
	 * Most attribute values accepted in one item.
	 */
	public const MAX_ATTRIBUTES = 20;

	/**
	 * Most bytes of the JSON list (50 items with many attributes fit easily).
	 */
	private const MAX_JSON = 131072;

	/**
	 * Product chosen by handler() for the current request (the product ID filter of WooCommerce runs once).
	 *
	 * @var \WC_Product|null
	 */
	private static ?\WC_Product $product = null;

	/**
	 * Session key of the recent operation tokens (a resent form adds nothing twice, E5).
	 */
	private const SESSION_OP = 'variant_studio_recent_ops';

	/**
	 * How many tokens are remembered.
	 */
	private const MAX_OPS = 20;

	/**
	 * Hooks the handler into the native WooCommerce add-to-cart flow (WC_Form_Handler::add_to_cart_action).
	 *
	 * @return void
	 */
	public static function register(): void {
		add_filter( 'woocommerce_add_to_cart_handler', array( self::class, 'handler' ), 10, 2 );
		add_action( 'woocommerce_add_to_cart_handler_' . self::HANDLER, array( self::class, 'handle_request' ) );
		add_filter( 'woocommerce_add_to_cart_validation', array( self::class, 'check_single' ), 20, 4 );
	}

	/**
	 * Filter callback: the same stock reservation check for one variant sent by the tile through the native form.
	 * WooCommerce alone would accept the pieces and the cart or checkout would lower their number later.
	 *
	 * @param mixed $passed       Result of the earlier validation.
	 * @param mixed $product_id   Product ID.
	 * @param mixed $quantity     Quantity.
	 * @param mixed $variation_id Variation ID.
	 * @return mixed
	 */
	public static function check_single( $passed, $product_id = 0, $quantity = 0, $variation_id = 0 ) {
		if ( ! $passed || ! isset( $_POST[ self::FIELD_SINGLE ] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Only adds a stock check, like the WooCommerce form.
			return $passed;
		}
		$id = absint( $variation_id );
		if ( 0 === $id && isset( $_POST['variation_id'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Missing -- As above.
			$id = absint( wp_unslash( $_POST['variation_id'] ) ); // phpcs:ignore WordPress.Security.NonceVerification.Missing -- An AJAX add of a theme may validate the parent only.
		}
		$product = wc_get_product( $id > 0 ? $id : absint( $product_id ) );
		if ( ! $product instanceof \WC_Product || ! WC()->cart instanceof \WC_Cart ) {
			return $passed;
		}
		$in_cart = WC()->cart->get_cart_item_quantities();
		if ( self::reservations_leave( $product, (float) $quantity + (float) ( $in_cart[ $product->get_stock_managed_by_id() ] ?? 0 ) ) ) {
			return $passed;
		}
		wc_add_notice( self::no_stock( $product ), 'error' );
		return false;
	}

	/**
	 * Whether the stock not reserved by other orders (checkout holds, unpaid orders) covers the pieces. True when
	 * nothing is reserved: WooCommerce then decides alone.
	 *
	 * @param \WC_Product $product  Product or variation.
	 * @param float       $required Pieces of this stock owner in the cart after the operation.
	 * @return bool
	 */
	private static function reservations_leave( \WC_Product $product, float $required ): bool {
		if ( ! $product->managing_stock() || $product->backorders_allowed() ) {
			return true;
		}
		$own  = self::own_order();
		$held = (float) wc_get_held_stock_quantity( $product, $own );
		// The Store API leaves out only the checkout draft, so an unpaid order counts there: both readings must pass.
		$session = WC()->session;
		$draft   = $session instanceof \WC_Session ? absint( $session->get( 'store_api_draft_order' ) ) : 0;
		if ( $draft !== $own ) {
			$held = max( $held, (float) wc_get_held_stock_quantity( $product, $draft ) );
		}
		return $held <= 0 || (float) $product->get_stock_quantity() >= $held + $required;
	}

	/**
	 * The customer's own unpaid order or checkout draft, as WC_Cart::check_cart_item_stock() excludes it (the Store
	 * API differs, see reservations_leave()).
	 *
	 * @return int 0 when there is none.
	 */
	private static function own_order(): int {
		$session = WC()->session;
		if ( ! $session instanceof \WC_Session ) {
			return 0;
		}
		$own = absint( $session->get( 'order_awaiting_payment' ) );
		return $own > 0 ? $own : absint( $session->get( 'store_api_draft_order' ) );
	}

	/**
	 * Message for too little stock.
	 *
	 * @param \WC_Product $product Product or variation.
	 * @return string
	 */
	private static function no_stock( \WC_Product $product ): string {
		/* translators: %s: product name with the variant. */
		return sprintf( __( 'There is not enough stock of %s for the chosen number of pieces.', 'makeonce-variation-tiles' ), esc_html( wp_strip_all_tags( $product->get_name() ) ) );
	}

	/**
	 * Filter callback: takes over every POST that carries the list of items of the tile, also when the settings have
	 * changed since the page was loaded - WooCommerce would otherwise add only the variant of the native fields.
	 *
	 * @param mixed $type    Handler type.
	 * @param mixed $product Product being added.
	 * @return mixed
	 */
	public static function handler( $type, $product ) {
		if ( ! $product instanceof \WC_Product ) {
			return $type;
		}
		$method = isset( $_SERVER['REQUEST_METHOD'] ) ? strtoupper( sanitize_key( wp_unslash( $_SERVER['REQUEST_METHOD'] ) ) ) : '';
		if ( 'POST' !== $method || ! isset( $_POST[ self::FIELD_ITEMS ] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Missing -- No nonce, like the WooCommerce form (ADR-022 p. 9, E5).
			return $type;
		}
		self::$product = $product;
		return self::HANDLER;
	}

	/**
	 * Action callback: adds the posted items and redirects like WooCommerce does after a successful add.
	 *
	 * @param mixed $url Redirect URL passed by WooCommerce.
	 * @return void
	 */
	public static function handle_request( $url = false ): void {
		// The product that passed the tile-mode check in handler(), not a second run of the product ID filter.
		$product       = self::$product;
		self::$product = null;
		if ( ! $product instanceof \WC_Product ) {
			return;
		}
		if ( ! $product instanceof \WC_Product_Variable || ! Swatches::renders_for( $product ) || Schema::DISPLAY_TILE !== Swatches::display_for( $product ) ) {
			self::fail( self::changed() );
			return;
		}
		// Only the three fields of the tile are read; an oversized list is dropped before it is copied.
		$post = array();
		foreach ( array( self::FIELD_ITEMS, self::FIELD_COUNT, self::FIELD_OP ) as $field ) {
			$value = isset( $_POST[ $field ] ) ? wp_unslash( $_POST[ $field ] ) : null; // phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- No nonce like the WooCommerce form (ADR-022 p. 9); every value is validated in add().
			if ( is_string( $value ) && strlen( $value ) <= self::MAX_JSON ) {
				$post[ $field ] = $value;
			}
		}
		if ( 'added' !== self::add( $product, $post ) || 0 !== wc_notice_count( 'error' ) ) {
			return;
		}

		$url = apply_filters( 'woocommerce_add_to_cart_redirect', $url, $product ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Core WooCommerce filter, same as its form handler.
		if ( is_string( $url ) && '' !== $url ) {
			wp_safe_redirect( $url );
			exit;
		}
		if ( 'yes' === get_option( 'woocommerce_cart_redirect_after_add' ) ) {
			wp_safe_redirect( wc_get_cart_url() );
			exit;
		}
	}

	/**
	 * Validates every item and adds them all, or nothing. Notices are added for the customer.
	 *
	 * @param \WC_Product_Variable $product Product of the form.
	 * @param array<mixed>         $post    Unslashed POST data.
	 * @return string "added", "duplicate" (the same operation was already added) or "error".
	 */
	public static function add( \WC_Product_Variable $product, array $post ): string {
		$cart = function_exists( 'WC' ) ? WC()->cart : null;
		if ( ! $cart instanceof \WC_Cart ) {
			return 'error';
		}

		$op      = isset( $post[ self::FIELD_OP ] ) && is_string( $post[ self::FIELD_OP ] ) && 1 === preg_match( '/^[A-Za-z0-9]{16,64}$/', $post[ self::FIELD_OP ] ) ? $post[ self::FIELD_OP ] : '';
		$session = WC()->session;
		if ( '' === $op ) {
			return self::fail( __( 'These pieces cannot be added to the cart.', 'makeonce-variation-tiles' ) ); // The tile always sends it.
		}
		if ( $session instanceof \WC_Session && in_array( $op, (array) $session->get( self::SESSION_OP ), true ) ) {
			wc_add_notice( __( 'These pieces are already in your cart.', 'makeonce-variation-tiles' ), 'notice' );
			return 'duplicate';
		}

		$items = self::parse( $post );
		if ( null === $items ) {
			return self::fail( __( 'Choose a variant for each piece and try again.', 'makeonce-variation-tiles' ) );
		}

		// What reaches the filter is what the product itself offers: unknown attributes and values are refused.
		$items = self::canonical( $product, $items );
		if ( null === $items ) {
			return self::fail( self::changed() );
		}

		/**
		 * Filters the items of one tile operation before validation (ADR-026). The result goes through the same
		 * validation as posted items (variation of this product, purchasable, in stock, attributes, limits).
		 *
		 * @param list<array{variation_id:int,quantity:int,attributes:array<string,string>}> $items   Items.
		 * @param \WC_Product_Variable                                                       $product Product.
		 */
		try {
			$items = self::normalize( apply_filters( 'variant_studio_cart_items', $items, $product ) ); // Must equal Hooks::CART_ITEMS.
		} catch ( \Throwable $e ) {
			self::log( $e );
			return self::fail( __( 'These pieces cannot be added to the cart.', 'makeonce-variation-tiles' ) );
		}
		if ( null === $items ) {
			return self::fail( __( 'Choose a variant for each piece and try again.', 'makeonce-variation-tiles' ) );
		}

		try {
			$valid = self::validate( $product, $items, $cart );
		} catch ( \Throwable $e ) {
			// Nothing was added yet: a filter of another plugin threw while the items were checked.
			self::log( $e );
			return self::fail( __( 'These pieces cannot be added to the cart.', 'makeonce-variation-tiles' ) );
		}
		if ( is_string( $valid ) ) {
			return self::fail( $valid );
		}

		// Each item: validation of other plugins against the cart with the items added so far (E9), then the add.
		// Any failure restores the cart as it was before this operation (E4).
		$before  = $cart->get_cart_contents();
		$removed = $cart->get_removed_cart_contents();
		$coupons = $cart->get_applied_coupons();
		$added   = array();
		$wanted  = array(); // Cart line key => quantity it must have after the whole operation.
		// Lines the Store API keeps as they are now: a rule about the whole cart must not start changing them either.
		$fitting = array();
		foreach ( $before as $key => $line ) {
			try {
				if ( self::line_fits( $line ) ) {
					$fitting[] = $key;
				}
			} catch ( \Throwable $e ) {
				self::log( $e ); // Only this line is left out; the others are still watched.
			}
		}
		foreach ( $valid as $item ) {
			$errors = wc_notice_count( 'error' );
			try {
				$ok = apply_filters( 'woocommerce_add_to_cart_validation', true, $product->get_id(), $item['quantity'], $item['variation_id'], $item['attributes'] ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Core WooCommerce filter, same as its form handler.
			} catch ( \Throwable $e ) {
				// Another plugin threw: the items added so far are taken back and the error is logged for the store.
				self::restore( $cart, $before, $removed, $coupons );
				self::log( $e );
				return self::fail( __( 'These pieces cannot be added to the cart.', 'makeonce-variation-tiles' ) );
			}
			if ( true !== (bool) $ok ) {
				self::restore( $cart, $before, $removed, $coupons );
				return self::fail( wc_notice_count( 'error' ) > $errors ? '' : __( 'These pieces cannot be added to the cart.', 'makeonce-variation-tiles' ) );
			}
			try {
				// WooCommerce unslashes the variation values again: pass them slashed so they stay as validated.
				$key = $cart->add_to_cart( $product->get_id(), $item['quantity'], $item['variation_id'], wp_slash( $item['attributes'] ) );
			} catch ( \Throwable $e ) {
				self::log( $e );
				$key = false;
			}
			// Another plugin changed a quantity while adding (this line or an earlier one): never keep more or fewer
			// pieces than were chosen.
			if ( false !== $key ) {
				$wanted[ $key ] = ( $wanted[ $key ] ?? (float) ( $before[ $key ]['quantity'] ?? 0 ) ) + $item['quantity'];
			}
			if ( false === $key || ! self::has_quantities( $cart, $wanted ) ) {
				self::restore( $cart, $before, $removed, $coupons );
				return self::fail( __( 'Nothing was added to the cart. Please check the pieces and try again.', 'makeonce-variation-tiles' ) );
			}
			$added[ $item['variation_id'] ] = ( $added[ $item['variation_id'] ] ?? 0 ) + $item['quantity'];
		}

		// Quantity rules that depend on the cart line or on the whole cart show up only now: the Store API (cart and
		// checkout blocks, mini-cart) would silently change such a quantity later, so nothing is kept.
		try {
			$fits = self::fits_store_api( $cart, $wanted, $fitting );
		} catch ( \Throwable $e ) {
			self::log( $e );
			$fits = false;
		}
		if ( ! $fits ) {
			self::restore( $cart, $before, $removed, $coupons );
			return self::fail( __( 'Nothing was added to the cart. Please check the pieces and try again.', 'makeonce-variation-tiles' ) );
		}

		if ( $session instanceof \WC_Session ) {
			$ops = array_merge( (array) $session->get( self::SESSION_OP, array() ), array( $op ) );
			$session->set( self::SESSION_OP, array_slice( $ops, -self::MAX_OPS ) );
		}
		wc_add_to_cart_message( $added, true );
		return 'added';
	}

	/**
	 * Whether every line of this operation has exactly the expected quantity.
	 *
	 * @param \WC_Cart            $cart   Cart.
	 * @param array<string,float> $wanted Line key => quantity.
	 * @return bool
	 */
	private static function has_quantities( \WC_Cart $cart, array $wanted ): bool {
		$lines = $cart->get_cart_contents();
		foreach ( $wanted as $key => $quantity ) {
			if ( ! isset( $lines[ $key ] ) || (float) $lines[ $key ]['quantity'] !== (float) $quantity ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * Whether the Store API would keep the quantity of every line of this operation, and of every other line it
	 * kept before the operation.
	 *
	 * @param \WC_Cart            $cart    Cart.
	 * @param array<string,float> $wanted  Line key => quantity.
	 * @param string[]            $fitting Keys of the lines that fitted before the operation.
	 * @return bool
	 */
	private static function fits_store_api( \WC_Cart $cart, array $wanted, array $fitting ): bool {
		if ( ! self::has_quantities( $cart, $wanted ) ) {
			return false;
		}
		$lines = $cart->get_cart_contents();
		foreach ( array_unique( array_merge( array_keys( $wanted ), $fitting ) ) as $key ) {
			if ( isset( $lines[ $key ] ) && ! self::line_fits( $lines[ $key ] ) ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * Whether the Store API would keep the quantity of one cart line, asked of the class it uses itself: filters,
	 * rounding and stock reserved by other orders.
	 *
	 * @param array<string,mixed> $line Cart line.
	 * @return bool
	 */
	private static function line_fits( array $line ): bool {
		if ( ! ( $line['data'] ?? null ) instanceof \WC_Product ) {
			return false;
		}
		if ( ! class_exists( QuantityLimits::class ) ) {
			return true; // validate() still checks the stock.
		}
		// Asked on the real session, so the answer is the one the Store API gives later.
		$quantity = $line['quantity'] ?? 0;
		return (float) ( new QuantityLimits() )->normalize_cart_item_quantity( $quantity, $line ) === (float) $quantity;
	}

	/**
	 * Restores the cart (session and the persistent cart of a logged-in customer) to the state before the operation.
	 *
	 * @param \WC_Cart            $cart    Cart.
	 * @param array<string,mixed> $before  Cart contents before the operation.
	 * @param array<string,mixed> $removed Removed ("undo") lines before the operation.
	 * @param string[]            $coupons Coupons applied before the operation.
	 * @return void
	 */
	private static function restore( \WC_Cart $cart, array $before, array $removed, array $coupons ): void {
		// Public cart operations undo the lines of this operation; WooCommerce then saves the persistent cart of a
		// logged-in customer too (it saved the partial cart after each add).
		foreach ( $cart->get_cart_contents() as $key => $line ) {
			try {
				if ( ! isset( $before[ $key ] ) ) {
					$cart->remove_cart_item( $key );
				} elseif ( (float) $line['quantity'] !== (float) $before[ $key ]['quantity'] ) {
					$cart->set_quantity( $key, $before[ $key ]['quantity'], false );
				}
			} catch ( \Throwable $e ) {
				continue; // A hook of another plugin threw: the contents are still set back below.
			}
		}
		$cart->set_removed_cart_contents( $removed ); // No "undo" entries for lines that were never really added.
		$cart->set_cart_contents( $before );
		$cart->set_applied_coupons( $coupons );
		try {
			$cart->calculate_totals(); // Saves the session (woocommerce_after_calculate_totals).
		} catch ( \Throwable $e ) {
			self::log( $e );
			// The totals of another plugin failed: still save the restored lines in the session, without any hook.
			if ( WC()->session instanceof \WC_Session ) {
				$lines = array();
				foreach ( $before as $key => $line ) {
					unset( $line['data'] );
					$lines[ $key ] = $line;
				}
				WC()->session->set( 'cart', $lines );
				WC()->session->set( 'applied_coupons', $coupons );
			}
		}
		// A line another plugin removed meanwhile is back: save the persistent cart of a logged-in customer again.
		try {
			( new \WC_Cart_Session( $cart ) )->persistent_cart_update();
		} catch ( \Throwable $e ) {
			self::log( $e );
		}
	}

	/**
	 * Reads the posted list. Null when anything is malformed or over the limits (nothing is added then).
	 *
	 * @param array<mixed> $post Unslashed POST data.
	 * @return list<array{variation_id:int,quantity:int,attributes:array<string,string>}>|null
	 */
	public static function parse( array $post ): ?array {
		// One JSON field, not hundreds of inputs: max_input_vars cannot cut the list or the native fields (E3, E4).
		$json  = $post[ self::FIELD_ITEMS ] ?? null;
		$count = $post[ self::FIELD_COUNT ] ?? null;
		if ( ! is_string( $json ) || '' === $json || strlen( $json ) > self::MAX_JSON ) {
			return null;
		}
		$list = json_decode( $json, true, 5 );
		if ( ! is_array( $list ) || array() === $list || count( $list ) > self::MAX_ITEMS || ! array_is_list( $list ) ) {
			return null;
		}
		// The count must match the list (a damaged request is refused, not added in part).
		if ( ! is_string( $count ) || 1 !== preg_match( '/^[1-9][0-9]{0,2}$/', $count ) || count( $list ) !== (int) $count ) {
			return null;
		}

		$items = array();
		foreach ( $list as $entry ) {
			if ( ! is_array( $entry ) || ! isset( $entry['id'], $entry['qty'] ) || ! is_string( $entry['id'] ) || ! is_string( $entry['qty'] ) ) {
				return null;
			}
			if ( 1 !== preg_match( '/^[1-9][0-9]{0,18}$/', $entry['id'] ) || 1 !== preg_match( '/^[1-9][0-9]{0,3}$/', $entry['qty'] ) ) {
				return null;
			}
			$attributes = $entry['attrs'] ?? array();
			if ( ! is_array( $attributes ) ) {
				return null;
			}
			$items[] = array(
				'variation_id' => (int) $entry['id'],
				'quantity'     => (int) $entry['qty'],
				'attributes'   => $attributes,
			);
		}
		return self::normalize( $items );
	}

	/**
	 * Checks the shape of a list of items (posted or returned by the filter). Unknown keys, wrong types and values
	 * over the limits refuse the whole list.
	 *
	 * @param mixed $items Items.
	 * @return list<array{variation_id:int,quantity:int,attributes:array<string,string>}>|null
	 */
	public static function normalize( $items ): ?array {
		if ( ! is_array( $items ) || array() === $items || count( $items ) > self::MAX_ITEMS ) {
			return null;
		}
		$out    = array();
		$pieces = 0;
		foreach ( $items as $item ) {
			if ( ! is_array( $item ) || array( 'attributes', 'quantity', 'variation_id' ) !== self::sorted_keys( $item ) ) {
				return null;
			}
			if ( ! is_int( $item['variation_id'] ) || $item['variation_id'] < 1 || ! is_int( $item['quantity'] ) || $item['quantity'] < 1 || $item['quantity'] > self::MAX_PIECES ) {
				return null;
			}
			$pieces += $item['quantity'];
			if ( $pieces > self::MAX_PIECES ) {
				return null;
			}
			if ( ! is_array( $item['attributes'] ) || count( $item['attributes'] ) > self::MAX_ATTRIBUTES ) {
				return null;
			}
			$attributes = array();
			foreach ( $item['attributes'] as $name => $value ) {
				// Names are what sanitize_title() makes of an attribute name, values are text without markup or control characters. Before the
				// filter add() checks both against the product itself.
				if ( ! is_string( $name ) || ! is_string( $value ) || 1 !== preg_match( '/^attribute_[a-z0-9_%.\-]+$/iD', $name ) || strlen( $name ) > 200 || strlen( $value ) > 400 || 1 !== preg_match( '//u', $value ) || 1 === preg_match( '/[\x00-\x1F\x7F]|<\/?[a-z!?][^>]*>/i', $value ) ) {
					return null;
				}
				$attributes[ $name ] = $value;
			}
			$out[] = array(
				'variation_id' => $item['variation_id'],
				'quantity'     => $item['quantity'],
				'attributes'   => $attributes,
			);
		}
		return $out;
	}

	/**
	 * Validates all items against the product, stock and the cart; merges items of the same variation and values.
	 *
	 * @param \WC_Product_Variable                                                       $product Product.
	 * @param list<array{variation_id:int,quantity:int,attributes:array<string,string>}> $items   Items.
	 * @param \WC_Cart                                                                   $cart    Cart.
	 * @return list<array{variation_id:int,quantity:int,attributes:array<string,string>}>|string Items or an error.
	 */
	public static function validate( \WC_Product_Variable $product, array $items, \WC_Cart $cart ) {
		$cannot = __( 'These pieces cannot be added to the cart.', 'makeonce-variation-tiles' );
		if ( ! $product->exists() || ! ( 'publish' === $product->get_status() || current_user_can( 'edit_post', $product->get_id() ) ) ) {
			return $cannot;
		}

		if ( null === Tile::quantity_max( $product ) ) {
			return self::changed(); // A minimum or a step set for the whole product after the page was loaded.
		}

		$merged     = array();
		$variations = array();
		foreach ( $items as $item ) {
			$variation = wc_get_product( $item['variation_id'] );
			if ( ! $variation instanceof \WC_Product_Variation || $variation->get_parent_id() !== $product->get_id() ) {
				return $cannot; // E1: not a variation of this product (or missing).
			}
			// A disabled variation is not on the product page: its name must not come back in a message.
			if ( 'publish' !== $variation->get_status() && ! current_user_can( 'edit_post', $variation->get_id() ) ) {
				return $cannot;
			}
			$name = esc_html( wp_strip_all_tags( $variation->get_name() ) );
			if ( ! $variation->is_purchasable() || ! $variation->is_in_stock() ) {
				/* translators: %s: product name with the variant. */
				return sprintf( __( '%s cannot be bought right now.', 'makeonce-variation-tiles' ), $name );
			}
			// A fixed value of the variation differs from the chosen one: the product was edited after the page load.
			foreach ( $variation->get_variation_attributes() as $key => $fixed ) {
				if ( '' !== (string) $fixed && isset( $item['attributes'][ $key ] ) && (string) $fixed !== $item['attributes'][ $key ] ) {
					return self::changed();
				}
			}
			$attributes = self::attributes( $product, $variation, $item['attributes'] );
			if ( null === $attributes ) {
				/* translators: %s: product name with the variant. */
				return sprintf( __( 'Choose a valid option of %s.', 'makeonce-variation-tiles' ), $name ); // E10.
			}
			if ( array() !== array_diff_key( $item['attributes'], $attributes ) ) {
				return self::changed(); // A chosen attribute is no longer used by this product.
			}
			$key = $item['variation_id'] . '|' . wp_json_encode( $attributes );
			if ( isset( $merged[ $key ] ) ) {
				$merged[ $key ]['quantity'] += $item['quantity'];
			} else {
				$merged[ $key ] = array(
					'variation_id' => $item['variation_id'],
					'quantity'     => $item['quantity'],
					'attributes'   => $attributes,
				);
			}
			$variations[ $item['variation_id'] ] = $variation;
		}

		// Quantities per variation and per stock owner (a variation can use the stock of the parent).
		$per_variation = array();
		$per_stock     = array();
		foreach ( $merged as $item ) {
			$id                   = $item['variation_id'];
			$owner                = $variations[ $id ]->get_stock_managed_by_id();
			$per_variation[ $id ] = ( $per_variation[ $id ] ?? 0 ) + $item['quantity'];
			$per_stock[ $owner ]  = ( $per_stock[ $owner ] ?? 0 ) + $item['quantity'];
		}
		$in_cart  = $cart->get_cart_item_quantities();
		$in_items = array();
		foreach ( $cart->get_cart_contents() as $line ) {
			$line_id              = (int) ( $line['variation_id'] ?? 0 );
			$in_items[ $line_id ] = ( $in_items[ $line_id ] ?? 0 ) + (float) ( $line['quantity'] ?? 0 );
		}

		// The same variation as the current native form would get for these values, with the data of that form
		// (other plugins can set limits only there, with woocommerce_available_variation).
		$form = self::form_data( $product, $merged, $variations );
		if ( null === $form ) {
			return self::changed();
		}
		foreach ( $per_variation as $id => $quantity ) {
			$variation = $variations[ $id ];
			$name      = esc_html( wp_strip_all_tags( $variation->get_name() ) );
			if ( $variation->is_sold_individually() && ( $quantity > 1 || isset( $in_items[ $id ] ) ) ) {
				/* translators: %s: product name with the variant. */
				return sprintf( __( 'Only one piece of %s can be bought per order.', 'makeonce-variation-tiles' ), $name ); // E9.
			}
			$max = Tile::quantity_max( $variation );
			if ( null === $max ) {
				return self::changed(); // A minimum or a step: the tile does not offer this product.
			}
			$owner    = $variation->get_stock_managed_by_id();
			$required = $per_stock[ $owner ] + (float) ( $in_cart[ $owner ] ?? 0 );
			if ( ( $variation->managing_stock() && ! $variation->has_enough_stock( $required ) ) || ! self::reservations_leave( $variation, $required ) ) {
				return self::no_stock( $variation );
			}
			if ( $quantity + ( $in_items[ $id ] ?? 0 ) > $max ) {
				/* translators: 1: maximum number of pieces, 2: product name with the variant. */
				return sprintf( _n( 'You can buy at most %1$d piece of %2$s.', 'You can buy at most %1$d pieces of %2$s.', $max, 'makeonce-variation-tiles' ), $max, $name );
			}
		}
		foreach ( $merged as $key => $item ) {
			$data = $form[ $key ];
			$name = esc_html( wp_strip_all_tags( $variations[ $item['variation_id'] ]->get_name() ) );
			if ( empty( $data['is_purchasable'] ?? true ) || empty( $data['is_in_stock'] ?? true ) || empty( $data['variation_is_active'] ?? true ) || empty( $data['variation_is_visible'] ?? true ) ) {
				/* translators: %s: product name with the variant. */
				return sprintf( __( '%s cannot be bought right now.', 'makeonce-variation-tiles' ), $name );
			}
			$min = $data['min_qty'] ?? 1;
			$max = $data['max_qty'] ?? '';
			if ( is_numeric( $min ) && $item['quantity'] < (float) $min ) {
				return $cannot;
			}
			if ( is_numeric( $max ) && $max > 0 && $item['quantity'] > (float) $max ) {
				/* translators: 1: maximum number of pieces, 2: product name with the variant. */
				return sprintf( _n( 'You can buy at most %1$d piece of %2$s.', 'You can buy at most %1$d pieces of %2$s.', (int) $max, 'makeonce-variation-tiles' ), (int) $max, $name );
			}
		}

		return array_values( $merged );
	}

	/**
	 * For every item the data the current native form would have for its values. Null when the form would match
	 * another variation (the product was changed after the page was loaded, also below the AJAX threshold).
	 *
	 * @param \WC_Product_Variable                                                               $product    Product.
	 * @param array<string,array{variation_id:int,quantity:int,attributes:array<string,string>}> $items      Items.
	 * @param array<int,\WC_Product_Variation>                                                   $variations Variations of the items.
	 * @return array<string,array<string,mixed>>|null
	 */
	private static function form_data( \WC_Product_Variable $product, array $items, array $variations ): ?array {
		$server = Tile::matches_on_server( $product );
		$store  = $server ? \WC_Data_Store::load( 'product' ) : null;
		$list   = $server ? array() : $product->get_available_variations(); // The list the form carries, in its order.
		$out    = array();
		foreach ( $items as $key => $item ) {
			$data = null;
			if ( $server ) {
				if ( (int) $store->find_matching_product_variation( $product, $item['attributes'] ) === $item['variation_id'] ) {
					$data = $product->get_available_variation( $variations[ $item['variation_id'] ] );
				}
			} else {
				foreach ( $list as $candidate ) {
					foreach ( (array) ( $candidate['attributes'] ?? array() ) as $attribute => $value ) {
						if ( '' !== (string) $value && isset( $item['attributes'][ $attribute ] ) && (string) $value !== $item['attributes'][ $attribute ] ) {
							continue 2;
						}
					}
					$data = (int) ( $candidate['variation_id'] ?? 0 ) === $item['variation_id'] ? $candidate : null;
					break;
				}
			}
			if ( ! is_array( $data ) ) {
				return null;
			}
			$out[ $key ] = $data;
		}
		return $out;
	}

	/**
	 * Values of all variation attributes of one item, the same way WooCommerce checks them in WC_Cart::add_to_cart():
	 * a fixed value comes from the variation, an "Any" value must be one of the product's values (E10).
	 *
	 * @param \WC_Product_Variable  $product   Product.
	 * @param \WC_Product_Variation $variation Variation.
	 * @param array<string,string>  $posted    Posted values.
	 * @return array<string,string>|null
	 */
	private static function attributes( \WC_Product_Variable $product, \WC_Product_Variation $variation, array $posted ): ?array {
		$fixed  = $variation->get_variation_attributes();
		$values = array();
		foreach ( $product->get_attributes() as $attribute ) {
			if ( ! $attribute instanceof \WC_Product_Attribute || ! $attribute->get_variation() ) {
				continue;
			}
			$key   = 'attribute_' . sanitize_title( $attribute->get_name() );
			$valid = isset( $fixed[ $key ] ) ? (string) $fixed[ $key ] : '';
			if ( '' !== $valid ) {
				$values[ $key ] = $valid; // A fixed value always comes from the variation; a posted one is ignored.
				continue;
			}
			$value = isset( $posted[ $key ] ) ? self::canonical_value( $attribute, $posted[ $key ] ) : null;
			if ( null === $value ) {
				return null;
			}
			$values[ $key ] = $value;
		}
		return $values;
	}

	/**
	 * The value of an attribute as the product has it, for a posted one, the way WooCommerce reads it in the form
	 * handler. Null when the product does not offer it.
	 *
	 * @param \WC_Product_Attribute $attribute Attribute of the product.
	 * @param string                $posted    Posted value.
	 * @return string|null
	 */
	private static function canonical_value( \WC_Product_Attribute $attribute, string $posted ): ?string {
		$value = $attribute->is_taxonomy()
			? sanitize_title( $posted )
			: html_entity_decode( wc_clean( $posted ), ENT_QUOTES, get_bloginfo( 'charset' ) );

		return '' !== $value && in_array( $value, array_map( 'strval', $attribute->get_slugs() ), true ) ? $value : null;
	}

	/**
	 * Replaces the posted attribute names and values with those of the product; anything it does not offer refuses
	 * the whole list.
	 *
	 * @param \WC_Product_Variable                                                       $product Product.
	 * @param list<array{variation_id:int,quantity:int,attributes:array<string,string>}> $items   Items.
	 * @return list<array{variation_id:int,quantity:int,attributes:array<string,string>}>|null
	 */
	private static function canonical( \WC_Product_Variable $product, array $items ): ?array {
		$known = array();
		foreach ( $product->get_attributes() as $attribute ) {
			if ( $attribute instanceof \WC_Product_Attribute && $attribute->get_variation() ) {
				$known[ 'attribute_' . sanitize_title( $attribute->get_name() ) ] = $attribute;
			}
		}
		foreach ( $items as $index => $item ) {
			$attributes = array();
			foreach ( $item['attributes'] as $name => $value ) {
				$name = (string) $name;
				$real = isset( $known[ $name ] ) ? self::canonical_value( $known[ $name ], $value ) : null;
				if ( null === $real ) {
					return null;
				}
				$attributes[ $name ] = $real;
			}
			$items[ $index ]['attributes'] = $attributes;
		}

		return $items;
	}

	/**
	 * Sorted keys of an array.
	 *
	 * @param array<mixed> $item Item.
	 * @return list<int|string>
	 */
	private static function sorted_keys( array $item ): array {
		$keys = array_keys( $item );
		sort( $keys, SORT_STRING );
		return $keys;
	}

	/**
	 * Message for a form that does not match the current product or settings any more.
	 *
	 * @return string
	 */
	private static function changed(): string {
		return __( 'The product options have changed. Reload the page and choose the pieces again.', 'makeonce-variation-tiles' );
	}

	/**
	 * Logs an error of another plugin (WooCommerce > Status > Logs); the customer does not see its text.
	 *
	 * @param \Throwable $error Error.
	 * @return void
	 */
	private static function log( \Throwable $error ): void {
		wc_get_logger()->error( get_class( $error ) . ': ' . $error->getMessage() . ' (' . $error->getFile() . ':' . $error->getLine() . ')', array( 'source' => 'variant-studio' ) );
	}

	/**
	 * Adds an error notice (if any) and reports the failure.
	 *
	 * @param string $message Message (already escaped values inside).
	 * @return string
	 */
	private static function fail( string $message ): string {
		if ( '' !== $message ) {
			wc_add_notice( $message, 'error' );
		}
		return 'error';
	}
}
