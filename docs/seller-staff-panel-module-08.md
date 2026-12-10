# Module 08 — Seller & Staff Panel

## Included workflows
- Dedicated WordPress roles: Manager, Order Manager, Support Staff, Packing Staff and Accountant.
- Capability-gated staff panel tabs.
- Staff account creation with unique username/email and minimum 12-character password.
- Staff directory and last-login timestamp, restricted to staff managers.
- WooCommerce order assignment to eligible staff.
- Packing queue with independent packing states (pending, picking, packed, dispatched); this does not change WooCommerce payment/order status.
- Customer support ticket creation and status workflow.
- Staff login, role, order and packing activity history.
- Frontend shortcodes: `[mnbs_staff_login]` and `[mnbs_staff_panel]`.

## Permission model
- `mnbs_manage_staff`: staff directory and activity history.
- `mnbs_manage_orders`: order assignment.
- `mnbs_pack_dispatch`: packing queue and updates; non-managers can update only orders assigned to their user ID.
- `mnbs_customer_support`: support ticket workflow.
- `mnbs_view_sales`: recent sales snapshot.
- `mnbs_access_panel`: access to the staff panel shell.

## Limitations / verification
- The sales tab is a recent 100-order snapshot, not a full accounting report. Refunds, fees, taxes and overhead are not reconciled here.
- Support tickets are internal records; customer-facing ticket portal, email notifications and threaded replies are not included.
- Staff login uses the site's WordPress authentication; this module does not implement a separate password system.
- Frontend staff panel currently displays assigned-order summaries; administrative actions remain in the protected WordPress admin panel.
- Requires WordPress role/capability support and WooCommerce for order/packing functions.
- PHP syntax and ZIP integrity can be checked locally; full role/capability, HPOS, theme, shortcode and WooCommerce behavior must be verified on a staging WordPress site.
