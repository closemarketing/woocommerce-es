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
	 * Module settings.
	 *
	 * @var array
	 */
	private $module_settings = array();

	/**
	 * Construct of class.
	 */
	public function __construct() {
		$this->id                 = INVOICE_PAYMENT::GATEWAY_ID;
		$this->method_title       = __( 'Invoice payment', 'woocommerce-es' );
		$this->method_description = __( 'Let customers pay by invoice with payment terms. Configured in Connect Ecommerce → Settings → Invoice payment.', 'woocommerce-es' );
		$this->has_fields         = false;
		$this->supports           = array( 'products' );
		$this->module_settings    = INVOICE_PAYMENT::get_settings();
		$this->enabled            = $this->module_settings['enabled'];

		$days              = $this->get_current_days();
		$this->title       = INVOICE_PAYMENT::replace_placeholders( $this->module_settings['title'], $days );
		$this->description = INVOICE_PAYMENT::replace_placeholders( $this->module_settings['description'], $days );

		add_action( 'woocommerce_thankyou_' . $this->id, array( $this, 'thankyou_page' ) );
	}

	/**
	 * Payment days for the current context: the cart on the front end, else the default.
	 *
	 * @return int
	 */
	private function get_current_days() {
		$days = ( is_admin() && ! wp_doing_ajax() ) ? null : INVOICE_PAYMENT::get_cart_days();

		return null === $days ? absint( $this->module_settings['default_days'] ) : $days;
	}

	/**
	 * Title with the current payment days. Computed on each call: the cart may load after the gateway.
	 *
	 * @return string
	 */
	public function get_title() {
		$this->title = INVOICE_PAYMENT::replace_placeholders( $this->module_settings['title'], $this->get_current_days() );

		return parent::get_title();
	}

	/**
	 * Description with the current payment days.
	 *
	 * @return string
	 */
	public function get_description() {
		$this->description = INVOICE_PAYMENT::replace_placeholders( $this->module_settings['description'], $this->get_current_days() );

		return parent::get_description();
	}

	/**
	 * The settings live in the Connect Ecommerce page; point there.
	 *
	 * @return void
	 */
	public function admin_options() {
		$url = admin_url( 'admin.php?page=connect_ecommerce&tab=general&subtab=invoice_payment' );
		echo '<h2>' . esc_html( $this->get_method_title() ) . '</h2>';
		echo wp_kses_post( wpautop( $this->get_method_description() ) );
		printf(
			'<p><a class="button button-primary" href="%s">%s</a></p>',
			esc_url( $url ),
			esc_html__( 'Open invoice payment settings', 'woocommerce-es' )
		);
	}

	/**
	 * Available when enabled, the user role is allowed and the cart has an allowed product.
	 *
	 * @return bool
	 */
	public function is_available() {
		if ( 'yes' !== $this->enabled ) {
			return false;
		}

		// Order pay page: the order already holds the terms.
		if ( is_wc_endpoint_url( 'order-pay' ) ) {
			return false;
		}

		if ( ! INVOICE_PAYMENT::user_can_use() ) {
			return false;
		}

		return null !== INVOICE_PAYMENT::get_cart_days();
	}

	/**
	 * Process the payment: set the terms, status and empty the cart.
	 *
	 * @param int $order_id Order ID.
	 *
	 * @return array
	 */
	public function process_payment( $order_id ) {
		$order = wc_get_order( $order_id );
		if ( ! $order ) {
			return array( 'result' => 'failure' );
		}

		$days = INVOICE_PAYMENT::get_order_items_days( $order );
		$days = null === $days ? absint( $this->module_settings['default_days'] ) : $days;

		INVOICE_PAYMENT::set_order_terms( $order, $days );

		$status = $this->module_settings['order_status'];
		$note   = sprintf(
			/* translators: %d: payment days. */
			__( 'Awaiting invoice payment (%d days).', 'woocommerce-es' ),
			$days
		);

		if ( 'processing' === $status ) {
			$order->save();
			$order->payment_complete();
			$order->add_order_note( $note );
		} else {
			$order->update_status( $status, $note );
			wc_maybe_reduce_stock_levels( $order_id );
		}

		if ( WC()->cart ) {
			WC()->cart->empty_cart();
		}

		return array(
			'result'   => 'success',
			'redirect' => $this->get_return_url( $order ),
		);
	}

	/**
	 * Instructions for an order, with its placeholders replaced.
	 *
	 * @param \WC_Order $order Order.
	 *
	 * @return string
	 */
	public function get_order_instructions( $order ) {
		$days = $order->get_meta( INVOICE_PAYMENT::ORDER_DAYS );
		$due  = $order->get_meta( INVOICE_PAYMENT::ORDER_DUE_DATE );

		return INVOICE_PAYMENT::replace_placeholders(
			$this->module_settings['instructions'],
			'' === $days ? null : absint( $days ),
			'' === $due ? null : absint( $due )
		);
	}

	/**
	 * Output instructions on the thank-you page.
	 *
	 * @param int $order_id Order ID.
	 *
	 * @return void
	 */
	public function thankyou_page( $order_id ) {
		$order = wc_get_order( $order_id );
		if ( $order ) {
			$text = $this->get_order_instructions( $order );
			if ( '' !== $text ) {
				echo wp_kses_post( wpautop( wptexturize( $text ) ) );
			}
		}
	}
}
