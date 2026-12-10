# Module 02 — Order Management & Checkout (v3.6.2)

## Existing capabilities retained
- WooCommerce order list with search, status and date filters.
- Sorting, pagination, page-size selection, and List / Board views.
- Order details, line items, totals, billing and shipping information.
- Per-order status changes with WooCommerce order notes.
- Billing detail editing.
- Incomplete checkout capture with privacy notice flow and conversion linking.

## Improvements in v3.6.2
- Bulk order status update for explicitly selected orders, maximum 100 per action.
- Select-all checkbox applies only to the currently displayed page.
- Bulk updates use a nonce and `manage_woocommerce` capability check, validate WooCommerce status slugs, skip missing orders and skip orders already in the requested status.
- Billing email is validated before customer billing details are saved; an invalid non-empty email is rejected instead of being saved as an empty value.

## Important behavior
- Bulk status updates change the original WooCommerce orders and add an order note.
- No bulk delete, trash, refund, payment capture, or stock adjustment is performed.
- Checkout capture is privacy-notice based. Displaying a notice is not itself legal consent; site owners must configure and present an appropriate privacy notice for their jurisdiction.
- Checkout Blocks, iframe checkouts, and private third-party AJAX checkout implementations may need dedicated adapters and live compatibility tests.

## Verification performed
- PHP syntax checks and ZIP integrity checks.
- Static review of the Order Management handlers and form wiring.
- No live WordPress / WooCommerce environment was available for browser or database integration tests.
