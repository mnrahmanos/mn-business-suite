# Module 07 — Landing Page Builder Audit (v3.6.7)

## Existing capabilities retained
- Public `mnbs_landing` custom post type and shortcode `[mnbs_landing_page id="123"]`.
- WooCommerce simple-product selection, templates, headline/subheadline, offer, CTA, countdown, font, gallery, FAQ and review highlights.
- Drag-sortable visual sections: text/story, benefits, image, testimonials and CTA.
- Duplicate as draft, first-party view/click/purchase event logging, and Landing Analytics submenu.
- WooCommerce order attribution via `_mnbs_landing_id`.

## v3.6.7 changes
- Product selection is validated as a published simple product when metadata is saved.
- Product rendering checks WooCommerce availability, product publication, purchasability and stock before displaying the order form.
- Quantity input respects WooCommerce maximum purchase quantity when available.
- CTA section links carry the landing-page reference for order attribution.
- Testimonials render as quoted blocks rather than generic paragraph text.
- Landing metadata sanitization is stricter; gallery is limited to 12 attachment IDs and custom sections to 30.
- Admin product column and public rendering fail gracefully if WooCommerce is inactive.

## Known limitations
- Builder currently supports simple WooCommerce products only; variable products and variation selectors are not included.
- This is a lightweight landing-page builder, not a full drag-and-drop visual page builder like Elementor.
- Countdown uses the configured site date/time and client-side display; it is not an inventory or offer enforcement mechanism.
- Analytics are first-party view/click/purchase event counts and do not replace ad-platform attribution.
- Live testing requires an installed WordPress + WooCommerce site and representative published products.

## Safety
No existing orders, stock quantities, or financial records are modified by this module update. Purchase attribution writes landing metadata/event records only.
