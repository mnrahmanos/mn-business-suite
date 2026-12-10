# Module 03 — Fraud Protection

## Included workflow
- Screens WooCommerce orders at checkout processing time.
- Calculates an advisory risk score using blacklist matches, repeat phone/address patterns, recent network-address activity, prior cancelled/refunded/failed outcomes, possible near-time duplicate orders, and completed-order ratio.
- Stores hashed phone, email, address, and IP identifiers; raw values are not stored in the fraud table.
- Provides High/Medium/Low risk classification, manual review, verification, manual hold, and blacklist management.
- Sends an administrator email when a new order crosses into the High-risk band.
- Risk scoring never automatically cancels an order.

## Manual hold safety
- When an eligible order is manually put on hold, its exact prior WooCommerce status is saved in `_mnbs_fraud_previous_status`.
- Release restores only a saved `pending` or `processing` status. If the previous state is missing or unsupported, the plugin leaves the WooCommerce status unchanged and records the reason. It does not guess a status.
- Completed, cancelled, and refunded orders are not moved to hold.

## Important limitations
- Delivery ratio is a WooCommerce order-outcome proxy, not a verified courier delivery ratio. Courier-specific delivery outcomes require provider synchronization and normalized courier status mapping.
- Historical scan checks are limited to the most recent 100 WooCommerce orders within the 90-day window. This is a bounded heuristic, not a full customer-history audit.
- IP similarity is a risk signal only; shared networks, mobile carriers, and household connections can produce false positives.
- Risk thresholds are heuristic and should be tuned against the store's own outcomes. Manual review is required for decisions.
- No live WooCommerce site, courier API, or production database was available for end-to-end testing.

## Data safety
The module creates/updates its own fraud-check and blacklist tables and writes fraud metadata to orders. It does not alter existing order totals, products, stock, or financial records. Manual Hold/Release changes WooCommerce order status only after an administrator action.
