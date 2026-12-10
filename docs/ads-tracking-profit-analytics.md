# Module 06 — Ads Tracking & Profit Analytics (v2.7.1)

## Included in this build
- Meta Pixel browser base code and PageView.
- TikTok Pixel browser base code and PageView.
- Google tag (gtag.js) configuration and ecommerce event forwarding for tracked events, including Purchase.
- WooCommerce ViewContent, AddToCart and InitiateCheckout browser events.
- WooCommerce Purchase browser event plus Meta Conversions API and TikTok Events API Purchase server requests when credentials are configured.
- Shared Purchase event ID for browser/server deduplication (Meta `eventID`, TikTok `event_id`).
- UTM capture (source, medium, campaign, content, term), first-party cookie persistence and order attribution metadata.
- Purchase event and ad-spend storage; manual spend entry and CSV import; campaign revenue/COGS/spend/estimated profit/ROAS overview.
- WooCommerce product Unit Cost (COGS) field used to estimate campaign profit.

## Ads Spend API Sync (v2.7.1)
- Meta Marketing API campaign/day Insights sync: configure a separate Meta Marketing API token with `ads_read`, numeric Ad Account ID (with or without `act_`), and Graph API version. The default is `v27.0`. Open Ad Spend and choose a date range, then run Sync Meta Ads Spend.
- TikTok Ads Reporting API campaign/day sync: configure a reporting access token with reporting permission and the Advertiser ID. Open Ad Spend and choose a date range, then run Sync TikTok Ads Spend.
- Sync replaces only rows previously imported as `API Sync` for that platform/date range. Manual and CSV rows are not deleted. API currency is stored per row; do not combine accounts with different currencies in a single ROAS total without conversion.
- API sync is user-triggered, not scheduled. Access-token scopes, API app review, account permissions, endpoint availability and rate limits are controlled by each platform.

## Configuration
Open MN Business Suite → Ads Tracking. Configure pixel IDs and server tokens in Pixel & API Settings. Keep access tokens private and use HTTPS. Use Meta Test Event Code while validating Meta CAPI. Make a low-value test order and confirm browser/server events in the platform's own test tools before relying on the reports.

CSV columns: `date,platform,campaign,amount,currency,reference`. Dates must use `YYYY-MM-DD`. Campaign text must match the UTM campaign value for campaign-level spend matching.

## Important limits in v2.7.0
- Meta Marketing API and TikTok Ads Reporting API spend synchronization are implemented as manual date-range sync. Credentials and account permissions are required; live account sync has not been verified in this development environment.
- Instagram and YouTube are represented through UTM source/medium/campaign attribution, not separate website pixels or direct ad-account APIs.
- Google tag ecommerce events are emitted; Google Ads offline conversion upload and Google Ads spend API sync are not implemented.
- ViewContent/AddToCart/InitiateCheckout browser events are emitted. Server-side CAPI forwarding for these three events is not implemented; server-side events currently cover Purchase.
- Event deduplication is implemented for Purchase. Browser AddToCart IDs are browser-generated and are not server matched.
- Campaign profit is an estimate: revenue − product COGS − ad spend. Enter Unit Cost (COGS) on each WooCommerce product. Payment fees, discounts, shipping subsidy and refunds are not fully reconciled, so this is not audited net profit.
- Attribution is UTM-based and currently uses the latest UTM values present when checkout is attached to the order; it is not a full multi-touch attribution model.
- This code has passed PHP syntax and ZIP integrity checks only. Live platform credentials, account permissions, checkout compatibility and real-world event delivery must be tested on the target WordPress site.
