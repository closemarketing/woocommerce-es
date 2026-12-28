<?php
/**
 * Hooks of the invoice payment module: gateway, Checkout block, emails and order cancellation.
 *
 * @package    WordPress
 * @author     Closetechnology
 */

namespace CLOSE\ConnectEcommerce\Payments;

use CLOSE\ConnectEcommerce\Helpers\INVOICE_PAYMENT;

defined( 'ABSPATH' ) || exit;

/**
 * Class Invoice_Payment_Module.
 */
class Invoice_Payment_Module {
	/**
	 * Registers the hooks. Runs when the plugin loads, before WooCommerce Blocks.
	 *
	 * The hooks on existing orders stay active when the module is disabled.
	 *
	 * @return void
	 */
	public static function init() {
		add_filter( 'woocommerce_payment_gateways', array( __CLASS__, 'add_gateway' ) );
		add_action( 'woocommerce_blocks_payment_method_type_registration', array( __CLASS__, 'register_block' ) );
		add_action( 'woocommerce_blocks_loaded', array( __CLASS__, 'register_cart_data' ) );
		add_action( 'admin_init', array( __CLASS__, 'redirect_gateway_settings' ) );

		add_action( 'woocommerce_thankyou_' . INVOICE_PAYMENT::GATEWAY_ID, array( __CLASS__, 'thankyou_instructions' ) );
		add_action( 'woocommerce_email_before_order_table', array( __CLASS__, 'email_instructions' ), 10, 3 );
		add_filter( 'woocommerce_cancel_unpaid_order', array( __CLASS__, 'keep_unpaid_order' ), 10, 2 );
	}

	/**
	 * Adds the gateway, only when the module is enabled.
	 *
	 * @param array $gateways Gateways.
	 * @return array
	 */
	public static function add_gateway( $gateways ) {
		if ( INVOICE_PAYMENT::is_enabled() ) {
			$gateways[] = Gateway_Invoice::class;
		}
		return $gateways;
	}

	/**
	 * Registers the payment method in the Checkout block.
	 *
	 * @param \Automattic\WooCommerce\Blocks\Payments\PaymentMethodRegistry $registry Registry.
	 * @return void
	 */
	public static function register_block( $registry ) {
		if ( INVOICE_PAYMENT::is_enabled() ) {
			$registry->register( new Gateway_Invoice_Blocks() );
		}
	}

	/**
	 * Adds the texts to the cart data, so the Checkout block updates them when the cart changes.
	 *
	 * @return void
	 */
	public static function register_cart_data() {
		if ( ! INVOICE_PAYMENT::is_enabled() || ! function_exists( 'woocommerce_store_api_register_endpoint_data' ) ) {
			return;
		}
		woocommerce_store_api_register_endpoint_data(
			array(
				'endpoint'        => 'cart',
				'namespace'       => INVOICE_PAYMENT::GATEWAY_ID,
				'data_callback'   => array( INVOICE_PAYMENT::class, 'get_checkout_texts' ),
				'schema_callback' => array( __CLASS__, 'get_cart_data_schema' ),
				'schema_type'     => ARRAY_A,
			)
		);
	}

	/**
	 * Schema of the cart data.
	 *
	 * @return array
	 */
	public static function get_cart_data_schema() {
		$text = array(
			'type'     => 'string',
			'context'  => array( 'view', 'edit' ),
			'readonly' => true,
		);
		return array(
			'title'       => array( 'description' => 'Invoice payment title.' ) + $text,
			'description' => array( 'description' => 'Invoice payment description.' ) + $text,
		);
	}

	/**
	 * Sends "Manage" in WooCommerce > Payments to the module settings.
	 *
	 * @return void
	 */
	public static function redirect_gateway_settings() {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- Read-only navigation.
		$page    = isset( $_GET['page'] ) ? sanitize_key( wp_unslash( $_GET['page'] ) ) : '';
		$section = isset( $_GET['section'] ) ? sanitize_key( wp_unslash( $_GET['section'] ) ) : '';
		// phpcs:enable WordPress.Security.NonceVerification.Recommended

		if ( 'wc-settings' === $page && INVOICE_PAYMENT::GATEWAY_ID === $section ) {
			wp_safe_redirect( admin_url( 'admin.php?page=connect_ecommerce&tab=general&subtab=invoice_payment' ) );
			exit;
		}
	}

	/**
	 * Instructions of an order.
	 *
	 * @param \WC_Order $order Order.
	 * @return string
	 */
	private static function get_instructions( $order ) {
		$terms = INVOICE_PAYMENT::get_order_terms( $order );
		return INVOICE_PAYMENT::replace_placeholders( INVOICE_PAYMENT::get_settings()['instructions'], $terms['days'], $terms['due_date'] );
	}

	/**
	 * Shows the instructions on the thank-you page.
	 *
	 * @param int $order_id Order ID.
	 * @return void
	 */
	public static function thankyou_instructions( $order_id ) {
		$order = wc_get_order( $order_id );
		if ( $order ) {
			echo wp_kses_post( wpautop( self::get_instructions( $order ) ) );
		}
	}

	/**
	 * Adds the instructions to the customer emails.
	 *
	 * @param \WC_Order $order         Order.
	 * @param bool      $sent_to_admin Whether the email is for the admin.
	 * @param bool      $plain_text    Whether the email is plain text.
	 * @return void
	 */
	public static function email_instructions( $order, $sent_to_admin, $plain_text = false ) {
		if ( $sent_to_admin || ! INVOICE_PAYMENT::is_invoice_order( $order ) || $order->has_status( array( 'cancelled', 'refunded', 'failed' ) ) ) {
			return;
		}
		$text = self::get_instructions( $order );
		if ( $plain_text ) {
			echo esc_html( $text ) . "\n\n";
		} else {
			echo wp_kses_post( wpautop( $text ) );
		}
	}

	/**
	 * Stops WooCommerce from cancelling pending invoice orders when the hold stock time ends.
	 *
	 * @param bool      $cancel Whether to cancel the order.
	 * @param \WC_Order $order  Order.
	 * @return bool
	 */
	public static function keep_unpaid_order( $cancel, $order ) {
		return INVOICE_PAYMENT::is_invoice_order( $order ) ? false : $cancel;
	}
}
