<?php
defined( 'ABSPATH' ) || exit;

class WGDP_Order_Handler {

	private static $instance = null;

	public static function instance() {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	private function __construct() {
		// Entitlement creation on payment.
		add_action( 'woocommerce_order_status_processing', array( $this, 'create_entitlements' ) );
		add_action( 'woocommerce_order_status_completed', array( $this, 'create_entitlements' ) );

		// Full revocation.
		add_action( 'woocommerce_order_status_refunded', array( $this, 'revoke_all_entitlements' ) );
		add_action( 'woocommerce_order_status_cancelled', array( $this, 'revoke_all_entitlements' ) );

		// Partial refund.
		add_action( 'woocommerce_order_refunded', array( $this, 'handle_partial_refund' ), 10, 2 );
		add_action( 'woocommerce_before_delete_order_item', array( $this, 'revoke_entitlements_for_deleted_order_item' ) );
		add_action( 'woocommerce_refund_deleted', array( $this, 'resync_refund_totals_after_deletion' ), 10, 2 );
		add_action( 'woocommerce_before_delete_order', array( $this, 'delete_refund_totals_for_order' ) );

		// Sales counter.
		add_action( 'woocommerce_order_status_processing', array( $this, 'update_sales_counter' ), 20 );
		add_action( 'woocommerce_order_status_completed', array( $this, 'update_sales_counter' ), 20 );

		// Remind customers still missing a recipient once the release gate opens.
		add_action( 'wgdp_product_released', array( $this, 'notify_unassigned_recipients_on_release' ) );
		add_action( 'wgdp_variation_released', array( $this, 'notify_unassigned_recipients_on_variation_release' ), 10, 2 );
		add_action( 'wgdp_notify_files_added', array( $this, 'notify_on_files_added' ), 10, 2 );
		add_action( 'wgdp_retry_release_notify', array( $this, 'notify_on_release_or_retry' ), 10, 2 );

		// Optional integration with Woo Conditional Preorders.
		add_action( 'wcpr_order_charge_succeeded', array( $this, 'handle_preorder_charge_succeeded' ), 10, 2 );
		add_action( 'wcpr_order_charge_status_repaired', array( $this, 'handle_preorder_charge_status_repaired' ), 10, 2 );
		add_action( 'wcpr_reservation_cancelled_campaign_failed', array( $this, 'handle_preorder_reservation_cancelled' ), 20, 2 );
		add_action( 'wcpr_reservation_cancelled_admin', array( $this, 'handle_preorder_reservation_cancelled' ), 20, 2 );
		add_action( 'wcpr_reservation_cancelled_customer', array( $this, 'handle_preorder_reservation_cancelled' ), 20, 2 );
		add_action( 'woocommerce_order_status_wcpr-cancelled', array( $this, 'handle_preorder_terminal_status' ), 20, 2 );
		// WCPR >= 1.0.3 uses "wcpr-camp-failed" ("wcpr-campaign-failed" overflowed the
		// 20-char status column and was stored truncated). Keep the old slug for older WCPR.
		add_action( 'woocommerce_order_status_wcpr-camp-failed', array( $this, 'handle_preorder_terminal_status' ), 20, 2 );
		add_action( 'woocommerce_order_status_wcpr-campaign-failed', array( $this, 'handle_preorder_terminal_status' ), 20, 2 );

		// Admin meta box.
		add_action( 'add_meta_boxes', array( $this, 'register_meta_box' ) );

		// AJAX handlers.
		add_action( 'wp_ajax_wgdp_resend_otp', array( $this, 'ajax_resend_otp' ) );
		add_action( 'wp_ajax_wgdp_revoke_entitlement', array( $this, 'ajax_revoke_entitlement' ) );
		add_action( 'wp_ajax_wgdp_add_entitlement', array( $this, 'ajax_add_entitlement' ) );
		add_action( 'wp_ajax_wgdp_refresh_order_recipients', array( $this, 'ajax_refresh_order_recipients' ) );

		// Tell WooCommerce that digital-only items don't need processing.
		add_filter( 'woocommerce_order_item_needs_processing', array( $this, 'item_needs_processing' ), 10, 3 );

		// Admin assets on order screens.
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue_order_assets' ) );

		// Orders list column (HPOS).
		add_filter( 'manage_woocommerce_page_wc-orders_columns', array( $this, 'add_orders_column' ) );
		add_action( 'manage_woocommerce_page_wc-orders_custom_column', array( $this, 'render_orders_column' ), 10, 2 );

		// Orders list column (legacy posts storage).
		add_filter( 'manage_edit-shop_order_columns', array( $this, 'add_orders_column' ) );
		add_action( 'manage_shop_order_posts_custom_column', array( $this, 'render_legacy_orders_column' ), 10, 2 );
	}

	/**
	 * Detect Conditional Preorder reservation orders without requiring that plugin.
	 */
	private function is_preorder_order( $order ) {
		return $order instanceof WC_Order && (bool) $order->get_meta( '_wcpr_campaign_product_id' );
	}

	/**
	 * True only after the preorder plugin has captured the campaign charge.
	 */
	private function preorder_charge_succeeded( WC_Order $order ) {
		return 'yes' === $order->get_meta( '_wcpr_charge_succeeded' );
	}

	/**
	 * Initial preorder reservation/authorization events are not paid delivery events.
	 */
	private function should_defer_preorder_order( WC_Order $order ) {
		return $this->is_preorder_order( $order ) && ! $this->preorder_charge_succeeded( $order );
	}

	private function decode_order_json_meta( WC_Order $order, $key ) {
		$json = $order->get_meta( $key );
		$data = ! empty( $json ) ? json_decode( $json, true ) : array();
		return is_array( $data ) ? $data : array();
	}

	private function get_counted_item_ids( WC_Order $order ) {
		return array_map( 'absint', $this->decode_order_json_meta( $order, '_wgdp_qty_counted_items' ) );
	}

	private function get_counted_quantities( WC_Order $order ) {
		return array_map( 'absint', $this->decode_order_json_meta( $order, '_wgdp_qty_counted_quantities' ) );
	}

	private function get_refund_decremented_quantities( WC_Order $order ) {
		return array_map( 'absint', $this->decode_order_json_meta( $order, '_wgdp_qty_refund_decremented_quantities' ) );
	}

	private function get_refund_baseline_quantities( WC_Order $order ) {
		return array_map( 'absint', $this->decode_order_json_meta( $order, '_wgdp_qty_refund_baseline_quantities' ) );
	}

	/**
	 * Per-item counter routing recorded at increment time: order_item_id =>
	 * ['to_product' => bool, 'to_variation' => bool]. Decrement paths must
	 * trust this instead of re-deriving routing from current product/variation
	 * settings, which may have changed since the sale was counted.
	 */
	private function get_counted_routing( WC_Order $order ) {
		return $this->decode_order_json_meta( $order, '_wgdp_qty_counted_routing' );
	}

	/**
	 * Look up the routing recorded for an order item at increment time. Falls
	 * back to a live re-derivation only for orders counted before this
	 * per-item routing record existed.
	 */
	private function get_routing_for_item( $counted_routing, $order_item_id, $product_id, $variation_id ) {
		$routing = $counted_routing[ (int) $order_item_id ] ?? ( $counted_routing[ (string) $order_item_id ] ?? null );
		if ( is_array( $routing ) ) {
			return $routing;
		}
		return $this->compute_counter_routing( $product_id, $variation_id );
	}

	private function get_effective_item_quantity( WC_Order $order, $item ) {
		$quantity     = (int) $item->get_quantity();
		$qty_refunded = abs( (int) $order->get_qty_refunded_for_item( $item->get_id() ) );
		return max( 0, $quantity - $qty_refunded );
	}

	private function get_counted_quantity_for_item( WC_Order $order, $item, $counted_quantities ) {
		$item_id = (int) $item->get_id();
		if ( isset( $counted_quantities[ $item_id ] ) ) {
			return (int) $counted_quantities[ $item_id ];
		}
		if ( isset( $counted_quantities[ (string) $item_id ] ) ) {
			return (int) $counted_quantities[ (string) $item_id ];
		}
		return (int) $item->get_quantity();
	}

	/**
	 * Determine which counters a sale of this product/variation routes to,
	 * based on current product/variation settings. Only call this at
	 * increment time — decrement paths must reuse the routing recorded then
	 * (see get_counted_routing()) rather than re-deriving it, since settings
	 * may change between purchase and refund/cancellation.
	 */
	private function compute_counter_routing( $product_id, $variation_id ) {
		$to_product = WGDP_Release_Gate::variation_counts_toward_product_threshold( $product_id, $variation_id ?: 0 );

		$to_variation = false;
		if ( $variation_id ) {
			$var_mode = get_post_meta( $variation_id, '_wgdp_release_mode', true );
			// Maintain the variation-level counter whenever the variation's own
			// min_sales_qty gating needs it, or whenever the sale is excluded from
			// the product-level counter — otherwise those sales would never be
			// tracked anywhere (see WGDP_Shortcodes::sold_count_shortcode()).
			$to_variation = ( 'min_sales_qty' === $var_mode || ! $to_product );
		}

		return array( 'to_product' => $to_product, 'to_variation' => $to_variation );
	}

	private function add_counter_delta( &$product_deltas, &$variation_deltas, $product_id, $variation_id, $qty, $routing ) {
		$qty = (int) $qty;
		if ( $qty <= 0 ) {
			return;
		}

		$this->add_signed_counter_delta( $product_deltas, $variation_deltas, $product_id, $variation_id, $qty, $routing );
	}

	/**
	 * Same accumulation as add_counter_delta() but allows negative amounts —
	 * needed by reconcile_item_refund_decrement() when a refund is deleted and
	 * a previously-applied decrement must be partially or fully reversed.
	 * $product_deltas / $variation_deltas are always applied via
	 * increment_paid_qty( $pid, -$qty ), so a negative entry here becomes a
	 * positive addition back to the counter.
	 */
	private function add_signed_counter_delta( &$product_deltas, &$variation_deltas, $product_id, $variation_id, $qty, $routing ) {
		$qty = (int) $qty;
		if ( 0 === $qty ) {
			return;
		}

		if ( ! empty( $routing['to_product'] ) ) {
			if ( ! isset( $product_deltas[ $product_id ] ) ) {
				$product_deltas[ $product_id ] = 0;
			}
			$product_deltas[ $product_id ] += $qty;
		}

		if ( $variation_id && ! empty( $routing['to_variation'] ) ) {
			if ( ! isset( $variation_deltas[ $variation_id ] ) ) {
				$variation_deltas[ $variation_id ] = array( 'product_id' => $product_id, 'qty' => 0 );
			}
			$variation_deltas[ $variation_id ]['qty'] += $qty;
		}
	}

	/**
	 * Reconcile an item's sales-counter refund-decrement bookkeeping against
	 * its current total refunded quantity.
	 *
	 * Used both when a new refund lands (total refunded quantity can only grow,
	 * so this only ever decrements further) and when a refund is deleted (total
	 * refunded quantity can drop, requiring the counter to be re-incremented
	 * back toward its original value). Mutates $refund_decremented_qty in place
	 * and accumulates the signed adjustment into $product_deltas /
	 * $variation_deltas for the caller to apply via increment_paid_qty().
	 *
	 * @param WC_Order      $order                  The order.
	 * @param WC_Order_Item $order_item             The (non-refund) order item.
	 * @param int[]         $counted_ids            Order item ids counted toward the sales counter.
	 * @param array         $counted_quantities     order_item_id => quantity counted.
	 * @param array         $refund_baseline_qty    order_item_id => refunded qty at count time.
	 * @param array         $refund_decremented_qty order_item_id => qty already decremented (mutated).
	 * @param array         $counted_routing        order_item_id => routing recorded at count time.
	 * @param array         $product_deltas         product_id => signed qty (mutated).
	 * @param array         $variation_deltas       variation_id => ['product_id' => .., 'qty' => signed qty] (mutated).
	 */
	private function reconcile_item_refund_decrement(
		WC_Order $order, $order_item, array $counted_ids, array $counted_quantities,
		array $refund_baseline_qty, array &$refund_decremented_qty, array $counted_routing,
		array &$product_deltas, array &$variation_deltas
	) {
		$order_item_id = (int) $order_item->get_id();
		if ( ! in_array( $order_item_id, $counted_ids, true ) ) {
			return;
		}

		$product_id   = $order_item->get_product_id();
		$variation_id = $order_item->get_variation_id();

		$counted_qty          = $this->get_counted_quantity_for_item( $order, $order_item, $counted_quantities );
		$total_refunded_qty   = abs( (int) $order->get_qty_refunded_for_item( $order_item_id ) );
		$already_removed      = (int) ( $refund_decremented_qty[ $order_item_id ] ?? ( $refund_decremented_qty[ (string) $order_item_id ] ?? 0 ) );
		$baseline_refunded    = (int) ( $refund_baseline_qty[ $order_item_id ] ?? ( $refund_baseline_qty[ (string) $order_item_id ] ?? 0 ) );
		$refunded_since_count = max( 0, $total_refunded_qty - $baseline_refunded );
		$correct_removed      = max( 0, min( $counted_qty, $refunded_since_count ) );

		$delta = $correct_removed - $already_removed;
		if ( 0 === $delta ) {
			return;
		}

		$routing = $this->get_routing_for_item( $counted_routing, $order_item_id, $product_id, $variation_id );
		$this->add_signed_counter_delta( $product_deltas, $variation_deltas, $product_id, $variation_id, $delta, $routing );

		$refund_decremented_qty[ $order_item_id ] = $correct_removed;
		unset( $refund_decremented_qty[ (string) $order_item_id ] );
	}

	/**
	 * Create entitlements and send OTP emails for an order.
	 *
	 * Trigger-aware: detects whether this is a processing or completed event
	 * and only creates entitlements for items whose trigger matches.
	 * On completed, also processes on_payment items as fallback for orders
	 * that skip processing.
	 */
	public function create_entitlements( $order_id, $forced_event = '' ) {
		$order = wc_get_order( $order_id );
		if ( ! $order ) {
			return;
		}

		if ( $this->should_defer_preorder_order( $order ) ) {
			return;
		}

		// Detect trigger event from current action.
		$current = $forced_event ?: current_action();
		if ( 'woocommerce_order_status_completed' === $current || 'on_completion' === $current ) {
			$current_event = 'on_completion';
		} else {
			$current_event = 'on_payment';
		}

		$ent  = WGDP_Entitlements::instance();
		$auth = WGDP_Google_Auth::instance();

		$has_drive_items = false;
		$created_any     = false;

		foreach ( $order->get_items() as $item ) {
			$product_id   = $item->get_product_id();
			$variation_id = $item->get_variation_id();
			$order_item_id = $item->get_id();

				// Get recipients from item meta.
			$recipients_json = $item->get_meta( '_wgdp_recipients' );
			if ( empty( $recipients_json ) ) {
				continue;
			}
			$recipients = json_decode( $recipients_json, true );
			if ( ! is_array( $recipients ) || empty( $recipients ) ) {
				continue;
			}
			$effective_qty = $this->get_effective_item_quantity( $order, $item );
			if ( $effective_qty <= 0 ) {
				continue;
			}
			$recipients = array_slice( $recipients, 0, $effective_qty );

			// Check if this item qualifies for digital entitlement (an upgrade disc has none of its own).
			if ( WGDP_Upgrade_Offers::is_upgrade_item( $item ) || ! WGDP_Product_Meta::variation_qualifies_for_digital( $product_id, $variation_id ?: 0 ) ) {
				continue;
			}

			// Per-item trigger check.
			$item_trigger = WGDP_Product_Meta::get_entitlement_trigger( $product_id );
			if ( 'on_payment' === $current_event && 'on_completion' === $item_trigger ) {
				// This item wants completion, but we're on processing — skip.
				continue;
			}
			if ( 'on_completion' === $current_event && 'on_payment' === $item_trigger ) {
				// Fallback: on_payment items that weren't created during processing
				// (e.g. order skipped processing) — allow creation on completed.
				// Already handled by the existing-for-item check above.
			}

			// Fetch active resources (multi-file, excludes retired).
			$resources = WGDP_Product_Meta::get_active_drive_resources( $product_id, $variation_id ?: 0 );
			if ( empty( $resources ) ) {
				continue;
			}

			// Resolve account.
			$account_id = WGDP_Product_Meta::get_account_for_item( $product_id, $variation_id );
			if ( empty( $account_id ) || ! $auth->is_account_connected( $account_id ) ) {
				$order->add_order_note( sprintf(
					'WGDP: No connected Google account for item "%s". Entitlements not created — the customer\'s order is on hold for manual assignment.',
					$item->get_name()
				) );
				// Alert the admin so a disconnect never strands customers silently
				// (one email per order; multiple items group into a single alert).
				WGDP_Notification_Email::send_admin_google_alert(
					$account_id,
					sprintf( 'create entitlements for order #%d ("%s")', $order_id, $item->get_name() ),
					'order_' . $order_id
				);
				continue;
			}

			$has_drive_items = true;

			// Hold the per-order-item lock across the whole recipient loop so a
			// concurrent trigger (webhook retry racing a status transition, or the
			// preorder-charge hook racing woocommerce_order_status_processing) cannot
			// both pass the non-atomic existence check and insert duplicate rows.
			// Mirrors the admin/self-service assignment paths.
			$lock_outcome = $ent->with_order_item_lock( $order_item_id, function () use (
				$ent, $order, $order_id, $order_item_id, $product_id, $variation_id,
				$account_id, $resources, $recipients, $item
			) {
				$recipient_created_any = false;

				foreach ( $recipients as $index => $email ) {
					$email = WGDP_Entitlements::normalize_email( $email );
					if ( ! is_email( $email ) ) {
						continue;
					}

					$result = $ent->create_entitlements_for_recipient( array(
						'order_id'        => $order_id,
						'order_item_id'   => $order_item_id,
						'product_id'      => $product_id,
						'variation_id'    => $variation_id ?: 0,
						'email'           => $email,
						'account_id'      => $account_id,
						'resources'       => $resources,
						'recipient_index' => $index + 1,
						// A revoked row for this exact order_item_id/asset/email tuple still
						// occupies the unique key, so a later re-trigger (e.g. a refund that
						// revoked this recipient gets reversed and effective quantity is
						// restored) must reactivate it — a plain INSERT would collide with
						// that row and fail every time, permanently blocking recreation.
						'reuse_revoked'   => true,
						// Never recreate an address Google rejected as not a Google account.
						'skip_invalid_recipient' => true,
					) );

					if ( is_wp_error( $result ) ) {
						$order->add_order_note( sprintf(
							'WGDP: Failed to create entitlements for %s on "%s" — %s',
							$email,
							$item->get_name(),
							$result->get_error_message()
						) );
						continue;
					}

					if ( ! empty( $result['already_exists'] ) ) {
						continue;
					}

					$mail_result = WGDP_Notification_Email::send_otp( $email, $result['tokens']['otp'], $result['tokens']['claim_token'], $order, $item );

					if ( is_wp_error( $mail_result ) ) {
						$order->add_order_note( sprintf(
							'WGDP: Entitlements created for %s on "%s", but verification email failed — %s',
							$email,
							$item->get_name(),
							$mail_result->get_error_message()
						) );
					} else {
						$order->add_order_note( sprintf(
							'WGDP: Verification email sent to %s for "%s" (%d file(s), primary entitlement #%d)',
							$email,
							$item->get_name(),
							$result['file_count'],
							$result['primary_id']
						) );
					}
					$recipient_created_any = true;
				}

				return $recipient_created_any;
			} );

			if ( true === $lock_outcome ) {
				$created_any = true;
			} elseif ( is_wp_error( $lock_outcome ) ) {
				// Lock could not be acquired — recipients got no entitlements. Leave a
				// trail so the shop owner knows to re-provision from the Access Manager
				// instead of silently dropping the grant.
				$order->add_order_note( sprintf(
					'WGDP: Could not provision Drive access for "%s" — %s. Retry from the Access Manager.',
					$item->get_name(),
					$lock_outcome->get_error_message()
				) );
			}
		}

		if ( $has_drive_items && ! $order->get_meta( '_wgdp_has_drive_items' ) ) {
			$order->update_meta_data( '_wgdp_has_drive_items', '1' );
			$order->save();
		}

		if ( $created_any ) {
			delete_transient( 'wgdp_permission_counts' );
		}
	}

	/**
	 * Process GDrive delivery after a conditional preorder campaign charge succeeds.
	 *
	 * The preorder plugin sets _wcpr_charge_succeeded before changing the order to
	 * processing, so the normal WooCommerce status hooks may already have handled
	 * this order. Treat the custom hook as an on-payment fallback; on-completion
	 * products still wait for the WooCommerce completed status.
	 */
	public function handle_preorder_charge_succeeded( $order, $product_id = 0 ) {
		if ( is_numeric( $order ) ) {
			$order = wc_get_order( absint( $order ) );
		}

		if ( ! $order instanceof WC_Order || ! $this->is_preorder_order( $order ) ) {
			return;
		}

		if ( ! $this->preorder_charge_succeeded( $order ) ) {
			return;
		}

		// The preorder plugin dispatches this hook once per order, so isolate each step:
		// a Drive API error while granting must not also skip the sales counter,
		// completion or the link email.
		$steps = array(
			'grant access'   => function () use ( $order ) {
				$this->create_entitlements( $order->get_id(), 'on_payment' );
			},
			'sales counter'  => function () use ( $order ) {
				$this->update_sales_counter( $order->get_id(), 'on_payment' );
			},
			'auto-complete'  => function () use ( $order ) {
				$this->maybe_complete_charged_digital_preorder( $order );
			},
			'link email'     => function () use ( $order ) {
				// A completed order already got WooCommerce's completed email, which
				// carries the self-service link; a processing one got no email at all.
				// Fresh read: an earlier step may have completed the order.
				$fresh = wc_get_order( $order->get_id() );
				if ( $fresh && $fresh->has_status( 'processing' ) ) {
					WGDP_Self_Service::instance()->send_preorder_charged_link( $fresh );
				}
			},
		);

		foreach ( $steps as $label => $step ) {
			try {
				$step();
			} catch ( \Throwable $e ) {
				$order->add_order_note( sprintf(
					'WGDP: Preorder charge follow-up step "%s" failed — %s. Retry from the Access Manager if access is missing.',
					$label,
					$e->getMessage()
				) );
			}
		}
	}

	/**
	 * A charged preorder stuck in a pre-charge status was restored to processing.
	 *
	 * The preorder plugin dispatches wcpr_order_charge_succeeded only once, so the
	 * status follow-ups (auto-complete, link email) are redone here. Grants and the
	 * sales counter already ran on the original success / the processing hook.
	 */
	public function handle_preorder_charge_status_repaired( $order, $product_id = 0 ) {
		if ( ! $order instanceof WC_Order || ! $this->is_preorder_order( $order ) || ! $this->preorder_charge_succeeded( $order ) ) {
			return;
		}
		try {
			$this->maybe_complete_charged_digital_preorder( $order );
			$fresh = wc_get_order( $order->get_id() );
			if ( $fresh && $fresh->has_status( 'processing' ) ) {
				WGDP_Self_Service::instance()->send_preorder_charged_link( $fresh );
			}
		} catch ( \Throwable $e ) {
			$order->add_order_note( 'WGDP: Follow-up after preorder status repair failed — ' . $e->getMessage() );
		}
	}

	/**
	 * Move a charged, digital-only preorder to "completed", as payment_complete() would.
	 *
	 * A normal paid order whose items all report "doesn't need processing" (see
	 * item_needs_processing()) goes straight to completed. Conditional Preorders
	 * instead hard-sets "processing" after the campaign charge, and WooCommerce's
	 * cached needs_processing() still holds the answer computed while the order
	 * was a deferred reservation. Without this, digital-only orders for products
	 * whose entitlement trigger is on_completion would sit in processing forever:
	 * their grants are never created, so maybe_auto_complete_order() never fires.
	 *
	 * Re-reads the order: earlier steps in the same hook (e.g. the sales counter
	 * opening a release gate, which auto-completes orders) may already have
	 * changed it, and completing a stale "processing" copy would fire the
	 * processing->completed transition (and its email) a second time.
	 */
	private function maybe_complete_charged_digital_preorder( WC_Order $order ) {
		$order = wc_get_order( $order->get_id() );
		if ( ! $order || ! $order->has_status( 'processing' ) ) {
			return;
		}

		$line_items = $order->get_items( 'line_item' );
		if ( empty( $line_items ) ) {
			return;
		}

		// Recompute instead of $order->needs_processing(): that value is object-cached
		// from reservation time, when item_needs_processing() deferred this order.
		foreach ( $line_items as $item ) {
			$product = $item->get_product();
			if ( ! $product ) {
				return;
			}
			$virtual_downloadable = $product->is_downloadable() && $product->is_virtual();
			// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- core WooCommerce filter.
			if ( apply_filters( 'woocommerce_order_item_needs_processing', ! $virtual_downloadable, $product, $order->get_id() ) ) {
				return;
			}
		}

		// Respect anything that customises the post-payment status, as payment_complete() does.
		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- core WooCommerce filter.
		$target = apply_filters( 'woocommerce_payment_complete_order_status', 'completed', $order->get_id(), $order );
		if ( 'completed' !== $target ) {
			return;
		}

		wp_cache_delete( 'order-needs-processing-' . $order->get_id(), 'orders' );
		$order->set_status( 'completed', 'WGDP: Digital-only preorder charged — marking completed so Drive access can be delivered.' );
		$order->save();
	}

	/**
	 * Revoke GDrive access when a conditional preorder reservation is cancelled.
	 */
	public function handle_preorder_reservation_cancelled( $order, $product_id = 0 ) {
		if ( is_numeric( $order ) ) {
			$order = wc_get_order( absint( $order ) );
		}

		if ( ! $order instanceof WC_Order || ! $this->is_preorder_order( $order ) ) {
			return;
		}

		// Do not gate this call on an unlocked "does the order have anything to
		// revoke" pre-check: that check can race a concurrent create_entitlements() call (e.g.
		// wcpr_order_charge_succeeded firing at the same time as this cancellation
		// event), reading stale "nothing to revoke" state and skipping revocation
		// entirely. revoke_all_entitlements() itself is fully locked and idempotent —
		// call it unconditionally and let its own locked reads decide what to revoke.
		$this->revoke_all_entitlements( $order->get_id() );
	}

	/**
	 * Revoke GDrive access if a preorder is moved directly into a terminal custom status.
	 */
	public function handle_preorder_terminal_status( $order_id, $order = null ) {
		if ( ! $order instanceof WC_Order ) {
			$order = wc_get_order( absint( $order_id ) );
		}

		if ( ! $order instanceof WC_Order || ! $this->is_preorder_order( $order ) ) {
			return;
		}

		// See handle_preorder_reservation_cancelled() — the unlocked pre-check was
		// removed for the same race-condition reason; revoke_all_entitlements() is
		// safe and cheap to call unconditionally.
		$this->revoke_all_entitlements( $order->get_id() );
	}

	/**
	 * Revoke all entitlements for an order (full refund/cancel).
	 */
	public function revoke_all_entitlements( $order_id ) {
		$order = wc_get_order( $order_id );
		if ( ! $order ) {
			return;
		}

		$result = $this->with_sales_counter_lock( $order_id, function () use ( $order_id ) {
			$order = wc_get_order( $order_id );
			if ( ! $order ) {
				return;
			}

			$ent = WGDP_Entitlements::instance();
			$counted_ids            = $this->get_counted_item_ids( $order );
			$counted_quantities     = $this->get_counted_quantities( $order );
			$refund_decremented_qty = $this->get_refund_decremented_quantities( $order );
			$counted_routing        = $this->get_counted_routing( $order );

			$drive_failures  = 0;
			$notified_emails = array(); // Track recipients to send one email each.
			$has_active_rows = false;

			// Hold the per-order-item lock while reading and revoking each item's rows
			// so a concurrent create_entitlements() call for the same item (which holds
			// the same lock while inserting) can't slip a fresh grant past a stale read
			// here. Mirrors handle_partial_refund() / revoke_entitlements_for_deleted_order_item().
			foreach ( $order->get_items() as $item ) {
				$order_item_id = $item->get_id();

				$lock_outcome = $ent->with_order_item_lock( $order_item_id, function () use (
					$ent, $order, $order_item_id, &$drive_failures, &$notified_emails, &$has_active_rows
				) {
					$rows = $ent->get_by_order_item( $order_item_id );
					foreach ( $rows as $row ) {
						if ( 'revoked' === $row['grant_status'] ) {
							continue;
						}
						$has_active_rows = true;

						$result = $ent->revoke_with_drive_delete( $row, WGDP_Entitlements::REVOCATION_REASON_ORDER_INELIGIBLE );
						if ( is_wp_error( $result ) ) {
							$drive_failures++;
							$order->add_order_note( sprintf(
								'WGDP: Failed to revoke Drive access for %s — %s',
								$row['recipient_email'],
								$result->get_error_message()
							) );
							continue;
						}

						// Queue one notification per recipient, collecting every product revoked for them.
						if ( ! isset( $notified_emails[ $row['recipient_email'] ] ) ) {
							$notified_emails[ $row['recipient_email'] ] = array();
						}
						$notified_emails[ $row['recipient_email'] ][] = $row;
					}
				} );

				if ( is_wp_error( $lock_outcome ) ) {
					$order->add_order_note( sprintf(
						'WGDP: Could not lock order item #%d for entitlement revocation — %s. Recheck from the Access Manager.',
						$order_item_id,
						$lock_outcome->get_error_message()
					) );
				}
			}

			if ( ! $has_active_rows && empty( $counted_ids ) ) {
				return;
			}

			// Send one revocation email per recipient, listing all products revoked for them.
			foreach ( $notified_emails as $email => $email_rows ) {
				$product_names = array_unique( array_map( array( 'WGDP_Entitlements', 'get_product_name' ), $email_rows ) );
				WGDP_Notification_Email::send_access_revoked( $email, implode( ', ', $product_names ), $email_rows[0]['order_id'] ?? 0 );
			}

			if ( $has_active_rows ) {
				if ( 0 === $drive_failures ) {
					$order->add_order_note( 'WGDP: All entitlements revoked.' );
				} elseif ( ! empty( $notified_emails ) ) {
					$order->add_order_note( sprintf( 'WGDP: Entitlements partially revoked (%d Drive permission removal(s) failed; access remains live for those recipients).', $drive_failures ) );
				} else {
					$order->add_order_note( sprintf( 'WGDP: Entitlement revocation failed for all %d Drive permission(s) — access remains live. Recheck from the Access Manager.', $drive_failures ) );
				}
			}

			// Decrement sales counter for previously counted items.
			if ( ! empty( $counted_ids ) ) {
				$product_deltas   = array();
				$variation_deltas = array();
				$matched_ids      = array();
				foreach ( $order->get_items() as $item ) {
					$product_id    = $item->get_product_id();
					$variation_id  = $item->get_variation_id();
					$order_item_id = $item->get_id();

					if ( ! in_array( $order_item_id, $counted_ids, true ) ) {
						continue;
					}
					$matched_ids[] = $order_item_id;

					$counted_qty     = $this->get_counted_quantity_for_item( $order, $item, $counted_quantities );
					$already_removed = $refund_decremented_qty[ $order_item_id ] ?? ( $refund_decremented_qty[ (string) $order_item_id ] ?? 0 );
					$qty             = max( 0, $counted_qty - (int) $already_removed );

					$routing = $this->get_routing_for_item( $counted_routing, $order_item_id, $product_id, $variation_id );
					$this->add_counter_delta( $product_deltas, $variation_deltas, $product_id, $variation_id, $qty, $routing );
				}

				// Counted items that no longer exist on the order (e.g. deleted while
				// the per-item lock was contended, which leaves decrement_sales_counter_
				// for_deleted_order_item() unable to run) never match the loop above but
				// stay in _wgdp_qty_counted_items. Recover their product/variation from
				// the entitlement rows — which persist after the line item is gone — so
				// the counter isn't left permanently inflated once this meta is wiped.
				foreach ( array_diff( $counted_ids, $matched_ids ) as $stale_item_id ) {
					$stale_rows = $ent->get_by_order_item( $stale_item_id );
					if ( empty( $stale_rows ) ) {
						continue;
					}
					$product_id   = (int) $stale_rows[0]['product_id'];
					$variation_id = (int) $stale_rows[0]['variation_id'];

					$counted_qty     = $counted_quantities[ $stale_item_id ] ?? ( $counted_quantities[ (string) $stale_item_id ] ?? 0 );
					$already_removed = $refund_decremented_qty[ $stale_item_id ] ?? ( $refund_decremented_qty[ (string) $stale_item_id ] ?? 0 );
					$qty             = max( 0, (int) $counted_qty - (int) $already_removed );

					$routing = $this->get_routing_for_item( $counted_routing, $stale_item_id, $product_id, $variation_id );
					$this->add_counter_delta( $product_deltas, $variation_deltas, $product_id, $variation_id, $qty, $routing );
				}
				foreach ( $product_deltas as $pid => $qty ) {
					WGDP_Release_Gate::increment_paid_qty( $pid, -$qty );
				}
				foreach ( $variation_deltas as $vid => $info ) {
					WGDP_Release_Gate::increment_variation_paid_qty( $info['product_id'], $vid, -$info['qty'] );
				}
				$order->delete_meta_data( '_wgdp_qty_counted_items' );
				$order->delete_meta_data( '_wgdp_qty_counted_quantities' );
				$order->delete_meta_data( '_wgdp_qty_refund_decremented_quantities' );
				$order->delete_meta_data( '_wgdp_qty_refund_baseline_quantities' );
				$order->delete_meta_data( '_wgdp_qty_counted_routing' );
				$order->save();
			}

			delete_transient( 'wgdp_permission_counts' );
		} );

		if ( is_wp_error( $result ) ) {
			$order->add_order_note( 'WGDP: Could not lock this order for entitlement revocation. Please retry the operation.' );
			return;
		}
	}

	/**
	 * Handle partial refund — revoke excess entitlements per item.
	 */
	public function handle_partial_refund( $order_id, $refund_id ) {
		$order  = wc_get_order( $order_id );
		$refund = wc_get_order( $refund_id );
		if ( ! $order || ! $refund ) {
			return;
		}

		// Keep the refund-totals cache in sync for every refunded item before any
		// early return below — the unassigned-order-items list relies on this cache
		// regardless of whether the order ends up fully refunded/cancelled.
		foreach ( $refund->get_items() as $refund_item ) {
			$order_item_id = $refund_item->get_meta( '_refunded_item_id' );
			if ( ! $order_item_id || ! $order->get_item( $order_item_id ) ) {
				continue;
			}
			WGDP_DB::set_refund_total( $order_item_id, abs( (int) $order->get_qty_refunded_for_item( $order_item_id ) ) );
		}

		// If order is fully refunded/cancelled, revoke_all_entitlements handles it via status hook.
		if ( in_array( $order->get_status(), array( 'refunded', 'cancelled' ), true ) ) {
			return;
		}

		// Detect full refund by amount — status hasn't changed yet at this point.
		// Round to cents before comparing to avoid float-precision drift across multiple partial refunds.
		$order_total    = round( (float) $order->get_total(), 2 );
		$total_refunded = round( (float) $order->get_total_refunded(), 2 );
		if ( $order_total > 0 && $total_refunded >= $order_total ) {
			$this->revoke_all_entitlements( $order_id );
			return;
		}

		$result = $this->with_sales_counter_lock( $order_id, function () use ( $order_id, $refund ) {
			$order = wc_get_order( $order_id );
			if ( ! $order ) {
				return;
			}

			$ent   = WGDP_Entitlements::instance();

			$counted_ids            = $this->get_counted_item_ids( $order );
			$counted_quantities     = $this->get_counted_quantities( $order );
			$refund_decremented_qty = $this->get_refund_decremented_quantities( $order );
			$refund_baseline_qty    = $this->get_refund_baseline_quantities( $order );
			$counted_routing        = $this->get_counted_routing( $order );
			$product_deltas         = array();
			$variation_deltas       = array();

			foreach ( $refund->get_items() as $refund_item ) {
				$refunded_qty = abs( $refund_item->get_quantity() );
				if ( $refunded_qty <= 0 ) {
					continue;
				}

				// Find the matching original order item.
				$order_item_id = $refund_item->get_meta( '_refunded_item_id' );
				if ( ! $order_item_id ) {
					continue;
				}

				$order_item = $order->get_item( $order_item_id );
				if ( ! $order_item ) {
					continue;
				}

				// Decrement sales counter for qualifying refunded items.
				$this->reconcile_item_refund_decrement(
					$order, $order_item, $counted_ids, $counted_quantities,
					$refund_baseline_qty, $refund_decremented_qty, $counted_routing,
					$product_deltas, $variation_deltas
				);

				// Calculate: remaining = original qty - total refunded qty.
				$remaining = $this->get_effective_item_quantity( $order, $order_item );

				// Hold the per-order-item lock across the count-then-revoke sequence so a
				// concurrent recipient assignment for the same order item can't slip in
				// between count_active_recipients_for_item() and the revocation below and
				// get revoked based on a now-stale snapshot. Mirrors create_entitlements().
				$lock_outcome = $ent->with_order_item_lock( $order_item_id, function () use ( $ent, $order, $order_item_id, $remaining ) {
					$active_count = $ent->count_active_recipients_for_item( $order_item_id );

					if ( $active_count <= $remaining ) {
						return;
					}

					$excess = $active_count - $remaining;
					// Get distinct recipient emails to revoke (limited to $excess recipients).
					$emails_to_revoke = $ent->get_revocation_candidates( $order_item_id, $excess );

					// Revoke all entitlements for each email.
					foreach ( $emails_to_revoke as $revoke_email ) {
						$sibling_rows = $ent->get_siblings( $order_item_id, $revoke_email );
						if ( empty( $sibling_rows ) ) {
							continue;
						}
						$failed_revoke = false;
						foreach ( $sibling_rows as $row ) {
							$result = $ent->revoke_with_drive_delete( $row, WGDP_Entitlements::REVOCATION_REASON_PARTIAL_REFUND );
							if ( is_wp_error( $result ) ) {
								$failed_revoke = true;
								$order->add_order_note( sprintf(
									'WGDP: Failed to revoke Drive access for %s — %s',
									$row['recipient_email'],
									$result->get_error_message()
								) );
							}
						}

						if ( $failed_revoke ) {
							$order->add_order_note( sprintf(
								'WGDP: Revocation for %s is pending retry because at least one Drive permission could not be removed.',
								$revoke_email
							) );
						} else {
							WGDP_Notification_Email::send_access_revoked( $revoke_email, WGDP_Entitlements::get_product_name( $sibling_rows[0] ), $sibling_rows[0]['order_id'] );
							$order->add_order_note( sprintf(
								'WGDP: Revoked all entitlements for %s (partial refund)',
								$revoke_email
							) );
						}
					}
				} );

				if ( is_wp_error( $lock_outcome ) ) {
					$order->add_order_note( sprintf(
						'WGDP: Could not lock order item #%d for partial-refund revocation — %s. Recheck from the Access Manager.',
						$order_item_id,
						$lock_outcome->get_error_message()
					) );
				}
			}

			// Apply sales counter decrements.
			foreach ( $product_deltas as $pid => $qty ) {
				WGDP_Release_Gate::increment_paid_qty( $pid, -$qty );
			}
			foreach ( $variation_deltas as $vid => $info ) {
				WGDP_Release_Gate::increment_variation_paid_qty( $info['product_id'], $vid, -$info['qty'] );
			}

			if ( ! empty( $refund_decremented_qty ) ) {
				$order->update_meta_data( '_wgdp_qty_refund_decremented_quantities', wp_json_encode( $refund_decremented_qty ) );
				$order->save();
			}

			delete_transient( 'wgdp_permission_counts' );
		} );

		if ( is_wp_error( $result ) ) {
			$order->add_order_note( 'WGDP: Could not lock this order for refund entitlement updates. Please retry the operation.' );
			return;
		}
	}

	/**
	 * Re-sync refund bookkeeping after a refund is deleted (a common "undo a
	 * mistake" admin action).
	 *
	 * The refund itself is already gone by the time this fires, so we can't tell
	 * which line items it covered — instead recompute everything for every item
	 * still on the order from WooCommerce's own refund records:
	 *  - the wgdp_refund_totals cache (used by the Missing Email list), and
	 *  - the release-gate sales counter + _wgdp_qty_refund_decremented_quantities,
	 *    which handle_partial_refund() decremented when the (now-deleted) refund
	 *    was created and never reverses on its own.
	 *
	 * Deliberately out of scope: re-granting entitlements that were revoked by
	 * the deleted refund. That's a manual, reviewable action from the Access
	 * Manager rather than something to automate silently here.
	 *
	 * @param int $refund_id Deleted refund order ID (unused).
	 * @param int $order_id  Parent order ID.
	 */
	public function resync_refund_totals_after_deletion( $refund_id, $order_id ) {
		// WC_Order::get_refunds() (which get_qty_refunded_for_item() reads) is served
		// from the 'orders' object cache and may still reflect the pre-deletion refund
		// list at this point — whether it's been invalidated yet is datastore- and
		// version-dependent. Bust the whole group before reading: this only runs on the
		// rare refund-deletion path, so the extra cache misses are cheap insurance
		// against resyncing back to the stale (inflated) totals.
		if ( class_exists( 'WC_Cache_Helper' ) && method_exists( 'WC_Cache_Helper', 'invalidate_cache_group' ) ) {
			WC_Cache_Helper::invalidate_cache_group( 'orders' );
		}

		$order = wc_get_order( $order_id );
		if ( ! $order ) {
			return;
		}

		$result = $this->with_sales_counter_lock( $order_id, function () use ( $order_id ) {
			$order = wc_get_order( $order_id );
			if ( ! $order ) {
				return;
			}

			$counted_ids            = $this->get_counted_item_ids( $order );
			$counted_quantities     = $this->get_counted_quantities( $order );
			$refund_decremented_qty = $this->get_refund_decremented_quantities( $order );
			$refund_baseline_qty    = $this->get_refund_baseline_quantities( $order );
			$counted_routing        = $this->get_counted_routing( $order );
			$product_deltas         = array();
			$variation_deltas       = array();

			foreach ( $order->get_items() as $order_item_id => $order_item ) {
				WGDP_DB::set_refund_total( $order_item_id, abs( (int) $order->get_qty_refunded_for_item( $order_item_id ) ) );

				$this->reconcile_item_refund_decrement(
					$order, $order_item, $counted_ids, $counted_quantities,
					$refund_baseline_qty, $refund_decremented_qty, $counted_routing,
					$product_deltas, $variation_deltas
				);
			}

			foreach ( $product_deltas as $pid => $qty ) {
				WGDP_Release_Gate::increment_paid_qty( $pid, -$qty );
			}
			foreach ( $variation_deltas as $vid => $info ) {
				WGDP_Release_Gate::increment_variation_paid_qty( $info['product_id'], $vid, -$info['qty'] );
			}

			$order->update_meta_data( '_wgdp_qty_refund_decremented_quantities', wp_json_encode( $refund_decremented_qty ) );
			$order->save();

			delete_transient( 'wgdp_permission_counts' );
		} );

		if ( is_wp_error( $result ) ) {
			$order->add_order_note( 'WGDP: Could not lock this order to reconcile the sales counter after a refund was deleted. Please recheck from the Access Manager.' );
		}
	}

	/**
	 * Clean up cached refund totals when a whole order is deleted.
	 *
	 * WooCommerce bulk-deletes an order's items directly in the datastore when
	 * the order itself is deleted, without firing woocommerce_before_delete_order_item
	 * per item — so the per-item cleanup in revoke_entitlements_for_deleted_order_item()
	 * never runs for this path. Sweep them here instead.
	 *
	 * @param int $order_id Order ID being deleted.
	 */
	public function delete_refund_totals_for_order( $order_id ) {
		$order = wc_get_order( $order_id );
		if ( ! $order ) {
			return;
		}

		WGDP_DB::delete_refund_totals_for_order_items( array_keys( $order->get_items() ) );
	}

	/**
	 * Revoke Drive access when an order line item is deleted in admin.
	 *
	 * WooCommerce deletes the item row after this hook, so entitlement rows still
	 * have enough context to remove any granted Drive permission.
	 *
	 * @param int $order_item_id Order item ID being deleted.
	 */
	public function revoke_entitlements_for_deleted_order_item( $order_item_id ) {
		$order_item_id = absint( $order_item_id );
		if ( ! $order_item_id ) {
			return;
		}

		// The order item row is going away regardless of whether entitlement
		// revocation below succeeds, so the cached refund total for it is moot —
		// drop it now rather than leaving an orphan row that could be inherited
		// by a future order_item_id (e.g. after a restored/re-imported DB).
		WGDP_DB::delete_refund_total( $order_item_id );

		$item     = class_exists( 'WC_Order_Factory' ) ? WC_Order_Factory::get_order_item( $order_item_id ) : null;
		$order_id = $item && method_exists( $item, 'get_order_id' ) ? absint( $item->get_order_id() ) : 0;

		$ent = WGDP_Entitlements::instance();
		$lock_result = $ent->with_order_item_lock( $order_item_id, function () use ( $ent, $order_item_id, $order_id ) {
			$rows = $ent->get_by_order_item( $order_item_id );
			if ( empty( $rows ) ) {
				return;
			}

			$revoked_count = 0;
			$error_count   = 0;
			// Prefer the item's own order id (authoritative); fall back to the
			// entitlement row only when the item could not be loaded. Use a
			// distinct name so we don't shadow the captured $order_id.
			$note_order_id = $order_id ?: (int) ( $rows[0]['order_id'] ?? 0 );

			foreach ( $rows as $row ) {
				if ( 'revoked' === ( $row['grant_status'] ?? '' ) ) {
					continue;
				}

				$result = $ent->revoke_with_drive_delete( $row, WGDP_Entitlements::REVOCATION_REASON_ORDER_ITEM_REMOVED );
				if ( is_wp_error( $result ) ) {
					$error_count++;
					continue;
				}

				$revoked_count++;
			}

			delete_transient( 'wgdp_permission_counts' );

			$order = $note_order_id ? wc_get_order( $note_order_id ) : null;
			if ( $order && ( $revoked_count || $error_count ) ) {
				$note = sprintf(
					'WGDP: Order item #%d was deleted. Revoked %d digital entitlement(s).',
					$order_item_id,
					$revoked_count
				);
				if ( $error_count ) {
					$note .= sprintf( ' %d entitlement(s) could not be fully removed from Drive and were marked for retry.', $error_count );
				}
				$order->add_order_note( $note );
			}
		} );

		// If the lock could not be acquired, no entitlements were revoked. Leave a
		// note and bail before decrementing the sales counter so we don't drop the
		// sale count while Drive permissions remain live (mirrors the other
		// with_order_item_lock call sites).
		if ( is_wp_error( $lock_result ) ) {
			$note_order_id = $order_id ?: 0;
			$order         = $note_order_id ? wc_get_order( $note_order_id ) : null;
			if ( $order ) {
				$order->add_order_note( sprintf(
					'WGDP: Could not acquire lock to revoke entitlements for deleted order item #%d (%s). Entitlements were not revoked and the sales counter was left unchanged.',
					$order_item_id,
					$lock_result->get_error_message()
				) );
			}
			error_log( sprintf(
				'WGDP: revoke_entitlements_for_deleted_order_item could not acquire lock for order item #%d: %s',
				$order_item_id,
				$lock_result->get_error_message()
			) );
			return;
		}

		$this->decrement_sales_counter_for_deleted_order_item( $order_id, $order_item_id, $item );
	}

	/**
	 * Remove a deleted line item from WGDP release-gate sales counters.
	 *
	 * @param int   $order_id      Order ID.
	 * @param int   $order_item_id Deleted order item ID.
	 * @param mixed $item          Order item before WooCommerce deletes it.
	 */
	private function decrement_sales_counter_for_deleted_order_item( $order_id, $order_item_id, $item ) {
		if ( ! $order_id || ! $item instanceof WC_Order_Item_Product ) {
			return;
		}

		$result = $this->with_sales_counter_lock( $order_id, function () use ( $order_id, $order_item_id, $item ) {
			$order = wc_get_order( $order_id );
			if ( ! $order ) {
				return;
			}

			$counted_ids = $this->get_counted_item_ids( $order );
			if ( ! in_array( $order_item_id, $counted_ids, true ) ) {
				return;
			}

			$product_id   = $item->get_product_id();
			$variation_id = $item->get_variation_id();

			$counted_quantities     = $this->get_counted_quantities( $order );
			$refund_decremented_qty = $this->get_refund_decremented_quantities( $order );
			$refund_baseline_qty    = $this->get_refund_baseline_quantities( $order );
			$counted_routing        = $this->get_counted_routing( $order );
			$counted_qty            = $this->get_counted_quantity_for_item( $order, $item, $counted_quantities );
			$product_deltas         = array();
			$variation_deltas       = array();

			// Partial refunds already decremented part of this item's counted
			// quantity. Only subtract what's still counted so we don't double-count
			// the refunded portion (mirrors revoke_all_entitlements()).
			$already_removed = $refund_decremented_qty[ $order_item_id ] ?? ( $refund_decremented_qty[ (string) $order_item_id ] ?? 0 );
			$remaining_qty   = max( 0, $counted_qty - (int) $already_removed );

			$routing = $this->get_routing_for_item( $counted_routing, $order_item_id, $product_id, $variation_id );
			$this->add_counter_delta( $product_deltas, $variation_deltas, $product_id, $variation_id, $remaining_qty, $routing );

			foreach ( $product_deltas as $pid => $qty ) {
				WGDP_Release_Gate::increment_paid_qty( $pid, -$qty );
			}
			foreach ( $variation_deltas as $vid => $info ) {
				WGDP_Release_Gate::increment_variation_paid_qty( $info['product_id'], $vid, -$info['qty'] );
			}

			$counted_ids = array_values( array_filter( $counted_ids, function ( $id ) use ( $order_item_id ) {
				return (int) $id !== (int) $order_item_id;
			} ) );
			unset(
				$counted_quantities[ $order_item_id ],
				$counted_quantities[ (string) $order_item_id ],
				$refund_decremented_qty[ $order_item_id ],
				$refund_decremented_qty[ (string) $order_item_id ],
				$refund_baseline_qty[ $order_item_id ],
				$refund_baseline_qty[ (string) $order_item_id ],
				$counted_routing[ $order_item_id ],
				$counted_routing[ (string) $order_item_id ]
			);

			$order->update_meta_data( '_wgdp_qty_counted_items', wp_json_encode( $counted_ids ) );
			$order->update_meta_data( '_wgdp_qty_counted_quantities', wp_json_encode( $counted_quantities ) );
			$order->update_meta_data( '_wgdp_qty_refund_decremented_quantities', wp_json_encode( $refund_decremented_qty ) );
			$order->update_meta_data( '_wgdp_qty_refund_baseline_quantities', wp_json_encode( $refund_baseline_qty ) );
			$order->update_meta_data( '_wgdp_qty_counted_routing', wp_json_encode( $counted_routing ) );
			$order->add_order_note( sprintf(
				'WGDP: Removed order item #%d from digital release sales counters.',
				$order_item_id
			) );
			$order->save();
		} );

		if ( is_wp_error( $result ) ) {
			$order = wc_get_order( $order_id );
			if ( $order ) {
				$order->add_order_note( 'WGDP: Could not lock this order to update release sales counters after an item was deleted. Please recalculate counters.' );
			}
		}
	}

	/**
	 * Execute a callback while holding a per-order sales counter lock.
	 */
	private function with_sales_counter_lock( $order_id, $callback ) {
		$lock_name = 'wgdp_sales_counter_' . absint( $order_id );
		return WGDP_DB::with_named_lock(
			$lock_name,
			10,
			$callback,
			new WP_Error( 'wgdp_sales_counter_lock_failed', 'Could not lock this order for sales counter update.' )
		);
	}

	/**
	 * Update the sales counter for qualifying items in an order.
	 *
	 * Uses per-item tracking via _wgdp_qty_counted_items (JSON array of item IDs)
	 * to prevent double-counting while supporting per-item trigger timing.
	 */
	public function update_sales_counter( $order_id, $forced_event = '' ) {
		// Detect trigger event from current action.
		$current = $forced_event ?: current_action();
		if ( 'woocommerce_order_status_completed' === $current || 'on_completion' === $current ) {
			$current_event = 'on_completion';
		} else {
			$current_event = 'on_payment';
		}

		$result = $this->with_sales_counter_lock( $order_id, function () use ( $order_id, $current_event ) {
			$order = wc_get_order( $order_id );
			if ( ! $order ) {
				return;
			}

			if ( $this->should_defer_preorder_order( $order ) ) {
				return;
			}

			// Load already-counted item IDs and net quantities.
			$counted_ids            = $this->get_counted_item_ids( $order );
			$counted_quantities     = $this->get_counted_quantities( $order );
			$refund_decremented_qty = $this->get_refund_decremented_quantities( $order );
			$refund_baseline_qty    = $this->get_refund_baseline_quantities( $order );
			$counted_routing        = $this->get_counted_routing( $order );

			$product_deltas   = array(); // product_id => qty (only counting variations).
			$variation_deltas = array(); // variation_id => ['product_id' => int, 'qty' => int].
			$new_counted      = array();

			foreach ( $order->get_items() as $item ) {
				$product_id    = $item->get_product_id();
				$variation_id  = $item->get_variation_id();
				$order_item_id = $item->get_id();

				// Skip if already counted, and upgrade discs: the Digital sale they
				// replace was counted already.
				if ( in_array( $order_item_id, $counted_ids, true ) || WGDP_Upgrade_Offers::is_upgrade_item( $item ) ) {
					continue;
				}

				// A variation without digital access (e.g. a DVD) can still count
				// toward the product's sales total when explicitly ticked to.
				$counted_non_digital = WGDP_Release_Gate::is_counted_non_digital_variation( $product_id, $variation_id ?: 0 );
				if ( ! $counted_non_digital && ! WGDP_Product_Meta::variation_qualifies_for_digital( $product_id, $variation_id ?: 0 ) ) {
					continue;
				}

				// Per-item trigger check (same logic as create_entitlements).
				$item_trigger = WGDP_Product_Meta::get_entitlement_trigger( $product_id );
				if ( 'on_payment' === $current_event && 'on_completion' === $item_trigger ) {
					continue;
				}

				// No Drive access is granted for a non-digital item, so the
				// account check below does not apply to it.
				if ( ! $counted_non_digital ) {
				// Mirror create_entitlements' account-connectivity check: if no
				// entitlement will be created for this item, don't advance the
				// release-gate counter for it either, and don't mark it counted —
				// leave it eligible for reprocessing once the account is reconnected.
				$account_id = WGDP_Product_Meta::get_account_for_item( $product_id, $variation_id );
				if ( empty( $account_id ) || ! WGDP_Google_Auth::instance()->is_account_connected( $account_id ) ) {
					$order->add_order_note( sprintf(
						'WGDP: No connected Google account for item "%s". Sales counter not incremented — the release-gate threshold may undercount until the account is reconnected and this order is reprocessed.',
						$item->get_name()
					) );
					// Reuse create_entitlements()'s dedupe key ('order_' . $order_id):
					// both hooks fire for the same order/account problem on the same
					// request (processing/completed), just at different priorities, so
					// sharing the key means only one admin email goes out per order —
					// whichever of the two runs first — instead of two near-duplicates.
					// If create_entitlements() didn't alert for this order (e.g. it
					// exited earlier for an unrelated reason), this call still fires
					// normally since the dedupe key won't have been used yet.
					WGDP_Notification_Email::send_admin_google_alert(
						$account_id,
						sprintf( 'update the sales counter for order #%d ("%s")', $order_id, $item->get_name() ),
						'order_' . $order_id
					);
					continue;
				}
				}

				$qty = $this->get_effective_item_quantity( $order, $item );
				if ( $qty <= 0 ) {
					continue;
				}

				$routing = $this->compute_counter_routing( $product_id, $variation_id );
				$this->add_counter_delta( $product_deltas, $variation_deltas, $product_id, $variation_id, $qty, $routing );

				$new_counted[] = $order_item_id;
				$counted_quantities[ (int) $order_item_id ] = $qty;
				$refund_decremented_qty[ (int) $order_item_id ] = 0;
				$refund_baseline_qty[ (int) $order_item_id ] = abs( (int) $order->get_qty_refunded_for_item( $order_item_id ) );
				$counted_routing[ (int) $order_item_id ] = $routing;
			}

			if ( empty( $product_deltas ) && empty( $variation_deltas ) && empty( $new_counted ) ) {
				return;
			}

			// Increment product-level counters.
			foreach ( $product_deltas as $pid => $qty ) {
				WGDP_Release_Gate::increment_paid_qty( $pid, $qty );
			}

			// Increment variation-level counters.
			foreach ( $variation_deltas as $vid => $info ) {
				WGDP_Release_Gate::increment_variation_paid_qty( $info['product_id'], $vid, $info['qty'] );
			}

			$counted_ids = array_merge( $counted_ids, $new_counted );
			$order->update_meta_data( '_wgdp_qty_counted_items', wp_json_encode( $counted_ids ) );
			$order->update_meta_data( '_wgdp_qty_counted_quantities', wp_json_encode( $counted_quantities ) );
			$order->update_meta_data( '_wgdp_qty_refund_decremented_quantities', wp_json_encode( $refund_decremented_qty ) );
			$order->update_meta_data( '_wgdp_qty_refund_baseline_quantities', wp_json_encode( $refund_baseline_qty ) );
			$order->update_meta_data( '_wgdp_qty_counted_routing', wp_json_encode( $counted_routing ) );
			$order->save();
		} );

		if ( is_wp_error( $result ) ) {
			$order = wc_get_order( $order_id );
			if ( $order ) {
				$order->add_order_note( 'WGDP: Could not lock this order for sales counter update. Please retry the operation.' );
			}
		}
	}

	/**
	 * Tell WooCommerce that digital-only items (no shipping) don't need processing.
	 *
	 * When all items in an order return false, WooCommerce sets the order
	 * status to "completed" instead of "processing" after payment.
	 */
	public function item_needs_processing( $needs_processing, $product, $order_id ) {
		if ( ! $product ) {
			return $needs_processing;
		}

		if ( $order_id ) {
			$order = wc_get_order( $order_id );
			if ( $order instanceof WC_Order && $this->should_defer_preorder_order( $order ) ) {
				return true;
			}
		}

		$product_id   = $product->get_parent_id() ?: $product->get_id();
		$variation_id = $product->get_parent_id() ? $product->get_id() : 0;

		if ( ! WGDP_Product_Meta::variation_qualifies_for_digital( $product_id, $variation_id ) ) {
			return $needs_processing;
		}

		// If the item requires shipping, it still needs processing.
		if ( WGDP_Product_Meta::item_requires_shipping( $product_id, $variation_id ) ) {
			return true;
		}

		return false;
	}

	/**
	 * Auto-complete a digital-only order if all entitlements are granted.
	 *
	 * Checks that every item in the order is digital-only (no shipping needed)
	 * and all entitlements have been granted before marking the order as completed.
	 */
	public function maybe_auto_complete_order( $order_id ) {
		$order = wc_get_order( $order_id );
		if ( ! $order ) {
			return;
		}

		// Only auto-complete orders that are currently processing.
		if ( 'processing' !== $order->get_status() ) {
			return;
		}

		$ent = WGDP_Entitlements::instance();

		foreach ( $order->get_items() as $item ) {
			$product_id   = $item->get_product_id();
			$variation_id = $item->get_variation_id();

			$qualifies = WGDP_Product_Meta::variation_qualifies_for_digital( $product_id, $variation_id ?: 0 );

			if ( $qualifies ) {
				// Item has digital access — check if it also needs shipping.
				if ( WGDP_Product_Meta::item_requires_shipping( $product_id, $variation_id ?: 0 ) ) {
					// Physical + digital item (e.g. DVD with digital) — order needs shipping.
					return;
				}

				// Fully-refunded item has nothing left to deliver — create_entitlements()
				// never creates rows for it (effective qty <= 0), so it can't block
				// completion on an empty entitlement list below.
				if ( $this->get_effective_item_quantity( $order, $item ) <= 0 ) {
					continue;
				}

				// Digital-only — verify all entitlements for this item are granted.
				$item_entitlements = $ent->get_by_order_item( $item->get_id() );
				if ( empty( $item_entitlements ) ) {
					// No entitlements yet (might not be created) — not ready.
					return;
				}
				$has_granted = false;
				foreach ( $item_entitlements as $e ) {
					if ( 'revoked' === $e['grant_status'] ) {
						continue; // Revoked entitlements don't block completion.
					}
					if ( 'granted' !== $e['grant_status'] ) {
						return; // Not yet granted.
					}
					$has_granted = true;
				}
				if ( ! $has_granted ) {
					// Every entitlement for this item was revoked — the customer has
					// no live access, so this item isn't actually delivered.
					return;
				}
			} else {
				// Non-digital item — order needs shipping.
				return;
			}
		}

		// All items are digital-only and all entitlements granted.
		$order->update_status( 'completed', 'WGDP: Auto-completed — all digital entitlements granted.' );
	}

	/**
	 * Register the admin meta box on order edit screens.
	 */
	public function register_meta_box() {
		// HPOS screen.
		$screen = null;
		try {
			if ( function_exists( 'wc_get_container' ) && class_exists( \Automattic\WooCommerce\Internal\Admin\Orders\PageController::class ) ) {
				$controller = wc_get_container()->get( \Automattic\WooCommerce\Internal\Admin\Orders\PageController::class );
				if ( method_exists( $controller, 'get_current_screen_id' ) ) {
					$screen = $controller->get_current_screen_id();
				}
			}
		} catch ( \Throwable $e ) {
			$screen = null;
		}

		if ( $screen ) {
			add_meta_box(
				'wgdp-recipients',
				'GDrive Digital Recipients',
				array( $this, 'render_meta_box' ),
				$screen,
				'normal',
				'default'
			);
		}

		// HPOS screen (generic).
		add_meta_box(
			'wgdp-recipients',
			'GDrive Digital Recipients',
			array( $this, 'render_meta_box' ),
			'woocommerce_page_wc-orders',
			'normal',
			'default'
		);

		// Legacy shop_order screen.
		add_meta_box(
			'wgdp-recipients',
			'GDrive Digital Recipients',
			array( $this, 'render_meta_box' ),
			'shop_order',
			'normal',
			'default'
		);
	}

	/**
	 * Render the meta box (HPOS).
	 */
	public function render_meta_box( $post_or_order ) {
		$order = $post_or_order instanceof WC_Order ? $post_or_order : wc_get_order( $post_or_order->ID );
		if ( ! $order ) {
			return;
		}
		echo '<div class="wgdp-order-recipients-content" data-order-id="' . esc_attr( $order->get_id() ) . '">';
		$this->render_meta_box_content( $order );
		echo '</div>';
	}

	/**
	 * Render the meta box content.
	 */
	private function render_meta_box_content( $order ) {
		if ( $this->should_defer_preorder_order( $order ) ) {
			echo '<p>Digital access is deferred until this preorder campaign is successfully charged.</p>';
			return;
		}

		$ent  = WGDP_Entitlements::instance();
		$rows = $ent->get_by_order( $order->get_id() );

		echo '<p style="margin:0 0 10px;"><button type="button" class="button button-small wgdp-refresh-order-recipients-btn" data-order-id="' . esc_attr( $order->get_id() ) . '">Refresh Digital Recipients</button></p>';

		// Group existing entitlements by order_item_id, then by recipient_email.
		$grouped = array();
		foreach ( $rows as $row ) {
			$grouped[ $row['order_item_id'] ][ $row['recipient_email'] ][] = $row;
		}

		$has_qualifying_items = false;

		foreach ( $order->get_items() as $item ) {
			$product_id   = $item->get_product_id();
			$variation_id = $item->get_variation_id();
			$order_item_id = $item->get_id();

			if ( WGDP_Upgrade_Offers::is_upgrade_item( $item ) || ! WGDP_Product_Meta::variation_qualifies_for_digital( $product_id, $variation_id ?: 0 ) ) {
				continue;
			}

			$has_qualifying_items = true;
			$by_email = isset( $grouped[ $order_item_id ] ) ? $grouped[ $order_item_id ] : array();

			echo '<h4 style="margin:12px 0 6px;">' . esc_html( $item->get_name() ) . '</h4>';

			if ( ! empty( $by_email ) ) {
				echo '<table class="widefat fixed striped wgdp-recipients-table" data-order-item-id="' . esc_attr( $order_item_id ) . '" style="margin-bottom:12px;">';
				echo '<thead><tr><th style="width:30px;">#</th><th>Email</th><th>Files</th><th>Verification</th><th>Grant</th><th>Actions</th></tr></thead>';
				echo '<tbody>';

				foreach ( $by_email as $email => $entitlements ) {
					$this->render_recipient_row( $entitlements );
				}

				echo '</tbody></table>';
			}

			// "Add Recipient" inline form.
			echo '<div class="wgdp-add-entitlement-form" style="margin-bottom:16px;">';
			echo '<input type="email" class="wgdp-add-email-input" placeholder="recipient@example.com" style="width:260px;margin-right:4px;" />';
			echo '<button type="button" class="button button-small wgdp-add-entitlement-btn" '
				. 'data-order-id="' . esc_attr( $order->get_id() ) . '" '
				. 'data-order-item-id="' . esc_attr( $order_item_id ) . '">'
				. 'Add Recipient</button>';
			echo '</div>';
		}

		if ( ! $has_qualifying_items ) {
			echo '<p>No saved items in this order qualify for digital access.</p>';
			echo '<p class="description">If you just added a SKU to a manual order, save/update the order items or refresh this box after WooCommerce finishes adding the item.</p>';
		}
	}

	/**
	 * AJAX: Re-render the order recipients meta box after WooCommerce order-item updates.
	 */
	public function ajax_refresh_order_recipients() {
		check_ajax_referer( 'wgdp_admin_nonce', 'nonce' );

		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_send_json_error( 'Permission denied.' );
		}

		$order_id = absint( $_POST['order_id'] ?? 0 );
		if ( ! $order_id ) {
			wp_send_json_error( 'Missing order ID.' );
		}

		$order = wc_get_order( $order_id );
		if ( ! $order ) {
			wp_send_json_error( 'Order not found.' );
		}

		ob_start();
		$this->render_meta_box_content( $order );
		$html = ob_get_clean();

		wp_send_json_success( array(
			'html' => $html,
		) );
	}

	/**
	 * Render a grouped recipient row in the meta box table.
	 *
	 * @param array $entitlements All entitlement rows for the same order_item_id + recipient_email.
	 */
	private function render_recipient_row( $entitlements ) {
		$active_entitlements = array_values( array_filter( $entitlements, function ( $row ) {
			return 'revoked' !== $row['grant_status'];
		} ) );
		$display_entitlements = ! empty( $active_entitlements ) ? $active_entitlements : $entitlements;
		$primary              = $display_entitlements[0];
		$file_count           = count( $display_entitlements );

		// Determine overall verification status (worst-case).
		$v_status = 'verified';
		foreach ( $display_entitlements as $e ) {
			if ( 'pending' === $e['verification_status'] || 'expired' === $e['verification_status'] ) {
				$v_status = $e['verification_status'];
				break;
			}
		}

		// Determine overall grant status.
		$g_statuses = array_unique( wp_list_pluck( $display_entitlements, 'grant_status' ) );
		if ( in_array( 'revocation_error', $g_statuses, true ) ) {
			$g_status = 'revocation_error';
		} elseif ( in_array( 'error', $g_statuses, true ) ) {
			$g_status = 'error';
		} elseif ( in_array( 'pending', $g_statuses, true ) ) {
			$g_status = 'pending';
		} elseif ( in_array( 'pending_release', $g_statuses, true ) ) {
			$g_status = 'pending_release';
		} elseif ( in_array( 'granted', $g_statuses, true ) ) {
			$g_status = 'granted';
		} elseif ( in_array( 'revoked', $g_statuses, true ) ) {
			$g_status = 'revoked';
		} else {
			$g_status = $g_statuses[0];
		}

		$v_class = 'wgdp-vstatus--' . esc_attr( $v_status );
		$g_class = 'wgdp-gstatus--' . esc_attr( $g_status );

		$grant_label = $g_status;
		if ( 'pending_release' === $grant_label ) {
			$grant_label = $this->are_pending_release_rows_released( $display_entitlements ) ? 'Queued for Grant' : 'Pending Release';
		} elseif ( 'revocation_error' === $grant_label ) {
			$grant_label = 'Revocation Error';
		} else {
			$grant_label = ucfirst( $grant_label );
		}

		echo '<tr>';
		echo '<td>' . esc_html( $primary['recipient_index'] ) . '</td>';
		echo '<td>' . esc_html( $primary['recipient_email'] ) . '</td>';
		echo '<td>' . esc_html( $file_count ) . ' file' . ( $file_count > 1 ? 's' : '' ) . '</td>';
		echo '<td><span class="wgdp-status-badge ' . $v_class . '">' . esc_html( ucfirst( $v_status ) ) . '</span></td>';
		echo '<td><span class="wgdp-status-badge ' . $g_class . '">' . esc_html( $grant_label ) . '</span>';

		// Show errors.
		foreach ( $entitlements as $e ) {
			if ( ! empty( $e['grant_error'] ) ) {
				echo '<br><small style="color:#d63638;">' . esc_html( $e['grant_error'] ) . '</small>';
				break; // Show first error only.
			}
			if ( ! empty( $e['revocation_error'] ) ) {
				echo '<br><small style="color:#d63638;">' . esc_html( $e['revocation_error'] ) . '</small>';
				break;
			}
		}
		echo '</td>';
		echo '<td>';

		if ( 'revoked' !== $g_status ) {
			// Use the primary entitlement (the one with OTP) for actions.
			$action_id = $primary['id'];
			// Find the entitlement with a claim_token_hash (the primary).
			foreach ( $entitlements as $e ) {
				if ( ! empty( $e['claim_token_hash'] ) ) {
					$action_id = $e['id'];
					break;
				}
			}

			if ( 'pending' === $v_status || 'expired' === $v_status ) {
				echo '<button type="button" class="button button-small wgdp-resend-otp-btn" '
					. 'data-entitlement-id="' . esc_attr( $action_id ) . '">Resend OTP</button> ';
			}
			echo '<button type="button" class="button button-small wgdp-am-request-new-email-btn" '
				. 'data-entitlement-id="' . esc_attr( $primary['id'] ) . '">Remove Account</button> ';
			if ( 'error' === $g_status ) {
				echo '<button type="button" class="button button-small wgdp-retry-grant-btn" '
					. 'data-entitlement-id="' . esc_attr( $primary['id'] ) . '">Retry Grant</button> ';
			}
			echo '<button type="button" class="button button-small wgdp-revoke-entitlement-btn" '
				. 'data-entitlement-id="' . esc_attr( $primary['id'] ) . '" '
				. 'style="color:#b32d2e;">Revoke</button>';
		}

		echo '</td>';
		echo '</tr>';
	}

	/**
	 * True when every pending_release row in a recipient group has an open release gate.
	 */
	private function are_pending_release_rows_released( $entitlements ) {
		$found_pending_release = false;

		foreach ( $entitlements as $row ) {
			if ( 'pending_release' !== ( $row['grant_status'] ?? '' ) ) {
				continue;
			}

			$found_pending_release = true;
			if ( ! WGDP_Release_Gate::is_item_released(
				(int) ( $row['product_id'] ?? 0 ),
				(int) ( $row['variation_id'] ?? 0 )
			) ) {
				return false;
			}
		}

		return $found_pending_release;
	}

	/**
	 * AJAX: Resend OTP for an entitlement.
	 */
	public function ajax_resend_otp() {
		check_ajax_referer( 'wgdp_admin_nonce', 'nonce' );

		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_send_json_error( 'Permission denied.' );
		}

		$entitlement_id = absint( $_POST['entitlement_id'] ?? 0 );
		if ( ! $entitlement_id ) {
			wp_send_json_error( 'Missing entitlement ID.' );
		}

		$ent = WGDP_Entitlements::instance();
		$row = $ent->get( $entitlement_id );
		if ( ! $row ) {
			wp_send_json_error( 'Entitlement not found.' );
		}

		if ( 'revoked' === $row['grant_status'] ) {
			wp_send_json_error( 'Cannot resend OTP for a revoked entitlement.' );
		}

		if ( 'verified' === $row['verification_status'] ) {
			wp_send_json_error( 'Cannot resend OTP — this entitlement is already verified.' );
		}

		$tokens = $ent->issue_otp_for_recipient_group( $entitlement_id );
		if ( is_wp_error( $tokens ) ) {
			wp_send_json_error( $tokens->get_error_message() );
		}

		$order = wc_get_order( $row['order_id'] );
		$item  = $order ? $order->get_item( $row['order_item_id'] ) : null;

		// issue_otp_for_recipient_group() has already rotated the OTP/claim token
		// and invalidated the group's prior tokens. If the order or item can no
		// longer be loaded we cannot render the email, so report the failure
		// rather than claiming success — the recipient received nothing and any
		// previously-valid token was just replaced.
		if ( ! $order || ! $item ) {
			delete_transient( 'wgdp_permission_counts' );
			wp_send_json_error( 'Verification code was created, but the order or line item could not be loaded, so no email was sent.' );
		}

		$mail_result = WGDP_Notification_Email::send_otp( $row['recipient_email'], $tokens['otp'], $tokens['claim_token'], $order, $item );
		if ( is_wp_error( $mail_result ) ) {
			wp_send_json_error( 'Verification code was created, but email failed: ' . $mail_result->get_error_message() );
		}

		delete_transient( 'wgdp_permission_counts' );
		wp_send_json_success( 'Verification email resent.' );
	}

	/**
	 * AJAX: Add a new entitlement to an order item.
	 */
	public function ajax_add_entitlement() {
		WGDP_Entitlements::ajax_create_entitlement( 'added by admin' );
	}

	/**
	 * AJAX: Revoke all entitlements for a recipient (all files in the same order item).
	 */
	public function ajax_revoke_entitlement() {
		check_ajax_referer( 'wgdp_admin_nonce', 'nonce' );

		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_send_json_error( 'Permission denied.' );
		}

		$entitlement_id = absint( $_POST['entitlement_id'] ?? 0 );
		if ( ! $entitlement_id ) {
			wp_send_json_error( 'Missing entitlement ID.' );
		}

		$ent = WGDP_Entitlements::instance();
		$row = $ent->get( $entitlement_id );
		if ( ! $row ) {
			wp_send_json_error( 'Entitlement not found.' );
		}

		if ( 'revoked' === $row['grant_status'] ) {
			wp_send_json_error( 'Already revoked.' );
		}

		// Scope: 'single' revokes only this entitlement; default revokes all siblings.
		$scope = isset( $_POST['scope'] ) ? sanitize_text_field( wp_unslash( $_POST['scope'] ) ) : 'all';

		if ( 'single' === $scope ) {
			$all_rows = array( $row );
		} else {
			// Collect all sibling rows (same order item + recipient), including the primary.
			$all_rows = $ent->get_siblings( $row['order_item_id'], $row['recipient_email'] );
			if ( empty( $all_rows ) ) {
				$all_rows = array( $row );
			}
		}

		$drive_warning = '';
		$revoked_count = 0;

		foreach ( $all_rows as $sibling ) {
			if ( 'revoked' === $sibling['grant_status'] ) {
				continue;
			}

			$result = $ent->revoke_with_drive_delete( $sibling, WGDP_Entitlements::REVOCATION_REASON_MANUAL );
			if ( is_wp_error( $result ) ) {
				$drive_warning = $drive_warning ?: $result->get_error_message();
				continue;
			}
			$revoked_count++;
		}

		// Send one revocation email for the recipient as long as at least one row
		// was actually revoked, even if a sibling's Drive delete failed. This
		// matches revoke_all_entitlements(), which notifies the recipient as soon
		// as any of their rows is successfully revoked; suppressing the email on a
		// partial failure would silently strip access to the succeeded files.
		if ( $revoked_count > 0 ) {
			WGDP_Notification_Email::send_access_revoked( $row['recipient_email'], WGDP_Entitlements::get_product_name( $row ), $row['order_id'] ?? 0 );
		}
		delete_transient( 'wgdp_permission_counts' );

		if ( $drive_warning ) {
			wp_send_json_success( array(
				'status'        => 'revocation_error',
				'message'       => 'Could not remove one or more Drive permissions. The row is marked Revocation Error and will retry automatically. Error: ' . $drive_warning,
				'revoked_count' => $revoked_count,
			) );
		}

		wp_send_json_success( array(
			'status'        => 'revoked',
			'message'       => 'Entitlement revoked.',
			'revoked_count' => $revoked_count,
		) );
	}

	/**
	 * Add Drive column to orders list.
	 */
	public function add_orders_column( $columns ) {
		$new_columns = array();
		foreach ( $columns as $key => $label ) {
			$new_columns[ $key ] = $label;
			if ( 'order_status' === $key ) {
				$new_columns['wgdp_drive'] = 'Drive';
			}
		}
		return $new_columns;
	}

	/**
	 * Render Drive column (HPOS).
	 */
	public function render_orders_column( $column_name, $order ) {
		if ( 'wgdp_drive' !== $column_name ) {
			return;
		}
		if ( is_numeric( $order ) ) {
			$order = wc_get_order( $order );
		}
		if ( ! $order ) {
			echo '&mdash;';
			return;
		}
		$this->output_drive_column_icon( $order );
	}

	/**
	 * Render Drive column on legacy shop_order list table.
	 */
	public function render_legacy_orders_column( $column_name, $post_id ) {
		$this->render_orders_column( $column_name, $post_id );
	}

	/**
	 * Output the Drive column icon.
	 */
	private function output_drive_column_icon( $order ) {
		if ( ! $order->get_meta( '_wgdp_has_drive_items' ) ) {
			echo '<span class="wgdp-column-icon wgdp-column-icon--none">&mdash;</span>';
			return;
		}

		$ent  = WGDP_Entitlements::instance();
		$rows = $ent->get_by_order( $order->get_id() );

		$has_errors          = false;
		$has_pending         = false;
		$has_pending_release = false;
		$has_queued_grant    = false;
		$has_granted         = false;
		$all_revoked         = true;

		foreach ( $rows as $row ) {
			if ( 'revoked' === $row['grant_status'] ) {
				continue;
			}
			$all_revoked = false;
			if ( in_array( $row['grant_status'], array( 'error', 'revocation_error' ), true ) ) {
				$has_errors = true;
			} elseif ( 'pending_release' === $row['grant_status'] ) {
				if ( WGDP_Release_Gate::is_item_released( (int) $row['product_id'], (int) ( $row['variation_id'] ?? 0 ) ) ) {
					$has_queued_grant = true;
				} else {
					$has_pending_release = true;
				}
			} elseif ( 'granted' === $row['grant_status'] ) {
				$has_granted = true;
			} else {
				$has_pending = true;
			}
		}

		if ( $all_revoked ) {
			echo '<span class="wgdp-column-icon wgdp-column-icon--revoked" title="All revoked">&#10005;</span>';
		} elseif ( $has_errors ) {
			echo '<span class="wgdp-column-icon wgdp-column-icon--warning" title="Has errors">&#9888;</span>';
		} elseif ( $has_pending ) {
			echo '<span class="wgdp-column-icon wgdp-column-icon--pending" title="Pending verification">&#9679;</span>';
		} elseif ( $has_pending_release ) {
			echo '<span class="wgdp-column-icon wgdp-column-icon--pending" title="Pending release">&#9679;</span>';
		} elseif ( $has_queued_grant ) {
			echo '<span class="wgdp-column-icon wgdp-column-icon--pending" title="Queued for Grant">&#9679;</span>';
		} else {
			echo '<span class="wgdp-column-icon wgdp-column-icon--ok" title="All granted">&#10003;</span>';
		}
	}

	/**
	 * Enqueue admin assets on order screens.
	 */
	public function enqueue_order_assets( $hook ) {
		$screen = get_current_screen();
		if ( ! $screen ) {
			return;
		}

		$is_order_edit = ( 'shop_order' === $screen->post_type && in_array( $hook, array( 'post.php', 'post-new.php' ), true ) )
			|| ( 'woocommerce_page_wc-orders' === $screen->id );
		$is_order_list = ( 'edit-shop_order' === $screen->id )
			|| ( 'edit.php' === $hook && 'shop_order' === $screen->post_type );

		if ( ! $is_order_edit && ! $is_order_list ) {
			return;
		}

		wp_enqueue_style(
			'wgdp-admin',
			WGDP_PLUGIN_URL . 'admin/css/wgdp-admin.css',
			array(),
			WGDP_VERSION
		);

		wp_enqueue_script(
			'wgdp-order-admin',
			WGDP_PLUGIN_URL . 'admin/js/wgdp-admin.js',
			array( 'jquery' ),
			WGDP_VERSION,
			true
		);
		wp_localize_script( 'wgdp-order-admin', 'wgdp', array(
			'ajax_url' => admin_url( 'admin-ajax.php' ),
			'nonce'    => wp_create_nonce( 'wgdp_admin_nonce' ),
		) );
	}

	/**
	 * When a product's release gate opens (min_sales_qty threshold met, or a
	 * manual release), email every order still missing a recipient for this
	 * product asking the customer to submit their Google account. Without
	 * this, an order with no recipient just sits — create_entitlements()
	 * never had anything to act on for it, and nothing else nudges the
	 * customer beyond the one link WooCommerce's own order emails carry.
	 *
	 * @param int $product_id Released product ID.
	 */
	public function notify_unassigned_recipients_on_release( $product_id ) {
		$this->notify_on_release_or_retry( $product_id, 0 );
	}

	/**
	 * Send the release reminder; if another reminder run for this product holds
	 * the lock, try again in a minute instead of dropping it.
	 *
	 * @param int $product_id   Product ID.
	 * @param int $variation_id Released variation ID, or 0 for the product.
	 */
	public function notify_on_release_or_retry( $product_id, $variation_id = 0 ) {
		$product_id   = (int) $product_id;
		$variation_id = (int) $variation_id;
		if ( ! get_post( $product_id ) ) {
			return;
		}
		if ( true !== $this->notify_unassigned_recipients_for_product( $product_id, $variation_id ) ) {
			wp_schedule_single_event( time() + 60, 'wgdp_retry_release_notify', array( $product_id, $variation_id ) );
		}
	}

	/**
	 * Same as notify_unassigned_recipients_on_release(), for a single
	 * variation's own release gate. Reuses the product-level lookup and
	 * narrows it to the released variation.
	 *
	 * @param int $product_id   Parent product ID.
	 * @param int $variation_id Released variation ID.
	 */
	public function notify_unassigned_recipients_on_variation_release( $product_id, $variation_id ) {
		$this->notify_on_release_or_retry( $product_id, $variation_id );
	}

	/**
	 * Files were added to a product or variation (scheduled by
	 * WGDP_Product_Meta::schedule_files_added_notice()). If the item is released,
	 * email buyers who still have no Google account on file. Not released yet:
	 * nothing is sent; the release reminder emails them when the goal is met.
	 *
	 * @param int $product_id   Product ID.
	 * @param int $variation_id Variation ID (0 for the product).
	 */
	public function notify_on_files_added( $product_id, $variation_id = 0 ) {
		$product_id   = (int) $product_id;
		$variation_id = (int) $variation_id;
		if ( ! get_post( $product_id ) || ! WGDP_Release_Gate::is_item_released( $product_id, $variation_id ) ) {
			return;
		}
		// Own dedupe key per variation, so an order already reminded at release
		// (for another option) still hears about this option's new files.
		$done = $this->notify_unassigned_recipients_for_product( $product_id, $variation_id, $variation_id ? 'files:' . $variation_id : 'files:' . $product_id );
		if ( true !== $done ) {
			// A release reminder for this product held the lock: try again shortly.
			wp_schedule_single_event( time() + 60, 'wgdp_notify_files_added', array( $product_id, $variation_id ) );
		}
	}

	/**
	 * Shared implementation: find unassigned order items for a product (optionally
	 * narrowed to one variation) and send one reminder email per affected order.
	 *
	 * @param int $product_id   Product ID.
	 * @param int $variation_id Optional variation ID to narrow to.
	 */
	private function notify_unassigned_recipients_for_product( $product_id, $variation_id = 0, $dedupe_key = null ) {
		$dedupe_key = null === $dedupe_key ? (int) $product_id : (string) $dedupe_key;
		return WGDP_DB::with_named_lock( 'wgdp_release_notify_' . $product_id, 10, function () use ( $product_id, $variation_id, $dedupe_key ) {
			$ent          = WGDP_Entitlements::instance();
			$product_name = get_the_title( $product_id );
			$page         = 1;
			$notified_orders = array();

			do {
				$result = $ent->get_unassigned_order_items( array(
					'product_id' => $product_id,
					'per_page'   => 100,
					'page'       => $page,
				) );

				foreach ( $result['items'] as $row ) {
					if ( $variation_id && (int) $row['variation_id'] !== (int) $variation_id ) {
						continue;
					}

					// A product-wide release or files added at product level reach every
					// variation: one still behind its own unmet gate is not told yet.
					if ( ! WGDP_Release_Gate::is_item_released( (int) $row['product_id'], (int) $row['variation_id'] ) ) {
						continue;
					}

					$order_id = (int) $row['order_id'];
					if ( isset( $notified_orders[ $order_id ] ) ) {
						continue; // One reminder per order, not per unassigned line item.
					}

					$order = wc_get_order( $order_id );
					if ( ! $order ) {
						continue;
					}

					$notified_orders[ $order_id ] = true;

					// Persistent, cross-invocation dedup: the wgdp_release_notify_<product_id>
					// lock above only stops a product-level and variation-level release for
					// the SAME product from re-notifying simultaneously (they share that lock
					// name) — it doesn't stop two separate, non-overlapping calls (a retry, or
					// a product release followed later by a variation release under it) from
					// each re-emailing the same still-unassigned order. This order-meta marker
					// makes "already reminded for this product's release" durable across calls.
					$reminded_products = json_decode( $order->get_meta( '_wgdp_release_reminder_sent_products' ), true );
					if ( ! is_array( $reminded_products ) ) {
						$reminded_products = array();
					}
					$reminded_keys = array_map( 'strval', $reminded_products );
					if ( in_array( (string) $dedupe_key, $reminded_keys, true ) ) {
						continue;
					}
					// The release reminder went out moments ago (files saved just as the
					// goal was reached): its link already lists this item, so don't send
					// a second email. Older reminders may predate this item's files.
					$reminded_at = json_decode( (string) $order->get_meta( '_wgdp_release_reminder_sent_at' ), true );
					$reminded_at = is_array( $reminded_at ) ? $reminded_at : array();
					if ( is_string( $dedupe_key ) && in_array( (string) (int) $product_id, $reminded_keys, true )
						&& ( time() - (int) ( $reminded_at[ (string) (int) $product_id ] ?? 0 ) ) < HOUR_IN_SECONDS ) {
						continue;
					}
					// A preorder not charged yet is told separately once it is.
					if ( $order->get_meta( '_wcpr_campaign_product_id' ) && 'yes' !== $order->get_meta( '_wcpr_charge_succeeded' ) ) {
						continue;
					}

					// The legacy order_id+key self-service link has no expiry of its
					// own — WGDP_Self_Service::is_link_expired() falls back to the
					// order's creation date when this meta is unset. A release can
					// happen long after an early order was placed (that's the whole
					// point of a min_sales_qty threshold), so without resetting this
					// here, the link we're about to send can already be dead on
					// arrival for older orders. Mirrors the admin's own "resend"
					// action (ajax_resend_order_email()).
					$order->update_meta_data( '_wgdp_self_service_link_resent_at', time() );
					$order->save();

					$url = add_query_arg(
						array(
							'order_id' => $order->get_id(),
							'key'      => $order->get_order_key(),
						),
						WGDP_Self_Service::get_page_url()
					);

					$mail_result = WGDP_Notification_Email::send_provide_email_reminder(
						$order->get_billing_email(),
						$order_id,
						$product_name,
						$url,
						is_string( $dedupe_key ) ? 'files_added' : 'release'
					);

					if ( is_wp_error( $mail_result ) ) {
						$order->add_order_note( sprintf(
							is_string( $dedupe_key )
								? 'WGDP: Files were added to %s, but the reminder email to provide a Google account failed — %s'
								: 'WGDP: %s reached its release goal, but the reminder email to provide a Google account failed — %s',
							$product_name,
							$mail_result->get_error_message()
						) );
					} else {
						$order->add_order_note( sprintf(
							is_string( $dedupe_key )
								? 'WGDP: Sent reminder asking for a Google account now that files were added to "%s".'
								: 'WGDP: Sent reminder asking for a Google account now that "%s" has been released.',
							$product_name
						) );

						// Only mark as reminded on a successful send — a failed send
						// should remain eligible for a future retry, not be silently
						// dedup-suppressed forever.
						$reminded_products[] = is_int( $dedupe_key ) ? $dedupe_key : (string) $dedupe_key;
						if ( is_int( $dedupe_key ) ) {
							// When each product's release reminder went out (product id => time).
							$reminded_at[ (string) (int) $product_id ] = time();
							$order->update_meta_data( '_wgdp_release_reminder_sent_at', wp_json_encode( $reminded_at ) );
						}
						$order->update_meta_data( '_wgdp_release_reminder_sent_products', wp_json_encode( array_values( array_unique( $reminded_products ) ) ) );
						$order->save();
					}
				}

				$page++;
			} while ( count( $result['items'] ) >= 100 );

			return true;
		}, false );
	}

}
