<?php
/**
 * Validates the VAT number when an order is created or edited in the WooCommerce admin.
 *
 * @package    Connect Ecommerce
 * @author     David Perez <david@close.technology>
 * @copyright  2025 Close Technology
 * @version    1.0.0
 */

namespace CLOSE\ConnectEcommerce\Admin;

use CLOSE\ConnectEcommerce\Helpers\ORDER;
use CLOSE\ConnectEcommerce\Helpers\VAT;

defined( 'ABSPATH' ) || exit;

/**
 * Order VAT validation in admin.
 */
class Order_VAT_Validation {

	/**
	 * Construct of class.
	 */
	public function __construct() {
		// Runs after WooCommerce has saved the order fields (priority 40).
		add_action( 'woocommerce_process_shop_order_meta', array( $this, 'validate_order_vat' ), 60 );

		// Makes "Recalculate" in the order items respect the intra-community VAT exemption.
		add_filter( 'woocommerce_order_is_vat_exempt', array( $this, 'maybe_exempt_order_vat' ), 10, 2 );

		// Instant feedback while editing the order.
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue_scripts' ) );
		add_action( 'wp_ajax_conecom_admin_validate_vat', array( $this, 'ajax_validate_vat' ) );
	}

	/**
	 * Loads the live validation script on the order edit screen.
	 *
	 * @return void
	 */
	public function enqueue_scripts() {
		$screen = get_current_screen();
		if ( ! $screen || ! in_array( $screen->id, array( 'shop_order', wc_get_page_screen_id( 'shop-order' ) ), true ) ) {
			return;
		}

		$settings = get_option( 'connect_ecommerce_public' );
		if ( 'yes' !== ( $settings['vat_vies_enabled'] ?? 'yes' ) ) {
			return;
		}

		$plugin_url = plugin_dir_url( dirname( __DIR__ ) );
		$version    = defined( 'WP_DEBUG' ) && WP_DEBUG ? time() : CONECOM_VERSION;

		wp_enqueue_script( 'conecom-admin-order-vat', $plugin_url . 'includes/assets/admin-order-vat.js', array(), $version, true );
		wp_localize_script(
			'conecom-admin-order-vat',
			'conecomAdminVat',
			array(
				'ajaxUrl' => admin_url( 'admin-ajax.php' ),
				'nonce'   => wp_create_nonce( 'conecom_admin_validate_vat' ),
				'i18n'    => array(
					'checking' => __( 'Validating VAT number...', 'woocommerce-es' ),
					'valid'    => __( 'VAT number is valid', 'woocommerce-es' ),
					'invalid'  => __( 'VAT number is not valid', 'woocommerce-es' ),
					'unverified' => __( 'Could not be verified: VIES service unavailable', 'woocommerce-es' ),
					'unsupported' => __( 'VIES only validates EU VAT numbers', 'woocommerce-es' ),
					'error'    => __( 'Could not validate the VAT number', 'woocommerce-es' ),
				),
			)
		);
	}

	/**
	 * AJAX: validates a VAT number. Read only, it does not touch the cart session or taxes.
	 *
	 * @return void
	 */
	public function ajax_validate_vat() {
		check_ajax_referer( 'conecom_admin_validate_vat', 'security' );

		if ( ! current_user_can( 'edit_shop_orders' ) ) {
			wp_send_json_error( array( 'message' => __( 'Permission denied', 'woocommerce-es' ) ), 403 );
		}

		$vat_number   = isset( $_POST['vat_number'] ) ? sanitize_text_field( wp_unslash( $_POST['vat_number'] ) ) : '';
		$country_code = isset( $_POST['country_code'] ) ? sanitize_text_field( wp_unslash( $_POST['country_code'] ) ) : '';

		if ( '' === trim( $vat_number ) ) {
			wp_send_json_success( array( 'status' => 'empty' ) );
		}

		// VIES only covers EU (and Northern Ireland) VAT numbers.
		if ( ! VAT::is_vies_supported( $vat_number, $country_code ) ) {
			wp_send_json_success( array( 'status' => 'unsupported' ) );
		}

		$result = VAT::validate_vat_number( $vat_number, $country_code );

		wp_send_json_success(
			array(
				'status'  => ! empty( $result['unverified'] ) ? 'unverified' : ( ! empty( $result['valid'] ) ? 'valid' : 'invalid' ),
				'message' => $result['message'] ?? '',
				'service' => $result['service_used'] ?? '',
			)
		);
	}

	/**
	 * Validates the order VAT number and stores the result, like the checkout does.
	 *
	 * @param int $order_id Order ID.
	 * @return void
	 */
	public function validate_order_vat( $order_id ) {
		$settings = get_option( 'connect_ecommerce_public' );
		$enabled  = isset( $settings['vat_vies_enabled'] ) ? $settings['vat_vies_enabled'] : 'yes';
		if ( 'yes' !== $enabled ) {
			return;
		}

		$order = wc_get_order( $order_id );
		if ( ! $order ) {
			return;
		}

		$resolved   = $this->resolve_vat_and_country( $order );
		$vat_number = $resolved['vat'];

		// No VAT number: clear any previous validation.
		if ( empty( $vat_number ) ) {
			$order->delete_meta_data( '_vat_validation_result' );
			$order->delete_meta_data( '_vat_number_validated' );
			$order->delete_meta_data( '_vat_validation_date' );
			$order->save_meta_data();
			return;
		}

		$country_code = $resolved['country'];

		// Non-EU VAT numbers cannot be checked in VIES: keep the order without a validation status.
		if ( ! VAT::is_vies_supported( $vat_number, $country_code ) ) {
			$order->delete_meta_data( '_vat_validation_result' );
			$order->delete_meta_data( '_vat_number_validated' );
			$order->delete_meta_data( '_vat_validation_date' );
			$order->save_meta_data();
			return;
		}

		$validation_result = VAT::validate_vat_number( $vat_number, $country_code );

		// VIES can fail for a moment (rate limit, member state down). Do not replace a definitive
		// result of the same VAT number with "unverified": the order would lose its status on save.
		if ( ! empty( $validation_result['unverified'] ) ) {
			$previous = $order->get_meta( '_vat_validation_result', true );
			$status   = $order->get_meta( '_vat_number_validated', true );
			if ( is_array( $previous ) && in_array( $status, array( 'yes', 'no' ), true ) && $this->is_same_vat_number( $previous, $vat_number ) ) {
				return;
			}
		}

		VAT::save_vat_validation_result( $order_id, $validation_result );
	}

	/**
	 * Applies the B2B intra-community VAT exemption to orders created in the admin.
	 *
	 * WooCommerce only stores the "is_vat_exempt" meta when the order comes from the checkout.
	 * Orders created or edited by hand have no value, so "Recalculate" always charged VAT. Only
	 * orders without that meta are touched: checkout orders and manual overrides keep their value.
	 *
	 * @param bool                      $is_vat_exempt Whether WooCommerce considers the order exempt.
	 * @param \WC_Abstract_Order|mixed $order         Order instance.
	 * @return bool
	 */
	public function maybe_exempt_order_vat( $is_vat_exempt, $order ) {
		if ( $is_vat_exempt || ! $order instanceof \WC_Order || '' !== (string) $order->get_meta( 'is_vat_exempt', true ) ) {
			return $is_vat_exempt;
		}

		if ( 'yes' !== $order->get_meta( '_vat_number_validated', true ) ) {
			return $is_vat_exempt;
		}

		$resolved = $this->resolve_vat_and_country( $order );

		return VAT::should_apply_vat_exemption( $resolved['country'], $resolved['vat'], true );
	}

	/**
	 * Whether a stored validation result belongs to the given VAT number.
	 *
	 * @param array  $result     Stored validation result.
	 * @param string $vat_number VAT number as written in the order, with or without country prefix.
	 * @return bool
	 */
	private function is_same_vat_number( $result, $vat_number ) {
		$stored = VAT::clean_vat_number( ( $result['country_code'] ?? '' ) . ( $result['vat_number'] ?? '' ) );
		$typed  = VAT::clean_vat_number( $vat_number );

		return '' !== $stored && ( $stored === $typed || substr( $stored, 2 ) === $typed );
	}

	/**
	 * Gets the VAT number and country from the address where it was written.
	 *
	 * Billing and shipping are both checked; the configured priority decides which one wins
	 * when both have a value.
	 *
	 * @param \WC_Order $order Order object.
	 * @return array{vat: string, country: string}
	 */
	private function resolve_vat_and_country( $order ) {
		$sources = array(
			'billing'  => array(
				'vat'     => ORDER::get_billing_vat( $order, true ) ?: $this->get_first_meta( $order, array( '_wc_billing/connect_ecommerce/billing_vat' ) ),
				'country' => $order->get_billing_country(),
			),
			'shipping' => array(
				'vat'     => $this->get_first_meta( $order, array( '_shipping_vat', '_wc_shipping/connect_ecommerce/billing_vat' ) ),
				'country' => $order->get_shipping_country(),
			),
		);

		$priority = 'shipping' === ORDER::get_vat_priority() ? array( 'shipping', 'billing' ) : array( 'billing', 'shipping' );
		foreach ( $priority as $type ) {
			if ( '' !== $sources[ $type ]['vat'] ) {
				return $sources[ $type ];
			}
		}

		return array(
			'vat'     => '',
			'country' => $sources['billing']['country'],
		);
	}

	/**
	 * Returns the first non-empty order meta value of a list of keys.
	 *
	 * @param \WC_Order $order Order object.
	 * @param array     $keys  Meta keys.
	 * @return string
	 */
	private function get_first_meta( $order, $keys ) {
		foreach ( $keys as $key ) {
			$value = trim( (string) $order->get_meta( $key, true ) );
			if ( '' !== $value ) {
				return sanitize_text_field( $value );
			}
		}
		return '';
	}
}
