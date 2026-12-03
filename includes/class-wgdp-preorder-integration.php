<?php
defined( 'ABSPATH' ) || exit;

/**
 * Optional integration with Woo Conditional Preorders.
 *
 * Both plugins work on their own. When both are active, this class explains
 * how they combine on a product (admin notices, product page, checkout and the
 * reservation email). Everything here is a no-op when Conditional Preorders
 * isn't active, and it only hooks into the generic wcpr_* extension points.
 * The grant/revoke behaviour itself lives in WGDP_Order_Handler.
 */
class WGDP_Preorder_Integration {

	private static $instance = null;

	public static function instance() {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	private function __construct() {
		add_action( 'wcpr_product_panel_start', array( $this, 'render_preorder_panel_note' ) );
		add_action( 'wcpr_campaign_box_after_notice', array( $this, 'render_campaign_box_note' ), 10, 2 );
		add_action( 'wcpr_email_reservation_confirmed_after_intro', array( $this, 'render_reservation_email_note' ), 10, 3 );
		add_action( 'wcpr_email_deadline_reminder_after_details', array( $this, 'render_reservation_email_note' ), 10, 3 );
		add_action( 'wcpr_email_goal_progress_after_details', array( $this, 'render_reservation_email_note' ), 10, 3 );
		add_action( 'wcpr_email_goal_reached_after_details', array( $this, 'render_reservation_email_note' ), 10, 3 );
	}

	/**
	 * Whether Woo Conditional Preorders is active.
	 */
	public static function is_active() {
		return class_exists( 'WCPR_Campaign_Manager' );
	}

	/**
	 * Whether a product is configured as a conditional preorder (pledge) campaign.
	 * For admin notices; customers only see pledge behaviour while it is live.
	 */
	public static function product_is_preorder( $product_id ) {
		return self::is_active() && 'yes' === get_post_meta( (int) $product_id, '_wcpr_enabled', true );
	}

	/**
	 * Whether the "Counts toward product threshold" variation setting applies.
	 * On a preorder product the campaign goal (with its own per-variation setting)
	 * replaces the sales threshold, unless Min Sales Qty is still in use on the
	 * product or any of its variations.
	 */
	public static function shows_threshold_setting( $product_id ) {
		$product_id = (int) $product_id;
		if ( ! self::product_is_preorder( $product_id ) || 'min_sales_qty' === get_post_meta( $product_id, '_wgdp_release_mode', true ) ) {
			return true;
		}
		$product = wc_get_product( $product_id );
		foreach ( $product ? $product->get_children() : array() as $variation_id ) {
			if ( 'min_sales_qty' === get_post_meta( (int) $variation_id, '_wgdp_release_mode', true ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Whether buying the product right now is a pledge (campaign enabled, within
	 * its dates and still collecting). Outside that window Conditional Preorders
	 * sells it as a normal product: paid at checkout, access granted as usual.
	 */
	public static function product_is_live_preorder( $product_id ) {
		if ( ! self::product_is_preorder( $product_id ) ) {
			return false;
		}
		return method_exists( 'WCPR_Campaign_Manager', 'is_active' ) ? (bool) WCPR_Campaign_Manager::is_active( (int) $product_id ) : true;
	}

	/**
	 * Whether a product (or any of its variations) delivers Drive files.
	 */
	public static function product_has_drive_files( $product_id ) {
		$product_id = (int) $product_id;
		$product    = wc_get_product( $product_id );
		if ( ! $product ) {
			return false;
		}
		if ( $product->is_type( 'variable' ) ) {
			foreach ( $product->get_children() as $variation_id ) {
				// Disabled variations are saved as 'private' and can't be bought.
				if ( 'publish' !== get_post_status( (int) $variation_id ) ) {
					continue;
				}
				if ( WGDP_Product_Meta::variation_qualifies_for_digital( $product_id, (int) $variation_id )
					&& ! empty( WGDP_Product_Meta::get_active_drive_resources( $product_id, (int) $variation_id ) ) ) {
					return true;
				}
			}
			return false;
		}
		return WGDP_Product_Meta::variation_qualifies_for_digital( $product_id, 0 )
			&& ! empty( WGDP_Product_Meta::get_active_drive_resources( $product_id, 0 ) );
	}

	/**
	 * Customer-facing sentence about when Drive access arrives for a pledge.
	 */
	private static function access_sentence( $product_id, $variation_id = 0 ) {
		return sprintf(
			/* translators: 1: when access is granted, e.g. "once you are charged" */
			__( 'Includes Google Drive access: %1$s, we will share it with your Google account.', 'woo-gdrive-permission' ),
			self::access_condition( $product_id, $variation_id )
		);
	}

	/**
	 * When Drive access arrives for a pledge, e.g. "once you are charged and the
	 * content is released". Accounts for deposit mode (access follows the balance
	 * charge) and any release hold that hasn't opened yet.
	 */
	public static function access_condition( $product_id, $variation_id = 0 ) {
		// A deposit is only taken when deposit mode has a real deposit configured;
		// otherwise Conditional Preorders saves the card and charges in full later.
		$deposit = 'deposit' === get_post_meta( (int) $product_id, '_wcpr_charge_mode', true )
			&& 'none' !== ( get_post_meta( (int) $product_id, '_wcpr_deposit_type', true ) ?: 'none' )
			&& (float) get_post_meta( (int) $product_id, '_wcpr_deposit_amount', true ) > 0;
		$text    = $deposit
			? __( 'once the campaign reaches its goal and your remaining balance is charged', 'woo-gdrive-permission' )
			: __( 'once the campaign reaches its goal and you are charged', 'woo-gdrive-permission' );

		if ( ! WGDP_Release_Gate::is_item_released( (int) $product_id, (int) $variation_id ) ) {
			$mode = WGDP_Release_Gate::get_effective_release_mode( (int) $product_id, (int) $variation_id );
			if ( 'manual_release' === $mode ) {
				$text .= __( ' and the content is released', 'woo-gdrive-permission' );
			} elseif ( 'min_sales_qty' === $mode ) {
				$text .= __( ' and the product reaches its release goal', 'woo-gdrive-permission' );
			}
		}
		return $text;
	}

	/**
	 * Notice at the top of the Conditional Preorder product tab.
	 */
	public function render_preorder_panel_note( $product_id ) {
		if ( ! self::product_has_drive_files( $product_id ) ) {
			return;
		}
		$mode = WGDP_Release_Gate::get_effective_release_mode( (int) $product_id, 0 );
		echo '<div class="options_group"><p class="form-field" style="background:#f0f6fc;border-left:4px solid #72aee6;padding:10px 12px;margin:10px 12px;">';
		echo '<strong>' . esc_html__( 'Works with GDrive:', 'woo-gdrive-permission' ) . '</strong> ';
		esc_html_e( 'this product also has Google Drive files. Nobody gets access when they reserve; once the goal is met and each customer is charged, they get access to the files automatically (after verifying their Google email).', 'woo-gdrive-permission' );
		if ( 'min_sales_qty' === $mode ) {
			echo '<br><strong style="color:#b32d2e;">' . esc_html__( 'Note:', 'woo-gdrive-permission' ) . '</strong> ';
			esc_html_e( 'the GDrive tab also has its own "Min Sales Qty" goal, which would hold access back a second time. The campaign goal here already does that; set GDrive\'s Release Mode to Immediate (or Manual Release to hold access until you are ready).', 'woo-gdrive-permission' );
		}
		echo '</p></div>';
	}

	/**
	 * Extra line in the product page's campaign box.
	 */
	public function render_campaign_box_note( $product_id, $charge_mode = '' ) {
		if ( ! self::product_has_drive_files( $product_id ) ) {
			return;
		}
		echo '<p class="wcpr-campaign-box__notice wgdp-campaign-box__access">' . esc_html( self::access_sentence( $product_id ) ) . '</p>';
	}

	/**
	 * Extra line in the reservation-confirmed email.
	 */
	public function render_reservation_email_note( $order, $product_id, $plain_text = false ) {
		// Use the variation actually reserved: siblings may differ in whether they
		// include Drive files and in their release mode.
		$variation_id = 0;
		$found        = false;
		if ( $order instanceof WC_Order ) {
			foreach ( $order->get_items() as $item ) {
				if ( (int) $item->get_product_id() !== (int) $product_id ) {
					continue;
				}
				$variation_id = (int) $item->get_variation_id();
				if ( WGDP_Product_Meta::variation_qualifies_for_digital( (int) $product_id, $variation_id )
					&& ! empty( WGDP_Product_Meta::get_active_drive_resources( (int) $product_id, $variation_id ) ) ) {
					$found = true;
					break;
				}
			}
		} else {
			$found = self::product_has_drive_files( $product_id );
		}
		if ( ! $found ) {
			return;
		}
		$text = self::access_sentence( $product_id, $variation_id );
		if ( $plain_text ) {
			echo esc_html( $text ) . "\n\n";
			return;
		}
		echo '<p>' . esc_html( $text ) . '</p>';
	}

	/**
	 * Admin notice at the top of the GDrive product tab for a preorder product.
	 */
	public static function render_gdrive_panel_note( $product_id, $release_mode ) {
		if ( ! self::product_is_preorder( $product_id ) ) {
			return;
		}
		echo '<div class="options_group"><p class="form-field" style="background:#f0f6fc;border-left:4px solid #72aee6;padding:10px 12px;margin:10px 12px;">';
		echo '<strong>' . esc_html__( 'This product is a conditional preorder (pledge) campaign.', 'woo-gdrive-permission' ) . '</strong> ';
		esc_html_e( 'Customers are only charged when the campaign goal is met, and Drive access starts automatically after each customer is charged. Use Release Mode "Immediate", or "Manual Release" to hold access until the content is ready.', 'woo-gdrive-permission' );
		if ( 'min_sales_qty' === $release_mode ) {
			echo '<br><strong style="color:#b32d2e;">' . esc_html__( 'Min Sales Qty is not needed here:', 'woo-gdrive-permission' ) . '</strong> ';
			esc_html_e( 'the campaign goal already decides whether anyone is charged or gets access. A second threshold would hold access back again after customers have paid.', 'woo-gdrive-permission' );
		}
		echo '</p></div>';
	}
}
