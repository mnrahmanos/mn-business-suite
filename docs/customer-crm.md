# Module 10 — Customer CRM

Version: 3.7.0

## Features
- Customer directory aggregated by billing email from the latest 1,000 WooCommerce orders.
- Search by billing name, phone, or email.
- Filter by New Customer, Repeat Customer, VIP Customer, or CRM Blacklisted.
- CSV export of the current search/segment result, with UTF-8 BOM and spreadsheet-formula protection.
- Customer profile with order history (up to 100 recent orders), order count, refunded/returned count, paid order total net of recorded refunds, average paid order value, last order date, and estimated lifetime purchase value.
- VIP segment: paid order total at least 20,000 in store currency or 5+ orders; Repeat: 2–4 orders; New: one or fewer orders. CRM Blacklisted overrides other segments.
- Private internal customer notes.
- Staff-entered communication history for phone, SMS, WhatsApp, email, or other channels, with direction and staff attribution.
- WooCommerce order notes displayed separately from manual communication history.

## Safety and data handling
- Requires WooCommerce and `manage_woocommerce` capability. Admin actions use WordPress nonces.
- CRM reads WooCommerce orders and does not modify order, stock, or financial records.
- The CRM blacklist is a CRM classification only; it does not automatically block checkout or synchronize with Module 03 Fraud Protection.
- Customer data is grouped by valid billing email. Guest orders without a billing email are not included.

## Limits
- Directory metrics and CSV export are based on the latest 1,000 orders returned by WooCommerce. Customer profile history displays up to 100 recent orders. These are operational snapshots, not a full historical warehouse.
- CLV/purchase totals include only Processing and Completed orders, less recorded refunds. Taxes/shipping follow the WooCommerce order total and this is not an audited accounting figure.
- Returned count recognizes `refunded` and `returned` statuses; stores using custom return statuses need explicit mapping.
- Communication records are manual; they are not automatically imported from SMS, WhatsApp, email, or phone providers.
- Live testing against a production WooCommerce store has not been performed.
