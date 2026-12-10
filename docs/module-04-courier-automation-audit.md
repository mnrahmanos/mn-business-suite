# Module 04 — Courier Automation Audit (v3.6.4)

## Implemented in this build

- Shared courier workspace for Steadfast, Pathao, RedX, Paperfly, eCourier and CarryBee.
- Encrypted-at-rest credential storage for provider credential fields.
- Local parcel register with manual create/update, courier-wise totals and delivery/return summaries.
- Duplicate local parcel prevention for the same WooCommerce order + provider pair.
- Safe parcel updates: omitted tracking, consignment and charge fields retain their existing values.
- Steadfast API adapter: connection/balance test, single booking, bulk booking, return request, manual status sync and 15-minute scheduled polling.
- Steadfast status sync updates the local parcel record only; it does not auto-complete/cancel/refund WooCommerce orders or adjust stock.

## Provider adapter status

| Provider | Adapter status | Live operations in this build |
|---|---|---|
| Steadfast | Implemented; merchant credentials required | Connection test, single/bulk booking, return request, status polling |
| Pathao | Credential fields only | None |
| RedX | Credential fields only | None |
| Paperfly | Credential fields only | None |
| eCourier | Credential fields only | None |
| CarryBee | Credential fields only | None |

Saving credentials for a provider does not activate an API adapter. Do not use the local parcel record form as proof that a parcel has been booked with a courier.

## Safety fixes in v3.6.4

- Prevent duplicate local parcel records for the same order and courier.
- Reject a supplied WooCommerce Order ID that cannot be loaded.
- Check database insert/update failures and show an error rather than a false success redirect.
- Preserve existing tracking ID, consignment ID and courier charge when update fields are omitted.

## External documentation research (not a live certification)

Public references were located for Pathao Aladdin API, RedX OpenAPI, Paperfly merchant API, eCourier merchant API and CarryBee API. These references are not a substitute for each merchant account's current documentation, account-specific credentials, test environment and provider approval. The adapters remain disabled until their exact request/response contracts can be verified with merchant credentials.

- Pathao API reference: https://github.com/refatbd/bangladesh-api-docs/blob/main/docs/pathao/README.md
- RedX API client reference: https://pub.dev/documentation/redx_courier/latest/index.html
- Paperfly merchant API client reference: https://pub.dev/packages/paperfly_courier
- eCourier API & Media Kits: https://ecourier.com.bd/resources/
- CarryBee OpenAPI reference: https://github.com/refatbd/bangladesh-api-docs/blob/main/openapi/carrybee-openapi.yaml

## Not completed / not verified

- Pathao, RedX, Paperfly, eCourier and CarryBee live adapters.
- Provider-specific city/zone/area lookup and rate quotation for every courier.
- Courier webhooks and complete scan-event timeline.
- Verified cancellation API for each provider.
- Live API tests: require merchant credentials and target WordPress environment.

## Validation

PHP syntax and ZIP integrity checks are build-time checks only. No live WordPress/WooCommerce installation or real courier merchant account was available for this build. Test on staging with a low-risk test order before production use.
