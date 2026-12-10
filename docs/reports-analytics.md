# Module 11 — Reports & Analytics (v3.7.1)

## Reports
- Sales detail plus daily, weekly and monthly aggregation by WooCommerce order creation date.
- Product-wise estimated profit using `_mnbs_unit_cost`, with refunded quantities and item-level refund amounts allocated to the relevant product when WooCommerce exposes those values.
- Campaign-wise estimated profit using order `_mnbs_utm_campaign`, with refunded quantities removed from estimated COGS.
- Courier parcel status/charge summary from `mnbs_parcels`.
- Customer-wise sales, abandoned checkout records, staff activity counts, refunds and tax.
- Expense report backed by the explicit `mnbs_expenses` ledger; admins can add dated expenses with category, amount, currency and reference.
- Summary cards show paid-like orders, sales, refunds, recorded COGS, recorded expenses and estimated profit after recorded expenses.

## Export
- CSV and Excel-compatible CSV (not native XLSX), with spreadsheet formula-injection mitigation for text cells.
- Print-friendly page; browser Print → Save as PDF (not a generated PDF binary).

## Calculation and scale limits
- Reports retrieve at most 5,000 orders per selected date range to limit memory use. Larger stores should use narrower date ranges; this is a hard cap, not pagination.
- Profit is estimated and excludes unrecorded overhead, payment fees and shipping subsidies. Expense entries are shown separately and subtracted in the summary card only.
- Product and campaign reports rely on recorded product cost metadata. If product cost is missing, estimated COGS is zero for that item.
- Courier and staff reports depend on records stored in their respective tables.
- Tax report reflects WooCommerce order tax totals; tax compliance treatment depends on store configuration and local rules.
- Orders use WooCommerce CRUD APIs and selected order creation date range.
- No live WordPress/WooCommerce dataset test has been performed in this build.
