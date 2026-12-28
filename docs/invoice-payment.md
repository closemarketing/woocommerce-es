# Invoice payment

Payment gateway (`conecom_invoice`) that lets customers pay by invoice within N days. The ERP issues the invoice, unpaid and with its due date. Disabled by default.

## Settings

Connect Ecommerce > Settings > Invoice payment (option `connect_ecommerce_invoice_payment`): texts, order status, global level, default days and user roles. With no roles selected, every logged-in user can use it. Guests need the `guest` role checked.

## Rules

Products and product categories store `_conecom_invoice_mode` (`allow` or `deny`, missing = inherit) and `_conecom_invoice_days` (missing = inherit).

- **Product:** product, then categories, then global. The first level that is not "inherit" decides. Variations use their parent.
- **Several categories:** any "allow" wins, with the highest days. Parent categories are not checked.
- **Cart:** the gateway shows when at least one product allows it. The highest days among the allowed products apply to the whole order.

## Order

- `_conecom_invoice_payment_days` and `_conecom_invoice_payment_due_date` (`Y-m-d`, store timezone).
- Due date = order date + days. It is recalculated when the order is saved in the admin.
- If the ERP document already exists, use "Update to ERP" after changing the days while it is a draft. Holded API v2 rejects any due date change once the invoice is approved, so with the "Approve and send" phase the days must be changed before sending the order.

## ERP sync

The gateway does not change when orders are synced: that depends on the connector's order status setting. "On hold" orders are not sent automatically in any mode; they are sent when completed or with "Send to ERP".

`ORDER::generate_order_data()` changes for these orders only:

- `paymentDays` (int) and `dueDate` (timestamp, at noon in the store timezone) are added. Each connector maps them to its own fields.
- `is_paid` is always `false` and `treasuryId` is removed. WooCommerce treats completed orders as paid, so connectors would otherwise register a payment.
