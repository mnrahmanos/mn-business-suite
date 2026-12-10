# Module 13 — Settings & Integrations Audit (v3.7.3)

## Changes in this build
- Reworked the central Settings & Integrations page with the shared navy/blue visual direction and responsive card layout.
- Added integration status summaries based on saved configuration and available verification markers.
- Courier status distinguishes saved Steadfast credentials from a successful saved connection test.
- Google Sheets status uses the OAuth refresh-token presence as an account-connected indicator.
- SMS status reports gateway configuration only; it does not claim that an SMS was delivered.
- Meta/TikTok status reports saved configuration only; it does not claim successful API event delivery or spend sync.
- Moved Meta/TikTok API token entry out of the central hub; tokens remain managed in the Ads module settings to avoid duplicating secret-entry surfaces.
- Business address now uses a multiline field; currency uses WooCommerce's supported currency list; timezone accepts only valid IANA identifiers or UTC.
- Retained the central notification and consent preferences while documenting that not every module consumes them yet.

## Data safety
- No orders, products, stock, customers, sales, expenses or historical financial records are modified by this settings-page update.
- Existing provider settings are not migrated or deleted.
- Currency remains a store-wide setting. Changing it does not convert existing product prices or historical order amounts; review prices and payment gateways before changing it.
- Provider secrets continue to be saved by their dedicated modules. This central page does not duplicate courier, SMS or Google OAuth credentials.

## Remaining limitations
- Notification and checkout-consent preferences are not yet wired to every module-specific notification/checkout workflow.
- Meta/TikTok token storage and API verification remain governed by the Ads module; this hub does not encrypt or test those credentials.
- A saved Google refresh token is a configuration indicator, not a fresh live API health check.
- Real API/OAuth tests require site-specific credentials and a staging WordPress/WooCommerce installation.
- No live WordPress UI, theme compatibility, role-by-role or external-provider test was performed in this build.
