<?php
/**
 * Invoice payment rules: settings, product resolution, cart days and due dates.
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
	/**
	 * Option name for the module settings.
	 *
	 * @var string
	 */
	const OPTION = 'connect_ecommerce_invoice_payment';

	/**
	 * Payment gateway ID.
	 *
	 * @var string
	 */
	const GATEWAY_ID = 'conecom_invoice';

	/**
	 * Product and term meta key for the mode (inherit, allow, deny).
	 *
	 * @var string
	 */
	const META_MODE = '_conecom_invoice_mode';

	/**
	 * Product and term meta key for the payment days.
	 *
	 * @var string
	 */
	const META_DAYS = '_conecom_invoice_days';

	/**
	 * Order meta key for the payment days.
	 *
	 * @var string
	 */
	const ORDER_DAYS = '_invoice_payment_due_days';

	/**
	 * Order meta key for the due date (Unix timestamp).
	 *
	 * @var string
	 */
	const ORDER_DUE_DATE = '_invoice_payment_due_date';

	/**
	 * Role key used for customers without an account.
	 *
	 * @var string
	 */
	const GUEST_ROLE = 'guest';

	/**
	 * Allowed order statuses after checkout.
	 *
	 * @var array
	 */
	const ORDER_STATUSES = array( 'on-hold', 'pending', 'processing' );

	/**
	 * Default settings.
	 *
	 * @return array
	 */
	public static function get_defaults() {
		return array(
			'enabled'      => 'no',
			'title'        => __( 'Invoice payment ({days} days)', 'woocommerce-es' ),
			'description'  => __( 'Pay by bank transfer within {days} days of receiving the invoice.', 'woocommerce-es' ),
			'instructions' => __( 'You will receive the invoice by email. Payment due on {due_date}.', 'woocommerce-es' ),
			'order_status' => 'on-hold',
			'allow_all'    => 'no',
			'default_days' => 30,
			'roles'        => array(),
		);
	}

	/**
	 * Get the module settings merged with defaults.
	 *
	 * @return array
	 */
	public static function get_settings() {
		$saved = get_option( self::OPTION, array() );
		$saved = is_array( $saved ) ? $saved : array();

		return array_merge( self::get_defaults(), $saved );
	}

	/**
	 * Sanitize the settings submitted from the settings page.
	 *
	 * @param mixed $input Raw input.
	 *
	 * @return array
	 */
	public static function sanitize_settings( $input ) {
		$input    = is_array( $input ) ? $input : array();
		$defaults = self::get_defaults();

		$status = isset( $input['order_status'] ) ? sanitize_key( $input['order_status'] ) : $defaults['order_status'];
		$roles  = isset( $input['roles'] ) && is_array( $input['roles'] ) ? array_map( 'sanitize_key', $input['roles'] ) : array();
		$days   = isset( $input['default_days'] ) ? absint( $input['default_days'] ) : $defaults['default_days'];

		return array(
			'enabled'      => ! empty( $input['enabled'] ) && 'no' !== $input['enabled'] ? 'yes' : 'no',
			'title'        => isset( $input['title'] ) ? sanitize_text_field( $input['title'] ) : $defaults['title'],
			'description'  => isset( $input['description'] ) ? sanitize_textarea_field( $input['description'] ) : $defaults['description'],
			'instructions' => isset( $input['instructions'] ) ? sanitize_textarea_field( $input['instructions'] ) : $defaults['instructions'],
			'order_status' => in_array( $status, self::ORDER_STATUSES, true ) ? $status : $defaults['order_status'],
			'allow_all'    => ! empty( $input['allow_all'] ) && 'no' !== $input['allow_all'] ? 'yes' : 'no',
			'default_days' => $days > 0 ? $days : $defaults['default_days'],
			'roles'        => array_values( array_unique( array_filter( $roles ) ) ),
		);
	}

	/**
	 * Whether the gateway is switched on.
	 *
	 * @return bool
	 */
	public static function is_enabled() {
		return 'yes' === self::get_settings()['enabled'];
	}

	/**
	 * Normalize a stored mode value.
	 *
	 * @param mixed $mode Stored value.
	 *
	 * @return string inherit|allow|deny.
	 */
	public static function normalize_mode( $mode ) {
		return in_array( $mode, array( 'allow', 'deny' ), true ) ? $mode : 'inherit';
	}

	/**
	 * Normalize stored days: a positive integer, or 0 when empty (inherit).
	 *
	 * @param mixed $days Stored value.
	 *
	 * @return int
	 */
	public static function normalize_days( $days ) {
		return '' === $days || null === $days ? 0 : absint( $days );
	}

	/**
	 * Resolve the invoice payment rule of a product.
	 *
	 * Order: product › categories › global. The first level that is not
	 * "inherit" decides; a variation uses its parent. Empty days fall back to
	 * the categories' days and then to the global default.
	 *
	 * @param \WC_Product|int $product Product object or ID.
	 *
	 * @return array{allowed: bool, days: int, source: string}
	 */
	public static function get_product_rule( $product ) {
		$settings     = self::get_settings();
		$default_days = absint( $settings['default_days'] );
		$product_id   = $product instanceof \WC_Product ? $product->get_id() : absint( $product );

		if ( $product instanceof \WC_Product && $product->get_parent_id() ) {
			$product_id = $product->get_parent_id();
		} elseif ( ! $product instanceof \WC_Product && 'product_variation' === get_post_type( $product_id ) ) {
			$product_id = (int) wp_get_post_parent_id( $product_id );
		}

		// Categories: any "allow" wins and brings the highest days set on them.
		$cat_mode = 'inherit';
		$cat_days = 0;
		$terms    = $product_id ? get_the_terms( $product_id, 'product_cat' ) : array();
		if ( is_array( $terms ) ) {
			foreach ( $terms as $term ) {
				$term_mode = self::normalize_mode( get_term_meta( $term->term_id, self::META_MODE, true ) );
				if ( 'deny' === $term_mode ) {
					$cat_mode = 'allow' === $cat_mode ? 'allow' : 'deny';
					continue;
				}
				$term_days = self::normalize_days( get_term_meta( $term->term_id, self::META_DAYS, true ) );
				if ( 'allow' === $term_mode ) {
					$cat_mode = 'allow';
				}
				$cat_days = max( $cat_days, $term_days );
			}
		}

		$product_mode = self::normalize_mode( get_post_meta( $product_id, self::META_MODE, true ) );
		$product_days = self::normalize_days( get_post_meta( $product_id, self::META_DAYS, true ) );
		$days         = $product_days ? $product_days : ( $cat_days ? $cat_days : $default_days );

		if ( 'inherit' !== $product_mode ) {
			return array(
				'allowed' => 'allow' === $product_mode,
				'days'    => $days,
				'source'  => 'product',
			);
		}

		if ( 'inherit' !== $cat_mode ) {
			return array(
				'allowed' => 'allow' === $cat_mode,
				'days'    => $cat_days ? $cat_days : $default_days,
				'source'  => 'category',
			);
		}

		return array(
			'allowed' => 'yes' === $settings['allow_all'],
			'days'    => $default_days,
			'source'  => 'global',
		);
	}

	/**
	 * Payment days for a set of products: the highest among those that allow
	 * invoice payment, or null when none does.
	 *
	 * @param array $products Products (objects or IDs).
	 *
	 * @return int|null
	 */
	public static function get_days_for_products( $products ) {
		$days = null;
		foreach ( (array) $products as $product ) {
			$rule = self::get_product_rule( $product );
			if ( $rule['allowed'] ) {
				$days = max( (int) $days, $rule['days'] );
			}
		}

		return $days;
	}

	/**
	 * Payment days for the current cart.
	 *
	 * @return int|null
	 */
	public static function get_cart_days() {
		if ( ! function_exists( 'WC' ) || ! WC()->cart ) {
			return null;
		}

		$products = array();
		foreach ( WC()->cart->get_cart() as $item ) {
			if ( ! empty( $item['data'] ) ) {
				$products[] = $item['data'];
			}
		}

		return self::get_days_for_products( $products );
	}

	/**
	 * Payment days for an order, from its line items.
	 *
	 * @param \WC_Order $order Order.
	 *
	 * @return int|null
	 */
	public static function get_order_items_days( $order ) {
		$products = array();
		foreach ( $order->get_items() as $item ) {
			if ( $item instanceof \WC_Order_Item_Product ) {
				$id = $item->get_variation_id() ? $item->get_variation_id() : $item->get_product_id();
				if ( $id ) {
					$products[] = $id;
				}
			}
		}

		return self::get_days_for_products( $products );
	}

	/**
	 * Whether a user may use invoice payment, by role.
	 *
	 * No roles selected: every logged-in user. Guests only when "guest" is selected.
	 *
	 * @param \WP_User|null $user User, or null for the current one.
	 *
	 * @return bool
	 */
	public static function user_can_use( $user = null ) {
		$user  = null === $user ? wp_get_current_user() : $user;
		$roles = (array) self::get_settings()['roles'];
		$guest = ! $user || ! $user->exists();

		if ( $guest ) {
			return in_array( self::GUEST_ROLE, $roles, true );
		}

		$roles = array_diff( $roles, array( self::GUEST_ROLE ) );
		if ( empty( $roles ) ) {
			return true;
		}

		return (bool) array_intersect( $roles, (array) $user->roles );
	}

	/**
	 * Due date timestamp from a start date and payment days.
	 *
	 * @param int $days Payment days.
	 * @param int $from Start timestamp.
	 *
	 * @return int
	 */
	public static function calculate_due_date( $days, $from ) {
		return (int) $from + absint( $days ) * DAY_IN_SECONDS;
	}

	/**
	 * Replace {days} and {due_date} placeholders.
	 *
	 * @param string   $text     Text with placeholders.
	 * @param int|null $days     Payment days.
	 * @param int|null $due_date Due date timestamp.
	 *
	 * @return string
	 */
	public static function replace_placeholders( $text, $days = null, $due_date = null ) {
		if ( null === $due_date && null !== $days ) {
			$due_date = self::calculate_due_date( $days, time() );
		}

		return strtr(
			(string) $text,
			array(
				'{days}'     => null === $days ? '' : (string) absint( $days ),
				'{due_date}' => null === $due_date ? '' : date_i18n( get_option( 'date_format' ), $due_date ),
			)
		);
	}

	/**
	 * Store payment days and due date on an order.
	 *
	 * @param \WC_Order $order Order.
	 * @param int       $days  Payment days.
	 *
	 * @return void
	 */
	public static function set_order_terms( $order, $days ) {
		$created = $order->get_date_created();
		$from    = $created ? $created->getTimestamp() : time();

		$order->update_meta_data( self::ORDER_DAYS, absint( $days ) );
		$order->update_meta_data( self::ORDER_DUE_DATE, self::calculate_due_date( $days, $from ) );
	}

	/**
	 * Payment terms keys for the order data sent to connectors.
	 *
	 * @param \WC_Order $order Order.
	 *
	 * @return array Empty when the order was not paid by invoice.
	 */
	public static function get_order_sync_data( $order ) {
		if ( self::GATEWAY_ID !== $order->get_payment_method() ) {
			return array();
		}

		$days = $order->get_meta( self::ORDER_DAYS );
		$due  = $order->get_meta( self::ORDER_DUE_DATE );
		if ( '' === $days || '' === $due ) {
			return array();
		}

		return array(
			'paymentDays' => absint( $days ),
			'dueDate'     => absint( $due ),
		);
	}
}
