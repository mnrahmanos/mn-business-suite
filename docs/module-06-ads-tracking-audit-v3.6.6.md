# Module 06 — Ads Tracking & Profit Analytics — v3.6.6 Audit

## Changes in this build
- Hardened manual ad-spend entry with date, amount, platform and currency validation.
- Hardened CSV import: requires expected columns, validates each row, rejects malformed row widths safely, and limits upload size to 5 MB.
- Added real calendar-date validation for date-range sync and spend rows.
- API spend replacement now validates the complete response before touching existing rows and uses a database transaction. If replacement fails, the previous API-synced records are rolled back.
- If Meta or TikTok pagination exceeds the supported 20-page safety limit, the sync stops without replacing existing records.
- Meta Conversions API now uses the configured Meta Graph API version instead of a hard-coded older version.
- Product Unit Cost saving now checks edit permission and rejects negative/non-numeric values.

## Existing capabilities retained
- Meta Pixel, TikTok Pixel and Google tag browser setup.
- WooCommerce ViewContent, AddToCart, InitiateCheckout and Purchase event hooks.
- UTM cookie capture and order attribution metadata.
- Meta Conversions API and TikTok Events API Purchase requests.
- Manual spend, CSV spend import, Meta campaign/day spend sync and TikTok campaign/day spend sync.
- Campaign revenue, COGS, spend, estimated profit and ROAS reporting.

## Known limitations — not represented as completed
- Google Ads spend API sync and offline conversion upload are not implemented.
- Instagram and YouTube use UTM attribution; separate platform-specific pixel or spend API integrations are not included.
- Server-side forwarding for ViewContent, AddToCart and InitiateCheckout is not implemented; server-side forwarding currently covers Purchase only.
- Attribution is UTM-based and uses the latest captured UTM values; it is not multi-touch attribution.
- Profit is an estimate (attributed order revenue less product COGS and matched campaign spend), not audited net profit. Payment fees, refunds, discount allocation and shipping subsidy are not fully reconciled.
- Meta/TikTok API credentials, permissions, app review, endpoint availability and live event delivery must be tested on the target store. No live ad account credentials were available in this build environment.
- Browser pixel firing and server event delivery must be checked in each platform's test events tool on the actual theme/checkout. Consent-management integration is not included; store owners must ensure tracking follows applicable privacy/consent requirements.

## Verification performed
- PHP syntax checks and ZIP integrity checks.
- No live WordPress, WooCommerce, Meta, TikTok or Google account test was performed.
