# Invoice payment

Payment gateway (`conecom_invoice`) that lets customers pay by invoice within N days. The ERP issues the invoice, unpaid and with its due date. Disabled by default.

## Settings

Connect Ecommerce > Settings > Invoice payment (option `connect_ecommerce_invoice_payment`): texts, order status, global level, default days, start date of the payment days (`due_from`: `invoice` or `order`) and user roles. With no roles selected, every logged-in user can use it. Guests need the `guest` role checked.

## Rules

Products and product categories store `_conecom_invoice_mode` (`allow` or `deny`, missing = inherit) and `_conecom_invoice_days` (missing = inherit).

- **Product:** product, then categories, then global. The first level that is not "inherit" decides. Variations use their parent.
- **Several categories:** any "allow" wins, with the highest days. Parent categories are not checked.
- **Cart:** the gateway shows when at least one product allows it. The highest days among the allowed products apply to the whole order.

## Order

- `_conecom_invoice_payment_days`: payment days of the order.
- `_conecom_invoice_payment_due_from`: `invoice` or `order`, copied from the settings when the order is placed, so changing the setting does not affect existing orders.
- Due date = invoice date (default) or order date + days. The invoice date is the one sent to the ERP: the day the order was completed (or placed, if the document is created before completing it), or the current day with "Send to ERP".
- The invoice date is saved when the document is created, in `_{order_meta_prefix}_invoice_date` (`Y-m-d`, store timezone). Later updates count from it. A date changed in the ERP is not read back.
- When counting from the invoice date, the due date is unknown until the invoice exists, so `{due_date}` in the texts is replaced with "N days from invoice date".
- If the ERP document already exists, use "Update to ERP" after changing the days while it is a draft. Holded API v2 rejects any due date change once the invoice is approved, so with the "Approve and send" phase the days must be changed before sending the order.

## ERP sync

The gateway does not change when orders are synced: that depends on the connector's order status setting. "On hold" orders are not sent automatically in any mode; they are sent when completed or with "Send to ERP".

`ORDER::generate_order_data()` changes for these orders only:

- `paymentDays` (int) and `dueDate` (timestamp, at noon in the store timezone) are added. Each connector maps them to its own fields.
- `is_paid` is always `false` and `treasuryId` is removed. WooCommerce treats completed orders as paid, so connectors would otherwise register a payment.
