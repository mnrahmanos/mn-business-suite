# Module 04 — Courier Automation (v2.5.3)

## Provider workspace
The module contains one courier workspace for Steadfast, Pathao Courier, RedX, Paperfly, eCourier and CarryBee.

## Steadfast operations implemented
- Server-side API authentication using merchant API Key and Secret Key.
- Merchant balance connection test.
- Single WooCommerce order booking.
- Bulk WooCommerce order booking (up to 500 order payloads per request), with per-item result inspection.
- Duplicate booking prevention for orders that already have a Steadfast parcel record.
- Consignment and tracking references stored in the parcel register and WooCommerce order metadata.
- Manual and scheduled (15-minute) return-aware status synchronization.
- Return-request submission through the provider return-request endpoint, with duplicate request protection.
- Common delivery, partial-delivery, cancellation, hold and return statuses mapped to the local parcel status vocabulary.

## Shared courier workspace
- Credential fields for all six providers; secrets/tokens/passwords are encrypted at rest.
- Shared parcel register, manual parcel record management and local courier-wise reports.
- Sandbox/production selection where relevant.

## Not represented as live functionality
- Pathao, RedX, Paperfly, eCourier and CarryBee adapters remain pending merchant-specific verification.
- Steadfast direct cancellation is not implemented; a return request is not the same as cancellation.
- Courier charge quotation, webhook ingestion and complete scan-event timeline are not implemented.
- Live integration cannot be verified until the merchant's credentials are entered and tested on the target WordPress site.

## Data integrity and safety
- Live booking requires an explicit admin action and confirmation.
- Bulk booking skips missing, invalid and already-recorded orders. Only API items explicitly returned as successful with a consignment/tracking reference are saved locally.
- Courier integration does not change WooCommerce order status, payment status, stock, refunds, inventory or financial records.
- Existing MN Business Suite modules are otherwise unchanged.
- Back up the site and database before updating; test on staging first.
