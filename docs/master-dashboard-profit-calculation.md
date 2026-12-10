# Module 01 — Master Dashboard & Profit Calculation (v3.6.0)

## Dashboard
- Date range filter (defaults to today), Last 7 Days and This Month shortcuts.
- Sales and order KPIs for the selected date range.
- Daily, weekly and monthly sales summaries.
- Order status summary, top-selling products, best attributed campaign, recent orders and low-stock alert.
- Expense breakdown and estimated net profit, margin and ROAS.

## Accounting definitions
- Gross Revenue (pre-discount) = paid WooCommerce order total + recorded order discount.
- Discounts = WooCommerce recorded discount total.
- Net Sales = paid (Processing/Completed) order total less recorded refunds.
- Product COGS = product `_mnbs_unit_cost` × non-refunded item quantity.
- Net Profit = Net Sales − COGS − Ads − Courier − SMS estimate − Other Expenses.
- ROAS = Net Sales ÷ total recorded ad spend in the store currency.

## Source precedence / double-count prevention
1. Ads: `mnbs_ads_spend` in the store currency is authoritative. Expense Ledger categories matching Ads/বিজ্ঞাপন are used only if no dedicated ad spend exists in the selected period.
2. Courier: `mnbs_parcels.courier_charge` is authoritative. Expense Ledger Courier/Delivery categories are fallback only when there are no dedicated courier charges.
3. SMS: accepted/sent/success rows in `mnbs_sms_logs` × configured `sms_unit_cost` are an estimate. Expense Ledger SMS/Message categories are fallback only when the estimate is zero.
4. Expense Ledger categories not recognized as Ads, Courier or SMS are Other Expenses. The recognized categories are excluded from Other Expenses so they are not deducted twice.
5. COD collection is a payment/settlement record and is not added to revenue.

## Important limitations
- This is a management dashboard, not audited accounting software. All amounts are assumed to be in the WooCommerce store currency; no FX conversion is performed.
- Facebook/Meta, TikTok and other platform spend are split by the platform label stored in Ad Spend. The dashboard total ROAS uses all recorded ad spend in the store currency.
- SMS cost is estimated from the configured unit price, not provider invoices.
- Courier charges are based on recorded parcel charges. Return fees not entered in parcel or expense records are not included.
- Packaging and other overhead should be entered in the Expense Ledger. Product cost requires `_mnbs_unit_cost` on the WooCommerce product.
- Gross Revenue is order total before discount (order total + discount); Net Sales includes WooCommerce tax/shipping as present in the order total and subtracts recorded refunds. Tax is not separately excluded from profit.
- Only Processing and Completed orders contribute to sales/COGS. Pending, cancelled and failed orders are counted in status KPIs but not revenue.
- Large stores may need pagination/caching optimization; the first release loads matching orders for the selected range.
