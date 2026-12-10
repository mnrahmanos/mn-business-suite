MN Business Suite v2.0.0
================================

PRODUCT DIRECTION
A provider-agnostic checkout data ingestion core. This is still a WordPress plugin
that acts as the central collection endpoint. It is not itself installable on Shopify
or arbitrary PHP platforms.

CORE MODULES
- WordPress/WooCommerce native adapter (existing capture path).
- Universal signed REST ingestion API: POST /wp-json/mnbs/v1/checkout-event
- Adapter-ready provider identifier and source tracking.
- Consent audit timestamp and consent-gated personal-data ingestion.
- Incomplete Orders admin list with source platform.
- HMAC-SHA256 request authentication with a 5-minute timestamp window.
- API secret generation from MN Business > Settings.
- Custom PHP server-side connector example in integrations/custom-php/.

SUPPORTED EVENT TYPES
- checkout_started
- checkout_updated
- checkout_abandoned
- order_completed

REQUEST FORMAT
{
  "event_id": "unique-event-id",
  "platform": "custom_php",
  "session_id": "opaque-checkout-session-id",
  "event_type": "checkout_updated",
  "consent": true,
  "consent_at": "2026-12-09 12:00:00",
  "customer": {
    "name": "Customer Name",
    "phone": "+8801XXXXXXXXX",
    "email": "customer@example.com",
    "address": "Customer address"
  },
  "items": [
    {"product_id": 123, "name": "Product", "quantity": 2, "line_total": 500}
  ],
  "cart_total": 500,
  "currency": "BDT"
}

SIGNATURE
- Generate Unix timestamp string.
- Raw body must be the exact JSON string sent over HTTP.
- signature = hex(HMAC-SHA256(timestamp + "." + raw_body, integration_secret))
- Headers: X-MNBS-Timestamp, X-MNBS-Signature, Content-Type: application/json
- Use HTTPS only. Never expose the integration secret in browser JavaScript.
- The API rejects timestamps more than 5 minutes from server time.

CONSENT AND DATA
- Personal customer data is accepted only when consent=true.
- Explicit consent=false deletes the matching platform/session record.
- An order_completed event marks an existing record completed and does not need to resend PII.
- A recoverable customer record requires at least name, phone or email.
- The receiving site must publish an appropriate privacy notice and honor applicable privacy laws.

PLATFORM COMPATIBILITY
- WooCommerce: native adapter included.
- Custom PHP: example server-side connector included.
- Shopify: endpoint is ready to receive events, but a Shopify app/webhook or approved
  Shopify integration must be separately developed and installed. Shopify checkout
  data access is subject to Shopify's platform APIs and permissions.
- Elementor, CartFlows, FunnelKit, CheckoutWC and other WordPress checkout builders:
  each needs a tested adapter or verified field mapping; universal detection is
  best-effort and cannot read cross-origin iframes or private plugin server state.
- Other commerce platforms: implement a server-side connector using this signed API.

IMPORTANT
This release provides the stable ingestion contract and one Custom PHP example.
It does not claim that every external platform adapter is already built or tested.
Do not send payment card data, passwords, or other highly sensitive data.
Back up the site before updating. Test on staging before production.
