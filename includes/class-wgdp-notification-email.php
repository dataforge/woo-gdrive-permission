<?php
defined( 'ABSPATH' ) || exit;

class WGDP_Notification_Email {

	/**
	 * Same-request dedupe set for admin Google-account alerts.
	 *
	 * @var array
	 */
	private static $google_alert_sent = array();


	/**
	 * Send OTP verification email to a recipient.
	 */
	public static function send_otp( $email, $otp, $claim_token, $order, $item ) {
		$product_name = $item->get_name();
		$order_id     = $order->get_id();
		$claim_url    = add_query_arg( 't', $claim_token, WGDP_Claim_Page::get_page_url() );
		$site_name    = get_bloginfo( 'name' );

		// Build product label with variation attributes if applicable.
		$product_label = $item->get_product_id() ? get_the_title( $item->get_product_id() ) : '';
		if ( '' === $product_label ) {
			$product_label = $product_name;
		}
		$variation_label = '';
		if ( $item->get_variation_id() ) {
			$attrs = $item instanceof WC_Order_Item_Product ? $item->get_formatted_meta_data( '_', true ) : array();
			$parts = array();
			foreach ( $attrs as $attr ) {
				$parts[] = wp_strip_all_tags( $attr->display_key . ': ' . $attr->display_value );
			}
			if ( ! empty( $parts ) ) {
				$variation_label = implode( ', ', $parts );
			}
		}

		$subject = sprintf( 'Verify your access to %s', $product_name );

		$content = '<h2 style="color:#333;margin:0 0 16px;">Verify Your Access</h2>'
			. '<p style="color:#555;font-size:15px;line-height:1.6;">You have been granted digital access as part of your order. Please verify your identity to claim it.</p>'
			. '<table style="width:100%;border-collapse:collapse;margin:16px 0;font-size:14px;">'
			. '<tr><td style="padding:8px 12px;color:#888;white-space:nowrap;vertical-align:top;">Order</td>'
			. '<td style="padding:8px 12px;color:#333;font-weight:600;">#' . esc_html( $order_id ) . '</td></tr>'
			. '<tr><td style="padding:8px 12px;color:#888;white-space:nowrap;vertical-align:top;">Product</td>'
			. '<td style="padding:8px 12px;color:#333;font-weight:600;">' . esc_html( $product_label ) . '</td></tr>'
			. ( $variation_label ? '<tr><td style="padding:8px 12px;color:#888;white-space:nowrap;vertical-align:top;">Variant</td>'
			. '<td style="padding:8px 12px;color:#333;">' . esc_html( $variation_label ) . '</td></tr>' : '' )
			. '</table>'
			. '<p style="color:#555;font-size:15px;line-height:1.6;">Use the following verification code to claim your access:</p>'
			. '<div style="text-align:center;margin:24px 0;">'
			. '<div style="display:inline-block;background:#f4f4f4;border:2px solid #ddd;border-radius:8px;padding:16px 32px;font-size:32px;font-weight:700;letter-spacing:8px;color:#333;">' . esc_html( $otp ) . '</div>'
			. '</div>'
			. '<p style="color:#555;font-size:15px;line-height:1.6;">This code expires in ' . WGDP_OTP::OTP_EXPIRY_MINUTES . ' minutes.</p>'
			. '<div style="text-align:center;margin:24px 0;">'
			. '<a href="' . esc_url( $claim_url ) . '" style="display:inline-block;background:#2271b1;color:#fff;text-decoration:none;padding:12px 32px;border-radius:4px;font-size:16px;font-weight:600;">Claim Your Access</a>'
			. '</div>'
			. '<p style="color:#888;font-size:14px;">Or copy this link into your browser: ' . esc_html( $claim_url ) . '</p>';

		$html = self::get_html_wrapper( $content, $site_name );

		return self::send( $email, $subject, $html );
	}

	/**
	 * Send a reminder asking the customer to submit a Google account for an
	 * order still missing one, prompted by the product's digital release
	 * (min_sales_qty threshold met, or manual release).
	 */
	public static function send_provide_email_reminder( $email, $order_id, $product_name, $url, $context = 'release' ) {
		$site_name = get_bloginfo( 'name' );

		if ( 'preorder_charged' === $context ) {
			// Sent when a conditional preorder campaign succeeds and the order is charged.
			// The product may still be behind its own release gate, so don't claim it's ready.
			$subject = sprintf( 'Your preorder for %s is confirmed — tell us where to send your digital access', $product_name );
			$lead    = '<h2 style="color:#333;margin:0 0 16px;">Your Preorder Is Confirmed!</h2>'
				. '<p style="color:#555;font-size:15px;line-height:1.6;">The preorder campaign for <strong>' . esc_html( $product_name ) . '</strong> reached its goal and your order has been charged.</p>';
		} elseif ( 'files_added' === $context ) {
			// Files were attached after this customer bought (e.g. a DVD that includes the digital version).
			$subject = sprintf( '%s is ready — tell us where to send your digital access', $product_name );
			$lead    = '<h2 style="color:#333;margin:0 0 16px;">Your Video Is Ready!</h2>'
				. '<p style="color:#555;font-size:15px;line-height:1.6;">The digital version of <strong>' . esc_html( $product_name ) . '</strong> is now available.</p>';
		} else {
			$subject = sprintf( '%s is ready — tell us where to send your digital access', $product_name );
			$lead    = '<h2 style="color:#333;margin:0 0 16px;">Your Video Is Ready!</h2>'
				. '<p style="color:#555;font-size:15px;line-height:1.6;"><strong>' . esc_html( $product_name ) . '</strong> has reached its release goal and digital access is now available.</p>';
		}

		$content = $lead
			. '<table style="width:100%;border-collapse:collapse;margin:16px 0;font-size:14px;">'
			. '<tr><td style="padding:8px 12px;color:#888;white-space:nowrap;vertical-align:top;">Order</td>'
			. '<td style="padding:8px 12px;color:#333;font-weight:600;">#' . esc_html( $order_id ) . '</td></tr>'
			. '</table>'
			. '<p style="color:#555;font-size:15px;line-height:1.6;">We don\'t have a Google account on file for this order yet. Let us know which Google account should receive access, and we\'ll send it right over.</p>'
			. '<div style="text-align:center;margin:24px 0;">'
			. '<a href="' . esc_url( $url ) . '" style="display:inline-block;background:#2271b1;color:#fff;text-decoration:none;padding:12px 32px;border-radius:4px;font-size:16px;font-weight:600;">Provide Your Google Account</a>'
			. '</div>'
			. '<p style="color:#888;font-size:14px;">Or copy this link into your browser: ' . esc_html( $url ) . '</p>';

		$html = self::get_html_wrapper( $content, $site_name );

		return self::send( $email, $subject, $html );
	}

	/**
	 * Send access-granted confirmation email.
	 */
	public static function send_access_granted( $email, $drive_link, $product_name, $resource_type = 'file' ) {
		$site_name = get_bloginfo( 'name' );
		$subject   = sprintf( 'Your access to %s is ready', $product_name );

		$type_label = 'folder' === $resource_type ? 'folder' : 'file';

		$content = '<h2 style="color:#333;margin:0 0 16px;">Access Granted!</h2>'
			. '<p style="color:#555;font-size:15px;line-height:1.6;">Your access to <strong>' . esc_html( $product_name ) . '</strong> has been granted.</p>'
			. '<p style="color:#555;font-size:15px;line-height:1.6;">Click the button below to open the ' . esc_html( $type_label ) . ' in Google Drive. Make sure you are signed in to Google with this email address (<strong>' . esc_html( $email ) . '</strong>).</p>'
			. '<div style="text-align:center;margin:24px 0;">'
			. '<a href="' . esc_url( $drive_link ) . '" style="display:inline-block;background:#00a32a;color:#fff;text-decoration:none;padding:12px 32px;border-radius:4px;font-size:16px;font-weight:600;">Open in Google Drive</a>'
			. '</div>'
			. '<p style="color:#888;font-size:14px;">Direct link: ' . esc_html( $drive_link ) . '</p>';

		$html = self::get_html_wrapper( $content, $site_name );

		return self::send( $email, $subject, $html );
	}

	/**
	 * Send a single access-granted email listing multiple files.
	 *
	 * @param string $email        Recipient email.
	 * @param array  $file_links   Array of ['name' => string, 'link' => string].
	 * @param string $product_name Product name.
	 */
	public static function send_access_granted_batch( $email, $file_links, $product_name ) {
		$site_name = get_bloginfo( 'name' );
		$subject   = sprintf( 'Your access to %s is ready', $product_name );

		$content = '<h2 style="color:#333;margin:0 0 16px;">Access Granted!</h2>'
			. '<p style="color:#555;font-size:15px;line-height:1.6;">Your access to <strong>' . esc_html( $product_name ) . '</strong> has been granted.</p>'
			. '<p style="color:#555;font-size:15px;line-height:1.6;">Make sure you are signed in to Google with this email address (<strong>' . esc_html( $email ) . '</strong>). Your files:</p>'
			. '<ul style="margin:16px 0;padding:0 0 0 20px;">';

		foreach ( $file_links as $fl ) {
			$name    = ( isset( $fl['name'] ) && '' !== $fl['name'] ) ? $fl['name'] : $fl['link'];
			$content .= '<li style="margin-bottom:8px;font-size:15px;">'
				. '<a href="' . esc_url( $fl['link'] ) . '" style="color:#2271b1;">' . esc_html( $name ) . '</a>'
				. '<br><span style="color:#888;font-size:14px;">' . esc_html( $fl['link'] ) . '</span>'
				. '</li>';
		}

		$content .= '</ul>';

		$html = self::get_html_wrapper( $content, $site_name );
		return self::send( $email, $subject, $html );
	}

	/**
	 * Send a "new files added" email for backfilled entitlements.
	 *
	 * @param string $email        Recipient email.
	 * @param array  $file_links   Array of ['name' => string, 'link' => string].
	 * @param string $product_name Product name.
	 * @param int    $order_id     Order ID.
	 */
	public static function send_new_files_added( $email, $file_links, $product_name, $order_id = 0 ) {
		$site_name = get_bloginfo( 'name' );
		$subject   = $order_id
			? sprintf( 'New files added to %s for order #%d', $product_name, $order_id )
			: sprintf( 'New files added to %s', $product_name );

		$content = '<h2 style="color:#333;margin:0 0 16px;">New Files Added</h2>'
			. '<p style="color:#555;font-size:15px;line-height:1.6;">New files have been added to <strong>' . esc_html( $product_name ) . '</strong> and shared with your account (<strong>' . esc_html( $email ) . '</strong>).</p>'
			. ( $order_id ? '<p style="color:#555;font-size:15px;line-height:1.6;">Order: <strong>#' . esc_html( $order_id ) . '</strong></p>' : '' )
			. '<p style="color:#555;font-size:15px;line-height:1.6;">Make sure you are signed in to Google with this email address. Your new files:</p>'
			. '<ul style="margin:16px 0;padding:0 0 0 20px;">';

		foreach ( $file_links as $fl ) {
			$name    = ( isset( $fl['name'] ) && '' !== $fl['name'] ) ? $fl['name'] : $fl['link'];
			$content .= '<li style="margin-bottom:8px;font-size:15px;">'
				. '<a href="' . esc_url( $fl['link'] ) . '" style="color:#2271b1;">' . esc_html( $name ) . '</a>'
				. '<br><span style="color:#888;font-size:14px;">' . esc_html( $fl['link'] ) . '</span>'
				. '</li>';
		}

		$content .= '</ul>';

		$html = self::get_html_wrapper( $content, $site_name );
		return self::send( $email, $subject, $html );
	}

	/**
	 * Send access-revoked notification email.
	 */
	public static function send_access_revoked( $email, $product_name, $order_id = 0 ) {
		$site_name = get_bloginfo( 'name' );
		$subject   = sprintf( 'Access to %s has been revoked', $product_name );

		$content = '<h2 style="color:#333;margin:0 0 16px;">Access Revoked</h2>'
			. '<p style="color:#555;font-size:15px;line-height:1.6;">Your access to <strong>' . esc_html( $product_name ) . '</strong>'
			. ( $order_id ? ' (Order #' . esc_html( $order_id ) . ')' : '' )
			. ' has been revoked.</p>'
			. '<p style="color:#555;font-size:15px;line-height:1.6;">If you believe this is an error, please contact the store.</p>';

		$html = self::get_html_wrapper( $content, $site_name );

		return self::send( $email, $subject, $html );
	}

	/**
	 * Send notification that specific files have been revoked (e.g. file removed from product config).
	 */
	public static function send_file_access_revoked( $email, $product_name, $file_names, $order_id = 0 ) {
		$site_name = get_bloginfo( 'name' );
		$subject   = sprintf( 'File access update for %s', $product_name );

		$files_list = '<ul style="margin:12px 0;padding:0 0 0 20px;">';
		foreach ( $file_names as $name ) {
			$files_list .= '<li style="margin-bottom:4px;font-size:15px;">' . esc_html( $name ) . '</li>';
		}
		$files_list .= '</ul>';

		$content = '<h2 style="color:#333;margin:0 0 16px;">File Access Revoked</h2>'
			. '<p style="color:#555;font-size:15px;line-height:1.6;">The following file(s) from <strong>' . esc_html( $product_name ) . '</strong>'
			. ( $order_id ? ' (Order #' . esc_html( $order_id ) . ')' : '' )
			. ' are no longer available:</p>'
			. $files_list
			. '<p style="color:#555;font-size:15px;line-height:1.6;">If updated files are available, you will receive a new access notification. If you believe this is an error, please contact the store.</p>';

		$html = self::get_html_wrapper( $content, $site_name );

		return self::send( $email, $subject, $html );
	}

	/**
	 * Wrap content in a responsive HTML email template.
	 */
	public static function get_html_wrapper( $content, $site_name = '' ) {
		if ( empty( $site_name ) ) {
			$site_name = get_bloginfo( 'name' );
		}

		return '<!DOCTYPE html><html><head><meta charset="UTF-8"><meta name="viewport" content="width=device-width, initial-scale=1.0"></head>'
			. '<body style="margin:0;padding:0;background:#f4f4f4;font-family:-apple-system,BlinkMacSystemFont,\'Segoe UI\',Roboto,Oxygen,Ubuntu,sans-serif;">'
			. '<table width="100%" cellpadding="0" cellspacing="0" style="background:#f4f4f4;padding:32px 16px;">'
			. '<tr><td align="center">'
			. '<table width="100%" cellpadding="0" cellspacing="0" style="max-width:560px;background:#fff;border-radius:8px;overflow:hidden;box-shadow:0 1px 3px rgba(0,0,0,0.1);">'
			. '<tr><td style="background:#2271b1;padding:20px 32px;">'
			. '<h1 style="color:#fff;margin:0;font-size:18px;font-weight:600;">' . esc_html( $site_name ) . '</h1>'
			. '</td></tr>'
			. '<tr><td style="padding:32px;">'
			. $content
			. '</td></tr>'
			. '<tr><td style="padding:16px 32px;background:#f9f9f9;border-top:1px solid #eee;">'
			. '<p style="color:#999;font-size:12px;margin:0;text-align:center;">This email was sent by ' . esc_html( $site_name ) . '</p>'
			. '</td></tr>'
			. '</table>'
			. '</td></tr>'
			. '</table>'
			. '</body></html>';
	}

	/**
	 * Get the billing email for an order if it differs from the recipient.
	 *
	 * @param int    $order_id       The order ID.
	 * @param string $recipient_email The Google account email.
	 * @return string|null The billing email if different, or null.
	 */
	public static function get_billing_email_if_different( $order_id, $recipient_email ) {
		$order = wc_get_order( $order_id );
		if ( ! $order ) {
			return null;
		}
		$billing = strtolower( trim( $order->get_billing_email() ) );
		if ( $billing && $billing !== strtolower( trim( $recipient_email ) ) ) {
			return $billing;
		}
		return null;
	}

	/**
	 * Send an alert email to the site admin when a Drive operation requested by
	 * a customer fails because the connected Google account is unavailable
	 * (disconnected, expired/revoked token, missing credentials, or undecryptable
	 * stored data).
	 *
	 * Fires on every customer-facing failure so the admin can check promptly
	 * rather than discovering it via an order note later. A short same-request
	 * dedupe (via $dedupe_key) prevents flooding from multi-file grants and
	 * webhook double-fires; distinct events across requests/time always email.
	 *
	 * @param string $account_id Google account id, or '' when unknown.
	 * @param string $context    Short description of what failed (e.g. "order #1234").
	 * @param string $dedupe_key Optional key to suppress duplicates within one request.
	 * @return bool|WP_Error False when suppressed/no admin email; true or WP_Error from wp_mail.
	 */
	public static function send_admin_google_alert( $account_id, $context, $dedupe_key = '' ) {
		if ( '' !== $dedupe_key ) {
			if ( isset( self::$google_alert_sent[ $dedupe_key ] ) ) {
				return false;
			}
			self::$google_alert_sent[ $dedupe_key ] = true;
		}

		$admin_email = get_option( 'admin_email' );
		if ( ! is_email( $admin_email ) ) {
			return false;
		}

		$site_name    = get_bloginfo( 'name' );
		$settings_url = admin_url( 'admin.php?page=wgdp&tab=settings' );
		$subject      = sprintf( '[%s] Google Drive account issue — %s', $site_name, $context );

		$content = '<h2 style="color:#333;margin:0 0 16px;">Google Drive account problem</h2>'
			. '<p style="color:#555;font-size:15px;line-height:1.6;">Woo GDrive Permission could not use your connected Google account to ' . esc_html( $context ) . '.</p>'
			. '<p style="color:#555;font-size:15px;line-height:1.6;">Drive access grants and revokes will not work until this is fixed. This is usually caused by:</p>'
			. '<ul style="color:#555;font-size:15px;line-height:1.6;">'
			. '<li>The Google account being disconnected, or its refresh token being expired or revoked.</li>'
			. '<li>The OAuth Client ID / Client Secret being missing or incorrect.</li>'
			. '<li>The stored account data no longer being decryptable (e.g. the site\'s AUTH_KEY changed).</li>'
			. '</ul>'
			. '<div style="text-align:center;margin:24px 0;">'
			. '<a href="' . esc_url( $settings_url ) . '" style="display:inline-block;background:#b32d2e;color:#fff;text-decoration:none;padding:12px 32px;border-radius:4px;font-size:16px;font-weight:600;">Check Google account settings</a>'
			. '</div>'
			. '<p style="color:#888;font-size:14px;">Once the account is reconnected, grants and revokes resume automatically. This email is sent per failing request; multiple items on one order or a multi-file grant are grouped into a single alert.</p>';

		$html = self::get_html_wrapper( $content, $site_name );
		return self::send( $admin_email, $subject, $html );
	}

	/**
	 * Alert the admin about a Drive grant that needs manual attention (a share
	 * Google will never accept as configured, or retries exhausted).
	 * Deduplicated per $dedupe_key for a day so one bad folder can't flood the inbox.
	 *
	 * @param string $title      Short problem summary (used in the subject).
	 * @param string $error      Google's error message.
	 * @param array  $row        Entitlement row.
	 * @param string $dedupe_key Key identifying this problem.
	 */
	public static function send_admin_grant_alert( $title, $error, $row, $dedupe_key, $retries_stopped = true ) {
		$transient = 'wgdp_grant_alert_' . md5( $dedupe_key );
		if ( get_transient( $transient ) ) {
			return false;
		}

		$admin_email = get_option( 'admin_email' );
		if ( ! is_email( $admin_email ) ) {
			return false;
		}

		$site_name   = get_bloginfo( 'name' );
		$manager_url = admin_url( 'admin.php?page=wgdp' );
		$subject     = sprintf( '[%s] Google Drive grant needs attention — %s', $site_name, $title );

		$content = '<h2 style="color:#333;margin:0 0 16px;">Google Drive access could not be granted</h2>'
			. '<p style="color:#555;font-size:15px;line-height:1.6;">' . esc_html( $title ) . '.</p>'
			. '<table style="width:100%;border-collapse:collapse;margin:16px 0;font-size:14px;">'
			. '<tr><td style="padding:6px 12px;color:#888;">Order</td><td style="padding:6px 12px;color:#333;">#' . esc_html( (string) ( $row['order_id'] ?? '' ) ) . '</td></tr>'
			. '<tr><td style="padding:6px 12px;color:#888;">Product</td><td style="padding:6px 12px;color:#333;">' . esc_html( WGDP_Entitlements::get_product_name( $row ) ) . '</td></tr>'
			. '<tr><td style="padding:6px 12px;color:#888;">Drive file</td><td style="padding:6px 12px;color:#333;">' . esc_html( (string) ( $row['cloud_asset_id'] ?? '' ) ) . '</td></tr>'
			. '<tr><td style="padding:6px 12px;color:#888;vertical-align:top;">Google said</td><td style="padding:6px 12px;color:#333;">' . esc_html( $error ) . '</td></tr>'
			. '</table>'
			. ( $retries_stopped
				? ''
				: '<p style="color:#555;font-size:15px;line-height:1.6;">Automatic retries are continuing; this is usually a Google-side outage or rate limit, or a network problem on this server. If it persists, check the Google account connection in the plugin settings.</p>' )
			. ( ! $retries_stopped ? '' : '<p style="color:#555;font-size:15px;line-height:1.6;">Automatic retries have stopped for this grant. A common cause is a shared <strong>folder</strong> containing files that were not added through "Google Picker" — this app can only share files it was given access to. Prefer adding individual files to the product. Saving the product restarts automatic retries for its waiting customers, or use <strong>Retry Grant</strong> in the Access Manager.</p>' )
			. '<div style="text-align:center;margin:24px 0;">'
			. '<a href="' . esc_url( $manager_url ) . '" style="display:inline-block;background:#b32d2e;color:#fff;text-decoration:none;padding:12px 32px;border-radius:4px;font-size:16px;font-weight:600;">Open Access Manager</a>'
			. '</div>'
			. '<p style="color:#888;font-size:14px;">Further alerts for the same problem are suppressed for 24 hours.</p>';

		$html   = self::get_html_wrapper( $content, $site_name );
		$result = self::send( $admin_email, $subject, $html );
		// Only suppress repeats once an alert actually went out; a failed send must
		// not silence the only signal for a grant that is no longer retried.
		if ( true === $result ) {
			set_transient( $transient, 1, DAY_IN_SECONDS );
		}
		return $result;
	}

	/**
	 * Tell the customer the recipient address isn't a Google account and give
	 * them the self-service link to provide one.
	 */
	public static function send_invalid_recipient_email( $to, $order_id, $product_name, $bad_email, $url ) {
		$site_name = get_bloginfo( 'name' );
		$subject   = sprintf( 'Action needed: a Google account is required for %s', $product_name );

		$content = '<h2 style="color:#333;margin:0 0 16px;">We need a Google account email</h2>'
			. '<p style="color:#555;font-size:15px;line-height:1.6;">We tried to share <strong>' . esc_html( $product_name ) . '</strong> (order #' . esc_html( (string) $order_id ) . ') with <strong>' . esc_html( $bad_email ) . '</strong>, but Google Drive reports that this address is not a Google account, so it cannot be given access.</p>'
			. '<p style="color:#555;font-size:15px;line-height:1.6;">Please provide an email address that is a Google account (for example a Gmail address, or a work/school address that signs in to Google). You can create a free Google account for an existing email address at accounts.google.com.</p>'
			. '<div style="text-align:center;margin:24px 0;">'
			. '<a href="' . esc_url( $url ) . '" style="display:inline-block;background:#2271b1;color:#fff;text-decoration:none;padding:12px 32px;border-radius:4px;font-size:16px;font-weight:600;">Provide a Google Account</a>'
			. '</div>'
			. '<p style="color:#888;font-size:14px;">Or copy this link into your browser: ' . esc_html( $url ) . '</p>';

		$html = self::get_html_wrapper( $content, $site_name );
		return self::send( $to, $subject, $html );
	}

	/**
	 * Email a Digital buyer the offer to upgrade to a disc, paying the difference.
	 *
	 * @param string   $to      Billing email.
	 * @param WC_Order $order   The original order.
	 * @param string   $show    Show (product) name.
	 * @param int      $units   Copies that can be upgraded.
	 * @param array[]  $options Each: label, price (per copy, after the credit), url.
	 * @param int      $expires Link expiry (timestamp).
	 * @return true|WP_Error
	 */
	public static function send_upgrade_offer( $to, $order, $show, $units, $options, $expires ) {
		$show    = wp_strip_all_tags( html_entity_decode( (string) $show, ENT_QUOTES, 'UTF-8' ) );
		$name    = trim( (string) $order->get_billing_first_name() );
		$buttons = '';
		foreach ( $options as $option ) {
			$buttons .= '<p style="margin:0 0 12px;"><a href="' . esc_url( $option['url'] ) . '" style="display:inline-block;background:#2271b1;color:#fff;text-decoration:none;padding:12px 22px;border-radius:4px;font-weight:600;">'
				. esc_html( sprintf(
					/* translators: 1: format, e.g. DVD, 2: price */
					__( 'Upgrade to %1$s for %2$s', 'woo-gdrive-permission' ),
					$option['label'],
					html_entity_decode( wp_strip_all_tags( wc_price( $option['price'] ) ), ENT_QUOTES, 'UTF-8' )
				) )
				. '</a></p>';
		}
		$copies = $units > 1
			/* translators: %d: number of copies */
			? '<p style="color:#333;font-size:15px;line-height:1.5;">' . esc_html( sprintf( __( 'The price is per copy. You ordered %d copies, and you can choose how many to upgrade at checkout.', 'woo-gdrive-permission' ), $units ) ) . '</p>'
			: '';
		$content = '<h2 style="color:#1d2327;font-size:20px;margin:0 0 16px;">' . esc_html__( 'Upgrade your order to a disc', 'woo-gdrive-permission' ) . '</h2>'
			. '<p style="color:#333;font-size:15px;line-height:1.5;">' . esc_html( $name ? sprintf( /* translators: %s: first name */ __( 'Hi %s,', 'woo-gdrive-permission' ), $name ) : __( 'Hello,', 'woo-gdrive-permission' ) ) . '</p>'
			. '<p style="color:#333;font-size:15px;line-height:1.5;">' . esc_html( sprintf(
				/* translators: 1: show name, 2: order number */
				__( 'Thank you for ordering the digital version of %1$s (order #%2$s). The show has not reached the number of orders needed to release it digitally, so you can upgrade to a DVD or Blu-ray instead and pay only the difference. What you paid for the digital version is credited at checkout.', 'woo-gdrive-permission' ),
				$show,
				$order->get_order_number()
			) ) . '</p>'
			. $buttons
			. $copies
			. '<p style="color:#333;font-size:15px;line-height:1.5;">' . esc_html__( 'The disc is shipped to you. If the show does reach its goal later, you will still get the digital version from your original order.', 'woo-gdrive-permission' ) . '</p>'
			. '<p style="color:#666;font-size:13px;line-height:1.5;">' . esc_html( sprintf(
				/* translators: %s: date */
				__( 'These links are just for your order and work until %s. If you are happy to wait for the digital version, you do not need to do anything.', 'woo-gdrive-permission' ),
				wp_date( get_option( 'date_format' ), $expires )
			) ) . '</p>';

		return self::send(
			$to,
			/* translators: %s: show name */
			sprintf( __( 'Upgrade your %s order to DVD or Blu-ray', 'woo-gdrive-permission' ), $show ),
			self::get_html_wrapper( $content )
		);
	}

	/**
	 * Alert the site admin about a disc upgrade that needs checking.
	 *
	 * @return true|WP_Error
	 */
	public static function send_admin_upgrade_alert( $message ) {
		$to = get_option( 'admin_email' );
		if ( ! is_email( $to ) ) {
			return new WP_Error( 'wgdp_no_admin_email', 'No admin email is set.' );
		}
		return self::send(
			$to,
			'[' . wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES ) . '] Disc upgrade needs checking',
			self::get_html_wrapper( '<p style="color:#333;font-size:15px;line-height:1.5;">' . esc_html( $message ) . '</p>' )
		);
	}

	/**
	 * Send an HTML email via wp_mail.
	 */
	private static function send( $to, $subject, $html ) {
		add_filter( 'wp_mail_content_type', array( __CLASS__, 'html_content_type' ) );
		try {
			$sent = wp_mail( $to, $subject, $html );
		} finally {
			remove_filter( 'wp_mail_content_type', array( __CLASS__, 'html_content_type' ) );
		}

		if ( ! $sent ) {
			return new WP_Error( 'wgdp_mail_failed', 'WordPress could not send the email.' );
		}

		return true;
	}

	/**
	 * Return HTML content type for wp_mail.
	 */
	public static function html_content_type() {
		return 'text/html';
	}
}
