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

/**
 * Sync Products.
 *
 * @since 1.0.0
 */
class ORDER {
	/**
	 * Invoice phase of a connector: 'draft' (phase 1), 'approve_send' (phase 2) or '' when never set.
	 *
	 * An empty value keeps the legacy behaviour driven by "approve_document" and "attach_pdf".
	 *
	 * @param array $settings Connector settings.
	 * @return string
	 */
	public static function get_invoice_phase( $settings ) {
		$phase = isset( $settings['invoice_phase'] ) ? $settings['invoice_phase'] : '';
		return in_array( $phase, array( 'draft', 'approve_send' ), true ) ? $phase : '';
	}

	/**
	 * Whether documents must be approved on creation.
	 *
	 * @param array $settings Connector settings.
	 * @return bool
	 */
	public static function should_approve_document( $settings ) {
		$phase = self::get_invoice_phase( $settings );
		if ( '' !== $phase ) {
			return 'approve_send' === $phase;
		}
		return isset( $settings['approve_document'] ) && 'yes' === $settings['approve_document'];
	}

	/**
	 * Creates invoice data to API
	 *
	 * @param array  $settings Settings data.
	 * @param string $order_id Order id to api.
	 * @param string $meta_key_order Meta key order.
	 * @param string $option_prefix Option prefix.
	 * @param object $api_erp API ERP.
	 * @param bool   $force    Force create.
	 * @param string $default_freeorder Fallback for the "Create document for free Orders?"
	 *                                  setting when the merchant never saved it, lets a
	 *                                  connector (e.g. one with no document to skip) opt in
	 *                                  to processing free orders by default.
	 * @param string $connector_name Connector display name, shown in the order note so it's
	 *                               clear which ERP a multi-connector site synced to. Falls
	 *                               back to $option_prefix when not given.
	 * @param string $meta_prefix    Per-connector prefix for order metadata.
	 *
	 * @return array
	 */
	public static function create_invoice( $settings, $order_id, $meta_key_order, $option_prefix, $api_erp, $force = false, $default_freeorder = 'no', $connector_name = '', $meta_prefix = '' ) {
		$connector_name = ! empty( $connector_name ) ? $connector_name : $option_prefix;
		$meta_prefix    = ! empty( $meta_prefix ) ? $meta_prefix : $option_prefix;
		$order          = wc_get_order( $order_id );
		$order_total    = (float) $order->get_total();
		$ec_invoice_id  = $order->get_meta( $meta_key_order );
		$freeorder      = isset( $settings['freeorder'] ) ? $settings['freeorder'] : $default_freeorder;
		$order_free_msg = __( 'Free order not created ', 'woocommerce-es' );
		$is_debug_log   = isset( $settings['debug_log'] ) && 'on' === $settings['debug_log'] ? true : false;

		// Not create order if free.
		if ( 'no' === $freeorder && empty( $order_total ) && empty( $ec_invoice_id ) ) {
			$order->update_meta_data( $meta_key_order, 'nocreate' );
			$order->save();

			$order->add_order_note( $order_free_msg );
			return array(
				'status'  => 'ok',
				'message' => $order_free_msg,
			);
		} elseif ( ! empty( $ec_invoice_id ) && 'nocreate' === $ec_invoice_id ) {
			$order_free_msg = __( 'Free order not created ', 'woocommerce-es' );
			return array(
				'status'  => 'ok',
				'message' => $order_free_msg,
			);
		}

		// Order refund.
		if ( is_a( $order, 'WC_Order_Refund' ) ) {
			return array(
				'status'  => 'error',
				'message' => __( 'Connot create refund', 'woocommerce-es' ),
			);
		}
		$doctype = isset( $settings['doctype'] ) ? $settings['doctype'] : 'invoice';

		// Create the inovice.
		$order_data = self::generate_order_data( $settings, $order, $option_prefix );
		if ( empty( $ec_invoice_id ) || $force ) {
			try {
				$doc_id     = $order->get_meta( '_' . $meta_prefix . '_doc_id' );
				$invoice_id = $order->get_meta( $meta_key_order );

				// Invoice date: the saved one when the document exists, or today when it is
				// created by hand.
				$is_invoice_payment = INVOICE_PAYMENT::is_invoice_order( $order );
				$is_new_document    = empty( $doc_id );
				$invoice_date_key   = INVOICE_PAYMENT::get_invoice_date_key( $meta_prefix );
				if ( $is_invoice_payment ) {
					$manual_date  = $force ? wp_date( 'Y-m-d' ) : '';
					$invoice_date = $is_new_document ? $manual_date : $order->get_meta( $invoice_date_key );
					if ( $invoice_date ) {
						$order_data = INVOICE_PAYMENT::set_invoice_date( $order_data, $order, $invoice_date );
					}
				}

				$result     = $api_erp->create_order( $order_data, $doc_id, $invoice_id, $force );

				$is_error = 'error' === ( $result['status'] ?? 'error' );
				// A failed update keeps the document only when the connector confirms it by returning
				// the same ID. Without it, the next sync creates a new document.
				$keeps_doc  = ! empty( $doc_id ) && (string) ( $result['document_id'] ?? '' ) === (string) $doc_id;
				$doc_id     = $is_error && ! $keeps_doc ? '' : ( $result['document_id'] ?? '' );
				$invoice_id = isset( $result['invoice_id'] ) ? $result['invoice_id'] : $invoice_id;
				$order->update_meta_data( $meta_key_order, $invoice_id );
				$order->update_meta_data( '_' . $meta_prefix . '_doc_id', $doc_id );
				$order->update_meta_data( '_' . $meta_prefix . '_doc_type', $doctype );
				if ( $is_invoice_payment && $is_new_document && $doc_id ) {
					$order->update_meta_data( $invoice_date_key, wp_date( 'Y-m-d', $order_data['date'] ) );
				}
				if ( ( $is_debug_log || $is_error ) && isset( $result['log_payload'] ) ) {
					$order->update_meta_data( '_' . $meta_prefix . '_log_payload', $result['log_payload'] );
				}
				$order->save();

				if ( $is_error ) {
					/* translators: %1$s: connector display name (e.g. Odoo, Holded). %2$s: error message returned by the connector. */
					$order_msg = sprintf( __( 'Error syncing order with %1$s: %2$s', 'woocommerce-es' ), $connector_name, $result['message'] ?? __( 'Unknown error occurred', 'woocommerce-es' ) );
				} else {
					/* translators: %1$s: connector display name (e.g. Odoo, Holded). %2$s: ERP order/invoice ID. */
					$order_msg = sprintf( __( 'Order synced correctly with %1$s, ID: %2$s', 'woocommerce-es' ), $connector_name, $invoice_id );
				}

				$order->add_order_note( $order_msg );

				if ( ! $is_error ) {
					self::maybe_send_document( $settings, $order, $result, $api_erp, $doctype, $meta_prefix, $connector_name );
				}
			} catch ( \Exception $e ) {
				$result = array(
					'status'  => 'error',
					'message' => $e->getMessage(),
				);
			}
		} else {
			$result = array(
				'status'  => 'ok',
				'message' => $doctype . ' ' . __( 'num: ', 'woocommerce-es' ) . $ec_invoice_id,
			);
		}
		if ( $is_debug_log ) {
			HELPER::save_log( 'create_order', $order_data, $result );
		}
		// Send alert if there was an error creating the order.
		if ( 'error' === $result['status'] && ! empty( $result['message'] ) ) {
			ALERT::send_order_error_alert( $order_id, $result['message'] );
		}
		return $result;
	}

	/**
	 * Phase 2: the connector approves the document and emails it to the customer.
	 *
	 * Any failure leaves an order note and sends an alert. The WooCommerce completed email
	 * is never suppressed, so it is the fallback the customer always gets.
	 *
	 * @param array     $settings       Connector settings.
	 * @param \WC_Order $order          Order.
	 * @param array     $result         Result of the connector create_order().
	 * @param object    $api_erp        API ERP.
	 * @param string    $doctype        Document type.
	 * @param string    $meta_prefix    Per-connector prefix for order metadata.
	 * @param string    $connector_name Connector display name.
	 * @return void
	 */
	private static function maybe_send_document( $settings, $order, $result, $api_erp, $doctype, $meta_prefix, $connector_name ) {
		if ( 'approve_send' !== self::get_invoice_phase( $settings ) ) {
			return;
		}
		$sent_key = '_' . $meta_prefix . '_doc_sent';
		if ( $order->get_meta( $sent_key ) ) {
			return;
		}

		$email = $order->get_billing_email();
		$error = '';
		if ( ! HELPER::connector_supports( $api_erp, 'send_document' ) ) {
			$error = __( 'the connector cannot send documents', 'woocommerce-es' );
		} elseif ( empty( $result['approved'] ) ) {
			$error = ! empty( $result['approve_msg'] ) ? $result['approve_msg'] : __( 'the document is not approved', 'woocommerce-es' );
		} elseif ( ! is_email( $email ) ) {
			$error = __( 'the order has no valid billing email', 'woocommerce-es' );
		} else {
			$subject = sprintf(
				/* translators: %1$s: document number, %2$s: store name. */
				__( 'Invoice %1$s from %2$s', 'woocommerce-es' ),
				$result['invoice_id'] ?? '',
				get_bloginfo( 'name', 'display' )
			);
			$sent = $api_erp->send_document( $settings, $doctype, $result['document_id'] ?? '', $email, $subject );
			if ( 'ok' !== ( $sent['status'] ?? 'error' ) ) {
				$error = ! empty( $sent['message'] ) ? $sent['message'] : __( 'unknown error', 'woocommerce-es' );
			}
		}

		if ( '' === $error ) {
			$order->update_meta_data( $sent_key, 1 );
			$order->save();
			/* translators: %1$s: connector display name, %2$s: customer email. */
			$order->add_order_note( sprintf( __( 'Invoice sent to the customer from %1$s (%2$s).', 'woocommerce-es' ), $connector_name, $email ) );
			return;
		}

		/* translators: %1$s: connector display name, %2$s: error detail. */
		$message = sprintf( __( 'Invoice NOT sent from %1$s: %2$s. The customer only got the WooCommerce email. Review it.', 'woocommerce-es' ), $connector_name, $error );
		$order->add_order_note( $message );
		ALERT::send_order_error_alert( $order->get_id(), $message );
	}

	/**
	 * Create refund invoice
	 *
	 * @param array  $settings Settings data.
	 * @param int    $refund_id Refund id.
	 * @param array  $args Arguments.
	 * @param string $option_prefix Option prefix.
	 * @param object $api_erp API ERP.
	 * @param string $meta_prefix Per-connector prefix for refund metadata.
	 *
	 * @return array
	 */
	public static function create_refund_invoice( $settings, $refund_id, $args, $option_prefix, $api_erp, $meta_prefix = '' ) {
		$meta_prefix = ! empty( $meta_prefix ) ? $meta_prefix : $option_prefix;
		if ( ! method_exists( $api_erp, 'create_refund' ) ) {
			return array(
				'status'  => 'error',
				'message' => __( 'API ERP does not support create refund', 'woocommerce-es' ),
			);
		}
		$refund_data = self::generate_order_refund_data( $settings, $refund_id, $args );

		// Check if there was an error generating refund data.
		if ( isset( $refund_data['error'] ) && true === $refund_data['error'] ) {
			return array(
				'status'      => 'error',
				'message'     => $refund_data['message'],
				'document_id' => '',
				'invoice_id'  => '',
			);
		}

		$result = $api_erp->create_refund( $settings, $refund_data['refund_data'] );
		$order  = $refund_data['order'];
		$refund = $refund_data['refund'];

		if ( 'error' === $result['status'] ) {
			$order_msg = __( 'Error syncing refund with ERP, ID: ', 'woocommerce-es' ) . $result['message'];
		} else {
			$order_msg = __( 'Refund synced correctly with ERP, ID: ', 'woocommerce-es' ) . $result['document_id'];
			// Stored on the refund itself (not the parent order) so each refund of a
			// multi-refund order keeps its own ERP doc/invoice id instead of the
			// last-synced refund overwriting the others.
			$refund->update_meta_data( '_' . $meta_prefix . '_refund_doc_id', $result['document_id'] );
			$refund->update_meta_data( '_' . $meta_prefix . '_refund_invoice_id', $result['invoice_id'] );
			$refund->save();
		}
		$order->add_order_note( $order_msg );

		return array(
			'status'      => $result['status'],
			'message'     => $order_msg,
			'document_id' => $result['document_id'] ?? '',
			'invoice_id'  => $result['invoice_id'] ?? '',
		);
	}

	/**
	 * Generate data for Order ERP
	 *
	 * @param object $settings Settings data.
	 * @param object $order Order data from WooCommerce.
	 * @param string $option_prefix Option prefix.
	 *
	 * @return array
	 */
	public static function generate_order_data( $settings, $order, $option_prefix ) {
		$order_label_id = self::generate_label_id( $order->get_id() );
		$doclang        = $order->get_billing_country() !== 'ES' ? 'en' : 'es';
		$shop_url       = wc_get_endpoint_url( 'shop' );

		if ( empty( $order->get_billing_company() ) ) {
			$contact_name = $order->get_billing_first_name() . ' ' . $order->get_billing_last_name();
		} else {
			$contact_name = $order->get_billing_company();
		}
		$first_name           = $order->get_billing_first_name();
		$last_name            = $order->get_billing_last_name();
		$billing_company      = $order->get_billing_company();
		$billing_address      = $order->get_billing_address_1() . ',' . $order->get_billing_address_2();
		$billing_city         = $order->get_billing_city();
		$billing_postcode     = $order->get_billing_postcode();
		$billing_state_code   = $order->get_billing_state();
		$billing_country_code = $order->get_billing_country();

		// Clean special chars.
		if ( isset( $settings['cleanchars'] ) && 'on' === $settings['cleanchars'] ) {
			$contact_name         = self::clean_special_chars( $contact_name );
			$first_name           = self::clean_special_chars( $first_name );
			$last_name            = self::clean_special_chars( $last_name );
			$billing_company      = self::clean_special_chars( $billing_company );
			$billing_address      = self::clean_special_chars( $billing_address );
			$billing_city         = self::clean_special_chars( $billing_city );
			$billing_postcode     = self::clean_special_chars( $billing_postcode );
			$billing_state_code   = self::clean_special_chars( $billing_state_code );
			$billing_country_code = self::clean_special_chars( $billing_country_code );
		}

		// State and Country.
		$order_description = get_bloginfo( 'name', 'display' ) . ' WooCommerce ' . $order_label_id;
		$woo_states        = WC()->countries->get_states( $billing_country_code );
		$billing_state     = ! empty( $billing_state_code ) && ! empty( $billing_country_code ) && ! empty( $woo_states[ $billing_state_code ] ) ? $woo_states[ $billing_state_code ] : '';
		if ( isset( $settings['cleanchars'] ) && 'on' === $settings['cleanchars'] ) {
			$billing_state = self::clean_special_chars( $billing_state );
		}

		$contact_code = self::get_billing_vat( $order );

		// Order Reference.
		$prefix = self::generate_prefix();

		/**
		 * ## Fields
		 * --------------------------- */
		$order_data = array(
			'contactUserID'          => $order->get_user_id(),
			'contactCode'            => $contact_code,
			'contactName'            => $contact_name,
			'contactFirstName'       => $first_name,
			'contactLastName'        => $last_name,
			'woocommerceCustomer'    => $order->get_user()->data->user_login ?? '',
			'marketplace'            => 'woocommerce',
			'woocommerceOrderStatus' => $order->get_status(),
			'woocommerceOrderId'     => $order_label_id,
			'woocommerceReference'   => $prefix . $order_label_id,
			'woocommerceUrl'         => $shop_url,
			'woocommerceOrderEdit'   => $order->get_edit_order_url(),
			'woocommerceStore'       => get_bloginfo( 'name', 'display' ),
			'contactEmail'           => $order->get_billing_email(),
			'contactCompany'         => $billing_company,
			'contact_phone'          => $order->get_billing_phone(),
			'contactAddress'         => $billing_address,
			'contactCity'            => $billing_city,
			'contactCp'              => $billing_postcode,
			'contactProvince'        => $billing_state,
			'contactCountryCode'     => $billing_country_code,
			'desc'                   => $order_description,
			'date'                   => $order->get_date_completed() ? strtotime( $order->get_date_completed() ) : strtotime( $order->get_date_created() ),
			'datestart'              => strtotime( $order->get_date_created() ),
			'notes'                  => $order->get_customer_note(),
			'saleschannel'           => null,
			'currency'               => $order->get_currency(),
			'language'               => $doclang,
			'items'                  => array(),
			'approveDoc'             => false,
			'total'                  => (float) $order->get_total(),
			'total_tax'              => (float) $order->get_total_tax(),
			'is_paid'                => $order->is_paid(),
		);

		// Approve document.
		if ( self::should_approve_document( $settings ) ) {
			$order_data['approveDoc'] = true;
		}

		// DesignID.
		$design_id = isset( $settings['design_id'] ) ? $settings['design_id'] : '';
		if ( $design_id ) {
			$order_data['designId'] = $design_id;
		}

		// Series ID.
		$series_number = isset( $settings['series'] ) ? $settings['series'] : '';
		if ( ! empty( $series_number ) && 'default' !== $series_number ) {
			$order_data['numSerieId'] = $series_number;
		}

		// Visitor Key.
		$visitor_key = isset( $settings['clientify_vk'] ) ? $settings['clientify_vk'] : '';
		if ( ! empty( $visitor_key ) ) {
			$order_data['clientify_vk'] = $visitor_key;
		}

		// Payment method.
		$order_data = array_merge( $order_data, PAYMENTS::get_equivalent_payment_method( $order, $settings ) );

		// Treasury.
		$order_data = array_merge( $order_data, PAYMENTS::get_equivalent_treasury( $order, $settings ) );

		// Invoice payment terms.
		$order_data = INVOICE_PAYMENT::add_order_sync_data( $order_data, $order );

		$result_items        = self::review_items( $order, $option_prefix, $settings );
		$order_data['items'] = $result_items['items'];

		// Add shipping if products not virtual.
		if ( ! $result_items['has_virtual'] ) {
			$order_data = array_merge(
				$order_data,
				array(
					'shippingAddress'    => $order->get_shipping_address_1() ? $order->get_shipping_address_1() . ',' . $order->get_shipping_address_2() : '',
					'shippingPostalCode' => $order->get_shipping_postcode(),
					'shippingCity'       => $order->get_shipping_city(),
					'shippingProvince'   => $order->get_shipping_state(),
					'shippingCountry'    => $order->get_shipping_country(),
				)
			);
		}

		return $order_data;
	}

	/**
	 * Review items
	 *
	 * @param object $order         Order.
	 * @param string $option_prefix Option prefix.
	 * @param array  $settings      Connector settings.
	 *
	 * @return object
	 */
	private static function review_items( $order, $option_prefix, $settings = array() ) {
		$subproducts  = 0;
		$fields_items = array();
		$index        = 0;
		$index_bund   = 0;
		$has_virtual  = true;
		$tax          = new \WC_Tax();

		$coupons         = $order->get_items( 'coupon' );
		$order_discounts = array();
		foreach ( $coupons as $item_coupon ) {
			$coupon      = new \WC_Coupon( $item_coupon->get_code() );
			$coupon_type = $coupon->get_discount_type();

			$order_discounts[] = array(
				'qty'      => $item_coupon->get_quantity(),
				'type'     => $coupon_type,
				'discount' => (string) $item_coupon->get_discount(),
				'amount'   => 'percent' === $coupon_type ? (float) $coupon->get_amount() : (float) $item_coupon->get_discount(),
				'tax'      => (float) $item_coupon->get_discount_tax(),
			);
		}
		// Order Items.
		foreach ( $order->get_items() as $item_id => $item ) {
			$product    = $item->get_product();
			$product_id = ! empty( $product ) ? $product->get_id() : 0;

			if ( $product && ! $product->is_virtual() ) {
				$has_virtual = false;
			}

			if ( ! empty( $product ) && $product->is_type( 'woosb' ) ) {
				$woosb_ids   = get_post_meta( $item['product_id'], 'woosb_ids', true );
				$woosb_prods = explode( ',', $woosb_ids );

				foreach ( $woosb_prods as $woosb_ids ) {
					$wb_prod    = explode( '/', $woosb_ids );
					$wb_prod_id = $wb_prod[0];
				}
				$subproducts = count( $woosb_prods );

				$fields_items[ $index ] = array(
					'name'     => $item['name'],
					'desc'     => self::get_item_description( $item, '', $order, $settings ),
					'units'    => floatval( $item['qty'] ),
					'subtotal' => 0,
					'tax'      => 0,
					'stock'    => $product->get_stock_quantity(),
				);

				// Use Source product ID instead of SKU.
				$prod_key         = '_' . $option_prefix . '_productid';
				$source_productid = get_post_meta( $item['product_id'], $prod_key, true );
				if ( $source_productid ) {
					$fields_items[ $index ]['productId'] = $source_productid;
				} else {
					$fields_items[ $index ]['sku'] = $product->get_sku();
				}
				$index_bund = $index;
				++$index;

				if ( $subproducts > 0 ) {
					$subproducts = --$subproducts;
					$vat_per     = 0;
					if ( floatval( $item['line_total'] ) ) {
						$vat_per = round( ( floatval( $item['line_tax'] ) * 100 ) / ( floatval( $item['line_total'] ) ), 4 );
					}
					$product_cost                            = floatval( $item['line_total'] );
					$fields_items[ $index_bund ]['subtotal'] = $fields_items[ $index_bund ]['subtotal'] + $product_cost;
					$fields_items[ $index_bund ]['tax']      = (float) number_format( $vat_per, 2, '.', '' );
				}
			} else {
				$item_qty   = (int) $item->get_quantity();
				$price_line = $item->get_subtotal() / $item_qty;

				$item_data = array(
					'name'      => $item->get_name(),
					'desc'      => self::get_item_description( $item, get_the_excerpt( $product_id ), $order, $settings ),
					'units'     => $item_qty,
					'subtotal'  => (float) number_format( $price_line, 2, '.', '' ),
					'sku'       => ! empty( $product ) ? $product->get_sku() : '',
					'image_url' => get_the_post_thumbnail_url( $product_id, 'post-thumbnail' ),
					'permalink' => get_the_permalink( $product_id ),
				);
				$item_data = array_merge(
					$item_data,
					self::get_taxes( $item, $tax )
				);

				// Discount.
				$line_discount = $item->get_subtotal() - $item->get_total();
				if ( $line_discount > 0 ) {
					$coupon = array_search( (string) $line_discount, array_column( $order_discounts, 'discount' ), true );
					if ( false !== $coupon && 'percent' === $order_discounts[ $coupon ]['type'] ) {
						// Percentage discount: amount is already the percentage value.
						$item_data['discount'] = (float) number_format( (float) $order_discounts[ $coupon ]['amount'], 2, '.', '' );
					} else {
						$item_data['discount'] = (float) number_format( ( $line_discount * 100 ) / $item->get_subtotal(), 2, '.', '' );
					}
				}

				$fields_items[] = $item_data;
				++$index;
			}
		}

		// Shipping Items.
		$shipping_items = $order->get_items( 'shipping' );
		if ( ! empty( $shipping_items ) ) {
			foreach ( $shipping_items as $shipping_item ) {
				$shipping_data = array(
					'name'     => __( 'Shipping:', 'woocommerce-es' ) . ' ' . $shipping_item->get_name(),
					'desc'     => '',
					'units'    => 1,
					'subtotal' => (float) $shipping_item->get_total(),
					'sku'      => 'shipping',
				);
				$shipping_data = array_merge(
					$shipping_data,
					self::get_taxes( $shipping_item, $tax )
				);

				// Opt-in: shipping without tax is sent with the ERP 0% tax instead of no tax.
				if ( empty( $shipping_data['taxes'] ) && empty( $shipping_data['tax'] ) && isset( $settings['shipping_zero_tax'] ) && 'yes' === $settings['shipping_zero_tax'] ) {
					$zero_tax = TAXES::get_zero_rate_erp_type();
					if ( '' !== $zero_tax ) {
						$shipping_data['taxes'] = array( $zero_tax );
					}
				}

				$fields_items[] = $shipping_data;
			}
		}

		// Items Fee.
		$items_fee = $order->get_items( 'fee' );
		if ( ! empty( $items_fee ) ) {
			foreach ( $items_fee as $item_fee ) {
				$fee_data = array(
					'name'     => $item_fee->get_name(),
					'desc'     => '',
					'units'    => 1,
					'subtotal' => (float) $item_fee->get_total(),
					'sku'      => 'fee',
				);
				$fee_data = array_merge(
					$fee_data,
					self::get_taxes( $item_fee, $tax )
				);

				$fields_items[] = $fee_data;
			}
		}

		return array(
			'items'       => $fields_items,
			'has_virtual' => $has_virtual,
		);
	}

	/**
	 * Builds the description sent to the ERP for an order line.
	 *
	 * When the connector setting `item_meta_desc` is enabled, the visible item meta
	 * (custom data stored on the line by configurators or personalisation plugins)
	 * is appended as one "Key: Value" line each. Keys listed in `item_meta_exclude`
	 * (comma-separated, case-insensitive) are skipped.
	 *
	 * @param \WC_Order_Item|array $item     Order item.
	 * @param string               $desc     Base description (product excerpt).
	 * @param \WC_Order|null       $order    Order.
	 * @param array                $settings Connector settings.
	 *
	 * @return string
	 */
	public static function get_item_description( $item, $desc = '', $order = null, $settings = array() ) {
		$desc = (string) $desc;

		if ( isset( $settings['item_meta_desc'] ) && 'yes' === $settings['item_meta_desc'] && $item instanceof \WC_Order_Item ) {
			$meta_lines = self::get_item_meta_lines( $item, $settings['item_meta_exclude'] ?? '' );
			if ( ! empty( $meta_lines ) ) {
				$desc = trim( $desc . "\n" . implode( "\n", $meta_lines ) );
			}
		}

		/**
		 * Filters the description sent to the ERP for an order line.
		 *
		 * @param string               $desc     Line description.
		 * @param \WC_Order_Item|array $item     Order item.
		 * @param \WC_Order|null       $order    Order.
		 * @param array                $settings Connector settings.
		 */
		$desc = (string) apply_filters( 'conecom_order_item_description', $desc, $item, $order, $settings );

		/**
		 * Filters the maximum length (characters) of an order line description sent to the ERP.
		 * Return 0 to disable truncation.
		 *
		 * @param int                  $max_length Maximum length.
		 * @param \WC_Order_Item|array $item       Order item.
		 * @param array                $settings   Connector settings.
		 */
		$max_length = (int) apply_filters( 'conecom_order_item_description_max_length', 1000, $item, $settings );

		return self::truncate_text( $desc, $max_length );
	}

	/**
	 * Truncates text to a maximum number of characters (multibyte safe).
	 *
	 * @param string $text       Text.
	 * @param int    $max_length Maximum length. 0 or less disables truncation.
	 *
	 * @return string
	 */
	private static function truncate_text( $text, $max_length ) {
		if ( $max_length <= 0 || mb_strlen( $text, 'UTF-8' ) <= $max_length ) {
			return $text;
		}

		return rtrim( mb_substr( $text, 0, $max_length - 1, 'UTF-8' ) ) . '…';
	}

	/**
	 * Returns the visible meta of an order item as "Key: Value" lines.
	 *
	 * Uses WooCommerce formatted meta, so hidden keys (starting with "_") and
	 * variation attributes already included in the line name are skipped.
	 *
	 * @param \WC_Order_Item $item         Order item.
	 * @param string         $exclude_keys Comma-separated meta keys to skip.
	 *
	 * @return array
	 */
	private static function get_item_meta_lines( $item, $exclude_keys = '' ) {
		$exclude = array_filter( array_map( 'trim', explode( ',', strtolower( (string) $exclude_keys ) ) ) );
		$lines   = array();

		foreach ( $item->get_formatted_meta_data() as $meta ) {
			$key   = trim( wp_strip_all_tags( (string) $meta->display_key ) );
			$value = trim( wp_strip_all_tags( (string) $meta->display_value ) );

			if ( '' === $key || '' === $value ) {
				continue;
			}
			if ( in_array( strtolower( (string) $meta->key ), $exclude, true ) || in_array( strtolower( $key ), $exclude, true ) ) {
				continue;
			}

			$lines[] = $key . ': ' . html_entity_decode( $value, ENT_QUOTES, 'UTF-8' );
		}

		return $lines;
	}

	/**
	 * Get taxes for an order item.
	 *
	 * - Strategy: "Key Only".
	 * - Gets the key configured in WooCommerce (e.g.: s_ivait22).
	 * - Sends ONLY the 'taxes' array.
	 * - Explicitly REMOVES the 'tax' field to avoid precedence conflicts in Holded.
	 *
	 * @param object $item Item object.
	 * @param object $tax Tax object.
	 *
	 * @return array
	 */
	private static function get_taxes( $item, $tax = null ) {
		$item_taxes = array();

		if ( empty( $tax ) ) {
			$tax = new \WC_Tax();
		}

		// Get the taxes applied to the line of the order
		$item_tax_data = $item->get_taxes();

		if ( ! empty( $item_tax_data['total'] ) && is_array( $item_tax_data['total'] ) ) {
			$tax_rate_ids = array_keys( $item_tax_data['total'] );

			$tax_rate_id_from_item = $tax_rate_ids[0];

			// Get the KEY of text configured in the plugin (Database)
			$tax_key = '';
			if ( class_exists( __NAMESPACE__ . '\\TAXES' ) ) {
				$tax_key = TAXES::get_tax_types_map( $tax_rate_id_from_item );
			}

			if ( ! empty( $tax_key ) ) {
				$item_taxes['taxes'] = array( trim( $tax_key ) );
			} else {
				$item_taxes['tax'] = ! empty( $item_tax_data['total'][ $tax_rate_id_from_item ] ) ? (float) number_format( (float) $item_tax_data['total'][ $tax_rate_id_from_item ], 2, '.', '' ) : 0;
			}
		}

		return $item_taxes;
	}

	/**
	 * Generate order refund data
	 *
	 * @param array  $settings Settings plugin.
	 * @param string $refund_id Refund id.
	 * @param array  $args Args.
	 *
	 * @return array
	 */
	public static function generate_order_refund_data( $settings, $refund_id, $args ) {
		$refund         = wc_get_order( $refund_id );
		$order          = wc_get_order( $refund->get_parent_id() );
		$order_label_id = self::generate_label_id( $order->get_id() );
		$prefix         = self::generate_prefix();

		// Check if contact has VAT number.
		$contact_vat = self::get_billing_vat( $order );
		if ( empty( $contact_vat ) ) {
			return array(
				'error'  => true,
				'status' => 'error',
				'message' => __( 'Cannot create refund: Contact does not have a VAT number', 'woocommerce-es' ),
			);
		}

		$refunded_by_id   = $refund->get_refunded_by();
		$refunded_by_user = ! empty( $refunded_by_id ) ? get_userdata( $refunded_by_id ) : null;
		$refunded_by_name = $refunded_by_user ? $refunded_by_user->display_name : __( 'Unknown', 'woocommerce-es' );

		$notes = sprintf(
			/* translators: 1: Refunded by 2: Refund reason 3: Order label id */
			__( 'Refunded by: %1$s - %2$s from order %3$s', 'woocommerce-es' ),
			$refunded_by_name,
			$refund->get_reason(),
			$order_label_id
		);

		// Holded reuses/overwrites the existing draft document for a repeated
		// woocommerceOrderId instead of creating a new one. Since one order can
		// have several partial refunds, each must get its own id here (the
		// refund's, not the parent order's) or a second refund would silently
		// clobber the first one's credit note in Holded.
		$refund_label_id = self::generate_label_id( $refund->get_id() );

		$refund_data = array(
			'contactCode'          => $contact_vat,
			'woocommerceOrderId'   => $refund_label_id,
			'woocommerceReference' => $prefix . $order_label_id . '-R' . $refund_label_id,
			'date'                 => strtotime( $refund->get_date_created()->date( 'Y-m-d H:i:s' ) ),
			'notes'                => $notes,
			'currency'             => $order->get_currency(),
			'approveDoc'           => false,
		);

		// Approve document.
		if ( self::should_approve_document( $settings ) ) {
			$refund_data['approveDoc'] = true;
		}

		$refund_data['items'] = self::generate_refund_items( $order, $refund, $args );

		return array(
			'refund_data' => $refund_data,
			'order'       => $order,
			'refund'      => $refund,
		);
	}

	/**
	 * Generate refund items
	 *
	 * @param object $order Order object.
	 * @param object $refund Refund object.
	 * @param array  $args Refund args.
	 *
	 * @return array
	 */
	public static function generate_refund_items( $order, $refund, $args ) {
		$items = array();
		foreach ( $args['line_items'] as $item_id => $item ) {
			if ( 0 === (int) $item['qty'] ) {
				continue;
			}
			$order_item = $order->get_item( $item_id );
			if ( ! $order_item ) {
				continue;
			}

			$product = $order_item->get_product();
			if ( ! $product ) {
				continue;
			}

			$item_data = array(
				'name'     => $product->get_name(),
				'sku'      => $product->get_sku(),
				'units'    => $item['qty'],
				'subtotal' => $item['refund_total'],
			);

			$item_data = array_merge(
				$item_data,
				self::get_taxes( $order_item )
			);

			$items[] = $item_data;
		}
		return $items;
	}

	/**
	 * Which VAT field has priority: 'billing' (default and fallback) or 'shipping'.
	 *
	 * @return string
	 */
	public static function get_vat_priority() {
		$settings = get_option( 'connect_ecommerce_public' );
		$priority = is_array( $settings ) && isset( $settings['vat_priority'] ) ? $settings['vat_priority'] : 'billing';
		return 'shipping' === $priority ? 'shipping' : 'billing';
	}

	/**
	 * Moves shipping VAT slugs first when shipping has priority. Billing slugs stay as fallback.
	 *
	 * @param array $slugs Meta keys or field slugs.
	 * @return array
	 */
	public static function prioritize_vat_slugs( $slugs ) {
		$slugs = array_values( (array) $slugs );
		if ( 'shipping' !== self::get_vat_priority() ) {
			return $slugs;
		}
		$shipping = array();
		$others   = array();
		foreach ( $slugs as $slug ) {
			if ( is_string( $slug ) && false !== strpos( $slug, 'shipping' ) ) {
				$shipping[] = $slug;
			} else {
				$others[] = $slug;
			}
		}
		return array_merge( $shipping, $others );
	}

	/**
	 * Gets Billing VAT info from order
	 *
	 * @param object $order         Order object to get info.
	 * @param bool   $exclude_blocks True to ignore the Blocks fields (namespaced keys) and the shipping keys, e.g. to show only classic/legacy billing values.
	 *
	 * @return string
	 */
	public static function get_billing_vat( $order, $exclude_blocks = false ) {
		$contact_code = '';
		if ( ! is_object( $order ) || ! is_callable( array( $order, 'get_meta' ) ) ) {
			return $contact_code;
		}

		/**
		 * Filters the order meta keys checked, in order, to find the billing VAT number.
		 *
		 * Lets stores add custom keys, e.g. the ones used by a VAT plugin they migrated from.
		 *
		 * @param array  $vat_field_slugs Meta keys or field slugs.
		 * @param object $order           Order object.
		 */
		$vat_field_slugs = (array) apply_filters( 'conecom_vat_field_slugs', CONECOM_VAT_FIELD_SLUGS, $order );
		$vat_field_slugs = self::prioritize_vat_slugs( $vat_field_slugs );
		if ( $exclude_blocks ) {
			$vat_field_slugs = array_filter(
				$vat_field_slugs,
				function ( $slug ) {
					return is_string( $slug ) && false === strpos( $slug, '/' ) && false === strpos( $slug, 'shipping' );
				}
			);
		}
		foreach ( $vat_field_slugs as $code_label ) {
			if ( ! is_string( $code_label ) || '' === $code_label ) {
				continue;
			}
			// Slugs already starting with an underscore (or the literal "VAT Number" label)
			// are meta keys as-is; other slugs need the underscore prefix added.
			if ( 'VAT Number' === $code_label || '_' === $code_label[0] ) {
				$meta_keys = array( $code_label );
			} else {
				// Some plugins store the key without the underscore: try it as a fallback.
				$meta_keys = array( '_' . $code_label, $code_label );
			}
			foreach ( $meta_keys as $meta_key ) {
				$contact_code = $order->get_meta( $meta_key );
				if ( ! empty( $contact_code ) ) {
					break 2;
				}
			}
		}
		return sanitize_text_field( $contact_code );
	}

	/**
	 * Whether the order has a value in the checkout Blocks VAT field (billing or shipping).
	 *
	 * @param object $order Order object.
	 *
	 * @return bool
	 */
	public static function has_blocks_vat( $order ) {
		if ( ! is_object( $order ) || ! is_callable( array( $order, 'get_meta' ) ) ) {
			return false;
		}
		foreach ( array( '_wc_billing/connect_ecommerce/billing_vat', '_wc_shipping/connect_ecommerce/billing_vat' ) as $key ) {
			if ( '' !== (string) $order->get_meta( $key ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Gets the billing VAT stored in user meta, including keys left by a previous VAT plugin.
	 *
	 * Read-only: never deletes or migrates the legacy keys.
	 *
	 * @param int $user_id User ID.
	 *
	 * @return string
	 */
	public static function get_user_vat( $user_id ) {
		$user_id = absint( $user_id );
		if ( ! $user_id ) {
			return '';
		}

		// Current key first, then the legacy ones.
		$slugs = array_merge( array( 'billing_vat' ), (array) apply_filters( 'conecom_vat_field_slugs', CONECOM_VAT_FIELD_SLUGS, null ) );
		$keys  = array();
		foreach ( $slugs as $slug ) {
			if ( ! is_string( $slug ) || '' === $slug ) {
				continue;
			}
			$bare   = ltrim( $slug, '_' );
			$keys[] = $slug;
			$keys[] = $bare;
			$keys[] = '_' . $bare;
		}

		foreach( array_unique( $keys ) as $key ) {
			$value = get_user_meta( $user_id, $key, true );
			if ( is_string( $value ) && '' !== trim( $value ) ) {
				return sanitize_text_field( $value );
			}
		}
		return '';
	}

	/**
	 * Generate reference
	 *
	 * @param int $order_id Order id.
	 *
	 * @return int
	 */
	private static function generate_label_id( $order_id ) {
		return is_multisite() ? ( get_current_blog_id() * 100000000 ) + $order_id : $order_id;
	}

	/**
	 * Generate prefix
	 *
	 * @return string
	 */
	private static function generate_prefix() {
		$http_host   = isset( $_SERVER['HTTP_HOST'] ) ? wp_unslash( $_SERVER['HTTP_HOST'] ) : wp_parse_url( home_url(), PHP_URL_HOST );
		$base_domain = basename( sanitize_text_field( (string) $http_host ) );
		$base_domain = str_replace( 'www.', '', $base_domain );
		return $base_domain . '_';
	}

	/**
	 * Sanitize strings for AEAT (VeriFactu) submission.
	 *
	 * - Removes diacritics and special characters.
	 * - Allows only whitelisted characters.
	 * - Collapses spaces and trims edges.
	 * - Truncates to the maximum allowed length.
	 *
	 * @param string      $value     Input string (UTF-8).
	 * @param int         $maxLen    Maximum allowed length (default 120).
	 * @param string      $whitelist Regex character class WITHOUT brackets.
	 * @param string|null $fallback  Value to return if empty after sanitization (null = empty string).
	 * @return string
	 */
	public static function clean_special_chars( string $value, int $maxLen = 120, string $whitelist = 'A-Za-z0-9ÑÇñç &\- ', ?string $fallback = null ): string {
		$value = trim( preg_replace( '/\s+/u', ' ', $value ) );
		if ( $value === '' ) {
			return $fallback ?? '';
		}

		$map   = array(
			'á' => 'a',
			'é' => 'e',
			'í' => 'i',
			'ó' => 'o',
			'ú' => 'u',
			'ñ' => 'ñ',
			'Á' => 'A',
			'É' => 'E',
			'Í' => 'I',
			'Ó' => 'O',
			'Ú' => 'U',
			'Ñ' => 'Ñ',
			'à' => 'a',
			'è' => 'e',
			'ì' => 'i',
			'ò' => 'o',
			'ù' => 'u',
			'À' => 'A',
			'È' => 'E',
			'Ì' => 'I',
			'Ò' => 'O',
			'Ù' => 'U',
			'â' => 'a',
			'ê' => 'e',
			'î' => 'i',
			'ô' => 'o',
			'û' => 'u',
			'Â' => 'A',
			'Ê' => 'E',
			'Î' => 'I',
			'Ô' => 'O',
			'Û' => 'U',
			'ä' => 'a',
			'ë' => 'e',
			'ï' => 'i',
			'ö' => 'o',
			'ü' => 'u',
			'Ä' => 'A',
			'Ë' => 'E',
			'Ï' => 'I',
			'Ö' => 'O',
			'Ü' => 'U',
			'ã' => 'a',
			'õ' => 'o',
			'Ã' => 'A',
			'Õ' => 'O',
			'å' => 'a',
			'Å' => 'A',
			'š' => 's',
			'Š' => 'S',
			'ž' => 'z',
			'Ž' => 'Z',
			'ý' => 'y',
			'Ý' => 'Y',
			'ÿ' => 'y',
			'Ÿ' => 'Y',
			'ø' => 'o',
			'Ø' => 'O',
			'æ' => 'ae',
			'Æ' => 'AE',
			'œ' => 'oe',
			'Œ' => 'OE',
			'ß' => 'ss',
			'ł' => 'l',
			'Ł' => 'L',
			'@' => ' ',
			'#' => ' ',
			'&' => 'Y',
			'ğ' => 'g',
			'Ğ' => 'G',
			'ő' => 'o',
			'Ő' => 'O',
			'Ė' => 'E',
			'ė' => 'e',
			'į' => 'i',
			'Į' => 'I',
		);
		$ascii = strtr( $value, $map );
		$ascii = strtr(
			strtoupper( $ascii ),
			array(
				'ñ' => 'Ñ',
				'ç' => 'Ç',
			)
		);

		// Replace non-whitelisted characters with spaces.
		$ascii = preg_replace( '/[^' . $whitelist . ']/u', ' ', $ascii );

		// Collapse multiple spaces and clean up
		$ascii = preg_replace( '/\s+/', ' ', $ascii );
		$ascii = preg_replace( '/-{2,}/', '-', $ascii );
		$ascii = trim( $ascii, " \t\n\r\0\x0B-" );

		if ( $maxLen > 0 && strlen( $ascii ) > $maxLen ) {
				$ascii = substr( $ascii, 0, $maxLen );
				$ascii = rtrim( $ascii );
		}

		if ( $ascii === '' && $fallback !== null ) {
				return $fallback;
		}

		return $ascii;
	}
}
