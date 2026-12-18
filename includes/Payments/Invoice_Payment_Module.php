<?php
/**
 * Invoice payment module bootstrap: gateway, Checkout block and emails.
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
	 * Register hooks. Called when the plugin file loads, before WooCommerce Blocks registers payment methods.
	 *
	 * @return void
	 */
	public static function init() {
		add_filter( 'woocommerce_payment_gateways', array( __CLASS__, 'add_gateway' ) );
		add_action( 'woocommerce_blocks_payment_method_type_registration', array( __CLASS__, 'register_blocks' ) );
		add_action( 'woocommerce_email_before_order_table', array( __CLASS__, 'email_instructions' ), 10, 3 );
		add_action( 'admin_init', array( __CLASS__, 'redirect_wc_settings' ) );
	}

	/**
	 * Add the gateway to WooCommerce.
	 *
	 * @param array $gateways Gateway classes.
	 *
	 * @return array
	 */
	public static function add_gateway( $gateways ) {
		$gateways[] = Gateway_Invoice::class;

		return $gateways;
	}

	/**
	 * Register the Checkout block integration.
	 *
	 * @param \Automattic\WooCommerce\Blocks\Payments\PaymentMethodRegistry $registry Registry.
	 *
	 * @return void
	 */
	public static function register_blocks( $registry ) {
		if ( class_exists( '\Automattic\WooCommerce\Blocks\Payments\Integrations\AbstractPaymentMethodType' ) ) {
			$registry->register( new Gateway_Invoice_Blocks() );
		}
	}

	/**
	 * Add the instructions to customer emails of invoice orders.
	 *
	 * @param \WC_Order $order         Order.
	 * @param bool      $sent_to_admin Sent to admin.
	 * @param bool      $plain_text    Plain text email.
	 *
	 * @return void
	 */
	public static function email_instructions( $order, $sent_to_admin, $plain_text = false ) {
		if ( $sent_to_admin || ! $order instanceof \WC_Order || INVOICE_PAYMENT::GATEWAY_ID !== $order->get_payment_method() ) {
			return;
		}

		$gateway = new Gateway_Invoice();
		$text    = $gateway->get_order_instructions( $order );
		if ( '' === $text ) {
			return;
		}

		if ( $plain_text ) {
			echo esc_html( wp_strip_all_tags( $text ) ) . PHP_EOL . PHP_EOL;
		} else {
			echo wp_kses_post( wpautop( wptexturize( $text ) ) );
		}
	}

	/**
	 * "Manage" in WooCommerce → Payments opens the Connect Ecommerce settings tab.
	 *
	 * @return void
	 */
	public static function redirect_wc_settings() {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- Read-only navigation.
		$page    = isset( $_GET['page'] ) ? sanitize_key( wp_unslash( $_GET['page'] ) ) : '';
		$tab     = isset( $_GET['tab'] ) ? sanitize_key( wp_unslash( $_GET['tab'] ) ) : '';
		$section = isset( $_GET['section'] ) ? sanitize_key( wp_unslash( $_GET['section'] ) ) : '';
		// phpcs:enable WordPress.Security.NonceVerification.Recommended

		if ( 'wc-settings' === $page && 'checkout' === $tab && INVOICE_PAYMENT::GATEWAY_ID === $section && current_user_can( 'manage_woocommerce' ) ) {
			wp_safe_redirect( admin_url( 'admin.php?page=connect_ecommerce&tab=general&subtab=invoice_payment' ) );
			exit;
		}
	}
}
