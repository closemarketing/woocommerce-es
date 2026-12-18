# Invoice payment

A WooCommerce payment gateway (`conecom_invoice`) that lets customers pay by invoice with payment terms. The order is created with a configurable status and the payment terms are sent to the connected ERP, which issues the invoice.

## Settings

Connect Ecommerce → Settings → **Invoice payment** (option `connect_ecommerce_invoice_payment`). "Manage" in WooCommerce → Payments redirects here.

| Key | Meaning |
|-----|---------|
| `enabled` | Master switch for the gateway. |
| `title`, `description`, `instructions` | Checkout and email texts. Placeholders: `{days}`, `{due_date}`. |
| `order_status` | `on-hold` (default), `pending` or `processing`. |
| `allow_all` | Global level: allow invoice payment on every product that inherits. |
| `default_days` | Days used when a level allows it but leaves days empty. |
| `roles` | Roles that may use it. Empty = every logged-in role. `guest` = customers without an account (never allowed unless checked). |

## Product and category levels

Meta keys on products (post meta) and product categories (term meta):

- `_conecom_invoice_mode`: `allow` or `deny`. Missing = inherit.
- `_conecom_invoice_days`: positive integer. Missing = inherit.

Resolution per product (`INVOICE_PAYMENT::get_product_rule()`): product › categories › global; the first level that is not "inherit" decides. Variations use their parent. Among categories, any `allow` wins and the highest days on them apply. Empty days fall back to the categories' days, then to `default_days`.

## Checkout

The gateway is available when it is enabled, the user's role is allowed and **at least one** cart item allows invoice payment. The payment days are the highest among the allowed items. Works with the classic checkout and the Checkout block.

## Order

On checkout the order gets:

- `_invoice_payment_due_days`: payment days.
- `_invoice_payment_due_date`: due date (Unix timestamp), order date + days.

The days can be edited in the order screen (General column); saving recalculates the due date.

## Connectors

`ORDER::generate_order_data()` adds `paymentDays` and `dueDate` (timestamp) to the order data of invoice orders. Each connector maps them to its own due date field. The full order data can be changed with the `conecom_order_data` filter:

```php
add_filter( 'conecom_order_data', function ( $order_data, $order, $settings ) {
	return $order_data;
}, 10, 3 );
```
