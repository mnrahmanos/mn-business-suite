# Module 13 — Settings & Integrations

Version 3.4.1 completes and hardens a central Settings & Integrations hub under MN Business Suite.

## Central settings
- General business profile: business name, email, phone, address and WhatsApp URL.
- Store currency and WordPress timezone.
- Facebook App ID, Meta Pixel/CAPI token, TikTok Pixel/Events API token and Google Tag ID.
- Checkout consent preference, notification preferences and report order-status selection.
- Profit calculation display preference.

## Dedicated integration settings
Courier API credentials, SMS gateway credentials, Google Sheets OAuth credentials, Meta/TikTok Ads reporting credentials and staff role permissions remain managed by their dedicated modules. The hub links to those settings rather than copying secret credentials into a second option store.

## Version 3.4.1 hardening
- Validates the profit method against supported values.
- Validates currency against WooCommerce currency definitions when available.
- Safely handles order-status saving when WooCommerce status APIs are unavailable.
- Keeps secret fields write-only in the central hub; blank submissions preserve saved values.

## Security and limitations
- Saving central settings requires `manage_options` and a WordPress nonce.
- API token fields are password inputs; blank values preserve the previously saved token.
- Currency changes update the WooCommerce store currency and can affect storefront prices/display. Back up and verify currency before changing it.
- The notification preferences and checkout consent preference are central configuration values; they do not override every module-specific notification/checkout rule yet.
- Profit method is a reporting preference and does not rewrite historical orders or automatically reconcile all fees, shipping, refunds or taxes.
- Facebook App ID is stored as a configuration value; Meta OAuth app authorization is not implemented by this hub.
- Live API/OAuth and role-by-role tests require the site's own credentials and staging environment.
