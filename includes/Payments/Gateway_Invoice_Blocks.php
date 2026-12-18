<?php
/**
 * Invoice payment integration for the Checkout block.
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
	 * Payment method name, matching the gateway ID.
	 *
	 * @var string
	 */
	protected $name = INVOICE_PAYMENT::GATEWAY_ID;

	/**
	 * Load settings.
	 *
	 * @return void
	 */
	public function initialize() {
		$this->settings = INVOICE_PAYMENT::get_settings();
	}

	/**
	 * Whether the payment method is active. Cart rules are checked by the gateway on the server.
	 *
	 * @return bool
	 */
	public function is_active() {
		return 'yes' === ( $this->settings['enabled'] ?? 'no' );
	}

	/**
	 * Script handles for the Checkout block.
	 *
	 * @return array
	 */
	public function get_payment_method_script_handles() {
		wp_register_script(
			'conecom-invoice-payment-blocks',
			CONECOM_PLUGIN_URL . 'includes/assets/invoice-payment-blocks.js',
			array( 'wc-blocks-registry', 'wc-settings', 'wp-element', 'wp-html-entities' ),
			CONECOM_VERSION,
			true
		);

		return array( 'conecom-invoice-payment-blocks' );
	}

	/**
	 * Data passed to the script.
	 *
	 * @return array
	 */
	public function get_payment_method_data() {
		$days = INVOICE_PAYMENT::get_cart_days();
		$days = null === $days ? absint( $this->settings['default_days'] ) : $days;

		return array(
			'title'       => INVOICE_PAYMENT::replace_placeholders( $this->settings['title'], $days ),
			'description' => INVOICE_PAYMENT::replace_placeholders( $this->settings['description'], $days ),
			'supports'    => array( 'products' ),
		);
	}
}
