# Module 09 — Google Sheets & WooCommerce Integration (v3.6.9)

## Included capabilities
- Google OAuth 2.0 authorization-code flow with per-user state validation and access-token refresh.
- Dedicated tabs for Orders, Products, Customers and Sales Report.
- Manual one-way WooCommerce → Google Sheets sync for Orders, Products, registered Customers and daily paid-order Sales summaries.
- Automatic order create/status-change queue, processed in batches of up to 20. Failed Google API batches remain queued for retry. The queue is capped at 1,000 pending order IDs to prevent unbounded option growth.
- Stable ID/key matching: existing rows are updated and missing rows appended.
- CSV exports for Orders, Products, Customers and Sales Report; product CSV import/update by SKU.
- Sync success/failure log in the plugin admin page.
- OAuth Client Secret is encrypted at rest using the WordPress auth salt when OpenSSL is available; legacy plaintext values remain readable.
- Google Sheets API writes use `RAW` input mode to prevent spreadsheet formula execution from imported customer/product text. CSV exports also neutralize formula-like cell values.

## Google Cloud setup
1. Create a Google Cloud project and enable Google Sheets API.
2. Configure the OAuth consent screen and create an OAuth Client ID (Web application).
3. Add the exact redirect URI shown in MN Business Suite → Google Sheets.
4. Save Client ID, Client Secret and Spreadsheet ID. Share the target spreadsheet with the Google account used during OAuth.
5. Connect Google Account and authorize the spreadsheet scope.
6. Enable Automatic Sync only after a successful connection and a manual test sync.

## Tabs and duplicate handling
The configured Sheet Tab Name is used for Orders. Separate `Products`, `Customers`, and `Sales Report` tabs are created when needed. The first column is the stable WooCommerce object ID for Orders/Products/Customers. Sales Report uses a Date + Currency key. Do not manually change or remove key columns.

## Scope and limitations
- Automatic synchronization currently covers order creation and status changes only. Products, registered customers and Sales summaries are manual syncs.
- Manual exports/syncs are capped at the latest 500 records per type to avoid large memory/API operations.
- Customer export includes registered WooCommerce customer accounts only; guest-only customers are not included as a separate directory.
- Product CSV import accepts `sku`, `name` (or `product_name`) and optional `regular_price`. It does not import orders/customers, delete products, or change existing product SKUs.
- This is one-way WooCommerce → Google Sheets. Spreadsheet edits are not written back to WooCommerce.
- Google OAuth/API operation requires the merchant's Google credentials, consent configuration, spreadsheet sharing and live-site testing. No live API test is claimed in this build.
- WordPress cron depends on site traffic; use a real server cron for reliable scheduled processing.
- The Sheet contains customer/order information. Restrict spreadsheet sharing to authorized staff and follow applicable privacy/retention requirements.
