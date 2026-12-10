# Module 08 — Seller & Staff Panel (v2.9.1)

## Included
- Individual WordPress staff accounts and role-based capabilities.
- Manager, Order Manager, Support Staff, Packing Staff and Accountant roles.
- Staff directory, order assignment, staff activity and login history.
- Assigned-order view in the `[mnbs_staff_panel]` front-end shortcode.
- Packing workflow states: Pending, Picking, Packed and Dispatched. These are stored as order metadata and do not change WooCommerce payment/order status.
- Customer support ticket creation and status workflow: Open, In Progress, Resolved and Closed, with Normal/High/Urgent priority.
- Nonce and capability checks on staff, ticket and packing actions.

## Setup
1. Back up the site and install/update the plugin.
2. Ensure WooCommerce is active.
3. Create staff accounts under MN Business Suite → Seller & Staff Panel → Staff & Roles.
4. Assign only the minimum required role.
5. Use Order Assignment to assign orders. Packing staff see only orders assigned to their account in the packing queue.
6. Use Customer Support to create and update internal support tickets.
7. Optional front-end staff page: add `[mnbs_staff_login]` and `[mnbs_staff_panel]` to appropriate private pages. Restrict page visibility and test role access.

## Boundaries / limitations
- This is a WordPress-admin-based workflow, not a separate authentication system.
- Support tickets are internal records; no public customer ticket portal, email/SMS notification, threaded replies or SLA automation is included.
- Packing states are operational metadata; Dispatched does not create a courier consignment or update WooCommerce order status.
- Sales report is a gross order summary, not a full accounting ledger. Refunds, fees, taxes and cost of goods are not reconciled here.
- Login history stores successful WordPress login events. Failed-login audit and session/device management are not included.
- Test on staging before production. Real-site role, WooCommerce HPOS and theme/plugin compatibility must be verified.
