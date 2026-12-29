<?php
/**
 * Invoice payment rules: settings, product terms, cart terms and order due dates.
 *
 * @package    WordPress
 * @author     Closetechnology
 */

namespace CLOSE\ConnectEcommerce\Helpers;

defined( 'ABSPATH' ) || exit;

/**
 * Class INVOICE_PAYMENT.
 */
class INVOICE_PAYMENT {
	const OPTION         = 'connect_ecommerce_invoice_payment';
	const GATEWAY_ID     = 'conecom_invoice';
	const GUEST_ROLE     = 'guest';
	const ORDER_STATUSES = array( 'on-hold', 'pending', 'processing' );

	/**
	 * Meta keys shared by products and product categories.
	 */
	const META_MODE = '_conecom_invoice_mode';
	const META_DAYS = '_conecom_invoice_days';

	/**
	 * Date the payment days are counted from.
	 */
	const FROM_INVOICE = 'invoice';
	const FROM_ORDER   = 'order';

	/**
	 * Order meta keys.
	 */
	const ORDER_DAYS     = '_conecom_invoice_payment_days';
	const ORDER_DUE_FROM = '_conecom_invoice_payment_due_from';

	/**
	 * Default settings.
	 *
	 * @return array
	 */
	public static function get_defaults() {
		return array(
			'enabled'      => 'no',
			'title'        => __( 'Invoice payment ({days} days)', 'woocommerce-es' ),
			'description'  => __( 'Pay by bank transfer. Payment due: {due_date}.', 'woocommerce-es' ),
			'instructions' => __( 'You will receive the invoice by email. Payment due: {due_date}.', 'woocommerce-es' ),
			'order_status' => 'on-hold',
			'allow_all'    => 'no',
			'default_days' => 30,
			'due_from'     => self::FROM_INVOICE,
			'roles'        => array(),
		);
	}

	/**
	 * Settings merged with the defaults.
	 *
	 * @return array
	 */
	public static function get_settings() {
		$saved = get_option( self::OPTION, array() );
		return array_merge( self::get_defaults(), is_array( $saved ) ? $saved : array() );
	}

	/**
	 * Whether the module is enabled.
	 *
	 * Reads the option directly because it runs before translations can be loaded.
	 *
	 * @return bool
	 */
	public static function is_enabled() {
		$saved = get_option( self::OPTION, array() );
		return is_array( $saved ) && 'yes' === ( $saved['enabled'] ?? 'no' );
	}

	/**
	 * Sanitizes the settings form.
	 *
	 * @param mixed $input Raw input.
	 * @return array
	 */
	public static function sanitize_settings( $input ) {
		$input    = is_array( $input ) ? $input : array();
		$defaults = self::get_defaults();
		$status   = $input['order_status'] ?? '';
		$roles    = array_map( 'sanitize_text_field', array_filter( (array) ( $input['roles'] ?? array() ), 'is_string' ) );
		$valid    = array_merge( array_keys( wp_roles()->get_names() ), array( self::GUEST_ROLE ) );
		$title    = sanitize_text_field( $input['title'] ?? '' );
		$days     = self::normalize_days( $input['default_days'] ?? 0 );

		return array(
			'enabled'      => 'yes' === ( $input['enabled'] ?? 'no' ) ? 'yes' : 'no',
			'title'        => '' !== $title ? $title : $defaults['title'],
			'description'  => sanitize_textarea_field( $input['description'] ?? $defaults['description'] ),
			'instructions' => sanitize_textarea_field( $input['instructions'] ?? $defaults['instructions'] ),
			'order_status' => in_array( $status, self::ORDER_STATUSES, true ) ? $status : $defaults['order_status'],
			'allow_all'    => 'yes' === ( $input['allow_all'] ?? 'no' ) ? 'yes' : 'no',
			'default_days' => $days ? $days : $defaults['default_days'],
			'due_from'     => self::normalize_due_from( $input['due_from'] ?? '' ),
			'roles'        => array_values( array_intersect( $valid, $roles ) ),
		);
	}

	/**
	 * Normalizes the date the payment days are counted from.
	 *
	 * @param mixed $due_from Raw value.
	 * @return string
	 */
	public static function normalize_due_from( $due_from ) {
		return self::FROM_ORDER === $due_from ? self::FROM_ORDER : self::FROM_INVOICE;
	}

	/**
	 * Normalizes a stored or submitted mode.
	 *
	 * @param mixed $mode Mode.
	 * @return string inherit, allow or deny.
	 */
	public static function normalize_mode( $mode ) {
		return in_array( $mode, array( 'allow', 'deny' ), true ) ? $mode : 'inherit';
	}

	/**
	 * Normalizes payment days. Zero means "not set".
	 *
	 * @param mixed $days Days.
	 * @return int
	 */
	public static function normalize_days( $days ) {
		return is_numeric( $days ) ? max( 0, (int) $days ) : 0;
	}

	/**
	 * Resolves whether a product can be paid by invoice and in how many days.
	 *
	 * Product, then categories, then global: the first level that is not "inherit" decides.
	 * Days follow the same order, skipping the levels that leave them empty.
	 *
	 * @param int $product_id Product or variation ID. Variations use their parent.
	 * @return array{allowed: bool, days: int}
	 */
	public static function get_product_rule( $product_id ) {
		$product_id = absint( $product_id );
		if ( 'product_variation' === get_post_type( $product_id ) ) {
			$product_id = (int) wp_get_post_parent_id( $product_id );
		}

		$rule = self::get_inherited_rule( $product_id );
		$mode = self::normalize_mode( get_post_meta( $product_id, self::META_MODE, true ) );
		$days = self::normalize_days( get_post_meta( $product_id, self::META_DAYS, true ) );

		return array(
			'allowed' => 'inherit' === $mode ? $rule['allowed'] : 'allow' === $mode,
			'days'    => $days ? $days : $rule['days'],
		);
	}

	/**
	 * Rule that a product gets from its categories and the global settings, without its own values.
	 *
	 * @param int $product_id Product ID.
	 * @return array{allowed: bool, days: int}
	 */
	public static function get_inherited_rule( $product_id ) {
		$settings = self::get_settings();
		$category = self::get_category_rule( $product_id );

		return array(
			'allowed' => 'inherit' === $category['mode'] ? 'yes' === $settings['allow_all'] : 'allow' === $category['mode'],
			'days'    => $category['days'] ? $category['days'] : (int) $settings['default_days'],
		);
	}

	/**
	 * Combines the rules of all the categories of a product.
	 *
	 * Any category that allows it wins, and the highest days apply.
	 *
	 * @param int $product_id Product ID.
	 * @return array{mode: string, days: int}
	 */
	private static function get_category_rule( $product_id ) {
		$rule  = array(
			'mode' => 'inherit',
			'days' => 0,
		);
		$terms = get_the_terms( $product_id, 'product_cat' );
		if ( ! is_array( $terms ) ) {
			return $rule;
		}

		foreach ( $terms as $term ) {
			$mode = self::normalize_mode( get_term_meta( $term->term_id, self::META_MODE, true ) );
			if ( 'deny' === $mode ) {
				$rule['mode'] = 'inherit' === $rule['mode'] ? 'deny' : $rule['mode'];
				continue;
			}
			if ( 'allow' === $mode ) {
				$rule['mode'] = 'allow';
			}
			$rule['days'] = max( $rule['days'], self::normalize_days( get_term_meta( $term->term_id, self::META_DAYS, true ) ) );
		}

		return $rule;
	}

	/**
	 * Finds the product with the highest payment days among those that allow it.
	 *
	 * @param int[] $product_ids Product IDs.
	 * @return array{product_id: int, days: int}|null Null when no product allows it.
	 */
	public static function get_highest_terms( $product_ids ) {
		$terms = null;
		foreach ( array_unique( $product_ids ) as $product_id ) {
			$rule = self::get_product_rule( $product_id );
			if ( $rule['allowed'] && ( null === $terms || $rule['days'] > $terms['days'] ) ) {
				$terms = array(
					'product_id' => $product_id,
					'days'       => $rule['days'],
				);
			}
		}
		return $terms;
	}

	/**
	 * Payment days of the current cart.
	 *
	 * @return int|null Null when no product allows it.
	 */
	public static function get_cart_days() {
		$cart = function_exists( 'WC' ) ? WC()->cart : null;
		if ( ! $cart ) {
			return null;
		}
		$terms = self::get_highest_terms( array_column( $cart->get_cart(), 'product_id' ) );
		return $terms ? $terms['days'] : null;
	}

	/**
	 * Product that sets the payment days of an order.
	 *
	 * @param \WC_Order $order Order.
	 * @return array{product_id: int, days: int}|null
	 */
	public static function get_order_items_terms( $order ) {
		$product_ids = array();
		foreach ( $order->get_items() as $item ) {
			if ( $item instanceof \WC_Order_Item_Product && $item->get_product_id() ) {
				$product_ids[] = $item->get_product_id();
			}
		}
		return self::get_highest_terms( $product_ids );
	}

	/**
	 * Whether the role of a user allows invoice payment.
	 *
	 * @param \WP_User|null $user User. Defaults to the current one.
	 * @return bool
	 */
	public static function user_can_use( $user = null ) {
		$user  = $user ? $user : wp_get_current_user();
		$roles = (array) self::get_settings()['roles'];

		if ( ! $user->exists() ) {
			return in_array( self::GUEST_ROLE, $roles, true );
		}

		$roles = array_diff( $roles, array( self::GUEST_ROLE ) );
		return empty( $roles ) || ! empty( array_intersect( $roles, (array) $user->roles ) );
	}

	/**
	 * Calculates the due date.
	 *
	 * @param int    $days Payment days.
	 * @param string $from Start date (Y-m-d).
	 * @return string Y-m-d.
	 */
	public static function calculate_due_date( $days, $from ) {
		return ( new \DateTimeImmutable( $from, wp_timezone() ) )
			->modify( '+' . absint( $days ) . ' days' )
			->format( 'Y-m-d' );
	}

	/**
	 * Timestamp of a date, at noon so the day is the same in the store timezone and in UTC.
	 *
	 * @param string $date Y-m-d.
	 * @return int
	 */
	public static function get_day_timestamp( $date ) {
		return ( new \DateTimeImmutable( $date . ' 12:00:00', wp_timezone() ) )->getTimestamp();
	}

	/**
	 * Date in the site date format.
	 *
	 * @param string $date Y-m-d.
	 * @return string
	 */
	public static function format_date( $date ) {
		return (string) wp_date( get_option( 'date_format' ), self::get_day_timestamp( $date ) );
	}

	/**
	 * Replaces the {days} and {due_date} placeholders.
	 *
	 * @param string $text     Text.
	 * @param int    $days     Payment days.
	 * @param string $due_date Due date (Y-m-d), or empty when it depends on the invoice date.
	 * @return string
	 */
	public static function replace_placeholders( $text, $days, $due_date = '' ) {
		/* translators: %d: payment days. */
		$due_text = $due_date ? self::format_date( $due_date ) : sprintf( __( '%d days from invoice date', 'woocommerce-es' ), absint( $days ) );
		return strtr(
			(string) $text,
			array(
				'{days}'     => (string) absint( $days ),
				'{due_date}' => $due_text,
			)
		);
	}

	/**
	 * Title and description shown at checkout for the current cart.
	 *
	 * @return array{title: string, description: string}
	 */
	public static function get_checkout_texts() {
		$settings = self::get_settings();
		$days     = self::get_cart_days() ?? (int) $settings['default_days'];
		$due_date = self::FROM_ORDER === $settings['due_from'] ? self::calculate_due_date( $days, (string) wp_date( 'Y-m-d' ) ) : '';

		return array(
			'title'       => self::replace_placeholders( $settings['title'], $days, $due_date ),
			'description' => self::replace_placeholders( $settings['description'], $days, $due_date ),
		);
	}

	/**
	 * Whether the order is paid by invoice.
	 *
	 * @param mixed $order Order.
	 * @return bool
	 */
	public static function is_invoice_order( $order ) {
		return $order instanceof \WC_Order && self::GATEWAY_ID === $order->get_payment_method();
	}

	/**
	 * Sets the payment days of an order, without saving it.
	 *
	 * It also keeps the date they are counted from, so later changes in the settings do not
	 * change the due date of existing orders.
	 *
	 * @param \WC_Order $order Order.
	 * @param int       $days  Payment days.
	 * @return void
	 */
	public static function set_order_days( $order, $days ) {
		$order->update_meta_data( self::ORDER_DAYS, absint( $days ) );
		$order->update_meta_data( self::ORDER_DUE_FROM, self::get_order_due_from( $order ) );
		$order->set_payment_method_title( self::replace_placeholders( self::get_settings()['title'], $days, self::get_order_due_date( $order ) ) );
	}

	/**
	 * Date the payment days of an order are counted from.
	 *
	 * @param \WC_Order $order Order.
	 * @return string
	 */
	private static function get_order_due_from( $order ) {
		$due_from = $order->get_meta( self::ORDER_DUE_FROM );
		return self::normalize_due_from( $due_from ? $due_from : self::get_settings()['due_from'] );
	}

	/**
	 * Due date of an order.
	 *
	 * @param \WC_Order $order        Order.
	 * @param string    $invoice_date Invoice date (Y-m-d), or empty when there is no invoice yet.
	 * @return string Y-m-d, or empty when it depends on an invoice that does not exist yet.
	 */
	public static function get_order_due_date( $order, $invoice_date = '' ) {
		$from = $invoice_date;
		if ( self::FROM_ORDER === self::get_order_due_from( $order ) ) {
			$created = $order->get_date_created();
			$from    = (string) wp_date( 'Y-m-d', $created ? $created->getTimestamp() : null );
		}
		return $from ? self::calculate_due_date( self::get_order_days( $order ), $from ) : '';
	}

	/**
	 * Payment days of an order.
	 *
	 * Orders created in the admin may have no days saved: they are resolved from their items.
	 *
	 * @param \WC_Order $order Order.
	 * @return int
	 */
	public static function get_order_days( $order ) {
		$days = self::normalize_days( $order->get_meta( self::ORDER_DAYS ) );
		if ( $days ) {
			return $days;
		}
		$terms = self::get_order_items_terms( $order );
		return $terms ? $terms['days'] : (int) self::get_settings()['default_days'];
	}

	/**
	 * Meta key with the invoice date (Y-m-d, store timezone) sent to a connector.
	 *
	 * It is saved per connector because each one can create its document on a different day.
	 *
	 * @param string $meta_prefix Per-connector prefix for order metadata.
	 * @return string
	 */
	public static function get_invoice_date_key( $meta_prefix ) {
		return '_' . $meta_prefix . '_invoice_date';
	}

	/**
	 * Adds the payment terms to the data sent to the ERP and marks the document as unpaid.
	 *
	 * WooCommerce considers completed orders as paid, but here the customer has not paid yet:
	 * without this, the connector would register a payment in the ERP.
	 *
	 * @param array     $order_data Order data. Its "date" is the invoice date.
	 * @param \WC_Order $order      Order.
	 * @return array
	 */
	public static function add_order_sync_data( $order_data, $order ) {
		if ( ! self::is_invoice_order( $order ) ) {
			return $order_data;
		}

		unset( $order_data['treasuryId'] );
		$order_data['is_paid']     = false;
		$order_data['paymentDays'] = self::get_order_days( $order );

		return self::set_invoice_date( $order_data, $order, (string) wp_date( 'Y-m-d', (int) $order_data['date'] ) );
	}

	/**
	 * Sets the invoice date and its due date.
	 *
	 * @param array     $order_data   Order data.
	 * @param \WC_Order $order        Order.
	 * @param string    $invoice_date Y-m-d.
	 * @return array
	 */
	public static function set_invoice_date( $order_data, $order, $invoice_date ) {
		$order_data['date']    = self::get_day_timestamp( $invoice_date );
		$order_data['dueDate'] = self::get_day_timestamp( self::get_order_due_date( $order, $invoice_date ) );
		return $order_data;
	}
}
