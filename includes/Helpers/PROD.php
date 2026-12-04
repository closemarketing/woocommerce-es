<?php
/**
 * Sync Products
 *
 * @package    WordPress
 * @author     David Perez <david@close.technology>
 * @copyright  2023 Closemarketing
 * @version    1.0
 */

namespace CLOSE\ConnectEcommerce\Helpers;

defined( 'ABSPATH' ) || exit;

use CLOSE\ConnectEcommerce\Helpers\TAX;
use CLOSE\ConnectEcommerce\Helpers\AI;

/**
 * Sync Products.
 *
 * @since 1.0.0
 */
class PROD {
	/**
	 * Syncronizes the product from item api to WooCommerce
	 *
	 * @param array  $settings Settings of the plugin.
	 * @param array  $item Item from API.
	 * @param object $api_erp API Object.
	 * @param bool   $generate_ai Force AI.
	 * @param int    $post_id Post ID when it comes forced.
	 * @return array
	 */
	public static function sync_product_item( $settings, $item, $api_erp, $generate_ai = false, $post_id = 0 ) {
		// Every import path (webhook, manual, cron, CLI) goes through here: serialize the same
		// product, so overlapping imports cannot both miss the lookup and create duplicates.
		// A known product also locks its current SKU, so a SKU change still meets the imports
		// and deletions that carry the old one.
		$lock_keys = array_unique(
			array_filter(
				array(
					self::get_sync_lock_key( $item, $api_erp ),
					$post_id ? self::get_product_lock_key( $post_id ) : '',
				)
			)
		);
		sort( $lock_keys, SORT_STRING );

		return self::with_locks(
			$lock_keys,
			function () use ( $settings, $item, $api_erp, $generate_ai, $post_id ) {
				return self::sync_product_item_unlocked( $settings, $item, $api_erp, $generate_ai, $post_id );
			}
		);
	}

	/**
	 * Runs a callback holding several product locks, taken in a fixed (sorted) order.
	 *
	 * @param array    $keys     Lock keys, sorted.
	 * @param callable $callback Callback returning a result array.
	 * @return array
	 */
	private static function with_locks( $keys, $callback ) {
		if ( empty( $keys ) ) {
			return $callback();
		}
		$key = array_shift( $keys );

		return WEBHOOK::with_lock(
			$key,
			function () use ( $keys, $callback ) {
				return self::with_locks( $keys, $callback );
			}
		);
	}

	/**
	 * Lock key of the product a sync writes.
	 *
	 * The lookup is by SKU, which is unique across WooCommerce, so the SKU (or the first
	 * variant SKU) identifies the product for every connector. Remote IDs are only used
	 * without any SKU, scoped to the connector class because they repeat across ERPs.
	 *
	 * @param array  $item    Item from API.
	 * @param object $api_erp API Object.
	 * @return string Lock key, empty when the item cannot be identified.
	 */
	private static function get_sync_lock_key( $item, $api_erp ) {
		$sku = $item['sku'] ?? '';
		if ( ( ! is_scalar( $sku ) || '' === (string) $sku ) && ! empty( $item['variants'] ) && is_array( $item['variants'] ) ) {
			$sku = self::get_lowest_sku( array_column( array_filter( $item['variants'], 'is_array' ), 'sku' ) );
		}
		if ( is_scalar( $sku ) && '' !== (string) $sku ) {
			return 'product|sku|' . self::normalize_lock_sku( $sku );
		}

		$id = $item['id'] ?? '';
		if ( is_scalar( $id ) && '' !== (string) $id ) {
			return 'product|id|' . ( is_object( $api_erp ) ? get_class( $api_erp ) : '' ) . '|' . $id;
		}

		return '';
	}

	/**
	 * Lock key of an existing WooCommerce product, matching the key its imports take.
	 *
	 * @param int $post_id WooCommerce product ID.
	 * @return string Lock key, empty when the product has no SKU at all.
	 */
	public static function get_product_lock_key( $post_id ) {
		$sku = (string) get_post_meta( (int) $post_id, '_sku', true );
		if ( '' === $sku ) {
			$variations = get_children(
				array(
					'post_parent' => (int) $post_id,
					'post_type'   => 'product_variation',
					'post_status' => 'any',
					'fields'      => 'ids',
				)
			);
			$skus       = array();
			foreach ( $variations as $variation_id ) {
				$skus[] = get_post_meta( (int) $variation_id, '_sku', true );
			}
			$sku = self::get_lowest_sku( $skus );
		}

		return '' === $sku ? '' : 'product|sku|' . self::normalize_lock_sku( $sku );
	}

	/**
	 * SKU as the database compares it (case-insensitive collation), so ABC and abc share a lock.
	 *
	 * @param string $sku SKU.
	 * @return string
	 */
	private static function normalize_lock_sku( $sku ) {
		$sku = trim( (string) $sku );

		return function_exists( 'mb_strtolower' ) ? mb_strtolower( $sku, 'UTF-8' ) : strtolower( $sku );
	}

	/**
	 * Lowest non-empty SKU: an identity of a variable product that does not depend on variant order.
	 *
	 * @param array $skus SKUs.
	 * @return string
	 */
	private static function get_lowest_sku( $skus ) {
		$skus = array_filter(
			array_map(
				function ( $sku ) {
					return is_scalar( $sku ) ? (string) $sku : '';
				},
				(array) $skus
			),
			'strlen'
		);
		if ( empty( $skus ) ) {
			return '';
		}
		sort( $skus, SORT_STRING );

		return reset( $skus );
	}

	/**
	 * Syncronizes the product without taking the product lock.
	 *
	 * @param array  $settings Settings of the plugin.
	 * @param array  $item Item from API.
	 * @param object $api_erp API Object.
	 * @param bool   $generate_ai Force AI.
	 * @param int    $post_id Post ID when it comes forced.
	 * @return array
	 */
	private static function sync_product_item_unlocked( $settings, $item, $api_erp, $generate_ai = false, $post_id = 0 ) {
		// Prevent errors.
		if ( empty( $item['kind'] ) ) {
			$item['kind'] = 'simple';
		}

		if ( empty( $item['name'] ) ) {
			$item['name'] = __( 'Product without name', 'woocommerce-es' );
		}

		if ( empty( $item['sku'] ) && empty( $item['variants'] ) ) { // Only for simple products.
			return array(
				'status'  => 'error',
				'post_id' => 0,
				'message' => __( 'SKU not finded in product. Product not imported: ', 'woocommerce-es' ) . $item['name'] . '(' . $item['kind'] . ')</br>',
			);
		}
		$item_sku = ! empty( $item['sku'] ) ? $item['sku'] : '';

		if ( empty( $item['variants'] ) && ( 'variants' === $item['kind'] || 'variable' === $item['kind'] ) ) {
			return array(
				'status'  => 'error',
				'post_id' => 0,
				'message' => __( 'Product variable without variants', 'woocommerce-es' ),
			);
		}

		$status         = 'ok';
		$message        = '';
		$is_filtered    = self::filter_product( $settings, $item );
		$is_new_product = $post_id ? false : true;

		if ( empty( $post_id ) ) {
			$post_id        = self::find_product( $item_sku );
			$is_new_product = empty( $post_id ) ? true : false;
		}

		$plugin_pack_active = in_array( 'woo-product-bundle/wpc-product-bundles.php', apply_filters( 'active_plugins', get_option( 'active_plugins' ) ) ) ? true : false;

		// Translations.
		$msg_product_created = __( 'Product created: ', 'woocommerce-es' );
		$msg_product_synced  = __( 'Product synced: ', 'woocommerce-es' );

		if ( ! $is_filtered && $item_sku && 'simple' === $item['kind'] && ! $post_id ) {
			// The SKU may belong to an existing WooCommerce variation: do not create a duplicate simple product.
			$variation_id = self::find_product( $item_sku, 'product_variation' );
			if ( $variation_id ) {
				$variation_parent = wp_get_post_parent_id( $variation_id );
				if ( ! $variation_parent || 'product' !== get_post_type( $variation_parent ) ) {
					// Remove orphaned variation, as find_parent_product() does, so the simple product can be created.
					wp_delete_post( $variation_id, true );
					$variation_id = 0;
				}
			}
			if ( $variation_id ) {
				return array(
					'status'  => 'ok',
					'post_id' => $variation_id,
					'prod_id' => ! empty( $item['id'] ) ? sanitize_text_field( $item['id'] ) : '',
					'message' => sprintf(
						/* translators: 1: product name, 2: SKU, 3: variation ID. */
						__( 'Product skipped: %1$s. SKU %2$s already exists as a WooCommerce variation (#%3$d).', 'woocommerce-es' ),
						$item['name'],
						$item_sku,
						$variation_id
					) . '<br/>',
				);
			}
		}

		if ( ! $is_filtered && $item_sku && 'simple' === $item['kind'] ) {
			$result_post = self::sync_product_simple( $settings, $item, $api_erp, false, $post_id );
			$post_id     = $result_post['post_id'] ?? 0;
			$message    .= $result_post['message'] ?? '';
		} elseif ( ! $is_filtered && ( 'variants' === $item['kind'] || 'variable' === $item['kind'] ) ) {
			// Variable product.
			// Check if any variants exists.
			$any_variant_sku = true;
			if ( ! $post_id ) {
				$post_id = 0;
				// Activar para buscar un archivo.
				$any_variant_sku = false;

				foreach ( $item['variants'] as $variant ) {
					if ( empty( $variant['sku'] ) ) {
						break;
					} else {
						$any_variant_sku = true;
					}
					$post_id = self::find_parent_product( $variant['sku'] );
					if ( $post_id ) {
						// Do not iterate if it's find it.
						break;
					}
				}
			}

			// Fix Parent product without SKU.
			if ( $post_id ) {
				$parent_product = wc_get_product( $post_id );
				if ( $parent_product && ! $parent_product->get_sku() && $item_sku ) {
					try {
						$parent_product->set_sku( $item_sku );
						$parent_product->save();
					} catch ( \Exception $e ) {
						// Error.
						return array(
							'status'  => 'error',
							'post_id' => $post_id,
							'message' => __( 'Error setting SKU to parent product: ', 'woocommerce-es' ) . $e->getMessage(),
						);
					}
				}
				unset( $parent_product );
			}

			if ( false === $any_variant_sku ) {
				$message .= __( 'Product not imported becouse any variant has got SKU: ', 'woocommerce-es' ) . $item['name'] . '(' . $item['kind'] . ') <br/>';
			} else {
				// Update meta for product.
				$result_prod = self::sync_product( $settings, $item, $api_erp, $post_id, 'variable', null );
				$post_id     = $result_prod['prod_id'] ?? 0;
				$message    .= 0 === $post_id || false === $post_id ? $msg_product_created : $msg_product_synced;
				$message    .= $item['name'] . '. SKU: ' . $item_sku . '(' . $item['kind'] . ') ' . $result_prod['message'] ?? '';
			}
		} elseif ( ! $is_filtered && 'pack' === $item['kind'] && $plugin_pack_active ) {
			$post_id = ! empty( $post_id ) ? $post_id : self::find_product( $item_sku );

			if ( ! $post_id ) {
				$post_id = self::create_product_post( $settings, $item );
				wp_set_object_terms( $post_id, 'woosb', 'product_type' );
			}
			if ( $post_id && $item_sku && 'pack' === $item['kind'] ) {
				// Create subproducts before.
				$pack_items      = '';
				$pack_items_sum  = 0;
				if ( isset( $item['packItems'] ) && ! empty( $item['packItems'] ) ) {
					foreach ( $item['packItems'] as $pack_item ) {
						$item_simple = $api_erp->get_products( $pack_item['pid'] );
						// Components are products of their own: take their lock like any other import.
						$result_pack_item = self::with_locks(
							array_filter( array( is_array( $item_simple ) ? self::get_sync_lock_key( $item_simple, $api_erp ) : '' ) ),
							function () use ( $settings, $item_simple, $api_erp ) {
								return self::sync_product_simple( $settings, $item_simple, $api_erp, true );
							}
						);
						// A component being imported elsewhere: never save the pack without it.
						if ( isset( $result_pack_item['code'] ) && 409 === (int) $result_pack_item['code'] ) {
							return array(
								'status'  => 'error',
								'code'    => 409,
								'post_id' => (int) $post_id,
								'message' => $result_pack_item['message'] ?? '',
							);
						}
						$product_pack_id = $result_pack_item['post_id'] ?? 0;
						$pack_items     .= $product_pack_id . '/' . $pack_item['u'] . ',';
						$message        .= ' x ' . $pack_item['u'];

						$item_pack_product = $product_pack_id ? wc_get_product( $product_pack_id ) : null;
						if ( $item_pack_product ) {
							$pack_items_sum += (float) $item_pack_product->get_regular_price() * (float) $pack_item['u'];
						}
					}
					$message   .= ' ';
					$pack_items = substr( $pack_items, 0, -1 );
				}

				// WPC Product Bundles only auto-calculates its displayed price when the
				// underlying `_price` postmeta is non-zero (its own fixed-price guard
				// otherwise forces the shown price to 0). The ERP has no pack price
				// concept, so fall back to the sum of the bundled items when empty.
				if ( empty( $item['price'] ) ) {
					$item['price'] = $pack_items_sum;
				}

				// Update meta for product.
				$result_prod = self::sync_product( $settings, $item, $api_erp, $post_id, 'pack', $pack_items );
				$post_id     = $result_prod['prod_id'] ?? 0;
			} else {
				return array(
					'status'  => 'error',
					'post_id' => $post_id,
					'message' => __( 'There was an error while inserting new product!', 'woocommerce-es' ) . ' ' . $item['name'],
				);
			}
			$message .= $item['name'] . '. SKU: ' . $item_sku . ' (' . $item['kind'] . ')' . $result_prod['message'] ?? '';
		} elseif ( ! $is_filtered && 'pack' === $item['kind'] && ! $plugin_pack_active ) {
			$message .= '<span class="warning">' . __( 'Product needs Plugin to import: ', 'woocommerce-es' );
			$message .= '<a href="https://wordpress.org/plugins/woo-product-bundle/" target="_blank">WPC Product Bundles for WooCommerce</a> ';
			$message .= '(' . $item['kind'] . ') </span>';
		} elseif ( $is_filtered ) {
			// Product not synced without SKU.
			$message .= '<span class="warning">' . __( 'Product filtered to not import: ', 'woocommerce-es' ) . $item['name'] . '(' . $item['kind'] . ') </span>';
		} elseif ( '' === $item_sku && 'simple' === $item['kind'] ) {
			// Product not synced without SKU.
			return array(
				'status'  => 'error',
				'post_id' => (int) $post_id,
				'prod_id' => $item['id'] ? sanitize_text_field( $item['id'] ) : '',
				'message' => __( 'SKU not finded in Simple product. Product not imported: ', 'woocommerce-es' ) . $item['name'] . '(' . $item['kind'] . ')</br>',
			);
		} elseif ( 'simple' !== $item['kind'] ) {
			// Product not synced type not supported.
			return array(
				'status'  => 'error',
				'post_id' => (int) $post_id,
				'prod_id' => $item['id'] ? sanitize_text_field( $item['id'] ) : '',
				'message' => __( 'Product type not supported. Product not imported: ', 'woocommerce-es' ) . $item['name'] . '(' . $item['kind'] . ')',
			);
		}

		if ( ( 'all' === $generate_ai && $post_id ) || ( 'new' === $generate_ai && $is_new_product && $post_id ) ) {
			// Generate description with AI for product.
			$settings_ai = get_option( 'connect_ecommerce_ai' );
			if ( AI::has_wp_ai() ) {
				$result_ai = AI::generate_description( $settings_ai ? $settings_ai : array(), $item );
				if ( 'ok' === $result_ai['status'] ) {
					$message      = '';
					$product_info = array(
						'ID' => $post_id,
					);
					if ( ! empty( $result_ai['data']['title'] ) ) {
						$product_info['post_title'] = $result_ai['data']['title'];
					} else {
						$message .=  __( 'Title not generated. ', 'woocommerce-es' );
					}
					if ( ! empty( $result_ai['data']['body'] ) ) {
						$product_info['post_content'] = $result_ai['data']['body'];
					} else {
						$message .=  __( 'Post content not generated. ', 'woocommerce-es' );
					}
					if ( ! empty( $result_ai['data']['seo_description'] ) ) {
						$product_info['post_excerpt'] = $result_ai['data']['seo_description'];
					} else {
						$message .=  __( 'Post excerpt not generated. ', 'woocommerce-es' );
					}

					// Update product.
					wp_update_post(
						$product_info,
					);

					self::update_product_seo( $post_id, $result_ai['data'] );
					$message .= __( 'Generated AI: ', 'woocommerce-es' );
					$message .= $result_ai['message'] ?? '';
				} else {
					$message .= '<span class="error">' . __( 'Error AI: ', 'woocommerce-es' );
					$message .= $result_ai['message'] ?? '';
					$message .= '</span>';
				}
			}
		}

		$tags     = ! empty( $item['tags'] ) ? $item['tags'] : array();
		$tags     = array_filter( $tags );
		$tags     = array_map( 'sanitize_text_field', $tags );
		$message .= ! empty( $item['tags'] ) ? ' ' . __( 'Tags: ', 'woocommerce-es' ) . implode( ', ', $item['tags'] ) : '';
		return array(
			'status'  => $status,
			'post_id' => (int) $post_id,
			'prod_id' => $item['id'] ? sanitize_text_field( $item['id'] ) : '',
			'message' => $message,
		);
	}

	/**
	 * Update product meta with the object included in WooCommerce
	 *
	 * Coded inspired from: https://github.com/woocommerce/wc-smooth-generator/blob/master/includes/Generator/Product.php
	 *
	 * @param object $settings Product settings.
	 * @param object $item Item Object from ERP.
	 * @param object $api_erp API Object.
	 * @param string $product_id Product ID. If is null, is new product.
	 * @param string $type Type of the product.
	 * @param array  $pack_items Array of packs: post_id and qty.
	 *
	 * @return int $product_id Product ID.
	 */
	public static function sync_product( $settings, $item, $api_erp, $product_id = 0, $type = 'simple', $pack_items = null ) {
		$import_stock       = ! empty( $settings['stock'] ) ? $settings['stock'] : 'no';
		$stock_visibility   = ! empty( $settings['stock_visibility'] ) ? $settings['stock_visibility'] : 'hide';
		$is_virtual         = ! empty( $settings['virtual'] ) && 'yes' === $settings['virtual'] ? true : false;
		$allow_backorders   = ! empty( $settings['backorders'] ) ? $settings['backorders'] : 'yes';
		$rate_id            = ! empty( $settings['rates'] ) ? $settings['rates'] : 'default';
		$post_status        = ! empty( $settings['prodst'] ) ? $settings['prodst'] : 'draft';
		$is_new_product     = ( 0 === $product_id || false === $product_id ) ? true : false;
		$settings_mergevars = get_option( 'connect_ecommerce_prod_mergevars' );
		$message            = '';
		$product            = null;
		$cogs_variable      = false;
		$item_sku           = ! empty( $item['sku'] ) ? $item['sku'] : '';
		$tax_slug           = ! empty( $item['taxes'] ) ? ( is_array( $item['taxes'] ) ? reset( $item['taxes'] ) : $item['taxes'] ) : '';
		$tax_class          = TAXES::get_tax_class_by_erp_id( $tax_slug );
		$tax_class          = null === $tax_class ? '' : $tax_class;

		// Preserve subscription product types — ERP has no subscription concept.
		// Read the type directly from the taxonomy (not via wc_get_product, which may be cached),
		// then restore it with wp_set_object_terms after every save so WooCommerce internals
		// cannot overwrite it. Any ERP shape (simple or variable) preserves the subscription
		// type because the ERP may legitimately change shape while the subscription remains.
		$preserved_sub_type = null;
		if ( ! $is_new_product ) {
			$existing_terms = get_the_terms( $product_id, 'product_type' );
			$existing_type  = ( ! empty( $existing_terms ) && ! is_wp_error( $existing_terms ) )
				? sanitize_title( current( $existing_terms )->name )
				: '';
			if ( in_array( $existing_type, array( 'subscription', 'variable-subscription' ), true ) ) {
				$preserved_sub_type = $existing_type;
			}
			unset( $existing_terms, $existing_type );
		}

		// Start.
		try {
			if ( null !== $preserved_sub_type ) {
				// Load via wc_get_product so the correct WC class is used for the sync.
				$product = wc_get_product( $product_id ) ?: null;
			}
			if ( null === $product ) {
				if ( 'simple' === $type ) {
					$product = new \WC_Product( $product_id );
				} elseif ( 'variable' === $type ) {
					$product = new \WC_Product_Variable( $product_id );
				} elseif ( 'pack' === $type ) {
					$product = new \WC_Product( $product_id );
				}
			}
		} catch ( \Exception $e ) {
			return array(
				'status'  => 'error',
				'props'   => [],
				'message' => __( 'Error creating variable product: ', 'woocommerce-es' ) . $e->getMessage(),
			);
		}

		// Common and default properties.
		$product_props     = array(
			'stock_status'     => 'instock',
			'backorders'       => $allow_backorders,
			'length'           => isset( $item['lenght'] ) ? $item['lenght'] : '',
			'width'            => isset( $item['width'] ) ? $item['width'] : '',
			'height'           => isset( $item['height'] ) ? $item['height'] : '',
			'tax_class'        => $tax_class,
		);

		// Stock is managed on the variations, not the parent — WooCommerce itself
		// never sets _manage_stock on a variable product's parent. Force this on
		// every sync (not just at creation) so products that already had it
		// enabled before this fix get corrected on their next sync too.
		// Backorders set to "keep": do not touch existing products (new ones get the WooCommerce default).
		if ( 'keep' === $allow_backorders ) {
			unset( $product_props['backorders'] );
		}

		if ( 'variable' === $type ) {
			$product_props['manage_stock']   = false;
			$product_props['stock_quantity'] = null;
		}

		if ( 'variable' !== $type ) {
			$rate_price = self::get_rate_price( $item, $rate_id );
			// A pack's price defaults to WPC Product Bundles' own auto-calculation from
			// its items (woosb_disable_auto_price = 'off'); only override it here when the
			// ERP explicitly provides a non-zero pack price, otherwise leave it untouched
			// instead of forcing it to 0 and overwriting the plugin's computed price.
			if ( 'pack' !== $type || ! empty( $rate_price ) ) {
				$product_props['regular_price'] = $rate_price;
			}
		}

		$price_sale = self::get_sale_price( $item, $settings );
		if ( ! empty( $price_sale ) && 'variable' !== $type ) {
			$product_props['sale_price'] = $price_sale;
		}

		$product_props_new = array();
		if ( $is_new_product ) {
			$product_props_new = array(
				'menu_order'         => 0,
				'name'               => isset( $item['name'] ) ? $item['name'] : '',
				'featured'           => false,
				'catalog_visibility' => 'visible',
				'short_description'  => '',
				'description'        => isset( $item['desc'] ) ? $item['desc'] : '',
				'sale_price'         => '',
				'date_on_sale_from'  => '',
				'date_on_sale_to'    => '',
				'total_sales'        => '',
				'tax_status'         => 'taxable',
				'sold_individually'  => false,
				'weight'             => $is_virtual ? '' : ( $item['weight'] ?? '' ),
				'upsell_ids'         => '',
				'cross_sell_ids'     => '',
				'parent_id'          => 0,
				'reviews_allowed'    => true,
				'purchase_note'      => '',
				'virtual'            => $is_virtual,
				'downloadable'       => false,
				'shipping_class_id'  => 0,
				'image_id'           => '',
				'gallery_image_ids'  => '',
				'status'             => $post_status,
			);

			if ( 'variable' !== $type ) {
				$product_props_new['manage_stock']   = 'yes' === $import_stock ? true : false;
				$product_props_new['stock_quantity'] = null;
			}
		}

		if ( ! empty( $item['barcode'] ) ) {
			try {
				$product->set_global_unique_id( $item['barcode'] );
			} catch ( \Exception $e ) {
				// Error.
			}
		}

		$product_props        = array_merge( $product_props, $product_props_new );
		$product_props['sku'] = $item_sku;
		// Set properties and save.
		$product->set_props( $product_props );
		$product->save();

		$product_id = $product->get_id();
		$item_stock = ! empty( $item['stock'] ) ? $item['stock'] : 0;

		switch ( $type ) {
			case 'simple':
			case 'grouped':
				// Values for simple products.
				// Check if the product can be sold.
				if ( 'no' === $import_stock && $item['price'] > 0 ) {
					$product_props['stock_status'] = 'instock';

					if ( 'hide' === $stock_visibility ) {
						$product_props['catalog_visibility'] = 'visible';
						try {
							wp_remove_object_terms( $product_id, 'exclude-from-catalog', 'product_visibility' );
							wp_remove_object_terms( $product_id, 'exclude-from-search', 'product_visibility' );
						} catch ( \Exception $e ) {}
					}
				} elseif ( 'yes' === $import_stock && $item_stock > 0 ) {
					$product_props['manage_stock']   = true;
					$product_props['stock_quantity'] = $item_stock;
					$product_props['stock_status']   = 'instock';

					if ( 'hide' === $stock_visibility ) {
						$product_props['catalog_visibility'] = 'visible';
						// Only call taxonomy functions if taxonomy exists
						try {
							wp_remove_object_terms( $product_id, 'exclude-from-catalog', 'product_visibility' );
							wp_remove_object_terms( $product_id, 'exclude-from-search', 'product_visibility' );
						} catch ( \Exception $e ) {}
					}
				} elseif ( 'yes' === $import_stock && 0 === $item_stock ) {
					$product_props['manage_stock']   = true;
					$product_props['stock_quantity'] = 0;
					$product_props['stock_status']   = 'outofstock';

					if ( 'hide' === $stock_visibility ) {
						$product_props['catalog_visibility'] = 'hidden';
						// Only call taxonomy functions if taxonomy exists
						try {
							wp_set_object_terms( $product_id, array( 'exclude-from-catalog', 'exclude-from-search' ), 'product_visibility' );
						} catch ( \Exception $e ) {}
					}
				} else {
					$product_props['manage_stock']   = true;
					$product_props['stock_quantity'] = $item['stock'];
					$product_props['stock_status']   = 'outofstock';

					if ( 'hide' === $stock_visibility ) {
						$product_props['catalog_visibility'] = 'hidden';
						// Only call taxonomy functions if taxonomy exists
						try {
							wp_set_object_terms( $product_id, array( 'exclude-from-catalog', 'exclude-from-search' ), 'product_visibility' );
						} catch ( \Exception $e ) {}
					}
				}
				break;
			case 'variable':
				$result_var    = self::sync_product_variable( $settings, $product, $item, $is_new_product, $rate_id );
				$product_props = ! empty( $result_var['props'] ) ? $result_var['props'] : array();
				$message      .= ! empty( $result_var['message'] ) ? $result_var['message'] : '';
				$cogs_variable = ! empty( $result_var['cogs_updated'] );
				break;
			case 'pack':
				self::sync_product_pack( $product, $item, $pack_items );
				break;
		}

		// Set attributes.
		$attributes = ! empty( $item['attributes'] ) && is_array( $item['attributes'] ) ? $item['attributes'] : array();
		$categories_ids = TAX::assign_product_categories( $attributes, $settings, $settings_mergevars, $is_new_product );
		$category_newp  = isset( $settings['catnp'] ) ? $settings['catnp'] : 'yes';
		$has_empty_category_attribute = TAX::has_empty_category_attribute( $attributes, $settings );
		$should_sync_categories       = ! empty( $categories_ids ) || $has_empty_category_attribute;
		$should_update_categories     = ( 'yes' === $category_newp && $is_new_product ) || 'no' === $category_newp;
		if ( $should_sync_categories && ! empty( $settings['catattr'] ) && $should_update_categories ) {
			$synced_category_ids = TAX::sync_terms_taxonomy( $settings, 'product_cat', $categories_ids, $product_id );
			if ( ! is_wp_error( $synced_category_ids ) ) {
				$product_props['category_ids'] = $synced_category_ids;
			}
		}

		// Imports image.
		self::put_product_images( $settings, $item, $product_id, $api_erp );

		// Adds custom fields and custom cats.
		if ( ! empty( $settings_mergevars['prod_mergevars'] ) ) {
			$product_info = array();
			foreach ( $settings_mergevars['prod_mergevars'] as $source_key => $custom_field ) {
				$field_key  = explode( '|', $custom_field );
				$field_type = isset( $field_key[0] ) ? $field_key[0] : 'cf';
				$field_slug = isset( $field_key[1] ) ? $field_key[1] : $field_key;
				if ( isset( $item[ $custom_field ] ) && 'cf' === $field_type ) {
					$product->update_meta_data( $field_slug, $item[ $custom_field ] );
				} elseif ( isset( $item[ $source_key ] ) && 'cf' === $field_type ) {
					$product->update_meta_data( $field_slug, $item[ $source_key ] );
				} elseif ( isset( $item[ $custom_field ] ) && 'tax' === $field_type ) {
					TAX::set_terms_taxonomy( $settings, $field_slug, $item[ $custom_field ], $product_id );
				} elseif ( isset( $item[ $custom_field ] ) && 'prod' === $field_type ) {
					$product_value               = $item[ $custom_field ];
					$product_info[ $field_slug ] = mb_convert_encoding( $product_value, 'UTF-8', mb_detect_encoding( $product_value ) );
				}
			}

			if ( ! empty( $product_info ) ) {
				$product_info['ID'] = $product_id;
				wp_update_post(
					$product_info,
				);
			}
		}

		$custom_fields = self::get_item_custom_fields( $item );
		if ( ! empty( $custom_fields ) ) {
			foreach ( $custom_fields as $key => $value ) {
				$product->update_meta_data( $key, $value );
			}
		}

		// Equivalence weight.
		if ( ! empty( $settings['prod_weight_eq'] ) && ! empty( $item[ $settings['prod_weight_eq'] ] ) ) {
			$product->update_meta_data( 'conecom_prod_weight_eq', $item[ $settings['prod_weight_eq'] ] );
		}

		// Save ERP ID.
		$product->update_meta_data( 'connect_ecommerce_id', $item['id'] );

		// Save last updated date from API (timestamp) for import stats; fallback to current time.
		$updated_ts = null;
		if ( ! empty( $item['last_updated'] ) ) {
			$updated_ts = is_numeric( $item['last_updated'] ) ? (int) $item['last_updated'] : strtotime( $item['last_updated'] );
		}
		if ( empty( $updated_ts ) || $updated_ts <= 0 ) {
			// Unix (UTC) like the ERP timestamps it is compared with, never the site's local offset.
			$updated_ts = time();
		}
		$product->update_meta_data( 'conecom_updated', $updated_ts );

		// For simple subscription products, keep _subscription_price in sync.
		// Use sale price as the recurring amount when active (WC Subscriptions behaviour).
		if ( 'subscription' === $preserved_sub_type ) {
			$price_sale_sub     = self::get_sale_price( $item, $settings );
			$subscription_price = ! empty( $price_sale_sub ) ? $price_sale_sub : self::get_rate_price( $item, $rate_id );
			$product->update_meta_data( '_subscription_price', $subscription_price );
		}

		// Cost of Goods (only when the plugin is active and the ERP sends a cost).
		if ( 'variable' !== $type ) {
			self::set_cost_of_goods( $product, $item );
		}

		// Set properties and save.
		$product->set_props( $product_props );
		$product->save();

		TAX::assign_product_brands( $attributes, $settings, $product->get_id() );

		if ( 'pack' === $type ) {
			// Only call taxonomy functions if taxonomy exists
			if ( taxonomy_exists( 'product_type' ) ) {
				wp_set_object_terms( $product_id, 'woosb', 'product_type' );
			}
		}

		// Restore subscription type after all saves — WooCommerce may reset the taxonomy
		// term during save when the WC class does not match the registered subscription type.
		if ( null !== $preserved_sub_type && taxonomy_exists( 'product_type' ) ) {
			wp_set_object_terms( $product_id, $preserved_sub_type, 'product_type' );
		}

		if ( 'variable' === $type ) {
			// Recalculate the parent's price range and stock status from its
			// variations now that they're all saved. The parent itself never
			// manages its own stock (see above), so WooCommerce must derive
			// its stock status from the variations instead.
			\WC_Product_Variable::sync( $product_id );

			if ( $cogs_variable ) {
				self::update_variable_cost_of_goods( $product_id );
			}
		}

		return array(
			'status'  => 'ok',
			'message' => $message,
			'prod_id' => $product_id,
		);
	}

	/**
	 * Creates the simple product post from item
	 *
	 * @param object  $settings Product settings.
	 * @param array   $item Item from ERP.
	 * @param object  $api_erp API Object.
	 * @param boolean $from_pack Item is a pack.
	 * @param integer $post_id Post ID.
	 *
	 * @return array
	 */
	private static function sync_product_simple( $settings, $item, $api_erp, $from_pack = false, $post_id = 0 ) {
		$message = '';
		$post_id = empty( $post_id ) ? self::find_product( $item['sku'] ) : $post_id;

		// Update meta for product.
		$result_prod = self::sync_product( $settings, $item, $api_erp, $post_id, 'simple', null );
		$post_id     = $result_prod['prod_id'] ?? 0;

		// Add custom taxonomies.
		self::add_custom_taxonomies( $post_id, $item, $settings );

		if ( $from_pack ) {
			$message .= '<br/>';
			if ( ! $post_id ) {
				$message .= __( 'Subproduct created: ', 'woocommerce-es' );
			} else {
				$message .= __( 'Subproduct synced: ', 'woocommerce-es' );
			}
		} else {
			if ( ! $post_id ) {
				$message .= __( 'Product created: ', 'woocommerce-es' );
			} else {
				$message .= __( 'Product synced: ', 'woocommerce-es' );
			}
		}
		$message .= $item['name'] . '. SKU: ' . $item['sku'] . ' (' . $item['kind'] . ')' . $result_prod['message'] ?? '';

		return array(
			'post_id' => $post_id,
			'message' => $message,
		);
	}

	/**
	 * Syncs product variable
	 *
	 * @param object  $settings Product settings.
	 * @param object  $product Product WooCommerce.
	 * @param array   $item Item from API.
	 * @param boolean $is_new_product Is new product?.
	 * @param int     $rate_id Rate ID.
	 *
	 * @return array
	 */
	public static function sync_product_variable( $settings, $product, $item, $is_new_product, $rate_id ) {
		$attributes      = array();
		$attributes_prod = array();
		$parent_sku      = $product->get_sku();
		$product_id      = $product->get_id();
		$is_virtual      = ( isset( $settings['virtual'] ) && 'yes' === $settings['virtual'] ) ? true : false;
		$import_stock    = ! empty( $settings['stock'] ) ? $settings['stock'] : 'no';
		$message         = '';
		$cogs_updated    = false;

		// Snapshot of variation IDs that existed before this sync — unlike
		// $variations_item (consumed below as each variant is matched), this
		// stays intact so newly added variants can still find a sibling to
		// copy the subscription schedule from (see the variant loop below).
		$existing_variation_ids = array();
		if ( ! $is_new_product ) {
			foreach ( $product->get_children() as $child_id ) {
				// get an instance of the WC_Variation_product Object.
				$variation_children = wc_get_product( $child_id );
				if ( ! $variation_children || ! $variation_children->exists() ) {
					continue;
				}
				$variations_item[ $child_id ] = $variation_children->get_sku();
				$existing_variation_ids[]     = $child_id;
			}
		}

		// Add custom taxonomies.
		self::add_custom_taxonomies( $product_id, $item, $settings );

		// Remove variations without SKU blank.
		if ( ! empty( $variations_item ) ) {
			foreach ( $variations_item as $variation_id => $variation_sku ) {
				if ( $parent_sku == $variation_sku ) {
					wp_delete_post(
						$variation_id,
						false,
					);
				}
			}
		}
		$variations_atachment_ids = array();
		foreach ( $item['variants'] as $variant ) {
			$variation_id = 0; // default value.
			if ( ! $is_new_product && ! empty( $variations_item ) && is_array( $variations_item ) ) {
				// array_search() returns false (not 0) when the SKU isn't found among
				// existing variations — normalize back to 0 so "0 === $variation_id"
				// checks below correctly treat it as a new variation instead of silently
				// never matching (false !== 0 under strict comparison). Cast both sides
				// to string first: ERPs that serialize numeric SKUs as JSON numbers give
				// $variant['sku'] as an int, while get_sku() always returns a string.
				$variant_sku_str        = (string) $variant['sku'];
				$variations_item_lookup = array_map( 'strval', $variations_item );
				$found_variation_id     = array_search( $variant_sku_str, $variations_item_lookup, true );
				if ( false !== $found_variation_id ) {
					$variation_id = $found_variation_id;
					unset( $variations_item[ $variation_id ] );
				}
			}

			if ( ! isset( $variant['categoryFields'] ) ) {
				$message .= '<span class="error">' . __( 'Variation has no attributes: ', 'woocommerce-es' ) . $item['name'] . '. Variant SKU: ' . $variant['sku'] . '(' . $item['kind'] . ') </span>';
				continue;
			}
			// Get all Attributes for the product.
			foreach ( $variant['categoryFields'] as $category_fields ) {
				if ( ! empty( $category_fields['field'] ) ) {
					if ( ! isset( $attributes[ $category_fields['name'] ] ) || ! in_array( $category_fields['field'], $attributes[ $category_fields['name'] ], true ) ) {
						$attributes[ $category_fields['name'] ][] = $category_fields['field'];
					}
					$attribute_name = wc_sanitize_taxonomy_name( $category_fields['name'] );
					// Array for product.
					$attributes_prod[ 'attribute_pa_' . $attribute_name ] = wc_sanitize_taxonomy_name( $category_fields['field'] );
				}
			}
			// Make Variations.
			$variation_price = self::get_rate_price( $variant, $rate_id );
			$variation_props = array(
				'parent_id'     => $product_id,
				'attributes'    => $attributes_prod,
				'regular_price' => $variation_price,
				'tax_class'     => 'parent',
			);

			$price_sale = self::get_sale_price( $variant, $settings );
			if ( ! empty( $price_sale ) ) {
				$variation_props['sale_price'] = $price_sale;
			}
			if ( 0 === $variation_id ) {
				// New variation.
				$variation_props_new = array(
					'tax_status'   => 'taxable',
					'weight'       => '',
					'length'       => '',
					'width'        => '',
					'height'       => '',
					'virtual'      => $is_virtual,
					'downloadable' => false,
					'image_id'     => '',
				);
				$variation_props     = array_merge( $variation_props, $variation_props_new );
			}
			$variation = new \WC_Product_Variation( $variation_id );
			$variation->set_props( $variation_props );

			// For variable-subscription products, sync subscription price and schedule.
			if ( 'variable-subscription' === $product->get_type() ) {
				// Use sale price as the recurring amount when active (WC Subscriptions behaviour).
				$price_sale_var     = self::get_sale_price( $variant, $settings );
				$subscription_price = ! empty( $price_sale_var ) ? $price_sale_var : $variation_price;
				$variation->update_meta_data( '_subscription_price', $subscription_price );

				// Copy the subscription schedule onto new variants so they inherit the
				// merchant's billing cadence instead of WooCommerce defaults. WC Subscriptions
				// stores the schedule per-variation, not on the parent, so prefer an existing
				// sibling variation as the source and only fall back to the parent's own meta
				// (e.g. set directly on the product before any variations existed).
				if ( 0 === $variation_id ) {
					$schedule_keys = array(
						'_subscription_period',
						'_subscription_period_interval',
						'_subscription_length',
						'_subscription_trial_length',
						'_subscription_trial_period',
						'_subscription_sign_up_fee',
					);
					$schedule_source = ! empty( $existing_variation_ids ) ? reset( $existing_variation_ids ) : $product_id;
					foreach ( $schedule_keys as $meta_key ) {
						$schedule_value = get_post_meta( $schedule_source, $meta_key, true );
						if ( '' === $schedule_value ) {
							$schedule_value = get_post_meta( $product_id, $meta_key, true );
						}
						if ( '' !== $schedule_value ) {
							$variation->update_meta_data( $meta_key, $schedule_value );
						}
					}
				}
			}

			// Stock.
			if ( 'yes' === $import_stock && isset( $variant['stock'] ) ) {
				$item_stock   = (int) $variant['stock'];
				$stock_status = 0 === $item_stock ? 'outofstock' : 'instock';
				$variation->set_stock_quantity( $item_stock );
				$variation->set_manage_stock( true );
				$variation->set_stock_status( $stock_status );
			} else {
				$variation->set_manage_stock( false );
				$variation->set_stock_status( 'instock' );
			}
			// Check for a SKU collision with another product AND with another
			// variation (find_product() defaults to post_type='product', which
			// misses existing product_variation rows — set_sku() below would
			// then throw WooCommerce's duplicate-SKU exception and abort the
			// whole sync instead of skipping just this variant).
			$duplicate_product_id   = self::find_product( $variant['sku'] );
			$duplicate_variation_id = self::find_product( $variant['sku'], 'product_variation' );
			$variation_prevent_id   = ! empty( $duplicate_product_id ) ? $duplicate_product_id : $duplicate_variation_id;
			if ( ! empty( $variation_prevent_id ) && (int) $variation_prevent_id !== (int) $variation_id ) {
				$message .= sprintf(
					/* translators: %s: SKU */
					__( 'Duplicated SKU: %s (not imported) ', 'woocommerce-es' ),
					$variant['sku']
				);
				continue;
			}
			if ( empty( $variation->get_sku( 'edit' ) ) ) {
				// 'edit' context reads the variation's own raw value — get_sku()'s
				// default 'view' context falls back to the parent SKU when empty,
				// which would make this check always look non-empty.
				// Covers brand-new products and new variants added to an existing
				// product — both cases need the SKU set once, on creation.
				$variation->set_sku( $variant['sku'] );
			}

			if ( ! empty( $variant['barcode'] ) ) {
				// WooCommerce validates global_unique_id uniqueness store-wide, so if the ERP
				// renamed this variant's SKU on resync (new $variation_id, unmatched by SKU),
				// its own barcode is still held by the now-orphaned sibling variation of this
				// same parent — free it there first, but only when it's confirmed to be that
				// stale sibling (same parent, same ERP variant id when available), never an
				// unrelated product that merely happens to share the barcode.
				$barcode_holder_id = wc_get_product_id_by_global_unique_id( $variant['barcode'] );
				if ( $barcode_holder_id && (int) $barcode_holder_id !== (int) $variation_id ) {
					$barcode_holder   = wc_get_product( $barcode_holder_id );
					$is_stale_sibling = $barcode_holder
						&& $barcode_holder->is_type( 'variation' )
						&& (int) $barcode_holder->get_parent_id() === (int) $product_id
						&& (string) $barcode_holder->get_meta( '_connect_ecommerce_productid' ) === (string) $variant['id'];
					if ( $is_stale_sibling ) {
						$barcode_holder->set_global_unique_id( '' );
						$barcode_holder->save();
					}
				}
				try {
					$variation->set_global_unique_id( $variant['barcode'] );
				} catch ( \Exception $e ) {
					// Error.
				}
			}

			// Custom fields for variations.
			$custom_fields = self::get_item_custom_fields( $variant );
			if ( ! empty( $custom_fields ) ) {
				foreach ( $custom_fields as $key => $value ) {
					$variation->update_meta_data( $key, $value );
				}
			}
			// Cost of Goods: variant cost, falling back to the parent item cost.
			$variant_cost_item = isset( $variant['cost'] ) && '' !== $variant['cost'] && null !== $variant['cost'] ? $variant : $item;
			if ( self::set_cost_of_goods( $variation, $variant_cost_item ) ) {
				$cogs_updated = true;
			}

			$variation->update_meta_data( '_connect_ecommerce_productid', $variant['id'] );
			$variation->save();
			$variation_id = empty( $variation_id ) ? $variation->get_id() : $variation_id; // prevents new variation id.

			// Add image to variation.
			if ( ! empty( $variant['image'] ) ) {
				$variations_atachment_ids[] = self::attach_image_to_product( $variation_id, $variant['image'] );
			}
		}
		if ( ! empty( $variations_atachment_ids ) ) {
			$product->set_gallery_image_ids( $variations_atachment_ids );
		}
		$var_prop   = TAX::make_attributes( $attributes, true );
		$data_store = $product->get_data_store();
		$data_store->sort_all_product_variations( $product_id );

		// Check if WooCommerce Variations have more than API and unset.
		if ( ! $is_new_product && ! empty( $variations_item ) ) {
			foreach ( $variations_item as $variation_id => $variation_sku ) {
				wp_update_post(
					array(
						'ID'          => $variation_id,
						'post_status' => 'draft',
					)
				);
			}
		}
		$attributes      = array();
		$attributes_prod = array();
		$att_props       = array();

		if ( ! empty( $item['attributes'] ) ) {
			foreach ( $item['attributes'] as $attribute ) {
				if ( ! isset( $attributes[ $attribute['name'] ] ) || ! in_array( $attribute['value'], $attributes[ $attribute['name'] ], true ) ) {
					$attributes[ $attribute['name'] ][] = $attribute['value'];
				}

				$attribute_name = wc_sanitize_taxonomy_name( $attribute['name'] );
				$attributes_prod[ 'attribute_pa_' . $attribute_name ] = wc_sanitize_taxonomy_name( $attribute['value'] );

				$att_props = TAX::make_attributes( $attributes, false );
			}
		}
		if ( ! empty( $att_props ) ) {
			$product_props['attributes'] = array_merge( $var_prop, $att_props );
		} else {
			$product_props['attributes'] = $var_prop;
		}

		return array(
			'status'       => 'ok',
			'props'        => $product_props,
			'message'      => $message,
			'cogs_updated' => $cogs_updated,
		);
	}

	/**
	 * Syncs product pack with WooCommerce
	 *
	 * @param object $product Product WooCommerce.
	 * @param array  $item Item API.
	 * @param string $pack_items String with ids.
	 *
	 * @return void
	 */
	public static function sync_product_pack( $product, $item, $pack_items ) {
		$product_id = $product->get_id();

		$wosb_metas = array(
			'woosb_ids'                    => $pack_items,
			'woosb_disable_auto_price'     => 'off',
			'woosb_discount'               => 0,
			'woosb_discount_amount'        => '',
			'woosb_shipping_fee'           => 'whole',
			'woosb_optional_products'      => 'off',
			'woosb_manage_stock'           => 'off',
			'woosb_limit_each_min'         => '',
			'woosb_limit_each_max'         => '',
			'woosb_limit_each_min_default' => 'off',
			'woosb_limit_whole_min'        => '',
			'woosb_limit_whole_max'        => '',
			'woosb_custom_price'           => $item['price'],
		);
		foreach ( $wosb_metas as $key => $value ) {
			update_post_meta( $product_id, $key, $value );
		}
		update_post_meta( $product_id, '_connect_ecommerce_productid', $item['id'] );
	}

	/**
	 * Filters product to not import to web
	 *
	 * @param  array  $settings Settings of the plugin.
	 * @param  array  $item Item product to filter.
	 *
	 * @return boolean True to not get the product, false to get it.
	 */
	public static function filter_product( $settings, $item ) {
		// Filters by Merge vars.
		$settings_mergevars = get_option( 'connect_ecommerce_prod_mergevars' );
		if ( ! empty( $settings_mergevars['prod_mergevars'] ) ) {
			$key = array_search( 'prod|post_status', $settings_mergevars['prod_mergevars'] );
			if ( false !== $key ) {
				$publish_status = $item[ $key ] ?? '';
				if ( empty( $publish_status ) ) {
					return true;
				}
			}
		}

		// Filter by sku.
		$filter = isset( $settings['filter_sku'] ) ? $settings['filter_sku'] : '';
		if ( ! empty( $filter ) && ! empty( $item['sku'] ) && fnmatch( $filter, $item['sku'] ) ) {
			return false;
		} elseif ( ! empty( $filter ) && ! empty( $item['sku'] ) && ! fnmatch( $filter, $item['sku'] ) ) {
			return true;
		}

		// Filter by tags.
		if ( empty( $settings['filter'] ) ) {
			return false;
		}
		if ( empty( $item['tags'] ) ) {
			return false;
		}

		$tags_option = explode( ',', $settings['filter'] );
		$tags_option = array_map( 'trim', $tags_option );
		$tags_option = array_map( 'sanitize_text_field', $tags_option );

		$tags_prod   = array_map( 'trim', $item['tags'] );
		$tags_prod   = array_map( 'sanitize_text_field', $tags_prod );
		$tags_prod   = array_filter( $tags_prod );

		return empty( array_intersect( $tags_option, $tags_prod ) ) ? true : false;
	}

	/**
	 * Creates the post for the product from item
	 *
	 * @param array  $settings Settings of the plugin.
	 * @param [type] $item Item product from api.
	 * @return int
	 */
	public static function create_product_post( $settings, $item ) {
		$post_arg = array(
			'post_title'   => ( $item['name'] ) ? $item['name'] : '',
			'post_content' => ( $item['desc'] ) ? $item['desc'] : '',
			'post_status'  => ! empty( $settings['prodst'] ) ? $settings['prodst'] : 'draft',
			'post_type'    => 'product',
		);
		$post_id   = wp_insert_post( $post_arg );
		if ( $post_id ) {
			update_post_meta( $post_id, '_sku', $item['sku'] );
		}

		return $post_id;
	}

	/**
	 * Checks if product has custom fields.
	 *
	 * @param array $item Item from API.
	 * @return array
	 */
	public static function get_item_custom_fields( $item ) {
		$custom_fields = array();
		foreach ( $item as $key => $value ) {
			if ( 0 === strpos( $key, 'cf|' ) && ! empty( $value ) ) {
				$custom_key                   = str_replace( 'cf|', '', $key );
				$custom_key                   = sanitize_text_field( $custom_key );
				$custom_fields[ $custom_key ] = $value;
			}
		}
		return $custom_fields;
	}

	/**
	 * Gets WooCommerce product SKUs and last modified for import stats.
	 * Products and variations with a SKU are returned, keyed by SKU.
	 * Uses conecom_updated (timestamp) when set, else post_modified.
	 * The comparison is always by SKU, so products created outside the connector are counted too.
	 *
	 * @return array Associative array sku => [ 'post_id' => int, 'is_variation' => bool, 'last_modified' => 'Y-m-d H:i:s' (GMT) ].
	 */
	public static function get_woocommerce_product_data_for_import_stats() {
		global $wpdb;
		$meta_sku     = '_sku';
		$meta_updated = 'conecom_updated';
		// Products matched by SKU only (no connector link required), with conecom_updated or post_modified for comparison.
		$results = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT P.ID AS post_id, P.post_type AS post_type, P.post_modified_gmt AS post_modified,
				PM_sku.meta_value AS sku, PM_updated.meta_value AS conecom_updated
				FROM {$wpdb->posts} AS P
				INNER JOIN {$wpdb->postmeta} AS PM_sku ON PM_sku.post_id = P.ID AND PM_sku.meta_key = %s
				LEFT JOIN {$wpdb->postmeta} AS PM_updated ON PM_updated.post_id = P.ID AND PM_updated.meta_key = %s
				WHERE P.post_type IN ( 'product', 'product_variation' )
				AND P.post_status != 'trash'
				AND PM_sku.meta_value != ''",
				$meta_sku,
				$meta_updated
			),
			ARRAY_A
		);
		$data = array();
		if ( ! empty( $results ) ) {
			foreach ( $results as $row ) {
				$sku = $row['sku'];
				$ts  = ! empty( $row['conecom_updated'] ) && is_numeric( $row['conecom_updated'] )
					? (int) $row['conecom_updated']
					: null;
				$data[ $sku ] = array(
					'post_id'       => (int) $row['post_id'],
					'is_variation'  => 'product_variation' === $row['post_type'],
					'last_modified' => $ts ? gmdate( 'Y-m-d H:i:s', $ts ) : $row['post_modified'],
				);
			}
		}
		return $data;
	}

	/**
	 * Finds simple and variation item in WooCommerce.
	 *
	 * @param string $sku SKU of product.
	 * @return string $product_id Products id.
	 */
	public static function find_product( $sku, $post_type = 'product' ) {
		global $wpdb;
		$meta_key     = '_sku';
		$result_query = $wpdb->get_var( $wpdb->prepare( "SELECT P.ID FROM $wpdb->posts AS P LEFT JOIN $wpdb->postmeta AS PM ON PM.post_id = P.ID WHERE P.post_type = '$post_type' AND PM.meta_key='$meta_key' AND PM.meta_value=%s AND P.post_status != 'trash' LIMIT 1", $sku ) );

		return (int) $result_query;
	}

	/**
	 * Finds simple and variation item in WooCommerce.
	 *
	 * @param string $sku SKU of product.
	 * @return string $product_id Products id.
	 */
	public static function find_parent_product( $sku ) {
		$post_id_var = self::find_product( $sku, 'product_variation' );

		if ( $post_id_var ) {
			$post_parent = wp_get_post_parent_id( (int) $post_id_var );
			if ( $post_parent && 'product' === get_post_type( $post_parent ) ) {
				return $post_parent;
			} else {
				// Remove orphaned variation.
				wp_delete_post( $post_id_var, true );
			}
		}
		return false;
	}

	/**
	 * Gets image from API products
	 *
	 * @param array  $item Item of API to get information.
	 * @param int $product_id Id of product to get information.
	 * @param object $api_erp API Object.
	 *
	 * @return bool
	 */
	public static function put_product_images( $settings, $item, $product_id, $api_erp ) {
		if ( self::has_valid_thumbnail( $product_id ) ) {
			return false;
		}

		$images = array();
		if ( ! empty( $item['images'] ) ) {
			$images = $item['images'] ?? array();
		} else {
			if ( ! HELPER::connector_supports( $api_erp, 'get_image_product' ) ) {
				return false;
			}

			// Ask API for image.
			$result_api = $api_erp->get_image_product( $settings, $item['id'], $product_id );

			if ( isset( $result_api['errors'] ) ) {
				$message = isset( $result_api['errors'][0]['message'] ) ? $result_api['errors'][0]['message'] : __( 'There was an error while inserting new product!', 'woocommerce-es' );
				HELPER::save_log( 'sync_product_image', $result_api, $message );
				return false;
			}
			if ( isset( $result_api['upload']['url'] ) ) {
				$images[] = array(
					'url'          => $result_api['upload']['url'],
					'file'         => $result_api['upload']['file'] ?? '',
					'content_type' => $result_api['upload']['content_type'] ?? $result_api['content_type'] ?? '',
				);
			}
		}

		if ( empty( $images ) ) {
			return false;
		}

		$first_image = true;
		foreach ( $images as $image ) {
			self::attach_image_to_product( $product_id, $image, $first_image );
			$first_image = false;
		}

		return true;
	}

	/**
	 * Adds image to product
	 *
	 * @param int    $product_id Product ID.
	 * @param array|string  $image Image data.
	 * @param bool   $first_image If is the first image for thumbnail.
	 *
	 * @return int $attach_id Attachment ID.
	 */
	private static function attach_image_to_product( $product_id, $image_data, $first_image = true ) {
		if ( empty( $image_data ) ) {
			return;
		}
		$image      = is_array( $image_data ) ? $image_data : [ 'url' => $image_data ];
		$attachment = array(
			'guid'           => $image['url'] ?? '',
			'post_mime_type' => $image['content_type'] ?? '',
			'post_title'     => $image['title'] ?? get_the_title( $product_id ),
			'post_content'   => $image['content'] ?? '',
			'post_status'    => 'inherit',
		);

		if ( empty( $image['file'] ) ) { 
			// Download image to server
			$image_url = $image['url'] ?? '';
			if ( empty( $image_url ) ) {
				return;
			}

			$handle_file         = [];
			$handle_file['name'] = basename( $image_url );
			$handle_file['tmp_name'] = download_url( $image_url );

			if ( empty( $attachment['post_mime_type'] ) && ! empty( $handle_file['tmp_name'] ) && file_exists( $handle_file['tmp_name'] ) ) {
				$finfo = finfo_open( FILEINFO_MIME_TYPE );
				if ( $finfo ) {
					$attachment['post_mime_type'] = finfo_file( $finfo, $handle_file['tmp_name'] );
					finfo_close( $finfo );
				}
			}

			// Check for download errors
			if ( is_wp_error( $handle_file['tmp_name'] ) ) {
				return 0;
			}

			// Prevents scripts in the name of the file.
			$base_name_after_download = basename( $handle_file['tmp_name'] );
			$handle_file['name'] = $base_name_after_download;

			// Check if the file already exists in the media library by GUID (URL)
			$attach_id = self::search_image( $image['url'] );
			$attach_id = $attach_id ? $attach_id : self::search_image( $base_name_after_download );
			if ( ! $attach_id ) {
				$attach_id = media_handle_sideload( $handle_file, $product_id, $attachment['post_title'], $attachment );
			}

			// Check for attachment errors
			if (is_wp_error($attach_id)) {
				@unlink($handle_file['tmp_name']);
				return;
			}
		} else {
			if ( ! file_exists( $image['file'] ) ) {
				return;
			}

			$attach_id  = wp_insert_attachment( $attachment, $image['file'], 0 );
		}

		if ( $first_image ) {
			// Set the product image.
			update_post_meta( $product_id, '_thumbnail_id', $attach_id );
		} else {
			// Add the image to the product gallery.
			$gallery = get_post_meta( $product_id, '_product_image_gallery', true );
			$gallery = $gallery ? $gallery . ',' . $attach_id : $attach_id;
			update_post_meta( $product_id, '_product_image_gallery', $gallery );
		}

		return $attach_id;
	}

	/**
	 * Search image by URL or filename
	 *
	 * @param [type] $image_url
	 * @return int
	 */
	private static function search_image( $image_url ) {
		global $wpdb;
		$attach_id = $wpdb->get_var(
			$wpdb->prepare(
				"SELECT ID FROM $wpdb->posts WHERE guid LIKE %s AND post_type = 'attachment' LIMIT 1", '%' . $wpdb->esc_like( $image_url )
			)
		);

		// If not found by URL, try searching by filename in the postmeta '_wp_attached_file'
		if ( ! $attach_id && ! empty( $image_url ) ) {
			$filename = basename( $image_url );
			$attach_id = $wpdb->get_var(
				$wpdb->prepare(
					"SELECT p.ID FROM $wpdb->posts p
					INNER JOIN $wpdb->postmeta pm ON p.ID = pm.post_id
					WHERE pm.meta_key = '_wp_attached_file'
					AND pm.meta_value LIKE %s
					AND p.post_type = 'attachment'
					LIMIT 1",
					'%' . $wpdb->esc_like( $filename )
				)
			);
		}
		return (int) $attach_id; 
	}

	/**
	 * Return all meta keys from WordPress database in post type
	 *
	 * @return array Array of metakeys.
	 */
	public static function get_all_custom_fields() {
		global $wpdb, $table_prefix;
		// If not, query for it and store it for later.
		$fields    = array();
		$sql       = "SELECT DISTINCT( {$table_prefix}postmeta.meta_key )
				FROM {$table_prefix}posts
				LEFT JOIN {$table_prefix}postmeta
					ON {$table_prefix}posts.ID = {$table_prefix}postmeta.post_id
					WHERE {$table_prefix}posts.post_type = 'product'";
		$meta_keys = $wpdb->get_col( $sql );

		foreach ( $meta_keys as $meta_key ) {
			if ( false !== strpos( $meta_key, '_oembed_' ) ) {
				continue;
			}
			$fields[ 'cf|' . $meta_key ] = $meta_key;
		}
		asort( $fields );
		return $fields;
	}

	/**
	 * Return all product fields
	 *
	 * @return array
	 */
	public static function get_all_product_fields() {
		return array(
			'prod|post_title'   => __( 'Product Title', 'woocommerce-es' ),
			'prod|post_content' => __( 'Product Description', 'woocommerce-es' ),
			'prod|post_excerpt' => __( 'Product Short Description', 'woocommerce-es' ),
			'prod|post_status'  => __( 'Product Publish Status', 'woocommerce-es' ),
		);
	}

	/**
	 * Update SEO for product
	 *
	 * @param int    $product_id Product ID.
	 * @param array $seo_data SEO data.
	 * 
	 * @return void
	 */
	private static function update_product_seo( $product_id, $seo_data ) {
		$plugins_seo_meta = array(
			'wordpress-seo/wp-seo.php' => [ // Yoast
				'seo_title' => '_yoast_wpseo_title',
				'seo_description' => '_yoast_wpseo_metadesc',
				'seo_keyword' => '_yoast_wpseo_keywords',
			],
			'wordpress-seo-premium/wp-seo-premium.php' => [ // Yoast Premium
				'seo_title' => '_yoast_wpseo_title',
				'seo_description' => '_yoast_wpseo_metadesc',
				'seo_keyword' => '_yoast_wpseo_keywords',
			],
			'seo-by-rank-math/rank-math.php' => [ // Rank Math
				'seo_title' => 'rank_math_title',
				'seo_description' => 'rank_math_description',
				'seo_keyword' => 'rank_math_focus_keyword',
			],
			'seopress/seopress.php' => [ // SEO Press
				'seo_title' => '_seopress_titles_title',
				'seo_description' => '_seopress_titles_description',
				'seo_keyword' => '_seopress_titles_keywords',
			],
			'all-in-one-seo-pack/all_in_one_seo_pack.php' => [ // All in One SEO Pack
				'seo_title' => '_aioseop_title',
				'seo_description' => '_aioseop_description',
				'seo_keyword' => '_aioseop_keywords',
			],
			'seopress-pro/seopress-pro.php' => [ // SEO Press Pro
				'seo_title' => '_seopress_titles_title',
				'seo_description' => '_seopress_titles_description',
				'seo_keyword' => '_seopress_titles_keywords',
			],
			'wp-meta-seo/wp-meta-seo.php' => [ // WP Meta SEO
				'seo_title' => '_wpseo_title',
				'seo_description' => '_wpseo_metadesc',
				'seo_keyword' => '_wpseo_keywords',
			],
			'autodescription/autodescription.php' => [ // SEO Framework
				'seo_title' => '_autodescription_title',
				'seo_description' => '_autodescription_description',
				'seo_keyword' => '_autodescription_keywords',
			],
		);

		foreach ( $plugins_seo_meta as $plugin => $meta ) {
			if ( is_plugin_active( $plugin ) ) {
				foreach ( $meta as $key => $value ) {
					if ( ! empty( $seo_data[ $key ] ) ) {
						update_post_meta( $product_id, $value, $seo_data[ $key ] );
					}
				}
			}
		}
	}

	/**
	 * Get sale price from item
	 *
	 * @param array $item Item from API.
	 * @param array $settings Settings of the plugin.
	 *
	 * @return string
	 */
	private static function get_sale_price( $item, $settings ) {
		$pricesale_discount = (float) ( $settings['pricesale_discount'] ?? 0 );
		if ( empty( $pricesale_discount ) || empty( $item['price'] ) ) {
			return '';
		}
		$price_sale = $item['price'] - ( $item['price'] * ( $pricesale_discount / 100 ) );
		if ( $price_sale > 0 ) {
			return number_format( $price_sale, 2, '.', '' );
		} else {
			return '';
		}
	}

	/**
	 * Get attribute category ID
	 *
	 * @param array $item Item from API.
	 *
	 * @return int
	 */
	private static function get_rate_price( $item, $rate_id ) {
		$price = null;

		if ( empty( $item ) ) {
			return $price;
		}

		if ( 'default' === $rate_id || '' === $rate_id || empty( $item['rates'] ) || ! is_array( $item['rates'] ) ) {
			$price = isset( $item['price'] ) ? $item['price'] : null;
		} else {
			$price_key = array_search( $rate_id, array_column( $item['rates'], 'id' ) );
			$price     = isset( $item['rates'][ $price_key ]['subtotal'] ) ? $item['rates'][ $price_key ]['subtotal'] : null;
			$price     = empty( $price ) && isset( $item['rates'][ $rate_id ]['subtotal'] ) ? $item['rates'][ $rate_id ]['subtotal'] : $price;
		}
		return (float) $price;
	}

	/**
	 * Add custom taxonomies to product
	 *
	 * @param int   $product_id Product ID.
	 * @param array $item Item from API.
	 *
	 * @return void
	 */
	private static function add_custom_taxonomies( $product_id, $item, $settings ) {
		// Set taxonomies.
		if ( ! empty( $item['taxonomies'] ) && is_array( $item['taxonomies'] ) ) {
			foreach ( $item['taxonomies'] as $taxonomy ) {
				if ( empty( $taxonomy['id'] ) || empty( $taxonomy['value'] ) ) {
					continue;
				}
				TAX::assign_product_term( $product_id, $taxonomy['id'], $taxonomy['value'], $settings );
			}
		}
	}

	/**
	 * Whether the WooCommerce Cost of Goods plugin is active.
	 *
	 * @return bool
	 */
	public static function is_cost_of_goods_active() {
		/**
		 * Filters whether the WooCommerce Cost of Goods plugin is considered active.
		 *
		 * @param bool $active True when the plugin is loaded.
		 */
		return (bool) apply_filters( 'conecom_cost_of_goods_active', class_exists( 'WC_COG' ) || function_exists( 'wc_cog' ) );
	}

	/**
	 * Gets the cost of goods sent by the ERP for an item.
	 *
	 * Empty, non numeric, zero or negative values are treated as "no cost sent",
	 * so the cost already saved in WooCommerce is never overwritten with a blank.
	 *
	 * @param array $item Item (product or variant) from the ERP.
	 *
	 * @return string|null Formatted cost, or null when the ERP sent no cost.
	 */
	public static function get_item_cost( $item ) {
		$cost = isset( $item['cost'] ) ? $item['cost'] : null;

		/**
		 * Filters the cost of goods received from the ERP before it is saved.
		 *
		 * Return null to skip saving the cost for this item.
		 *
		 * @param mixed $cost Cost from the ERP.
		 * @param array $item Item (product or variant) from the ERP.
		 */
		$cost = apply_filters( 'conecom_product_cost', $cost, $item );

		if ( null === $cost || '' === $cost || ! is_numeric( $cost ) || (float) $cost <= 0 ) {
			return null;
		}

		return wc_format_decimal( $cost );
	}

	/**
	 * Saves the ERP cost in the WooCommerce Cost of Goods field of a simple product or variation.
	 *
	 * Does nothing when the plugin is not active or the ERP sent no cost. The caller saves the product.
	 *
	 * @param \WC_Product $product Product or variation.
	 * @param array       $item    Item (product or variant) from the ERP.
	 *
	 * @return bool True when the cost was set.
	 */
	public static function set_cost_of_goods( $product, $item ) {
		if ( ! self::is_cost_of_goods_active() || ! $product instanceof \WC_Product ) {
			return false;
		}

		$cost = self::get_item_cost( $item );
		if ( null === $cost ) {
			return false;
		}

		$product->update_meta_data( '_wc_cog_cost', $cost );
		if ( $product->is_type( 'variation' ) ) {
			// Own cost from the ERP, not inherited from the parent default cost.
			$product->update_meta_data( '_wc_cog_default_cost', 'no' );
		}

		return true;
	}

	/**
	 * Updates the min/max Cost of Goods meta of a variable product from its variations.
	 *
	 * Mirrors what the Cost of Goods plugin does when a variable product is saved in the admin.
	 *
	 * @param int $product_id Variable product ID.
	 *
	 * @return void
	 */
	private static function update_variable_cost_of_goods( $product_id ) {
		$product = wc_get_product( $product_id );
		if ( ! $product ) {
			return;
		}

		$min_cost = '';
		$max_cost = '';
		foreach ( $product->get_children() as $child_id ) {
			if ( 'publish' !== get_post_status( $child_id ) ) {
				continue;
			}
			$child_cost = get_post_meta( $child_id, '_wc_cog_cost', true );
			if ( '' === $child_cost || ! is_numeric( $child_cost ) ) {
				continue;
			}
			$min_cost = '' === $min_cost ? (float) $child_cost : min( $min_cost, (float) $child_cost );
			$max_cost = '' === $max_cost ? (float) $child_cost : max( $max_cost, (float) $child_cost );
		}

		$product->update_meta_data( '_wc_cog_cost', wc_format_decimal( $min_cost ) );
		$product->update_meta_data( '_wc_cog_min_variation_cost', wc_format_decimal( $min_cost ) );
		$product->update_meta_data( '_wc_cog_max_variation_cost', wc_format_decimal( $max_cost ) );
		$product->save_meta_data();
	}

	/**
	 * Checks if product has a valid thumbnail.
	 *
	 * @param int $product_id Product ID.
	 * @return bool
	 */
	private static function has_valid_thumbnail( $product_id ) {
		$thumbnail_id = get_post_thumbnail_id( $product_id );
		if ( ! $thumbnail_id ) {
			return false;
		}
		$image_path = get_attached_file( $thumbnail_id );
		if ( ! $image_path || ! file_exists( $image_path ) ) {
			return false;
		}
		$image_url = wp_get_attachment_url( $thumbnail_id );
		if ( ! $image_url ) {
			return false;
		}
		return true;
	}

	/**
	 * Get import statistics (only when connector has get_all_product_skus).
	 *
	 * @param object $connapi_erp Connector API object.
	 * @param array  $options Plugin options.
	 * @return array Import statistics.
	 */
	public static function get_import_stats( $connapi_erp, $options, $settings = array() ) {
		if ( ! $connapi_erp || ! HELPER::connector_supports( $connapi_erp, 'get_all_product_skus' ) ) {
			return array(
				'status'  => 'error',
				'message' => __( 'Connector does not support import statistics', 'woocommerce-es' ),
			);
		}

		$connector_id  = isset( $settings['connector_id'] ) ? sanitize_key( $settings['connector_id'] ) : '';
		$transient_key = 'conecom_all_product_skus_v2_' . sanitize_key( $options['slug'] ) . ( $connector_id ? '_' . $connector_id : '' );
		$api_result    = get_transient( $transient_key );
		if ( false === $api_result ) {
			$api_result = $connapi_erp->get_all_product_skus();
			if ( ! isset( $api_result['status'] ) || 'error' !== $api_result['status'] ) {
				set_transient( $transient_key, $api_result, HOUR_IN_SECONDS );
			}
		}

		// Accept 'error' as failure; 'ok' or 'success' (e.g. connect-woocommerce-neo) as success.
		if ( isset( $api_result['status'] ) && 'error' === $api_result['status'] ) {
			$message = isset( $api_result['message'] ) && ! empty( $api_result['message'] )
				? $api_result['message']
				: __( 'Error fetching product SKUs from API', 'woocommerce-es' );
			return array(
				'status'  => 'error',
				'message' => $message,
			);
		}

		// Normalize API result: array of SKUs or array of items with 'sku' (and optionally 'last_updated', 'tags').
		$api_skus         = array();
		$api_skus_updated = array();
		$api_skus_tags    = array();
		if ( isset( $api_result['data'] ) && is_array( $api_result['data'] ) ) {
			$raw = $api_result['data'];
		} elseif ( is_array( $api_result ) ) {
			$raw = $api_result;
		} else {
			$raw = array();
		}

		foreach ( $raw as $item ) {
			if ( is_string( $item ) ) {
				$api_skus[ $item ] = true;
			} elseif ( is_array( $item ) && ! empty( $item['sku'] ) ) {
				$sku              = $item['sku'];
				$api_skus[ $sku ] = true;
				if ( ! empty( $item['last_updated'] ) ) {
					$api_skus_updated[ $sku ] = $item['last_updated'];
				}
				if ( ! empty( $item['tags'] ) ) {
					$api_skus_tags[ $sku ] = (array) $item['tags'];
				}
			}
		}

		$api_total_count = count( $api_skus );
		if ( isset( $api_result['total_count'] ) && is_numeric( $api_result['total_count'] ) ) {
			$api_total_count = max( $api_total_count, absint( $api_result['total_count'] ) );
		}
		$products_without_sku_count = null;
		if ( isset( $api_result['products_without_sku_count'] ) && is_numeric( $api_result['products_without_sku_count'] ) ) {
			$products_without_sku_count = absint( $api_result['products_without_sku_count'] );
		}

		// Apply tag filter if configured (mirrors PROD::filter_product() logic).
		$filter_tag = ! empty( $settings['filter'] ) ? $settings['filter'] : '';
		if ( ! empty( $filter_tag ) ) {
			$tags_option           = array_map( 'sanitize_text_field', array_map( 'trim', explode( ',', $filter_tag ) ) );
			$filtered_skus         = array();
			$filtered_skus_updated = array();

			foreach ( $api_skus as $sku => $dummy ) {
				$product_tags = isset( $api_skus_tags[ $sku ] ) ? $api_skus_tags[ $sku ] : array();
				$product_tags = array_map( 'sanitize_text_field', array_map( 'trim', (array) $product_tags ) );
				if ( ! empty( array_intersect( $tags_option, $product_tags ) ) ) {
					$filtered_skus[ $sku ] = true;
					if ( isset( $api_skus_updated[ $sku ] ) ) {
						$filtered_skus_updated[ $sku ] = $api_skus_updated[ $sku ];
					}
				}
			}

			$api_skus         = $filtered_skus;
			$api_skus_updated = $filtered_skus_updated;
		}

		$api_count = count( $api_skus );
		$api_ids   = array_keys( $api_skus );

		$wp_products = self::get_woocommerce_product_data_for_import_stats();
		$wp_count    = count( $wp_products );
		$wp_skus     = array_keys( $wp_products );

		$new_properties = array_diff( $api_ids, $wp_skus );
		$new_count      = count( $new_properties );

		$outdated_count = 0;
		foreach ( $wp_products as $sku => $wp_data ) {
			// Variations are skipped on import, so they can never be brought up to date.
			if ( ! isset( $api_skus[ $sku ] ) || ! empty( $wp_data['is_variation'] ) ) {
				continue;
			}
			$api_date = isset( $api_skus_updated[ $sku ] ) ? $api_skus_updated[ $sku ] : null;
			$wp_date  = isset( $wp_data['last_modified'] ) ? $wp_data['last_modified'] : null;
			if ( empty( $api_date ) || empty( $wp_date ) ) {
				continue;
			}
			$api_ts = is_numeric( $api_date ) ? (int) $api_date : strtotime( $api_date );
			$wp_ts  = is_numeric( $wp_date ) ? (int) $wp_date : strtotime( $wp_date );
			if ( $api_ts > 0 && $wp_ts > 0 && $api_ts > $wp_ts ) {
				++$outdated_count;
			}
		}

		$import_count = $new_count + $outdated_count;

		$to_delete    = array_diff( $wp_skus, $api_ids );
		$delete_count = count( $to_delete );

		return array(
			'status'                     => 'success',
			'api_count'                  => $api_count,
			'api_total_count'            => $api_total_count,
			'products_without_sku_count' => $products_without_sku_count,
			'available_count'            => $api_count,
			'filter_tag'                 => $filter_tag,
			'wp_count'                   => $wp_count,
			'import_count'               => $import_count,
			'new_count'                  => $new_count,
			'outdated_count'             => $outdated_count,
			'delete_count'               => $delete_count,
		);
	}
}
