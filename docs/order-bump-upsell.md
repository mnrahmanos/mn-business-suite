# Module 12 — Order Bump & Upsell (v3.3.1)

Admin: MN Business Suite → Order Bump & Upsell.

## Offer types
- Checkout Order Bump: opt-in checkbox; offer is added only when the customer selects it and the configured trigger product is present (or trigger ID is 0).
- Product Bundle / Combo and Quantity Discount: percentage discount on the configured trigger product after the minimum quantity is reached. This is a quantity-threshold rule, not a multi-SKU bundle builder.
- Cross Sell / Frequently Bought Together: related product links on product and cart pages.
- Upsell / Special Offer: related product link on the trigger product page.
- Conditional Offer: percentage discount on the trigger product when cart subtotal reaches the configured minimum.

Offer product IDs must refer to published purchasable WooCommerce products. Discount is capped at 90%. Offer item IDs are saved to order line item metadata. Analytics are counted per offer once when the order reaches Processing or Completed; canceled/failed orders are not counted. Analytics show accepted offer line items and line-item revenue, not incremental profit.

## Important limitations
- No visual offer designer, true multi-product bundle/kit pricing, A/B testing, automatic recommendation engine, or offer scheduling.
- Product-page upsell/cross-sell currently displays product links; it does not automatically add a product to cart.
- Conditional Offer currently applies a percentage discount to the configured trigger product; it is not a complex rule builder.
- Checkout bump relies on classic WooCommerce checkout hooks. Validate compatibility with the active Elementor/PRO Elements checkout and WooCommerce Checkout Block before production use.
- Real checkout, tax, coupon, subscription, variable-product and concurrent-session behavior must be tested on staging.
