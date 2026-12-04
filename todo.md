## Reference

- Build and deployment guide: https://github.com/dataforge/wp-plugin-updater-guide

## Open items

### LOW

- **Updater performs no checksum/signature verification of the downloaded release zip** — left open. Verified accurate (`get_asset_url()` picks the release zip's `browser_download_url` with no hash/signature check; `check_update()` hands that URL to WP core's upgrader). Fixing properly needs release-side signing infrastructure (e.g. GitHub Actions signing the zip) plus verification logic here — out of scope for a small patch.

- **No 429/rate-limit-specific backoff in Drive API wrapper** — left open. Verified accurate (all Drive wrapper methods treat HTTP 429 like any other error with no dedicated backoff). Not a practical bug: cron already retries ~20 min up to 50 times, outlasting any real Google throttling window. Left open as a low-priority hardening item.

## Planned: DVD / Blu-ray upgrade offers for Digital buyers (agreed 2026-12-03)

When a show stalls below its sales goal, Digital buyers ($20) get nothing. Let them upgrade to a disc paying the difference.

- **Trigger:** a "Send upgrade offers" button on a gated, unreleased show. Manual only, no deadline.
- **Eligible:** paid Digital lines only (shipping no, counts toward goal yes, counted in `_wgdp_qty_counted_items`), order processing/completed, effective qty > 0. Not Digital Test. Tracked per order line, not per order.
- **Link:** emailed to the billing address. A random token per line, stored hashed and revocable; not the order key. Works for guests (no My Account).
- **Cart:** the show's real DVD or Blu-ray variation at full price, plus an automatic per-line upgrade-credit coupon worth what the Digital line cost. RS and Woo must match (both feed QBO), and woo-invoice-to-repairshopr already sends coupons as a "Coupon: CODE" line. No new POS items; the show's own DVD/Blu-ray inventory goes down in both systems.
- **Counting:** upgrade lines don't count toward the goal and get no second digital entitlement. The buyer keeps digital through the original Digital line.
- **Safety:**
  - partial units (qty > 1; can mix DVD and Blu-ray);
  - a named lock so two tabs can't both pay;
  - a failed or cancelled upgrade order frees the units;
  - server-side checks in both classic and block checkout;
  - no new offers once the show is released;
  - the admin is alerted if the original Digital line is refunded after an upgrade.
