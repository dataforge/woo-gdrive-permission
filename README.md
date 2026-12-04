# Woo GDrive Permission

Per-recipient entitlement system with OTP verification for granting Google Drive viewer access on WooCommerce purchases.

## Requirements

- WordPress 5.8+
- PHP 7.4+
- WooCommerce 7.0+
- Google Cloud project with Drive API enabled

## Features

- **Google Drive Access Control** — Automatically grants read-only Google Drive access (files or folders) when customers purchase digital products.
- **OTP Verification** — 6-digit one-time password sent to the recipient's email to verify ownership before granting access.
- **Self-Service Email Collection** — Customers provide their Google email via a link in their order confirmation email. If they enter the wrong address, they can simply go back and re-enter it.
- **Multi-Account Support** — Connect multiple Google accounts and assign different Drive resources per product or variation.
- **Variable Product Support** — Assign different Drive resources to different variations (e.g., DVD vs Digital).
- **Release Gates** — Control when digital content becomes available:
  - **Immediate** — Access granted on verification (default).
  - **Minimum Sales Qty** — Access granted once a sales threshold is reached. Variations count toward it unless "Counts toward product threshold" is unticked, including variations that give no digital access, or whose Drive files are not attached yet (so DVD and Blu-ray sales can unlock the digital version). Such sales made before 3.4.169/3.4.170, or while the box was unticked, are not counted afterwards (a recalculation only rescans counted sales). Digital access is set up when the buyer gives a Google email (at checkout, or from the link in their order email). A buyer who bought before the option had Drive files was not asked at checkout. When files are added to it, those buyers are emailed a link to give their Google account, but only once the item is released: while a sales goal isn't met nothing is sent, and the release email asks them when it is. They can also use the link in their order emails, or an admin can add it on the order.
  - **Manual Release** — Admin releases content manually.
- **Disc Upgrade Offers** — When a show (variable product) is held by a sales goal or manual release, its paid Digital buyers can be offered an upgrade to the show's own DVD or Blu-ray, paying only the difference. See [Disc upgrade offers](#disc-upgrade-offers).
- **Automatic Refund Handling** — Revokes Google Drive permissions when orders are refunded or cancelled. Partial refunds revoke excess entitlements.
- **Auto-Retry** — Failed Drive grants are retried automatically every 20 minutes.
- **Block Checkout Support** — Full integration with WooCommerce Blocks checkout.
- **HPOS Compatible** — Supports WooCommerce High-Performance Order Storage.
- **Dashboard Widget** — At-a-glance entitlement counts and recent failures on the WordPress dashboard.
- **Access Manager** — Admin interface to view, search, and manage all entitlements with bulk actions.

## Setup

### 1. Google Cloud Configuration

1. Create a project in [Google Cloud Console](https://console.cloud.google.com/).
2. Enable the **Google Drive API**.
3. Create **OAuth 2.0 credentials** (Web application type).
4. Add your site's callback URL as an authorized redirect URI:
   ```
   https://yoursite.com/wp-admin/admin.php?page=wgdp
   ```

### 2. Plugin Configuration

1. Install and activate the plugin.
2. Go to **WooCommerce > Woo GDrive Permission**.
3. Enter your OAuth Client ID and Client Secret.
4. Click **Add Google Account** and authorize access.
5. Optionally set a root folder scope to limit browsing.

### 3. Product Configuration

1. Edit a WooCommerce product (simple or variable).
2. In the product data panel, find the **GDrive Permission** tab.
3. Select a connected Google account.
4. Click "Google Picker" and choose the Drive files (or folder) to grant access to. The plugin can only share files chosen there.
5. Choose a release mode (Immediate, Minimum Sales, or Manual).

## Customer Flow

1. Customer places an order for a product with digital access.
2. Order confirmation email includes a **"Provide Google Email"** link.
3. Customer enters their Google account email on the self-service page.
4. A verification email is sent with a 6-digit OTP code and a claim link.
5. Customer clicks the claim link and enters the code.
6. Google Drive viewer access is granted and the customer receives an access confirmation email with a link to the content.

## Admin Tools

### Access Manager

Located at **WooCommerce > Woo GDrive Permission > Access Manager**:

- Summary cards showing counts by status (Granted, Pending, Error, Revoked, etc.).
- Searchable/filterable entitlement table.
- Inline actions: assign email, resend OTP, change recipient, verify permission, revoke access.

### Disc upgrade offers

On a show that is not released yet, the Drive panel shows **Disc upgrade offers**, with the number of paid Digital order lines that can still be upgraded. **Send upgrade offers** emails each of those buyers at their billing address (once; tick "Also resend" to send again with a new link, which retires the old one). Nothing is sent automatically.

- **Who:** paid Digital lines only: no shipping, counted toward the show's goal, order Processing or Completed, not refunded. Not Digital Test.
- **The link** works for guests. It holds a random token (stored only as a hash, valid 180 days) for that order line. It puts the chosen DVD or Blu-ray in the cart, fills in the address from the original order and goes to checkout. It stops working once the show is released.
- **Price:** the cart line is the show's real DVD or Blu-ray at its normal price. What the buyer paid for Digital comes off as a coupon line, `upgrade-credit-<order>-<line>`, so WooCommerce and the RepairShopr invoice both show the disc at full price and the credit, and the disc's stock goes down as for any sale. The credit applies only to its upgrade line, other coupons don't apply to that line, and it can't be removed while the upgrade is in the cart.
- **Units:** tracked per original order line. A buyer with 2 Digital can upgrade both, or 1 to DVD and 1 to Blu-ray. Unpaid upgrade checkouts hold their units for an hour; failed or cancelled upgrade orders, and refunds of the upgrade line, free them. Both checkouts check the units left under a lock.
- **Counting:** an upgrade line never counts toward the show's goal and gets no digital access of its own; the buyer keeps that through the original Digital line, so they still get the digital version if the show reaches its goal later.
- **Notes and alerts:** both orders get notes. If an original Digital line ends up with more paid upgrades than paid units (refunded, cancelled, or upgraded twice), the site admin is emailed.

### Dashboard Widget

The **GDrive Entitlements** widget on the WordPress dashboard shows:

- Entitlement counts by status.
- Recent grant failures with error details.

## Email Notifications

The plugin sends these emails (among others):

| Email | When | Contains |
|-------|------|----------|
| Verification | After email submitted | 6-digit OTP + claim link |
| Access Granted | After OTP verified | Google Drive link |
| Access Revoked | On refund or admin action | Revocation notice |
| Disc upgrade offer | Admin presses "Send upgrade offers" | DVD / Blu-ray upgrade links with prices |

## License

GPL-2.0-or-later
