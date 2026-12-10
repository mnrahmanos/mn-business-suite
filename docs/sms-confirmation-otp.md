# Module 05 — SMS Confirmation & OTP (v2.6.0)

## Included
- Configurable HTTPS SMS gateway adapter (JSON request body template, HTTP GET/POST, custom authorization header, sender ID).
- Encrypted-at-rest API token storage using the WordPress authentication salt and OpenSSL.
- Manual SMS sending, test SMS, SMS attempt history, and retry for failed attempts.
- WooCommerce order status notification templates for Pending, On Hold, Processing, Completed, Refunded, Cancelled, plus optional custom `shipped`, `delivered` and `returned` statuses if the store registers and uses those statuses.
- Optional checkout OTP widget, rate-limited resend, expiry, verification, and optional enforcement on the standard WooCommerce checkout hooks.
- Manual incomplete-checkout recovery SMS only for records with `consent=1` and `status=abandoned`.
- SMS usage counts and basic success/failure history.

## Safety defaults
- Gateway disabled by default.
- All automatic order-status SMS events disabled by default.
- OTP disabled and not required by default.
- Incomplete-checkout recovery is manual only and filters to records with recorded consent.
- No SMS is sent during plugin activation or upgrade.

## Gateway setup
1. Obtain API endpoint, token/auth header, sender ID and request JSON contract from the chosen SMS provider.
2. In MN Business → SMS & OTP → Gateway Settings, enter the HTTPS endpoint and provider-specific JSON body template.
3. Save credentials, enable the gateway and send a test SMS.
4. Configure templates and selectively enable desired order-status events.
5. Enable OTP only after successful gateway testing. Test the site's custom Elementor/PRO Elements checkout before making OTP mandatory.

Default JSON template:
```json
{"to":"{{phone}}","message":"{{message}}","sender_id":"{{sender_id}}"}
```

Placeholders: `{{phone}}`, `{{message}}`, `{{sender_id}}`.

Template placeholders: `{{site_name}}`, `{{order_id}}`, `{{customer_name}}`, `{{tracking_id}}`, `{{total}}`, `{{otp}}`, `{{minutes}}`.

## Limitations requiring provider-specific work
- This is a generic configurable HTTPS gateway adapter, not a pre-certified integration for a named Bangladesh SMS provider. Provider request formats and response semantics must be verified with that provider.
- A successful HTTP 2xx response is recorded as `accepted` by the gateway; it does not prove handset delivery. Carrier delivery receipts require provider DLR/webhook support and a provider-specific callback adapter.
- Cost analytics currently provide usage counts, not billed cost, unless provider billing data is added.
- OTP field placement and enforcement use standard WooCommerce checkout hooks. Compatibility with the site's Elementor + PRO Elements checkout must be verified before enabling mandatory OTP.
- The module does not send recovery SMS automatically; the admin manually triggers it from the consented incomplete-checkout list.


## v2.6.1 completion work
- Courier parcel status transitions now trigger configured Shipped, Delivered and Returned SMS templates. This uses the MN Courier parcel status-change event, including Steadfast API sync and manual parcel status updates.
- Optional automatic abandoned-checkout recovery runs on the existing five-minute abandoned-checkout cron. It only selects records with consent=1, status=abandoned, a valid phone and last activity older than the configured delay. It makes one automatic attempt per abandoned record; failed attempts remain in the SMS log for manual retry.
- Delivery receipt callback endpoint: `wp-admin/admin-post.php?action=mnbs_sms_dlr`. Configure the provider to send `message_id` and `status` (delivered/failed) plus the shared `token` query parameter. Configure the response message-ID JSON path in settings. DLR works only if the SMS provider supports callbacks and sends a matching message ID.
- SMS credit refresh can call a configured HTTPS balance endpoint and read a numeric balance at a configurable JSON path. This requires the SMS provider's balance API contract. Optional cost-per-SMS provides an estimated local usage cost only; it is not an invoice.
- Gateway accepted, SMS delivered and failed are distinct states. HTTP 2xx alone is not treated as handset delivery.
- Module 05 remains provider-neutral. Live DLR and balance verification require the selected SMS provider's actual API docs and credentials.


## v3.6.5 audit and corrections
- Fixed the SMS log database insert format list so all 11 inserted columns have matching formats.
- Added explicit defaults for DLR, provider balance, estimated SMS cost and automatic recovery settings to avoid undefined settings on fresh installs and upgrades.
- Added the checkout OTP phone field's `name` attribute so the verified phone is actually submitted with standard WooCommerce checkout data.
- OTP verification now rejects malformed codes before password-hash comparison. Checkout still requires the verified phone to match the billing phone and the server-side verification transient.
- Estimated SMS cost uses gateway-accepted attempts rather than all log rows (failed requests are not counted as estimated billable sends), and displays the WooCommerce store currency instead of hard-coded BDT.

## Verification boundary
PHP syntax and ZIP integrity can be checked locally. Actual delivery, DLR callbacks, provider balance, carrier billing and Elementor/PRO Elements checkout behavior require a configured provider account and a staging/live WooCommerce test. Mandatory OTP should remain disabled until that site-specific test passes.
