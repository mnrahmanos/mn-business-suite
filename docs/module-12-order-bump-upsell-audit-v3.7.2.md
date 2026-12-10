# Module 12 — Order Bump & Upsell (v3.7.2)

## Included functionality
- Checkout order bump with explicit opt-in checkbox; selected offer is added to the cart only when its trigger condition matches.
- Product bundle/quantity-threshold discount rules, conditional subtotal discount rules, product-page upsell links, and cart/product cross-sell links.
- Published/purchasable product validation when saving an offer; trigger product validation when a trigger ID is supplied.
- Admin offer list with per-offer Enable/Disable and Delete actions, protected by capability checks and nonces.
- Offer line-item metadata and once-per-order conversion recording when the order reaches Processing or Completed.
- Checkout bump guard is cleared after successful order creation so the same customer may accept the offer on a later order.

## Important limits
- “Bundle” is a quantity threshold discount on the configured trigger product, not a multi-SKU bundle builder.
- Product-page upsell and cross-sell are recommendation links; they do not force-add products to cart.
- Conditional offers apply the configured percentage discount to the configured trigger product when cart subtotal reaches the threshold.
- Offer analytics count accepted offer line items and their recorded line-item revenue, not incremental profit or causal uplift.
- Checkout bump uses classic WooCommerce checkout hooks. Compatibility with Elementor/PRO Elements checkout and WooCommerce Checkout Block must be validated on staging.
- Live tests for taxes, coupons, variable products, stock races, subscriptions, and concurrent sessions have not been performed.
