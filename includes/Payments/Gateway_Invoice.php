<?php
/**
 * Invoice payment gateway.
 *
 * @package    WordPress
 * @author     Closetechnology
 */

namespace CLOSE\ConnectEcommerce\Payments;

use CLOSE\ConnectEcommerce\Helpers\INVOICE_PAYMENT;

defined( 'ABSPATH' ) || exit;

/**
 * Class Gateway_Invoice.
 */
class Gateway_Invoice extends \WC_Payment_Gateway {
	/**
	 * Construct of class.
	 */
	public function __construct() {
		$this->id                 = INVOICE_PAYMENT::GATEWAY_ID;
		$this->method_title       = __( 'Invoice payment', 'woocommerce-es' );
		$this->method_description = __( 'Let customers pay by invoice with payment terms. The invoice is issued by your ERP.', 'woocommerce-es' );
		$this->enabled            = INVOICE_PAYMENT::is_enabled() ? 'yes' : 'no';
		$this->title              = $this->method_title;
	}

	/**
	 * Title with the payment days of the current cart, or of the order open in the admin.
	 *
	 * @return string
	 */
	public function get_title() {
		global $theorder;

		// The order screen prints the gateway title instead of the one saved in the order.
		if ( is_admin() && INVOICE_PAYMENT::is_invoice_order( $theorder ) && $theorder->get_payment_method_title() ) {
			return $theorder->get_payment_method_title();
		}

		$this->title = INVOICE_PAYMENT::get_checkout_texts()['title'];
		return parent::get_title();
	}

	/**
	 * Description with the payment days of the current cart.
	 *
	 * @return string
	 */
	public function get_description() {
		$this->description = INVOICE_PAYMENT::get_checkout_texts()['description'];
		return parent::get_description();
	}

	/**
	 * Keeps the switch in WooCommerce > Payments in step with the module setting.
	 *
	 * @param string $key   Option key.
	 * @param mixed  $value Value.
	 * @return bool
	 */
	public function update_option( $key, $value = '' ) {
		if ( 'enabled' !== $key ) {
			return parent::update_option( $key, $value );
		}
		$settings            = INVOICE_PAYMENT::get_settings();
		$settings['enabled'] = 'yes' === $value ? 'yes' : 'no';
		$this->enabled       = $settings['enabled'];
		return update_option( INVOICE_PAYMENT::OPTION, $settings );
	}

	/**
	 * Available when the role is allowed and at least one cart product allows it.
	 *
	 * @return bool
	 */
	public function is_available() {
		return 'yes' === $this->enabled
			&& ! is_wc_endpoint_url( 'order-pay' )
			&& INVOICE_PAYMENT::user_can_use()
			&& null !== INVOICE_PAYMENT::get_cart_days();
	}

	/**
	 * Saves the payment terms and leaves the order unpaid in the configured status.
	 *
	 * @param int $order_id Order ID.
	 * @return array
	 * @throws \Exception When no product of the order allows invoice payment.
	 */
	public function process_payment( $order_id ) {
		$order = wc_get_order( $order_id );
		$terms = INVOICE_PAYMENT::get_order_items_terms( $order );
		if ( ! $terms ) {
			throw new \Exception( esc_html__( 'Invoice payment is not available for these products.', 'woocommerce-es' ) );
		}

		INVOICE_PAYMENT::set_order_terms( $order, $terms['days'] );

		// Not payment_complete(): the customer has not paid yet.
		$order->update_status(
			INVOICE_PAYMENT::get_settings()['order_status'],
			/* translators: %d: payment days. */
			sprintf( __( 'Awaiting invoice payment (%d days).', 'woocommerce-es' ), $terms['days'] )
		);
		wc_maybe_reduce_stock_levels( $order_id );

		if ( WC()->cart ) {
			WC()->cart->empty_cart();
		}

		return array(
			'result'   => 'success',
			'redirect' => $this->get_return_url( $order ),
		);
	}
}
