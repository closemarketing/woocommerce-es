<?php
/**
 * Invoice payment in the Checkout block.
 *
 * @package    WordPress
 * @author     Closetechnology
 */

namespace CLOSE\ConnectEcommerce\Payments;

use Automattic\WooCommerce\Blocks\Payments\Integrations\AbstractPaymentMethodType;
use CLOSE\ConnectEcommerce\Helpers\INVOICE_PAYMENT;

defined( 'ABSPATH' ) || exit;

/**
 * Class Gateway_Invoice_Blocks.
 */
final class Gateway_Invoice_Blocks extends AbstractPaymentMethodType {
	/**
	 * Payment method name, same as the gateway ID.
	 *
	 * @var string
	 */
	protected $name = INVOICE_PAYMENT::GATEWAY_ID;

	/**
	 * Required by the parent class; the settings are read when needed.
	 *
	 * @return void
	 */
	public function initialize() {}

	/**
	 * Whether the script is loaded. The gateway checks cart and role on the server.
	 *
	 * @return bool
	 */
	public function is_active() {
		return INVOICE_PAYMENT::is_enabled();
	}

	/**
	 * Script handles.
	 *
	 * @return string[]
	 */
	public function get_payment_method_script_handles() {
		wp_register_script(
			'conecom-invoice-payment-blocks',
			CONECOM_PLUGIN_URL . 'includes/assets/invoice-payment-blocks.js',
			array( 'wc-blocks-registry', 'wc-settings', 'wp-data', 'wp-element', 'wp-html-entities' ),
			CONECOM_VERSION,
			true
		);
		return array( 'conecom-invoice-payment-blocks' );
	}

	/**
	 * Initial texts, used until the cart data is loaded.
	 *
	 * @return array
	 */
	public function get_payment_method_data() {
		return INVOICE_PAYMENT::get_checkout_texts();
	}
}
