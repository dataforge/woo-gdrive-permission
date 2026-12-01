<?php
defined( 'ABSPATH' ) || exit;

class WGDP_Google_Auth {

	private static $instance = null;

	/**
	 * Set by get_all_accounts() when the stored accounts option is non-empty
	 * but failed to decrypt (e.g. AUTH_KEY changed, corrupted option). Checked
	 * by with_accounts_lock() to avoid mistaking "undecryptable" for "empty"
	 * and overwriting the still-encrypted-but-unreadable data with a fresh,
	 * near-empty accounts array.
	 */
	private $decrypt_failed = false;

	const TOKEN_ENDPOINT = 'https://oauth2.googleapis.com/token';
	const AUTH_ENDPOINT  = 'https://accounts.google.com/o/oauth2/v2/auth';
	const SCOPE          = 'https://www.googleapis.com/auth/drive.file email';
	const CIPHER         = 'aes-256-cbc';

	public static function instance() {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	private function __construct() {
		add_action( 'wp_ajax_wgdp_test_connection', array( $this, 'ajax_test_connection' ) );
		add_action( 'wp_ajax_wgdp_disconnect', array( $this, 'ajax_disconnect' ) );
		add_action( 'wp_ajax_wgdp_update_account_label', array( $this, 'ajax_update_account_label' ) );
		add_action( 'wp_ajax_wgdp_get_picker_token', array( $this, 'ajax_get_picker_token' ) );
	}

	/**
	 * Credential management is intentionally narrower than day-to-day Woo actions.
	 */
	public static function current_user_can_manage_credentials() {
		return current_user_can( 'manage_options' ) || current_user_can( 'manage_wgdp_settings' );
	}

	/**
	 * Check if at least one account is connected.
	 */
	public function has_accounts() {
		$accounts = $this->get_all_accounts();
		return ! empty( $accounts );
	}

	/**
	 * Whether the stored wgdp_accounts option exists but could not be decrypted
	 * (e.g. AUTH_KEY changed, corrupted option), as of the most recent read.
	 * Every read path (has_accounts(), is_account_connected(), get_access_token(),
	 * etc.) silently sees an empty accounts array in this state, which is
	 * indistinguishable from "no account ever connected" — this flag lets
	 * callers (admin notices) surface the real cause instead.
	 */
	public function has_decrypt_failure() {
		$this->get_all_accounts();
		return $this->decrypt_failed;
	}

	/**
	 * Check if a specific account is connected.
	 */
	public function is_account_connected( $account_id ) {
		$accounts = $this->get_all_accounts();
		if ( ! isset( $accounts[ $account_id ] ) ) {
			return false;
		}
		if ( empty( $accounts[ $account_id ]['refresh_token'] ) ) {
			return false;
		}
		// If refresh_access_token() has already confirmed this account's refresh
		// token is permanently expired/revoked, treat it as disconnected so
		// callers (cron retries, order handler) stop burning a live HTTP round
		// trip to Google every retry cycle for a token known to be dead.
		return ! get_transient( 'wgdp_token_error_' . $account_id );
	}

	/**
	 * Whether a WP_Error represents a Google-account connectivity problem (as
	 * opposed to a transient API/network failure that an automatic retry could
	 * clear). Used to surface clearer customer messages and to fire the admin
	 * alert, since these need an admin action rather than a silent retry.
	 *
	 * @param mixed $error WP_Error to inspect.
	 * @return bool
	 */
	public static function is_account_error( $error ) {
		if ( ! is_wp_error( $error ) ) {
			return false;
		}
		$codes = array(
			'wgdp_not_connected',
			'wgdp_no_credentials',
			'wgdp_no_connected_account',
			'wgdp_no_account',
			'wgdp_decrypt_failed',
		);
		foreach ( $error->get_error_codes() as $code ) {
			if ( in_array( $code, $codes, true ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Get a valid access token for a specific account, auto-refreshing if expired.
	 */
	public function get_access_token( $account_id ) {
		$cache_key = 'wgdp_access_token_' . $account_id;
		$cached    = get_transient( $cache_key );
		if ( $cached ) {
			return $cached;
		}

		$accounts = $this->get_all_accounts();
		if ( ! isset( $accounts[ $account_id ] ) ) {
			return new WP_Error( 'wgdp_not_connected', 'Google account not connected.' );
		}

		$account = $accounts[ $account_id ];

		if ( empty( $account['refresh_token'] ) ) {
			return new WP_Error( 'wgdp_not_connected', 'Google account not connected.' );
		}

		// If we have an access token that hasn't expired, use it.
		if ( ! empty( $account['access_token'] ) && ! empty( $account['expires_at'] ) && $account['expires_at'] > time() + 60 ) {
			set_transient( $cache_key, $account['access_token'], $account['expires_at'] - time() - 60 );
			return $account['access_token'];
		}

		return $this->refresh_access_token( $account_id );
	}

	/**
	 * Force a genuine token refresh with Google, bypassing the locally cached
	 * expires_at bookkeeping. Used when a token that still looks unexpired
	 * locally has already been rejected by Google (e.g. a 401 response),
	 * since get_access_token() would otherwise just re-serve the same dead
	 * token until expires_at naturally elapses.
	 */
	public function force_refresh_access_token( $account_id ) {
		delete_transient( 'wgdp_access_token_' . $account_id );
		$token = $this->refresh_access_token( $account_id );

		// A concurrent request won the refresh race: use the token it obtained
		// instead of failing this request.
		if ( is_wp_error( $token ) && 'wgdp_refresh_race' === $token->get_error_code() ) {
			$winner = get_transient( 'wgdp_access_token_' . $account_id );
			if ( $winner ) {
				return $winner;
			}
		}
		return $token;
	}

	/**
	 * Refresh the access token for a specific account.
	 */
	private function refresh_access_token( $account_id ) {
		$accounts = $this->get_all_accounts();
		if ( ! isset( $accounts[ $account_id ] ) || empty( $accounts[ $account_id ]['refresh_token'] ) ) {
			return new WP_Error( 'wgdp_not_connected', 'No refresh token available.' );
		}

		$client_id     = get_option( 'wgdp_oauth_client_id', '' );
		$client_secret = $this->get_client_secret();

		if ( empty( $client_id ) || empty( $client_secret ) ) {
			return new WP_Error( 'wgdp_no_credentials', 'OAuth client credentials not configured.' );
		}

		// Self-heal: a prior refresh may have had Google rotate the refresh_token
		// but then failed to persist it (lock contention/timeout), leaving a
		// pending token cached below while the stored one is stale. Persist it
		// now so we don't submit an already-superseded refresh_token to Google,
		// which would otherwise look like a dead/revoked account.
		// Stored encrypted (matching the at-rest guarantee of the accounts option)
		// rather than as plaintext in the transient.
		$pending_key           = 'wgdp_pending_refresh_token_' . $account_id;
		$pending_encrypted     = get_transient( $pending_key );
		$pending_refresh_token = $pending_encrypted ? $this->decrypt( $pending_encrypted ) : false;
		if ( $pending_refresh_token && $pending_refresh_token !== $accounts[ $account_id ]['refresh_token'] ) {
			$healed = $this->with_accounts_lock( function ( $locked_accounts ) use ( $account_id, $pending_refresh_token ) {
				if ( ! isset( $locked_accounts[ $account_id ] ) ) {
					return null;
				}
				$locked_accounts[ $account_id ]['refresh_token'] = $pending_refresh_token;
				return $locked_accounts;
			} );
			if ( ! is_wp_error( $healed ) && null !== $healed ) {
				delete_transient( $pending_key );
				$accounts[ $account_id ]['refresh_token'] = $pending_refresh_token;
			}
		}

		// HTTP refresh outside the lock.
		$account  = $accounts[ $account_id ];
		$response = wp_remote_post( self::TOKEN_ENDPOINT, array(
			'body'    => array(
				'grant_type'    => 'refresh_token',
				'refresh_token' => $account['refresh_token'],
				'client_id'     => $client_id,
				'client_secret' => $client_secret,
			),
			'timeout' => 15,
		) );

		if ( is_wp_error( $response ) ) {
			return $response;
		}

		$body = json_decode( wp_remote_retrieve_body( $response ), true );
		$code = wp_remote_retrieve_response_code( $response );

		if ( $code !== 200 || empty( $body['access_token'] ) ) {
			// Before treating this as a real failure, check whether a concurrent
			// refresh already won the race. Check the cached access token first:
			// a concurrent refresh caches its token (see below) before persisting
			// the rotated refresh_token via with_accounts_lock(), so relying only
			// on the refresh_token comparison below would miss a winner whose
			// lock write simply hasn't landed yet.
			$cached = get_transient( 'wgdp_access_token_' . $account_id );
			if ( $cached ) {
				return $cached;
			}

			// Also check whether the persisted refresh_token has already been
			// rotated by a concurrent refresh. In that case the token we submitted
			// is stale-but-not-revoked, so don't flag the account.
			$current_accounts      = $this->get_all_accounts();
			$current_refresh_token = $current_accounts[ $account_id ]['refresh_token'] ?? null;
			if ( null !== $current_refresh_token && $current_refresh_token !== $account['refresh_token'] ) {
				return new WP_Error( 'wgdp_refresh_race', 'Refresh token was rotated by a concurrent request; retry.' );
			}

			// Also check the pending-rotation transient: a concurrent refresh may
			// have rotated the token but failed to persist it (lock contention),
			// so the persisted value above still matches what we submitted even
			// though it has already been superseded at Google's end.
			$pending_encrypted_check = get_transient( $pending_key );
			$pending_check           = $pending_encrypted_check ? $this->decrypt( $pending_encrypted_check ) : false;
			if ( $pending_check && $pending_check !== $account['refresh_token'] ) {
				return new WP_Error( 'wgdp_refresh_race', 'Refresh token was rotated by a concurrent request; retry.' );
			}

			$error_msg = $body['error_description'] ?? ( $body['error'] ?? 'Unknown error refreshing token.' );

			// Flag the account for an admin notice when the refresh token is permanently dead.
			$error_lower = strtolower( $error_msg );
			if ( false !== strpos( $error_lower, 'expired' ) || false !== strpos( $error_lower, 'revoked' ) ) {
				$email = $accounts[ $account_id ]['email'] ?? $account_id;
				set_transient( 'wgdp_token_error_' . $account_id, $email . ': ' . $error_msg, DAY_IN_SECONDS );
			}

			return new WP_Error( 'wgdp_token_error', $error_msg );
		}

		// Cache the freshly-issued token immediately, before attempting to persist
		// it to the accounts option. Google already granted this token — a lock
		// failure below (contention, not a real auth problem) must not discard it.
		$expires_in = isset( $body['expires_in'] ) ? (int) $body['expires_in'] : 3600;
		$cache_ttl  = min( 55 * MINUTE_IN_SECONDS, $expires_in - 60 );
		if ( $cache_ttl > 0 ) {
			set_transient( 'wgdp_access_token_' . $account_id, $body['access_token'], $cache_ttl );
		}

		// Same for a rotated refresh_token: cache it (encrypted) before the lock
		// write, so a lock failure below doesn't strand Google's already-rotated
		// token unrecoverably — the self-heal step above will pick it up and
		// persist it on the next refresh call.
		if ( ! empty( $body['refresh_token'] ) && $body['refresh_token'] !== $account['refresh_token'] ) {
			set_transient( $pending_key, $this->encrypt( $body['refresh_token'] ), DAY_IN_SECONDS );
		}

		// Inside lock: update tokens, save.
		$lock_result = $this->with_accounts_lock( function ( $accounts ) use ( $account_id, $body ) {
			if ( ! isset( $accounts[ $account_id ] ) ) {
				return null;
			}
			$accounts[ $account_id ]['access_token'] = $body['access_token'];
			$accounts[ $account_id ]['expires_at']   = time() + ( $body['expires_in'] ?? 3600 );
			if ( ! empty( $body['refresh_token'] ) ) {
				$accounts[ $account_id ]['refresh_token'] = $body['refresh_token'];
			}
			return $accounts;
		} );

		if ( is_wp_error( $lock_result ) ) {
			// The token itself is valid and already cached above — don't fail a
			// customer-facing operation over lock contention on persisting the
			// accounts option. Any rotated refresh_token is also cached above
			// (encrypted) and will be self-healed into storage on the next call.
			error_log( sprintf(
				'WGDP: Refreshed access token for account %s but failed to persist it (%s). Serving the token from cache; will retry persisting on next refresh.',
				$account_id,
				$lock_result->get_error_message()
			) );
			return $body['access_token'];
		}

		if ( null === $lock_result ) {
			// Account was disconnected/deleted while the refresh was in flight —
			// don't resurrect a token cache entry for an account we no longer track.
			delete_transient( 'wgdp_access_token_' . $account_id );
			delete_transient( $pending_key );
			return new WP_Error( 'wgdp_not_connected', 'Google account not connected.' );
		}

		// Persisted successfully — no pending rotation left to self-heal.
		delete_transient( $pending_key );

		// A successful refresh means the refresh token is not (or no longer) dead,
		// so clear any stale "expired/revoked" flag from an earlier failed attempt.
		delete_transient( 'wgdp_token_error_' . $account_id );

		return $body['access_token'];
	}

	/**
	 * Build the Google OAuth authorization URL.
	 */
	public function get_auth_url() {
		$client_id = get_option( 'wgdp_oauth_client_id', '' );
		if ( empty( $client_id ) ) {
			return '';
		}

		$params = array(
			'client_id'     => $client_id,
			'redirect_uri'  => $this->get_redirect_uri(),
			'response_type' => 'code',
			'scope'         => self::SCOPE,
			'access_type'   => 'offline',
			'prompt'        => 'consent',
			'state'         => wp_create_nonce( 'wgdp_oauth_state' ),
		);

		return self::AUTH_ENDPOINT . '?' . http_build_query( $params );
	}

	/**
	 * Exchange an authorization code for tokens — creates a new account entry.
	 */
	public function handle_callback( $code ) {
		$client_id     = get_option( 'wgdp_oauth_client_id', '' );
		$encrypted_raw = get_option( 'wgdp_oauth_client_secret', '' );
		$client_secret = $this->get_client_secret();

		if ( empty( $client_id ) || empty( $client_secret ) ) {
			$detail = '';
			if ( empty( $client_id ) ) {
				$detail .= ' Client ID is empty.';
			}
			if ( empty( $encrypted_raw ) ) {
				$detail .= ' Client Secret was never saved.';
			} elseif ( empty( $client_secret ) ) {
				$detail .= ' Client Secret decryption failed — please re-enter and save your secret.';
			}
			return new WP_Error( 'wgdp_no_credentials', 'OAuth client credentials not configured.' . $detail );
		}

		$redirect_uri = $this->get_redirect_uri();

		// HTTP exchange outside the lock.
		$response = wp_remote_post( self::TOKEN_ENDPOINT, array(
			'body'    => array(
				'code'          => $code,
				'client_id'     => $client_id,
				'client_secret' => $client_secret,
				'redirect_uri'  => $redirect_uri,
				'grant_type'    => 'authorization_code',
			),
			'timeout' => 15,
		) );

		if ( is_wp_error( $response ) ) {
			return $response;
		}

		$body      = json_decode( wp_remote_retrieve_body( $response ), true );
		$code_resp = wp_remote_retrieve_response_code( $response );

		if ( $code_resp !== 200 || empty( $body['access_token'] ) ) {
			$error_msg = $body['error_description'] ?? ( $body['error'] ?? 'Unknown error exchanging code.' );
			error_log( sprintf(
				'WGDP OAuth token exchange failed: HTTP %d — %s (redirect_uri: %s, client_id: %s…)',
				$code_resp,
				$error_msg,
				$redirect_uri,
				substr( $client_id, 0, 12 )
			) );
			return new WP_Error( 'wgdp_token_error', $error_msg );
		}

		// Google only returns a refresh_token on the first consent grant. If consent
		// was cached (no refresh_token returned), we cannot persist a usable account —
		// tied entitlements would silently never grant. Force the user to re-authorize.
		if ( empty( $body['refresh_token'] ) ) {
			return new WP_Error(
				'wgdp_no_refresh_token',
				'Google did not return a refresh token, so this account cannot be used for automated access. This usually happens when the account was already authorized. Please remove the app\'s access at https://myaccount.google.com/permissions and then connect again.'
			);
		}

		$user_email = $this->fetch_user_email( $body['access_token'] );

		// Inside lock: reuse the existing account_id if this Google account (by
		// email) is already connected or was previously connected, otherwise
		// generate a collision-safe ID.
		//
		// Minting a fresh ID on every reconnect orphans every existing
		// product/variation _wgdp_account_id reference and entitlement row
		// still pointing at the old ID (see disconnect()'s docblock) — those
		// items silently stop granting access with no admin-facing warning.
		// Keying reconnects to the same email onto the same account_id avoids
		// creating that orphan in the first place.
		//
		// A live-accounts email match alone isn't enough: disconnect() removes
		// the account entry entirely, so the exact "disconnect a dead token,
		// then reconnect" remediation the plugin's own admin notice recommends
		// would still mint a fresh ID and re-orphan everything. The email
		// registry (get_email_registry()) is disconnect's one exception — it's
		// never cleared there — so a reused ID survives even a full disconnect.
		$account_id = null;
		$normalized_email = $user_email ? strtolower( trim( $user_email ) ) : '';
		$result = $this->with_accounts_lock( function ( $accounts ) use ( $body, $user_email, $normalized_email, &$account_id ) {
			$registry = $this->get_email_registry();
			if ( $normalized_email && isset( $registry[ $normalized_email ] ) ) {
				$account_id = $registry[ $normalized_email ];
			}

			if ( null === $account_id && $user_email ) {
				foreach ( $accounts as $existing_id => $existing_account ) {
					if ( isset( $existing_account['email'] ) && 0 === strcasecmp( $existing_account['email'], $user_email ) ) {
						$account_id = $existing_id;
						break;
					}
				}
			}

			if ( null === $account_id ) {
				do {
					$account_id = wp_generate_password( 8, false );
				} while ( isset( $accounts[ $account_id ] ) );
			}

			$accounts[ $account_id ] = array(
				'type'          => 'google_drive',
				// Preserve an admin-assigned label across reconnect; only default
				// to the email for a genuinely new account.
				'label'         => $accounts[ $account_id ]['label'] ?? ( $user_email ? $user_email : 'Google Account' ),
				'email'         => $user_email,
				'refresh_token' => $body['refresh_token'] ?? '',
				'access_token'  => $body['access_token'],
				'expires_at'    => time() + ( $body['expires_in'] ?? 3600 ),
			);

			if ( $normalized_email ) {
				$registry[ $normalized_email ] = $account_id;
				$this->save_email_registry( $registry );
			}

			return $accounts;
		} );

		if ( is_wp_error( $result ) ) {
			return $result;
		}

		// A successful reconnect proves the token is valid again. If this reused
		// an existing account_id that had a confirmed-dead token error on file,
		// clear it now — otherwise is_account_connected() would keep reporting
		// this account as disconnected until the stale transient expires.
		delete_transient( 'wgdp_token_error_' . $account_id );

		// Cache for the shorter of 55 min or the token's actual lifetime (minus a
		// 60s safety margin) so a short-lived token is never served stale, matching
		// refresh_access_token().
		$expires_in = isset( $body['expires_in'] ) ? (int) $body['expires_in'] : 3600;
		$cache_ttl  = min( 55 * MINUTE_IN_SECONDS, $expires_in - 60 );
		if ( $cache_ttl > 0 ) {
			set_transient( 'wgdp_access_token_' . $account_id, $body['access_token'], $cache_ttl );
		}

		return $account_id;
	}

	/**
	 * Disconnect a specific account.
	 *
	 * Refuses to disconnect while any entitlement still depends on this account
	 * for revocation (non-'revoked' grant_status): removing the credential would
	 * leave those rows permanently unable to authenticate a future Drive-side
	 * revoke (refund, cancellation, manual revoke, etc.), since reconnecting
	 * issues a different account_id that the old rows do not reference.
	 *
	 * Exception: if refresh_access_token() has already confirmed this account's
	 * refresh token is permanently expired/revoked (wgdp_token_error_<id> is
	 * set), that Drive-side revoke is already unreachable through this account
	 * regardless of whether we disconnect it — blocking disconnect here would
	 * only brick the exact "disconnect and reconnect" remediation the admin
	 * notice for that same condition tells the admin to perform.
	 *
	 * @return true|WP_Error True on success, WP_Error if refused or the lock failed.
	 */
	public function disconnect( $account_id ) {
		$token_confirmed_dead = (bool) get_transient( 'wgdp_token_error_' . $account_id );
		if ( ! $token_confirmed_dead ) {
			$active = WGDP_Entitlements::instance()->count_active_by_account( $account_id );
			if ( $active > 0 ) {
				return new WP_Error(
					'wgdp_account_in_use',
					sprintf(
						/* translators: %d: number of active entitlements */
						'Cannot disconnect: %d active entitlement(s) still depend on this account for revocation. Revoke or reassign them first.',
						$active
					)
				);
			}
		}

		$blocked_by_race = false;
		$result          = $this->with_accounts_lock( function ( $accounts ) use ( $account_id, $token_confirmed_dead, &$blocked_by_race ) {
			if ( ! isset( $accounts[ $account_id ] ) ) {
				return null;
			}
			// Re-check active entitlements now that the lock is held, to shrink the
			// window between the pre-lock check above and this unset — a new
			// entitlement could have been assigned to this account in between.
			if ( ! $token_confirmed_dead ) {
				$active = WGDP_Entitlements::instance()->count_active_by_account( $account_id );
				if ( $active > 0 ) {
					$blocked_by_race = true;
					return null;
				}
			}
			unset( $accounts[ $account_id ] );
			return $accounts;
		} );

		if ( is_wp_error( $result ) ) {
			return $result;
		}

		if ( $blocked_by_race ) {
			return new WP_Error(
				'wgdp_account_in_use',
				'Cannot disconnect: an entitlement was assigned to this account while disconnecting. Please try again.'
			);
		}

		delete_transient( 'wgdp_access_token_' . $account_id );
		delete_transient( 'wgdp_token_error_' . $account_id );
		return true;
	}

	/**
	 * Clear all stored Google account data.
	 *
	 * Recovery path for the undecryptable-credentials state (AUTH_KEY changed
	 * after a migration/restore, or the option was corrupted). In that state the
	 * data is permanently unreachable: every read path sees an empty array, and
	 * with_accounts_lock() deliberately refuses to write to avoid overwriting
	 * the still-encrypted blob — so reconnecting a fresh account is impossible
	 * until it is cleared. Only an admin who understands the old data is lost
	 * invokes this; it is a no-op when the stored data actually decrypts.
	 *
	 * @return bool True if the option existed and was deleted.
	 */
	public function reset_accounts() {
		if ( ! self::current_user_can_manage_credentials() ) {
			return false;
		}

		$this->decrypt_failed = false;
		return delete_option( 'wgdp_accounts' );
	}

	/**
	 * Get the email of a specific account.
	 */
	public function get_account_email( $account_id ) {
		$accounts = $this->get_all_accounts();
		return $accounts[ $account_id ]['email'] ?? '';
	}

	/**
	 * Test the connection for a specific account.
	 */
	public function test_connection( $account_id ) {
		$token = $this->get_access_token( $account_id );
		if ( is_wp_error( $token ) ) {
			return $token;
		}

		$response = wp_remote_get( 'https://www.googleapis.com/drive/v3/files?' . http_build_query( array(
			'pageSize' => 1,
			'fields'   => 'files(id,name)',
		) ), array(
			'headers' => array( 'Authorization' => 'Bearer ' . $token ),
			'timeout' => 15,
		) );

		if ( is_wp_error( $response ) ) {
			return $response;
		}

		$code = wp_remote_retrieve_response_code( $response );
		if ( $code !== 200 ) {
			$body = json_decode( wp_remote_retrieve_body( $response ), true );
			$msg  = $body['error']['message'] ?? 'HTTP ' . $code;
			return new WP_Error( 'wgdp_drive_error', 'Drive API error: ' . $msg );
		}

		return true;
	}

	/**
	 * Clear all per-account transient access token caches.
	 */
	public function clear_token_cache() {
		$accounts = $this->get_all_accounts();
		foreach ( array_keys( $accounts ) as $account_id ) {
			delete_transient( 'wgdp_access_token_' . $account_id );
		}
	}

	/**
	 * Get all accounts for UI display (without sensitive token data).
	 */
	public function get_accounts() {
		$accounts = $this->get_all_accounts();
		$safe     = array();
		foreach ( $accounts as $id => $account ) {
			$safe[ $id ] = array(
				'type'  => $account['type'] ?? 'google_drive',
				'label' => $account['label'] ?? '',
				'email' => $account['email'] ?? '',
			);
		}
		return $safe;
	}

	/**
	 * Update the display label for an account.
	 */
	public function update_account_label( $account_id, $label ) {
		$result = $this->with_accounts_lock( function ( $accounts ) use ( $account_id, $label ) {
			if ( ! isset( $accounts[ $account_id ] ) ) {
				return null;
			}
			$accounts[ $account_id ]['label'] = $label;
			return $accounts;
		} );
		return ! is_wp_error( $result ) && null !== $result;
	}

	/**
	 * AJAX: Return the access token for a given account (for Google Picker).
	 */
	public function ajax_get_picker_token() {
		check_ajax_referer( 'wgdp_admin_nonce', 'nonce' );

		if ( ! self::current_user_can_manage_credentials() ) {
			wp_send_json_error( 'Permission denied.' );
		}

		$account_id = isset( $_POST['account_id'] ) ? sanitize_text_field( wp_unslash( $_POST['account_id'] ) ) : '';
		if ( empty( $account_id ) ) {
			wp_send_json_error( 'No account specified.' );
		}

		$accounts = $this->get_accounts();
		if ( ! isset( $accounts[ $account_id ] ) ) {
			wp_send_json_error( 'Account not found.' );
		}

		$token = $this->get_access_token( $account_id );
		if ( is_wp_error( $token ) ) {
			wp_send_json_error( $token->get_error_message() );
		}

		wp_send_json_success( array( 'token' => $token ) );
	}

	/**
	 * AJAX: Test connection for a specific account.
	 */
	public function ajax_test_connection() {
		check_ajax_referer( 'wgdp_admin_nonce', 'nonce' );

		if ( ! self::current_user_can_manage_credentials() ) {
			wp_send_json_error( 'Permission denied.' );
		}

		$account_id = isset( $_POST['account_id'] ) ? sanitize_text_field( wp_unslash( $_POST['account_id'] ) ) : '';
		if ( empty( $account_id ) ) {
			wp_send_json_error( 'No account specified.' );
		}

		delete_transient( 'wgdp_access_token_' . $account_id );
		$result = $this->test_connection( $account_id );

		if ( is_wp_error( $result ) ) {
			wp_send_json_error( $result->get_error_message() );
		}

		$email = $this->get_account_email( $account_id );
		wp_send_json_success( 'Connected! Google account: ' . $email );
	}

	/**
	 * AJAX: Disconnect a specific account.
	 */
	public function ajax_disconnect() {
		check_ajax_referer( 'wgdp_admin_nonce', 'nonce' );

		if ( ! self::current_user_can_manage_credentials() ) {
			wp_send_json_error( 'Permission denied.' );
		}

		$account_id = isset( $_POST['account_id'] ) ? sanitize_text_field( wp_unslash( $_POST['account_id'] ) ) : '';
		if ( empty( $account_id ) ) {
			wp_send_json_error( 'No account specified.' );
		}

		$result = $this->disconnect( $account_id );
		if ( is_wp_error( $result ) ) {
			wp_send_json_error( $result->get_error_message() );
		}
		wp_send_json_success( 'Disconnected.' );
	}

	/**
	 * AJAX: Update account label.
	 */
	public function ajax_update_account_label() {
		check_ajax_referer( 'wgdp_admin_nonce', 'nonce' );

		if ( ! self::current_user_can_manage_credentials() ) {
			wp_send_json_error( 'Permission denied.' );
		}

		$account_id = isset( $_POST['account_id'] ) ? sanitize_text_field( wp_unslash( $_POST['account_id'] ) ) : '';
		$label      = isset( $_POST['label'] ) ? sanitize_text_field( wp_unslash( $_POST['label'] ) ) : '';

		if ( empty( $account_id ) ) {
			wp_send_json_error( 'No account specified.' );
		}

		if ( $this->update_account_label( $account_id, $label ) ) {
			wp_send_json_success( 'Label updated.' );
		} else {
			wp_send_json_error( 'Account not found.' );
		}
	}

	/**
	 * Get the OAuth redirect URI.
	 */
	public function get_redirect_uri() {
		return admin_url( 'admin.php?page=wgdp&tab=settings' );
	}

	/**
	 * Fetch the Google account email using an access token.
	 */
	private function fetch_user_email( $access_token ) {
		$response = wp_remote_get( 'https://www.googleapis.com/oauth2/v2/userinfo', array(
			'headers' => array( 'Authorization' => 'Bearer ' . $access_token ),
			'timeout' => 10,
		) );

		if ( is_wp_error( $response ) ) {
			error_log( 'WGDP: Failed to fetch Google account email during connect: ' . $response->get_error_message() );
			return '';
		}

		$code = wp_remote_retrieve_response_code( $response );
		$body = json_decode( wp_remote_retrieve_body( $response ), true );

		if ( 200 !== $code || empty( $body['email'] ) ) {
			error_log( sprintf( 'WGDP: Failed to fetch Google account email during connect: HTTP %d.', $code ) );
			return '';
		}

		return $body['email'];
	}

	/**
	 * Execute a callback within a MySQL named lock for safe read-modify-write.
	 *
	 * The callback receives the current accounts array. If it returns an array,
	 * that array is saved as the new accounts data. If it returns null, the
	 * save is skipped. Use &$ref variables to extract extra data from the callback.
	 *
	 * @param callable $callback Receives $accounts, returns $accounts array or null.
	 * @return array|null|WP_Error Callback return value, or WP_Error on lock failure.
	 */
	private function with_accounts_lock( $callback ) {
		if ( ! $this->acquire_lock() ) {
			return new WP_Error( 'wgdp_lock_failed', 'Could not acquire accounts lock.' );
		}

		try {
			$accounts = $this->get_all_accounts();

			if ( $this->decrypt_failed ) {
				return new WP_Error( 'wgdp_decrypt_failed', 'Stored Google account data could not be decrypted (AUTH_KEY may have changed, or the option is corrupted). Refusing to modify accounts to avoid data loss; check the server error log.' );
			}

			$result = $callback( $accounts );

			if ( null !== $result ) {
				$this->save_all_accounts( $result );
			}

			return $result;
		} finally {
			$this->release_lock();
		}
	}

	/**
	 * Acquire a MySQL named lock.
	 */
	private function acquire_lock() {
		global $wpdb;
		// Pin to the primary connection so acquire and release land on the same
		// session; otherwise on HyperDB/replica setups the lock provides no
		// exclusion for the encrypted-credential mutations it guards.
		WGDP_DB::pin_locks_to_primary();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$result = $wpdb->get_var( "SELECT GET_LOCK('wgdp_accounts', 5)" );
		return '1' === (string) $result;
	}

	/**
	 * Release the MySQL named lock.
	 */
	private function release_lock() {
		global $wpdb;
		WGDP_DB::pin_locks_to_primary();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$wpdb->get_var( "SELECT RELEASE_LOCK('wgdp_accounts')" );
	}

	/**
	 * Get all accounts (decrypted, with tokens). Private.
	 */
	private function get_all_accounts() {
		$this->decrypt_failed = false;

		$encrypted = get_option( 'wgdp_accounts', '' );
		if ( empty( $encrypted ) ) {
			return array();
		}

		$decrypted = $this->decrypt( $encrypted );
		if ( empty( $decrypted ) ) {
			// Stored data exists but couldn't be decrypted — do not conflate
			// with "no accounts connected". Flag it so with_accounts_lock()
			// refuses to persist a write that would overwrite it.
			$this->decrypt_failed = true;
			error_log( 'WGDP: Failed to decrypt stored Google accounts data. AUTH_KEY may have changed, or the wgdp_accounts option is corrupted.' );
			return array();
		}

		$accounts = json_decode( $decrypted, true );
		return is_array( $accounts ) ? $accounts : array();
	}

	/**
	 * Read and decrypt the OAuth client secret.
	 *
	 * @return string Decrypted client secret, or '' when unset/undecryptable.
	 */
	public function get_client_secret() {
		return $this->decrypt( get_option( 'wgdp_oauth_client_secret', '' ) );
	}

	/**
	 * Save all accounts (encrypted). Private.
	 */
	private function save_all_accounts( $accounts ) {
		$encrypted = $this->encrypt( wp_json_encode( $accounts ) );
		update_option( 'wgdp_accounts', $encrypted, false );
	}

	/**
	 * Get the persistent email → account_id registry.
	 *
	 * Deliberately separate from the wgdp_accounts option and, unlike it, never
	 * cleared by disconnect() — this is what lets a later reconnect of the same
	 * Google account reuse its original account_id instead of minting a new one
	 * (see the reuse logic in handle_callback()). Holds only email/ID pairs, no
	 * tokens, so it doesn't need encryption.
	 */
	private function get_email_registry() {
		$registry = get_option( 'wgdp_account_email_registry', array() );
		return is_array( $registry ) ? $registry : array();
	}

	/**
	 * Save the email → account_id registry. Private.
	 */
	private function save_email_registry( $registry ) {
		update_option( 'wgdp_account_email_registry', $registry, false );
	}

	/**
	 * Encrypt a value using AES-256-CBC.
	 */
	public function encrypt( $value ) {
		if ( empty( $value ) ) {
			return '';
		}

		$key = $this->get_encryption_key();

		if ( function_exists( 'sodium_crypto_secretbox' ) ) {
			$nonce     = random_bytes( SODIUM_CRYPTO_SECRETBOX_NONCEBYTES );
			$encrypted = sodium_crypto_secretbox( $value, $nonce, $key );
			return 'v2s::' . base64_encode( $nonce . $encrypted );
		}

		if ( in_array( 'aes-256-gcm', openssl_get_cipher_methods(), true ) ) {
			$iv        = random_bytes( 12 );
			$tag       = '';
			$encrypted = openssl_encrypt( $value, 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $iv, $tag );
			if ( false !== $encrypted ) {
				return 'v2g::' . base64_encode( $iv . $tag . $encrypted );
			}
		}

		// Authenticated CBC fallback (encrypt-then-MAC) for hosts lacking both
		// libsodium and AES-GCM. The HMAC closes the defense-in-depth gap where
		// the legacy unauthenticated CBC format could be tampered with undetected.
		$iv        = openssl_random_pseudo_bytes( openssl_cipher_iv_length( self::CIPHER ) );
		$encrypted = openssl_encrypt( $value, self::CIPHER, $key, OPENSSL_RAW_DATA, $iv );
		if ( false === $encrypted ) {
			return '';
		}

		$mac_key = hash_hmac( 'sha256', 'wgdp-cbc-mac', $key, true );
		$hmac    = hash_hmac( 'sha256', $iv . $encrypted, $mac_key, true );

		return 'v1c::' . base64_encode( $iv . $hmac . $encrypted );
	}

	/**
	 * Decrypt a value using AES-256-CBC.
	 */
	public function decrypt( $value ) {
		if ( empty( $value ) ) {
			return '';
		}

		$key = $this->get_encryption_key();

		if ( 0 === strpos( $value, 'v2s::' ) ) {
			if ( ! function_exists( 'sodium_crypto_secretbox_open' ) ) {
				return '';
			}
			$raw = base64_decode( substr( $value, 5 ), true );
			if ( false === $raw || strlen( $raw ) <= SODIUM_CRYPTO_SECRETBOX_NONCEBYTES ) {
				return '';
			}
			$nonce      = substr( $raw, 0, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES );
			$ciphertext = substr( $raw, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES );
			$decrypted  = sodium_crypto_secretbox_open( $ciphertext, $nonce, $key );
			return ( false === $decrypted ) ? '' : $decrypted;
		}

		if ( 0 === strpos( $value, 'v2g::' ) ) {
			$raw = base64_decode( substr( $value, 5 ), true );
			if ( false === $raw || strlen( $raw ) <= 28 ) {
				return '';
			}
			$iv         = substr( $raw, 0, 12 );
			$tag        = substr( $raw, 12, 16 );
			$ciphertext = substr( $raw, 28 );
			$decrypted  = openssl_decrypt( $ciphertext, 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $iv, $tag );
			return ( false === $decrypted ) ? '' : $decrypted;
		}

		if ( 0 === strpos( $value, 'v1c::' ) ) {
			$raw    = base64_decode( substr( $value, 5 ), true );
			$iv_len = openssl_cipher_iv_length( self::CIPHER );
			if ( false === $raw || strlen( $raw ) <= $iv_len + 32 ) {
				return '';
			}
			$iv         = substr( $raw, 0, $iv_len );
			$hmac       = substr( $raw, $iv_len, 32 );
			$ciphertext = substr( $raw, $iv_len + 32 );
			$mac_key    = hash_hmac( 'sha256', 'wgdp-cbc-mac', $key, true );
			$expected   = hash_hmac( 'sha256', $iv . $ciphertext, $mac_key, true );
			if ( ! hash_equals( $expected, $hmac ) ) {
				return '';
			}
			$decrypted = openssl_decrypt( $ciphertext, self::CIPHER, $key, OPENSSL_RAW_DATA, $iv );
			return ( false === $decrypted ) ? '' : $decrypted;
		}

		// Unknown/unrecognized format (e.g. the legacy unauthenticated
		// base64(iv)::ciphertext scheme, dropped once all stored values were
		// confirmed migrated to the authenticated v2s/v2g/v1c formats).
		return '';
	}

	/**
	 * Derive encryption key from WordPress AUTH_KEY.
	 */
	private function get_encryption_key() {
		if ( ! defined( 'AUTH_KEY' ) || '' === AUTH_KEY ) {
			error_log( 'WGDP: AUTH_KEY is not defined or empty; credential encryption is insecure.' );
		}
		$salt = defined( 'AUTH_KEY' ) && '' !== AUTH_KEY ? AUTH_KEY : wp_salt( 'auth' );
		return hash( 'sha256', $salt, true );
	}
}
