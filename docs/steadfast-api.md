# Steadfast Courier API Integration (MN Business Suite v2.5.3)

## Implemented adapter operations

- Server-side API authentication using `Api-Key` and `Secret-Key` headers.
- Connection verification through `GET /get_balance`, with the returned merchant balance displayed in settings.
- Single WooCommerce order booking through `POST /create_order`.
- Bulk WooCommerce order booking through `POST /create_order/bulk-order` (up to 500 order payloads; individual item results are checked before local records are created).
- Duplicate booking prevention based on any existing Steadfast parcel record for that WooCommerce order.
- Consignment and tracking references saved to the existing parcel table and WooCommerce order metadata.
- Manual status refresh through `GET /status_with_return_status_by_cid/{consignment_id}`.
- Scheduled status refresh every 15 minutes for up to 30 active parcels per run.
- Return request submission through `POST /create_return_request`, with a local note and WooCommerce order note. This is a return request, not an immediate parcel cancellation.
- Status mapping for common delivery, hold, partial-delivery, cancellation and return states.

## API base URL and authentication

Base URL: `https://portal.packzy.com/api/v1` (fixed in code; not editable to prevent credential forwarding to an arbitrary host).

Headers: `Api-Key`, `Secret-Key`, `Accept: application/json`, `Content-Type: application/json`.

## Setup

1. Open MN Business > Courier Automation > Integration Settings.
2. Enable Steadfast and enter the API Key and Secret Key from the merchant account.
3. Save credentials.
4. Click Test Steadfast Connection. A successful test stores the timestamp and current balance.
5. Only after the test succeeds, use Parcel Record to book a single order or submit a comma/newline-separated list of order IDs for bulk booking.

Secrets are encrypted server-side using the WordPress authentication salt. Keep WordPress salts stable and private. If salts are rotated, re-enter the merchant credentials.

## Booking safety

- Every booking creates a real Steadfast consignment. The UI asks for confirmation.
- An order with an existing Steadfast parcel record is blocked from being booked again, including records that were manually created.
- Bulk booking skips missing orders, invalid recipient details and orders already having a Steadfast parcel record. The API response is inspected item-by-item; only confirmed successes are stored locally.
- COD amount is the full WooCommerce order total only for Cash on Delivery; prepaid orders send COD amount `0`.
- The integration does not change WooCommerce order status, payment status, stock, refunds or financial records. It only saves courier references and order notes.
- Return request submission is separate from cancellation. No unsupported cancellation endpoint is called.

## Status synchronization

Manual status sync and WordPress Cron (15-minute interval) call the return-aware status endpoint. Cron processes up to 30 active Steadfast parcels per run. WordPress Cron depends on site traffic; a server cron is recommended for predictable execution. Steadfast status APIs may cache responses, so repeated refreshes do not necessarily return a new scan immediately.

The courier status updates only the local parcel record. It never automatically completes, cancels, refunds, or otherwise changes the WooCommerce order.

## Not represented as live features

- Courier charge calculation: no verified merchant-specific quote/charge endpoint is used by this adapter.
- Direct parcel cancellation: not implemented because a verified cancellation endpoint/contract was not established.
- Webhook receiver: not implemented; polling is used.
- Delivery event timeline: the current UI stores current status, not a complete scan history.

## API references consulted

- Steadfast API v1 overview and endpoints: https://github.com/refatbd/bangladesh-api-docs/blob/main/docs/steadfast/README.md
- Bulk booking and item-level result behavior: https://github.com/TeamRSBDigital/SteadFast-API-Documnetation/blob/main/steadfast_api_documentation.md
- Tracking and return-aware status endpoint: https://github.com/refatbd/bangladesh-api-docs/blob/main/docs/steadfast/03-tracking-and-status.md
- Official Steadfast WordPress plugin feature listing: https://wordpress.org/plugins/steadfast-api/

A live API test cannot be performed from the build environment. It requires the merchant's valid API Key and Secret Key and must be tested from the target WordPress installation.
