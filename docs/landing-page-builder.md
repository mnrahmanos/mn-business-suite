# Module 07 — Landing Page Builder (v2.8.0)

Create WooCommerce product landing pages without installing a separate page builder.

## Admin
- MN Business Suite → Landing Pages → Add New.
- Select a published simple WooCommerce product.
- Choose Clean Product, Premium Offer, or Minimal template.
- Set headline, subheadline, offer banner, CTA label/color, optional countdown, font, gallery attachment IDs, FAQ lines (`question | answer`), and review highlights.
- Publish to make the landing page public. Duplicate from the landing page list; copies are created as drafts.
- Landing Analytics reports page views, CTA clicks, and orders that retain the landing reference through checkout.

## Frontend
- Responsive product page with product image, optional gallery, price, short description, quantity and WooCommerce checkout form.
- Uses the WooCommerce product and checkout flow; only simple products are selectable in this first builder release.
- Product reviews are rendered from approved WooCommerce review comments. Review highlights are manually editable.
- Countdown is display-only; it does not change product price, stock, or checkout eligibility.
- Optional shortcode: `[mnbs_landing_page id="123"]` for a published landing page.

## Analytics and limitations
- First-party view, CTA click, and order conversion counters are stored in `wp_mnbs_landing_stats` (with the site's actual table prefix).
- Conversion is counted when an order created from the landing page reaches Processing or Completed; pending/failed orders are not counted.
- This is not a full attribution or revenue report. Consent management, A/B testing, drag-and-drop sections, variable-product variation selection, and per-section analytics are not included in v2.8.0.
- Bengali font choices use local CSS font-family names and fall back to sans-serif; actual font availability depends on the active theme/system. No remote font is downloaded.

## v2.8.1 Visual Section Builder
The editor includes a sortable section list. Administrators can drag to reorder, add/remove sections, enable or disable them, and edit headings/content. Supported blocks: Text/Story, Benefits, Image (enter a WordPress Media Library attachment ID), Testimonials (text content), and CTA. This is a lightweight sortable block editor, not a full freeform canvas editor.
