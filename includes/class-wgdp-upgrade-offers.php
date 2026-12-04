<?php
defined( 'ABSPATH' ) || exit;

/**
 * Upgrade offers: Digital buyers of a show that has not been released (its
 * sales goal is not met) can be emailed a link to upgrade to the show's own
 * DVD or Blu-ray, paying the difference.
 *
 * - The upgrade order sells the show's real disc variation (same SKU, stock
 *   and price as any disc sale). The amount paid for Digital comes off as a
 *   virtual coupon, one per original order line ("upgrade-credit-<order>-<item>"),
 *   so WooCommerce, RepairShopr and the books all show "DVD 26.95, coupon -20.00".
 * - Upgrade lines never count toward a sales goal and carry no digital access:
 *   the buyer keeps that through the original Digital line.
 * - Units are tracked per original order line. Unpaid upgrade checkouts hold
 *   their units for an hour; failed or cancelled upgrade orders free them, and
 *   so does a refund of the upgrade line.
 */
class WGDP_Upgrade_Offers {

	const QUERY_VAR     = 'wgdp_upgrade';
	const CART_KEY      = 'wgdp_upgrade';           // Cart item data: array( 'order' => id, 'item' => id ).
	const ITEM_ORDER    = '_wgdp_upgrade_of_order'; // Upgrade order line: original order id.
	const ITEM_ITEM     = '_wgdp_upgrade_of_item';  // Upgrade order line: original order line id.
	const SRC_META      = '_wgdp_upgrade_src_';     // Upgrade order meta, + original line id.
	const TOKENS_META   = '_wgdp_upgrade_tokens';   // Original order: line id => array( hash, created, expires ).
	const OFFERED_META  = '_wgdp_upgrade_offered';  // Original order: line id => time the offer was emailed.
	const NOTED_META    = '_wgdp_upgrade_noted';    // Upgrade order line: original order was told.
	const COUPON_PREFIX = 'upgrade-credit-';
	const LINK_DAYS     = 180;
	const HOLD_SECONDS  = HOUR_IN_SECONDS;

	private static $instance = null;

	/** @var array Per-request cache of credits by "order-item". */
	private static $credit_cache = array();

	public static function instance() {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	private function __construct() {
		// The emailed link.
		add_action( 'template_redirect', array( $this, 'handle_link' ), 5 );

		// Cart and coupon.
		add_filter( 'woocommerce_get_shop_coupon_data', array( $this, 'virtual_coupon' ), 10, 2 );
		add_filter( 'woocommerce_coupon_get_items_to_apply', array( $this, 'coupon_items_to_apply' ), 10, 2 );
		add_filter( 'woocommerce_coupon_is_valid_for_product', array( $this, 'coupon_valid_for_product' ), 20, 4 );
		add_action( 'woocommerce_cart_loaded_from_session', array( $this, 'sync_cart_coupons' ), 20 );
		add_action( 'woocommerce_removed_coupon', array( $this, 'keep_credit' ) );
		add_filter( 'woocommerce_get_item_data', array( $this, 'cart_item_data' ), 10, 2 );
		add_action( 'woocommerce_check_cart_items', array( $this, 'check_cart' ) );

		// Checkout.
		add_action( 'woocommerce_checkout_create_order_line_item', array( $this, 'tag_order_line' ), 10, 4 );
		add_action( 'woocommerce_after_checkout_validation', array( $this, 'validate_classic_checkout' ), 10, 2 );
		add_action( 'woocommerce_store_api_checkout_update_order_from_request', array( $this, 'validate_store_api_checkout' ), 5, 1 );

		// After payment, and refunds.
		foreach ( array( 'processing', 'completed', 'on-hold' ) as $status ) {
			add_action( 'woocommerce_order_status_' . $status, array( $this, 'on_upgrade_order_paid' ), 30 );
		}
		add_action( 'woocommerce_order_refunded', array( $this, 'on_original_reduced' ), 30 );
		add_action( 'woocommerce_order_status_refunded', array( $this, 'on_original_reduced' ), 30 );
		add_action( 'woocommerce_order_status_cancelled', array( $this, 'on_original_reduced' ), 30 );

		// Admin.
		add_action( 'wp_ajax_wgdp_send_upgrade_offers', array( $this, 'ajax_send_offers' ) );
	}

	/* ------------------------------------------------------------------
	 * Helpers used across the plugin.
	 * ------------------------------------------------------------------ */

	/** Whether an order line is an upgrade (sold through an upgrade link). */
	public static function is_upgrade_item( $item ) {
		return $item instanceof WC_Order_Item_Product && '' !== (string) $item->get_meta( self::ITEM_ITEM );
	}

	/** Whether a cart line is an upgrade. */
	public static function is_upgrade_cart_item( $cart_item ) {
		return is_array( $cart_item ) && ! empty( $cart_item[ self::CART_KEY ] );
	}

	/** The coupon code that carries the credit for an original order line. */
	public static function coupon_code( $order_id, $item_id ) {
		return self::COUPON_PREFIX . absint( $order_id ) . '-' . absint( $item_id );
	}

	/** @return int[]|null array( order_id, item_id ) for an upgrade credit code. */
	private static function parse_code( $code ) {
		if ( is_string( $code ) && preg_match( '/^' . preg_quote( self::COUPON_PREFIX, '/' ) . '(\d+)-(\d+)$/', strtolower( (string) $code ), $m ) ) {
			return array( (int) $m[1], (int) $m[2] );
		}
		return null;
	}

	/** array( order, item ) an upgrade cart line or order line refers to, or null. */
	private static function ref_of( $line ) {
		if ( $line instanceof WC_Order_Item_Product ) {
			return self::is_upgrade_item( $line )
				? array( (int) $line->get_meta( self::ITEM_ORDER ), (int) $line->get_meta( self::ITEM_ITEM ) )
				: null;
		}
		if ( self::is_upgrade_cart_item( $line ) ) {
			return array( (int) ( $line[ self::CART_KEY ]['order'] ?? 0 ), (int) ( $line[ self::CART_KEY ]['item'] ?? 0 ) );
		}
		return null;
	}

	/** A line item of this order (WC_Order::get_item() would load any order's item). */
	private static function order_item( $order, $item_id ) {
		$item = $order ? $order->get_item( absint( $item_id ) ) : null;
		return ( $item instanceof WC_Order_Item_Product && (int) $item->get_order_id() === (int) $order->get_id() ) ? $item : null;
	}

	/**
	 * Credit per unit: what is still paid for the line (after any discount and
	 * refunds) per unit still held, but never more than one unit originally
	 * cost (a $0 refund of one copy must not double the other's credit).
	 * Rounded down to the cent so the credit for all units never exceeds what
	 * was paid.
	 */
	private static function unit_credit( $order, $item ) {
		$units = max( 0, (int) $item->get_quantity() - abs( (int) $order->get_qty_refunded_for_item( $item->get_id() ) ) );
		$paid  = (float) $item->get_total() - abs( (float) $order->get_total_refunded_for_item( $item->get_id() ) );
		if ( $units <= 0 || $paid <= 0 ) {
			return 0.0;
		}
		$factor = pow( 10, wc_get_price_decimals() );
		$each   = min( $paid / $units, (float) $item->get_total() / max( 1, (int) $item->get_quantity() ) );
		return floor( round( $each * $factor, 6 ) ) / $factor;
	}

	/* ------------------------------------------------------------------
	 * Eligibility.
	 * ------------------------------------------------------------------ */

	/**
	 * An original order line that can be upgraded.
	 *
	 * @return array|WP_Error Keys: order, item, product_id, variation_id, units, credit, show.
	 */
	public static function get_source( $order_id, $item_id ) {
		$order = wc_get_order( $order_id );
		$item  = self::order_item( $order, $item_id );
		if ( ! $item || self::is_upgrade_item( $item ) ) {
			return new WP_Error( 'wgdp_upgrade_not_found', __( 'This upgrade link is not valid.', 'woo-gdrive-permission' ) );
		}
		if ( ! in_array( $order->get_status(), array( 'processing', 'completed' ), true ) ) {
			return new WP_Error( 'wgdp_upgrade_order_status', __( 'This order can no longer be upgraded. Please contact us.', 'woo-gdrive-permission' ) );
		}

		$product_id   = (int) $item->get_product_id();
		$variation_id = (int) $item->get_variation_id();
		// A paid digital-only line that counts toward the show's goal (Digital,
		// not Digital Test or a disc), and that was actually counted.
		$counted = json_decode( (string) $order->get_meta( '_wgdp_qty_counted_items' ), true );
		if ( ! $variation_id
			|| WGDP_Product_Meta::item_requires_shipping( $product_id, $variation_id )
			|| ! WGDP_Product_Meta::variation_qualifies_for_digital( $product_id, $variation_id )
			|| ! WGDP_Release_Gate::variation_counts_toward_product_threshold( $product_id, $variation_id )
			|| ! is_array( $counted ) || ! in_array( (int) $item_id, array_map( 'intval', $counted ), true ) ) {
			return new WP_Error( 'wgdp_upgrade_not_eligible', __( 'This item cannot be upgraded.', 'woo-gdrive-permission' ) );
		}

		$units  = max( 0, (int) $item->get_quantity() - abs( (int) $order->get_qty_refunded_for_item( $item_id ) ) );
		$credit = self::unit_credit( $order, $item );
		if ( $units <= 0 || $credit <= 0 ) {
			return new WP_Error( 'wgdp_upgrade_refunded', __( 'This item was refunded, so it cannot be upgraded.', 'woo-gdrive-permission' ) );
		}

		if ( WGDP_Release_Gate::is_item_released( $product_id, $variation_id ) ) {
			return new WP_Error( 'wgdp_upgrade_released', __( 'Good news: this show has now been released, so your digital copy is on its way and the upgrade offer has ended.', 'woo-gdrive-permission' ) );
		}

		return array(
			'order'        => $order,
			'item'         => $item,
			'product_id'   => $product_id,
			'variation_id' => $variation_id,
			'units'        => $units,
			'credit'       => $credit,
			'show'         => get_the_title( $product_id ),
		);
	}

	/**
	 * Disc variations of a show that can be offered.
	 *
	 * @return array variation_id => array( 'label' => string, 'price' => float ).
	 */
	public static function get_targets( $product_id ) {
		$product = wc_get_product( $product_id );
		$targets = array();
		if ( ! $product || ! $product->is_type( 'variable' ) ) {
			return $targets;
		}
		foreach ( $product->get_children() as $vid ) {
			$variation = wc_get_product( $vid );
			if ( ! $variation || 'publish' !== $variation->get_status() || ! $variation->is_purchasable() || ! $variation->is_in_stock()
				|| ! WGDP_Product_Meta::item_requires_shipping( $product_id, $vid ) ) {
				continue;
			}
			$targets[ (int) $vid ] = array(
				'label' => wc_get_formatted_variation( $variation, true, false, false ),
				'price' => (float) $variation->get_price(),
			);
		}
		return $targets;
	}

	/**
	 * Units of an original line already taken by upgrade orders: paid ones,
	 * on-hold ones, and unpaid checkouts from the last hour.
	 *
	 * @param int  $item_id    Original order line id.
	 * @param int  $exclude    An upgrade order to leave out (the one being checked out).
	 * @param bool $paid_only  Only count orders that are paid or on hold.
	 */
	public static function used_units( $item_id, $exclude = 0, $paid_only = false ) {
		$statuses = $paid_only ? array( 'wc-processing', 'wc-completed', 'wc-on-hold' ) : array( 'wc-processing', 'wc-completed', 'wc-on-hold', 'wc-pending', 'wc-checkout-draft' );
		$orders   = wc_get_orders( array(
			'type'       => 'shop_order',
			'limit'      => -1,
			'status'     => $statuses,
			'meta_query' => array( array( 'key' => self::SRC_META . absint( $item_id ), 'compare' => 'EXISTS' ) ), // phpcs:ignore WordPress.DB.SlowDBQuery
		) );
		$used = 0;
		foreach ( $orders as $order ) {
			if ( (int) $exclude === (int) $order->get_id() ) {
				continue;
			}
			if ( in_array( $order->get_status(), array( 'pending', 'checkout-draft' ), true ) ) {
				$touched = $order->get_date_modified() ?: $order->get_date_created();
				if ( ! $touched || $touched->getTimestamp() < time() - self::HOLD_SECONDS ) {
					continue;
				}
			}
			foreach ( $order->get_items() as $line ) {
				if ( (int) $line->get_meta( self::ITEM_ITEM ) === (int) $item_id ) {
					$used += max( 0, (int) $line->get_quantity() - abs( (int) $order->get_qty_refunded_for_item( $line->get_id() ) ) );
				}
			}
		}
		return $used;
	}

	/** Units of an original line in the current cart, optionally leaving one cart line out. */
	private static function units_in_cart( $item_id, $skip_key = '' ) {
		$units = 0;
		if ( function_exists( 'WC' ) && WC()->cart ) {
			foreach ( WC()->cart->get_cart() as $key => $line ) {
				$ref = self::ref_of( $line );
				if ( $ref && $ref[1] === (int) $item_id && $key !== $skip_key ) {
					$units += (int) $line['quantity'];
				}
			}
		}
		return $units;
	}

	/** The draft/awaiting-payment order of the current session, if any. */
	private static function session_order_id() {
		if ( ! function_exists( 'WC' ) || ! WC()->session ) {
			return 0;
		}
		foreach ( array( 'store_api_draft_order', 'order_awaiting_payment' ) as $key ) {
			$order = wc_get_order( absint( WC()->session->get( $key, 0 ) ) );
			if ( $order && in_array( $order->get_status(), array( 'checkout-draft', 'pending', 'failed' ), true ) ) {
				return $order->get_id();
			}
		}
		return 0;
	}

	/* ------------------------------------------------------------------
	 * Links.
	 * ------------------------------------------------------------------ */

	/** Issue a new link token for an original line (the previous one stops working). */
	private static function issue_token( $order_id, $item_id ) {
		$token = rtrim( strtr( base64_encode( random_bytes( 24 ) ), '+/', '-_' ), '=' );
		$saved = WGDP_DB::with_named_lock( 'wgdp_upgrade_tokens_' . absint( $order_id ), 5, function () use ( $order_id, $item_id, $token ) {
			$order = wc_get_order( $order_id );
			if ( ! $order ) {
				return false;
			}
			$tokens = json_decode( (string) $order->get_meta( self::TOKENS_META ), true );
			$tokens = is_array( $tokens ) ? $tokens : array();
			$tokens[ (string) absint( $item_id ) ] = array(
				'hash'    => hash( 'sha256', $token ),
				'created' => time(),
				'expires' => time() + self::LINK_DAYS * DAY_IN_SECONDS,
			);
			$order->update_meta_data( self::TOKENS_META, wp_json_encode( $tokens ) );
			$order->save();
			return true;
		}, false );
		return $saved ? $token : false;
	}

	private static function token_is_valid( $order, $item_id, $token ) {
		$tokens = json_decode( (string) $order->get_meta( self::TOKENS_META ), true );
		$record = is_array( $tokens ) ? ( $tokens[ (string) absint( $item_id ) ] ?? null ) : null;
		return is_array( $record ) && ! empty( $record['hash'] ) && (int) ( $record['expires'] ?? 0 ) > time()
			&& hash_equals( (string) $record['hash'], hash( 'sha256', (string) $token ) );
	}

	/** Client IP, following X-Forwarded-For only through proxies listed in the wgdp_trusted_proxies filter. */
	private static function client_ip() {
		$ip      = isset( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) : '';
		$trusted = (array) apply_filters( 'wgdp_trusted_proxies', array() );
		if ( $ip && in_array( $ip, $trusted, true ) && isset( $_SERVER['HTTP_X_FORWARDED_FOR'] ) ) {
			$chain = array_reverse( array_values( array_filter( array_map( 'trim', explode( ',', sanitize_text_field( wp_unslash( $_SERVER['HTTP_X_FORWARDED_FOR'] ) ) ) ) ) ) );
			foreach ( $chain as $hop ) {
				if ( ! in_array( $hop, $trusted, true ) ) {
					$ip = $hop;
					break;
				}
			}
		}
		return $ip ?: 'unknown';
	}

	public static function link_url( $order_id, $item_id, $token, $variation_id ) {
		return add_query_arg(
			array(
				self::QUERY_VAR => absint( $order_id ) . '-' . absint( $item_id ) . '-' . $token,
				'format'        => absint( $variation_id ),
			),
			home_url( '/' )
		);
	}

	/** The emailed link: check it, put the upgrade in the cart and go to checkout. */
	public function handle_link() {
		if ( empty( $_GET[ self::QUERY_VAR ] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- emailed link, authenticated by its token.
			return;
		}
		header( 'Referrer-Policy: no-referrer' );
		nocache_headers();
		if ( ! defined( 'DONOTCACHEPAGE' ) ) {
			define( 'DONOTCACHEPAGE', true );
		}

		$raw = sanitize_text_field( wp_unslash( $_GET[ self::QUERY_VAR ] ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$vid = absint( $_GET['format'] ?? 0 ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$ip  = self::client_ip();

		$result = null;
		$order  = null;
		if ( ! WGDP_DB::consume_rate_limit( 'upgrade_link_' . $ip, 30, HOUR_IN_SECONDS ) ) {
			$result = new WP_Error( 'wgdp_upgrade_rate', __( 'Too many attempts. Please try again later.', 'woo-gdrive-permission' ) );
		} elseif ( ! preg_match( '/^(\d+)-(\d+)-([A-Za-z0-9_-]{20,})$/', $raw, $m ) ) {
			$result = new WP_Error( 'wgdp_upgrade_bad_link', __( 'This upgrade link is not valid.', 'woo-gdrive-permission' ) );
		} else {
			$order = wc_get_order( (int) $m[1] );
			if ( ! $order || ! self::token_is_valid( $order, (int) $m[2], $m[3] ) ) {
				$result = new WP_Error( 'wgdp_upgrade_bad_link', __( 'This upgrade link is not valid or has expired. Please contact us.', 'woo-gdrive-permission' ) );
			} else {
				$result = $this->add_to_cart( (int) $m[1], (int) $m[2], $vid );
			}
		}

		// A first visit has no session yet: start one so the notice survives the
		// redirect (not for rate-limited requests, which get no notice).
		if ( 'wgdp_upgrade_rate' !== ( is_wp_error( $result ) ? $result->get_error_code() : '' ) && function_exists( 'WC' ) && WC()->session && ! WC()->session->has_session() ) {
			WC()->session->set_customer_session_cookie( true );
		}
		if ( is_wp_error( $result ) ) {
			wc_add_notice( $result->get_error_message(), 'error' );
			// The show's page prints the notice. Only a valid link may reveal which
			// show it is for; anything else goes to the shop page.
			$valid  = $order && isset( $m[3] ) && self::token_is_valid( $order, (int) $m[2], $m[3] );
			$item   = $valid ? self::order_item( $order, (int) $m[2] ) : null;
			$target = $item instanceof WC_Order_Item_Product && $item->get_product_id() && 'publish' === get_post_status( $item->get_product_id() )
				? get_permalink( $item->get_product_id() )
				: ( wc_get_page_permalink( 'shop' ) ?: home_url( '/' ) );
		} else {
			wc_add_notice( $result, 'success' );
			$target = wc_get_checkout_url();
		}
		wp_safe_redirect( $target );
		exit;
	}

	/**
	 * Put an upgrade in the cart.
	 *
	 * @return string|WP_Error Success message.
	 */
	public function add_to_cart( $order_id, $item_id, $variation_id ) {
		$source = self::get_source( $order_id, $item_id );
		if ( is_wp_error( $source ) ) {
			return $source;
		}
		$targets = self::get_targets( $source['product_id'] );
		if ( ! isset( $targets[ $variation_id ] ) ) {
			return new WP_Error( 'wgdp_upgrade_format', __( 'That format is not available right now. Please contact us.', 'woo-gdrive-permission' ) );
		}
		if ( ! WC()->cart ) {
			return new WP_Error( 'wgdp_upgrade_cart', __( 'Your cart could not be opened. Please try again.', 'woo-gdrive-permission' ) );
		}
		if ( WC()->session && ! WC()->session->has_session() ) {
			WC()->session->set_customer_session_cookie( true );
		}

		// Already in the cart: just go to checkout.
		foreach ( WC()->cart->get_cart() as $line ) {
			$ref = self::ref_of( $line );
			if ( $ref && $ref[1] === (int) $item_id && (int) $line['variation_id'] === (int) $variation_id ) {
				return __( 'Your upgrade is in your cart.', 'woo-gdrive-permission' );
			}
		}

		$in_cart = self::units_in_cart( $item_id );
		$left    = $source['units'] - self::used_units( $item_id, self::session_order_id() ) - $in_cart;
		if ( $left <= 0 ) {
			if ( $in_cart > 0 ) {
				return new WP_Error( 'wgdp_upgrade_used', __( 'Your cart already has an upgrade for every copy in this order. To choose a different format, remove the upgrade from your cart and open the link again.', 'woo-gdrive-permission' ) );
			}
			if ( $source['units'] - self::used_units( $item_id, 0, true ) > 0 ) {
				return new WP_Error( 'wgdp_upgrade_used', __( 'An upgrade checkout for this order was started in another browser within the last hour. Please finish it there, or try again in an hour.', 'woo-gdrive-permission' ) );
			}
			return new WP_Error( 'wgdp_upgrade_used', __( 'This order has already been upgraded. If you think this is wrong, please contact us.', 'woo-gdrive-permission' ) );
		}

		$variation = wc_get_product( $variation_id );
		$key       = WC()->cart->add_to_cart(
			$source['product_id'],
			$left,
			$variation_id,
			$variation ? $variation->get_variation_attributes() : array(),
			array( self::CART_KEY => array( 'order' => (int) $order_id, 'item' => (int) $item_id ) )
		);
		if ( ! $key ) {
			return new WP_Error( 'wgdp_upgrade_cart', __( 'The upgrade could not be added to your cart. Please contact us.', 'woo-gdrive-permission' ) );
		}
		$this->sync_cart_coupons( WC()->cart );

		// Fill in the checkout from the original order for guests (a signed-in
		// customer has their own saved addresses).
		if ( ! is_user_logged_in() && WC()->customer ) {
			$order = $source['order'];
			$props = array();
			foreach ( array( 'first_name', 'last_name', 'company', 'address_1', 'address_2', 'city', 'state', 'postcode', 'country', 'phone', 'email' ) as $field ) {
				$billing = 'get_billing_' . $field;
				if ( is_callable( array( $order, $billing ) ) && '' !== (string) $order->$billing() ) {
					$props[ 'billing_' . $field ] = $order->$billing();
				}
				$shipping = 'get_shipping_' . $field;
				if ( is_callable( array( $order, $shipping ) ) ) {
					$value = (string) $order->$shipping();
					$props[ 'shipping_' . $field ] = '' !== $value ? $value : ( 'email' === $field ? '' : (string) ( $props[ 'billing_' . $field ] ?? '' ) );
				}
			}
			unset( $props['shipping_email'] );
			WC()->customer->set_props( $props );
			WC()->customer->save();
		}

		return sprintf(
			/* translators: 1: format, e.g. DVD, 2: show name, 3: order number */
			__( 'The %1$s of %2$s is in your cart, with the credit from order #%3$s applied.', 'woo-gdrive-permission' ),
			$targets[ $variation_id ]['label'],
			$source['show'],
			$source['order']->get_order_number()
		);
	}

	/* ------------------------------------------------------------------
	 * Coupon (the credit) and cart.
	 * ------------------------------------------------------------------ */

	/** Credit per unit for an original line (order and line only; eligibility is checked elsewhere). */
	private static function credit_for( $order_id, $item_id ) {
		$key = $order_id . '-' . $item_id;
		if ( ! array_key_exists( $key, self::$credit_cache ) ) {
			$order = wc_get_order( $order_id );
			$item  = self::order_item( $order, $item_id );
			self::$credit_cache[ $key ] = ( $item && ! self::is_upgrade_item( $item ) ) ? self::unit_credit( $order, $item ) : 0.0;
		}
		return self::$credit_cache[ $key ];
	}

	/** The credit is a coupon that only exists in code. */
	public function virtual_coupon( $data, $code ) {
		$ref = self::parse_code( $code );
		if ( false !== $data || ! $ref ) {
			return $data;
		}
		$credit = self::credit_for( $ref[0], $ref[1] );
		if ( $credit <= 0 ) {
			return $data;
		}
		return array(
			'discount_type'  => 'fixed_product',
			'amount'         => $credit,
			'individual_use' => false,
			'description'    => sprintf( 'Upgrade credit for Digital in order #%d', $ref[0] ),
		);
	}

	/** The credit applies only to its own upgrade line; other coupons never apply to upgrade lines. */
	public function coupon_items_to_apply( $items, $coupon ) {
		$mine = self::parse_code( $coupon->get_code() );
		return array_filter( $items, function ( $item ) use ( $mine ) {
			$ref = self::ref_of( $item->object );
			return $mine ? ( $ref && $ref === $mine ) : ! $ref;
		} );
	}

	public function coupon_valid_for_product( $valid, $product, $coupon, $values ) {
		$mine = self::parse_code( $coupon->get_code() );
		$ref  = self::ref_of( $values );
		if ( $mine ) {
			return $ref && $ref === $mine;
		}
		return $ref ? false : $valid;
	}

	/**
	 * Keep each upgrade line's credit applied, and drop a credit whose line has
	 * gone. Runs whenever the cart is loaded, classic or block checkout.
	 */
	public function sync_cart_coupons( $cart ) {
		if ( ! $cart instanceof WC_Cart ) {
			return;
		}
		$wanted = array();
		foreach ( $cart->get_cart() as $line ) {
			$ref = self::ref_of( $line );
			if ( $ref ) {
				$wanted[ self::coupon_code( $ref[0], $ref[1] ) ] = true;
			}
		}
		$applied = $cart->get_applied_coupons();
		$keep    = array_values( array_filter( $applied, function ( $code ) use ( $wanted ) {
			return ! self::parse_code( $code ) || isset( $wanted[ strtolower( $code ) ] );
		} ) );
		foreach ( array_keys( $wanted ) as $code ) {
			if ( ! in_array( $code, array_map( 'strtolower', $keep ), true ) ) {
				$keep[] = $code;
			}
		}
		if ( $keep !== $applied ) {
			$cart->set_applied_coupons( $keep );
		}
	}

	/** The credit can't be removed on its own: put it straight back while its upgrade is in the cart. */
	public function keep_credit( $code ) {
		if ( self::parse_code( $code ) && WC()->cart ) {
			$this->sync_cart_coupons( WC()->cart );
		}
	}

	public function cart_item_data( $data, $cart_item ) {
		$ref = self::ref_of( $cart_item );
		if ( $ref ) {
			$order    = wc_get_order( $ref[0] );
			$data[]   = array(
				'key'   => __( 'Upgrade from order', 'woo-gdrive-permission' ),
				'value' => '#' . ( $order ? $order->get_order_number() : $ref[0] ),
			);
		}
		return $data;
	}

	/** Cart checks (classic cart/checkout and the Store API): still eligible, within the units left. */
	public function check_cart() {
		if ( ! WC()->cart ) {
			return;
		}
		foreach ( WC()->cart->get_cart() as $key => $line ) {
			$error = $this->line_error( $line, $key, self::session_order_id() );
			if ( $error ) {
				wc_add_notice( $error, 'error' );
			}
		}
	}

	/** Why an upgrade cart line can't be bought, or ''. */
	private function line_error( $line, $cart_key, $exclude_order ) {
		$ref = self::ref_of( $line );
		if ( ! $ref ) {
			return '';
		}
		$source = self::get_source( $ref[0], $ref[1] );
		if ( is_wp_error( $source ) ) {
			return $source->get_error_message() . ' ' . __( 'Please remove the upgrade from your cart.', 'woo-gdrive-permission' );
		}
		if ( (int) $line['product_id'] !== $source['product_id'] ) {
			return __( 'This upgrade is not valid. Please remove it from your cart.', 'woo-gdrive-permission' );
		}
		if ( ! isset( self::get_targets( $source['product_id'] )[ (int) $line['variation_id'] ] ) ) {
			return __( 'This format of the upgrade is not available right now. Please remove it from your cart, or contact us.', 'woo-gdrive-permission' );
		}
		$left = $source['units'] - self::used_units( $ref[1], $exclude_order ) - self::units_in_cart( $ref[1], $cart_key );
		if ( (int) $line['quantity'] > $left ) {
			return $left > 0
				/* translators: %d: number of copies */
				? sprintf( _n( 'Only %d copy can be upgraded. Please lower the quantity of the upgrade.', 'Only %d copies can be upgraded. Please lower the quantity of the upgrade.', $left, 'woo-gdrive-permission' ), $left )
				: __( 'This order has already been upgraded. Please remove the upgrade from your cart.', 'woo-gdrive-permission' );
		}
		return '';
	}

	/* ------------------------------------------------------------------
	 * Checkout.
	 * ------------------------------------------------------------------ */

	/** Mark the order line and the order (both checkouts create lines through this hook). */
	public function tag_order_line( $item, $cart_item_key, $values, $order ) {
		$ref = self::ref_of( $values );
		if ( ! $ref ) {
			return;
		}
		$original = wc_get_order( $ref[0] );
		$item->add_meta_data( self::ITEM_ORDER, $ref[0], true );
		$item->add_meta_data( self::ITEM_ITEM, $ref[1], true );
		$item->add_meta_data( __( 'Upgrade from order', 'woo-gdrive-permission' ), '#' . ( $original ? $original->get_order_number() : $ref[0] ), true );
		$order->update_meta_data( self::SRC_META . $ref[1], (string) $ref[0] );
	}

	/** Check the order being placed: every upgrade line still allowed and carrying its credit. */
	private function order_errors( WC_Order $order ) {
		$errors  = array();
		$coupons = array_map( 'strtolower', $order->get_coupon_codes() );
		$by_src  = array();
		foreach ( $order->get_items() as $item ) {
			$ref = self::ref_of( $item );
			if ( ! $ref ) {
				continue;
			}
			if ( ! in_array( self::coupon_code( $ref[0], $ref[1] ), $coupons, true ) ) {
				$errors[] = __( 'The upgrade credit is missing. Please open the upgrade link from your email again.', 'woo-gdrive-permission' );
				continue;
			}
			$by_src[ $ref[1] ] = array( $ref[0], ( $by_src[ $ref[1] ][1] ?? 0 ) + (int) $item->get_quantity() );
		}
		foreach ( $by_src as $item_id => $pair ) {
			// Serialised per original line: two checkouts can't both take the last unit.
			$error = WGDP_DB::with_named_lock( 'wgdp_upgrade_src_' . $item_id, 10, function () use ( $pair, $item_id, $order ) {
				$source = self::get_source( $pair[0], $item_id );
				if ( is_wp_error( $source ) ) {
					return $source->get_error_message();
				}
				$left = $source['units'] - self::used_units( $item_id, $order->get_id() );
				return $pair[1] > $left ? __( 'This order has already been upgraded. Please remove the upgrade from your cart.', 'woo-gdrive-permission' ) : '';
			}, __( 'Please try again in a moment.', 'woo-gdrive-permission' ) );
			if ( $error ) {
				$errors[] = $error;
			}
		}
		return array_unique( $errors );
	}

	/** Classic checkout: the order doesn't exist yet, so check the cart. */
	public function validate_classic_checkout( $data, $errors ) {
		if ( ! WC()->cart ) {
			return;
		}
		$exclude = self::session_order_id();
		foreach ( WC()->cart->get_cart() as $key => $line ) {
			$ref = self::ref_of( $line );
			if ( ! $ref ) {
				continue;
			}
			$error = WGDP_DB::with_named_lock( 'wgdp_upgrade_src_' . $ref[1], 10, function () use ( $line, $key, $exclude ) {
				return $this->line_error( $line, $key, $exclude );
			}, __( 'Please try again in a moment.', 'woo-gdrive-permission' ) );
			if ( $error ) {
				$errors->add( 'wgdp_upgrade', $error );
			}
			if ( ! in_array( self::coupon_code( $ref[0], $ref[1] ), array_map( 'strtolower', WC()->cart->get_applied_coupons() ), true ) ) {
				$errors->add( 'wgdp_upgrade', __( 'The upgrade credit is missing. Please open the upgrade link from your email again.', 'woo-gdrive-permission' ) );
			}
		}
	}

	/** Block checkout: the draft order holds the lines (and, saved, reserves the units). */
	public function validate_store_api_checkout( $order ) {
		if ( ! $order instanceof WC_Order ) {
			return;
		}
		$errors = $this->order_errors( $order );
		if ( $errors ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- returned as JSON by the Store API.
			throw new \Automattic\WooCommerce\StoreApi\Exceptions\RouteException( 'wgdp_upgrade_invalid', implode( ' ', $errors ), 400 );
		}
	}

	/* ------------------------------------------------------------------
	 * After payment and refunds.
	 * ------------------------------------------------------------------ */

	/** Note the upgrade on the original order, and alert the admin if a line was upgraded twice. */
	public function on_upgrade_order_paid( $order_id ) {
		$order = wc_get_order( $order_id );
		if ( ! $order ) {
			return;
		}
		foreach ( $order->get_items() as $item ) {
			$ref = self::ref_of( $item );
			if ( ! $ref ) {
				continue;
			}
			$original  = wc_get_order( $ref[0] );
			$orig_item = self::order_item( $original, $ref[1] );
			if ( 'on-hold' !== $order->get_status() && 'yes' !== $item->get_meta( self::NOTED_META ) ) {
				if ( $original ) {
					$original->add_order_note( sprintf(
						'WGDP: %1$d × %2$s upgraded to %3$s in order #%4$s.',
						(int) $item->get_quantity(),
						$orig_item ? $orig_item->get_name() : 'Digital',
						$item->get_name(),
						$order->get_order_number()
					) );
				}
				$order->add_order_note( sprintf( 'WGDP: Upgrade of order #%s. The credit for the Digital purchase is the %s coupon line. This line does not count toward the sales goal and has no digital access of its own.', $original ? $original->get_order_number() : $ref[0], self::coupon_code( $ref[0], $ref[1] ) ) );
				$item->update_meta_data( self::NOTED_META, 'yes' );
				$item->save();
			}
			$this->check_over_upgraded( $ref[0], $ref[1] );
		}
	}

	/** Refund or cancel of an original order: alert if it now has more upgrades than units. */
	public function on_original_reduced( $order_id ) {
		$order = wc_get_order( $order_id );
		if ( ! $order ) {
			return;
		}
		foreach ( $order->get_items() as $item ) {
			if ( ! self::is_upgrade_item( $item ) && $order->get_meta( self::TOKENS_META ) ) {
				$this->check_over_upgraded( $order_id, $item->get_id() );
			}
		}
	}

	private function check_over_upgraded( $order_id, $item_id ) {
		$used = self::used_units( $item_id, 0, true );
		if ( $used <= 0 ) {
			return;
		}
		$order = wc_get_order( $order_id );
		$item  = self::order_item( $order, $item_id );
		$units = 0;
		if ( $item && in_array( $order->get_status(), array( 'processing', 'completed' ), true ) ) {
			$units = max( 0, (int) $item->get_quantity() - abs( (int) $order->get_qty_refunded_for_item( $item_id ) ) );
		}
		if ( $used <= $units ) {
			return;
		}
		$key = 'wgdp_upgrade_alert_' . $item_id . '_' . $used . '_' . $units;
		if ( get_transient( $key ) ) {
			return;
		}
		set_transient( $key, 1, DAY_IN_SECONDS );
		$message = sprintf(
			'Order #%1$s has %2$d paid disc upgrade(s) for "%3$s", but only %4$d unit(s) of that Digital purchase are still paid for (refunded, cancelled, or upgraded twice). Please check the upgrade orders and refund or charge as needed.',
			$order ? $order->get_order_number() : $order_id,
			$used,
			$item ? $item->get_name() : 'Digital',
			$units
		);
		if ( $order ) {
			$order->add_order_note( 'WGDP: ' . $message );
		}
		WGDP_Notification_Email::send_admin_upgrade_alert( $message );
	}

	/* ------------------------------------------------------------------
	 * Admin: the "Send upgrade offers" button.
	 * ------------------------------------------------------------------ */

	/** Original Digital lines of a show that could be upgraded now. @return array[] get_source() results. */
	public static function eligible_sources( $product_id ) {
		global $wpdb;
		$product = wc_get_product( $product_id );
		if ( ! $product || ! $product->is_type( 'variable' ) ) {
			return array();
		}
		$rows = $wpdb->get_results( $wpdb->prepare( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			"SELECT oi.order_item_id, oi.order_id FROM {$wpdb->prefix}woocommerce_order_items oi
			INNER JOIN {$wpdb->prefix}woocommerce_order_itemmeta pm ON pm.order_item_id = oi.order_item_id AND pm.meta_key = '_product_id' AND pm.meta_value = %d
			WHERE oi.order_item_type = 'line_item' ORDER BY oi.order_id",
			$product_id
		), ARRAY_A );
		$sources = array();
		foreach ( $rows as $row ) {
			$source = self::get_source( (int) $row['order_id'], (int) $row['order_item_id'] );
			if ( ! is_wp_error( $source ) ) {
				$source['left'] = $source['units'] - self::used_units( (int) $row['order_item_id'] );
				$sources[]      = $source;
			}
		}
		return $sources;
	}

	/** The box under the release status on a show's Drive panel. */
	public static function render_admin_box( $product_id ) {
		$product = wc_get_product( $product_id );
		if ( ! $product || ! $product->is_type( 'variable' ) ) {
			return;
		}
		$sources = self::eligible_sources( $product_id );
		$waiting = 0;
		$offered = 0;
		foreach ( $sources as $source ) {
			if ( $source['left'] > 0 ) {
				$waiting++;
				$sent = json_decode( (string) $source['order']->get_meta( self::OFFERED_META ), true );
				if ( is_array( $sent ) && isset( $sent[ (string) $source['item']->get_id() ] ) ) {
					$offered++;
				}
			}
		}
		$targets = self::get_targets( $product_id );
		?>
		<p class="form-field wgdp-upgrade-offers">
			<label><?php esc_html_e( 'Disc upgrade offers', 'woo-gdrive-permission' ); ?></label>
			<span class="description">
				<?php
				if ( ! $sources ) {
					esc_html_e( 'No paid Digital orders are waiting on this show.', 'woo-gdrive-permission' );
				} else {
					echo esc_html( sprintf(
						/* translators: 1: number of Digital orders, 2: number already sent an offer */
						__( '%1$d Digital order line(s) can be upgraded to a disc; %2$d already sent an offer.', 'woo-gdrive-permission' ),
						$waiting,
						$offered
					) );
				}
				if ( ! $targets ) {
					echo ' ' . esc_html__( 'There is no DVD or Blu-ray option to offer (none is published and in stock or on backorder).', 'woo-gdrive-permission' );
				}
				?>
			</span>
			<?php if ( $waiting && $targets ) : ?>
				<br><button type="button" class="button wgdp-send-upgrade-offers-btn" data-product-id="<?php echo esc_attr( $product_id ); ?>"><?php esc_html_e( 'Send upgrade offers', 'woo-gdrive-permission' ); ?></button>
				<label style="float:none;width:auto;margin-left:8px;"><input type="checkbox" class="wgdp-upgrade-resend" value="1"> <?php esc_html_e( 'Also resend to buyers already sent an offer', 'woo-gdrive-permission' ); ?></label>
			<?php endif; ?>
		</p>
		<?php
	}

	public function ajax_send_offers() {
		check_ajax_referer( 'wgdp_admin_nonce', 'nonce' );
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_send_json_error( 'Permission denied.' );
		}
		$product_id = absint( $_POST['product_id'] ?? 0 );
		$resend     = ! empty( $_POST['resend'] );
		if ( ! $product_id ) {
			wp_send_json_error( 'Missing product ID.' );
		}
		$result = WGDP_DB::with_named_lock( 'wgdp_upgrade_send_' . $product_id, 1, function () use ( $product_id, $resend ) {
			return self::send_offers( $product_id, $resend );
		}, new WP_Error( 'wgdp_busy', 'Offers for this show are already being sent.' ) );
		if ( is_wp_error( $result ) ) {
			wp_send_json_error( $result->get_error_message() );
		}
		wp_send_json_success( $result );
	}

	/**
	 * Email the offer to every eligible Digital buyer of a show.
	 *
	 * @return array|WP_Error Keys: sent, skipped, failed, message.
	 */
	public static function send_offers( $product_id, $resend = false ) {
		$targets = self::get_targets( $product_id );
		if ( ! $targets ) {
			return new WP_Error( 'wgdp_upgrade_no_targets', 'This show has no DVD or Blu-ray option to offer (none is published and in stock or on backorder).' );
		}
		if ( function_exists( 'set_time_limit' ) ) {
			set_time_limit( 300 ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
		}
		$sent    = 0;
		$skipped = 0;
		$failed  = array();
		foreach ( self::eligible_sources( $product_id ) as $source ) {
			$order   = $source['order'];
			$item_id = $source['item']->get_id();
			$offered = json_decode( (string) $order->get_meta( self::OFFERED_META ), true );
			$offered = is_array( $offered ) ? $offered : array();
			if ( $source['left'] <= 0 || ( ! $resend && isset( $offered[ (string) $item_id ] ) ) ) {
				$skipped++;
				continue;
			}
			$email = $order->get_billing_email();
			$token = is_email( $email ) ? self::issue_token( $order->get_id(), $item_id ) : false;
			if ( ! $token ) {
				$failed[] = '#' . $order->get_order_number();
				continue;
			}
			$options = array();
			foreach ( $targets as $vid => $target ) {
				$options[] = array(
					'label' => $target['label'],
					'price' => max( 0, $target['price'] - $source['credit'] ),
					'url'   => self::link_url( $order->get_id(), $item_id, $token, $vid ),
				);
			}
			$result = WGDP_Notification_Email::send_upgrade_offer( $email, $order, $source['show'], $source['left'], $options, time() + self::LINK_DAYS * DAY_IN_SECONDS );
			if ( is_wp_error( $result ) ) {
				$failed[] = '#' . $order->get_order_number();
				continue;
			}
			$fresh = wc_get_order( $order->get_id() );
			$map   = json_decode( (string) $fresh->get_meta( self::OFFERED_META ), true );
			$map   = is_array( $map ) ? $map : array();
			$map[ (string) $item_id ] = time();
			$fresh->update_meta_data( self::OFFERED_META, wp_json_encode( $map ) );
			$fresh->add_order_note( sprintf(
				'WGDP: Disc upgrade offer emailed to %1$s for %2$s (%3$s).',
				$email,
				$source['item']->get_name(),
				implode( ', ', array_map( function ( $o ) {
					return $o['label'] . ' ' . html_entity_decode( wp_strip_all_tags( wc_price( $o['price'] ) ) );
				}, $options ) )
			) );
			$fresh->save();
			$sent++;
		}
		$message = sprintf( '%d offer(s) sent.', $sent );
		if ( $skipped ) {
			$message .= sprintf( ' %d skipped (already sent an offer or already upgraded).', $skipped );
		}
		if ( $failed ) {
			$message .= ' Could not send for order(s) ' . implode( ', ', $failed ) . '.';
		}
		return array( 'sent' => $sent, 'skipped' => $skipped, 'failed' => $failed, 'message' => $message );
	}
}
