# Elementor / PRO Elements Checkout Adapter

Version: 2.0.3

The adapter targets Elementor Free + PRO Elements when its Checkout widget renders the standard WooCommerce checkout form (`form.checkout`). It also supports the standard WooCommerce classic checkout form.

## Collection flow

1. The frontend detects a checkout form and displays a short privacy notice (no recovery checkbox).
2. After the visitor actively enters a name, phone or email, the browser waits 1.2 seconds after the latest field change and sends the entered fields to the site's WordPress AJAX endpoint.
3. The endpoint verifies the WordPress nonce and WooCommerce session key.
4. The server obtains cart items, quantities, totals and currency from the WooCommerce cart; browser-submitted cart totals are not trusted.
5. The record stores the notice display timestamp and source `elementor_pro_elements` or `wordpress_woocommerce`. It does not mark consent as granted.
6. The WooCommerce order-completed hook marks the matching record Completed.

## Privacy and data handling

The notice is informational and is not represented as consent. The site owner must publish an appropriate privacy policy, determine and document a lawful basis for this processing under applicable law, define retention/deletion periods, restrict staff access, and honor applicable data-subject requests. Only customer-entered checkout contact fields and cart metadata are captured. Passwords, payment-card data, hidden credentials and unrelated form fields are excluded.

## Limitations

- The Elementor Checkout widget must render a standard WooCommerce `form.checkout`.
- Custom checkout plugins using iframes, independent forms, or private AJAX endpoints require a dedicated tested adapter.
- Checkout Blocks support is not claimed in this release.
- Auto-save requires the privacy notice to be present and at least one contact field to be entered.

## Installation and verification

1. Back up the site and database.
2. Update the existing plugin using the v2.0.3 ZIP (do not install a duplicate copy).
3. Clear page, browser and CDN caches.
4. Open the live checkout page and verify the privacy notice appears before entering details.
5. Enter test name/phone/email, wait about 1.2 seconds, then check **MN Business → Incomplete Orders**.
6. Complete a test order and confirm the record changes to **Completed**.

Static PHP/JavaScript syntax checks do not replace a live test on the target WordPress site.


## v2.0.3 checkout attempt isolation
Each checkout page visit receives its own attempt key. Repeated autosaves within that visit update one record; a later visit in the same WooCommerce session creates a separate record. Completed orders are matched to the current attempt key. Address detection excludes email and phone fields.
