=== MN Business Suite ===
Contributors: mn-business-suite
Tags: woocommerce, business-management, checkout-recovery, fraud-protection, courier, sms, otp
Requires at least: 6.2
Requires PHP: 7.4
Stable tag: 1.0.6

Complete Business Management for WooCommerce.

= Version 1.0.0 =
* Added GitHub Releases-based automatic updates using the native WordPress plugin updater.
* Added repository configuration and manual update check to Security & Backup settings.
* Uses the public MN Business Suite GitHub Releases feed by default. Future version-tagged releases are published automatically by GitHub Actions.

= Version 1.0.3 =
* Preconfigured the MN Business Suite public GitHub repository for native WordPress plugin updates.
* GitHub Actions now builds and publishes a version-tagged release with the installable ZIP when the plugin version is bumped.
* WordPress can discover and install newer releases through Plugins > Updates without manual ZIP uploads.
* Update checks remain available from Security & Backup.

= Version 1.0.4 =
* Fixed an undefined WooCommerce helper call that could stop MN Business Suite admin menu pages from registering.
* Uses the WooCommerce class check safely when choosing the admin menu position.

= Version 1.0.5 =
* Fixed GitHub release updates being missed by WordPress after its update transient was saved.
* Applies the MN Business Suite update offer when WordPress reads or sets the plugin update transient.

= Version 1.0.6 =
* Fixed missing MN Business Suite admin pages by keeping submenu page registrations intact while hiding their sidebar entries.
* Preserved Seller Panel and Panel Users as the visible MN Business Suite submenu items.

== Description ==
Includes dashboard, order management, customer management, consent-based incomplete checkout recovery, fraud checks, courier automation workspace, Steadfast API adapter and SMS Confirmation & OTP module.

== Module 05 — SMS Confirmation & OTP ==
Provides a configurable HTTPS JSON SMS gateway adapter, encrypted API token storage, manual SMS, order status templates, SMS attempt history, optional checkout OTP and manual consent-based incomplete checkout recovery SMS.

Gateway, automatic notifications and OTP are disabled by default. Configure and test the chosen provider before enabling paid SMS features.

== Important limitations ==
The SMS module uses a configurable generic gateway contract; it is not a pre-certified adapter for a specific SMS vendor. A successful HTTP response means the gateway accepted the request, not that the handset received it. Provider-specific delivery receipts require a DLR webhook adapter. Mandatory OTP must be tested with the site's active checkout builder before enabling.

= 2.8.1 =
* Module 07: added sortable visual section builder with text, benefits, image, testimonials and CTA blocks.
* Added section enable/disable, add/remove and frontend rendering.

= Version 3.0.0 =
* Added Module 09 Google Sheets & WooCommerce Integration: OAuth, manual Sheets export, order queue sync, CSV export/import, and sync logs.

= Module 11 — Reports & Analytics (3.2.0) =
Added date-filtered business reports, product/campaign estimated profit, courier parcel status summary, customer sales, abandoned checkout, staff activity, refund and tax reports. CSV and Excel-compatible CSV exports are available. PDF uses a print-friendly page (browser Print > Save as PDF).

Expense reporting uses the explicit mnbs_expenses ledger. Profit is estimated from recorded product COGS and order refunds, excluding unrecorded overhead, payment fees and shipping subsidies. CSV export protects against spreadsheet formula injection. Reports are bounded to 5,000 orders per date range; narrow the date range on larger stores. Print / Save as PDF opens a print-friendly page and does not generate a PDF file directly. Live-site testing is required.


= Module 13 — Settings & Integrations (3.4.0) =
Adds a central settings hub for business profile, currency/timezone, tracking IDs/tokens, WhatsApp URL, checkout preferences, notifications, order-status reporting and profit display preference. Dedicated courier, SMS, Google Sheets, Ads reporting and staff permission settings remain in their respective modules and are linked from the hub.

= 3.6.0 =
* Added Module 01 Master Dashboard with date filters, sales/order KPIs, daily/weekly/monthly analytics, top products, campaign summary, low-stock alert and expense breakdown.
* Added explicit profit calculation and cost-source precedence to prevent duplicate Ads/Courier/SMS deductions; COD collection is not treated as revenue.


= 3.6.2 =
* Improved Module 02 Order Management with nonce-protected bulk order status updates (maximum 100 selected orders).
* Added current-page select-all and billing email validation before saving customer details.
* Preserved existing order filters, List / Board views, order details and checkout capture workflows.

= 3.6.1 =
* Introduced a shared global UI design system with the specified navy/blue palette, Inter typography, card and form styling, and responsive admin foundations.
* Kept module layouts task-specific rather than forcing every module into the same dashboard layout.

= 3.6.5 =
* Module 05: fixed SMS log insert formats and completed missing settings defaults.
* Fixed OTP phone submission on standard WooCommerce checkout and added malformed-code validation.
* Corrected estimated SMS cost to count gateway-accepted sends and use the store currency.
* Preserved nested event/template defaults for older settings records.

= 3.6.4 =
* Courier parcel register now blocks duplicate local parcel records for the same WooCommerce order and provider.
* Parcel updates preserve existing tracking, consignment and courier charge fields when those inputs are not submitted.
* Added explicit database-write failure handling and missing-order validation for parcel creation/update.
* Clarified provider readiness: only Steadfast has a live API adapter; Pathao, RedX, Paperfly, eCourier and CarryBee remain credential placeholders pending verified adapters and merchant testing.

= 3.6.3 =
* Fraud Protection: manual hold records the exact previous WooCommerce status and restores only supported previous states on release.
* Fraud Protection: records clearer audit-history events for hold/release edge cases.


= 3.6.8 =
* Module 08 Seller & Staff Panel: restricted navigation tabs by capability and hid the staff directory from users without staff-management permission.
* Improved staff login audit attribution without temporarily switching the current WordPress user.
* Added WooCommerce availability checks to order assignment and packing actions.
* Added support-ticket input validation, database-write error handling and missing-ticket checks.
* Replaced nested login shortcode text with a working login link in the frontend staff panel.
* Limited the staff sales snapshot to the latest 100 orders and labeled it clearly as a recent snapshot, not a lifetime total.
* Preserved existing role capabilities, order assignment metadata and packing status workflow.

= 3.6.9 =
* Module 09: encrypt saved Google OAuth Client Secret at rest with the WordPress auth salt when OpenSSL is available; legacy plaintext settings remain readable.
* Google Sheets writes use RAW input mode to prevent cell text from being evaluated as formulas.
* Added CSV export formula-injection mitigation and stricter product CSV import validation, 5 MB upload cap and malformed-row handling.
* Sales Report sync now creates daily paid-order summaries by date and currency, separate from order-level export.
* Bounded the pending order sync queue to 1,000 IDs and clarified the 500-record manual export/sync limit.


= 3.7.0 =
* Module 10 Customer CRM: added customer segment filtering and CSV export with spreadsheet formula-injection protection.
* Added average order value and last-order date to customer directory and profile metrics.
* Hardened communication channel/direction validation and retained capability/nonce checks.
* Clarified that CRM blacklist is a CRM-only label and does not automatically block checkout or alter Fraud Protection.
* CRM remains read-only toward WooCommerce order and financial records.

= 3.7.1 =
* Module 11 Reports & Analytics: added date-range summary cards for paid-like orders, sales, refunds, recorded COGS, recorded expenses and estimated profit after expenses.
* Corrected product-level refund allocation and net refunded quantities in product profitability; corrected campaign and summary COGS for refunded quantities.
* Added strict calendar-date validation and automatic normalization when start/end dates are reversed.
* Bounded report order retrieval to 5,000 orders per selected date range to reduce memory risk and disclosed the limit in the UI.
* Added expense-ledger existence and database-write error checks.
* Added CSV spreadsheet-formula injection protection while preserving numeric negative values.
* Clarified that the PDF option is a print-friendly page, not a generated PDF binary.

= 3.7.2 =
* Module 12: add secure offer enable/disable controls and validate published trigger/offer products.
* Clear per-checkout accepted-bump guard after successful order creation so repeat customers can accept the same offer on later orders.
* Preserve existing offer configuration, WooCommerce order data, and prior module code.


= 3.7.3 =
* Module 13 Settings & Integrations: refreshed responsive central settings UI and integration status cards.
* Validated currency against WooCommerce-supported currencies and timezone against IANA identifiers/UTC.
* Kept Meta/TikTok API tokens in the Ads module instead of duplicating secret fields in the central hub.
* Added clearer warnings that saved credentials and configuration do not prove live provider connectivity.
