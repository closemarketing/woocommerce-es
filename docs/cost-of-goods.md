# Cost of Goods support

The product sync saves the cost price sent by the ERP in the fields of the
[Cost of Goods for WooCommerce](https://close.technology/likes/cost-of-goods/) plugin,
so its profit reports use the ERP cost without entering it by hand.

## When it runs

The cost is saved only when **both** conditions are true:

1. The Cost of Goods plugin is active (`WC_COG` class or `wc_cog()` function loaded).
2. The ERP item has a `cost` value that is numeric and greater than zero.

Otherwise nothing changes: no meta is written and any cost already saved in
WooCommerce (manually or by a previous sync) is kept. An empty, `null` or `0`
cost from the ERP never overwrites an existing cost.

## Fields written

| Product type | Meta | Value |
|--------------|------|-------|
| Simple / pack | `_wc_cog_cost` | Item `cost`. |
| Variation | `_wc_cog_cost` | Variant `cost`, or the parent item `cost` when the variant has none. |
| Variation | `_wc_cog_default_cost` | `no` (own cost, not inherited from the parent default cost). |
| Variable (parent) | `_wc_cog_cost`, `_wc_cog_min_variation_cost`, `_wc_cog_max_variation_cost` | Min/max of the published variations' costs, recalculated after the sync when at least one variation cost was saved. |

When the Cost of Goods plugin syncs its values with the WooCommerce core Cost of
Goods field, that sync is triggered by the plugin itself when these meta are saved.

## Connector contract

Connectors only need to return the cost in the universal product item
(see `docs/webhooks.md`):

```php
array(
	'sku'      => 'ABC',
	'price'    => 20,
	'cost'     => 12.5,
	'variants' => array(
		array( 'sku' => 'ABC-RED', 'price' => 20, 'cost' => 11 ),
	),
)
```

Holded and FactuSol already send `cost`.

## Hooks

- `conecom_cost_of_goods_active` (bool): override the plugin detection.
- `conecom_product_cost` (mixed `$cost`, array `$item`): change the cost before it
  is saved, e.g. map it from `purchasePrice`. Return `null` to skip the item.

```php
add_filter(
	'conecom_product_cost',
	function ( $cost, $item ) {
		return ! empty( $item['purchasePrice'] ) ? $item['purchasePrice'] : $cost;
	},
	10,
	2
);
```

## Tests

`tests/WooCommerce/CostOfGoodsSyncTest.php` (`composer test -- --filter=CostOfGoodsSyncTest`).
