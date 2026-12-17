<?php
/**
 * Admin order VAT validation tests
 *
 * @package    WordPress
 * @author     David Perez <david@close.technology>
 * @copyright  2025 CLOSE
 * @version    1.0.0
 */

namespace CLOSE\ConnectEcommerce\Tests\Unit;

use CLOSE\ConnectEcommerce\Admin\Order_VAT_Validation;
use WP_UnitTestCase;

/**
 * Validates the VAT of orders created or edited in the WooCommerce admin.
 */
class AdminOrderVATValidationTest extends WP_UnitTestCase {

	/**
	 * Validator under test.
	 *
	 * @var Order_VAT_Validation
	 */
	private $validator;

	/**
	 * Setup test environment
	 *
	 * @return void
	 */
	public function setUp(): void {
		parent::setUp();

		update_option(
			'connect_ecommerce_public',
			array(
				'vat_show'         => 'yes',
				'vat_vies_enabled' => 'yes',
			)
		);

		$this->validator = new Order_VAT_Validation();
	}

	/**
	 * Tear down test environment
	 *
	 * @return void
	 */
	public function tearDown(): void {
		remove_all_filters( 'conecom_pre_vies_validation' );
		\CLOSE\ConnectEcommerce\Helpers\VAT::clear_cache();

		parent::tearDown();
	}

	/**
	 * Makes VIES answer valid only for the given prefixless number.
	 *
	 * @param string $valid_vat Number VIES accepts.
	 * @return void
	 */
	private function mock_vies( $valid_vat ) {
		\CLOSE\ConnectEcommerce\Helpers\VAT::clear_cache();
		add_filter(
			'conecom_pre_vies_validation',
			function ( $pre, $country, $vat ) use ( $valid_vat ) {
				return array(
					'valid'   => $vat === $valid_vat,
					'message' => 'mock',
				);
			},
			20,
			3
		);
	}

	/**
	 * Creates an order with billing data.
	 *
	 * @param string $vat     Billing VAT.
	 * @param string $country Billing country.
	 * @return \WC_Order
	 */
	private function create_order( $vat, $country ) {
		$order = wc_create_order();
		$order->set_billing_country( $country );
		$order->update_meta_data( '_billing_vat', $vat );
		$order->save();

		return $order;
	}

	/**
	 * A valid billing VAT is saved as validated.
	 */
	public function test_valid_billing_vat_is_saved() {
		$this->mock_vies( 'A28015865' );
		$order = $this->create_order( 'ESA28015865', 'ES' );

		$this->validator->validate_order_vat( $order->get_id() );

		$order = wc_get_order( $order->get_id() );
		$this->assertSame( 'yes', $order->get_meta( '_vat_number_validated' ) );
	}

	/**
	 * An invalid billing VAT is saved as not valid.
	 */
	public function test_invalid_billing_vat_is_saved() {
		$this->mock_vies( 'A28015865' );
		$order = $this->create_order( 'ESX1234', 'ES' );

		$this->validator->validate_order_vat( $order->get_id() );

		$order = wc_get_order( $order->get_id() );
		$this->assertSame( 'no', $order->get_meta( '_vat_number_validated' ) );
	}

	/**
	 * Clearing the VAT removes the previous validation.
	 */
	public function test_empty_vat_clears_previous_validation() {
		$order = $this->create_order( '', 'ES' );
		$order->update_meta_data( '_vat_number_validated', 'yes' );
		$order->update_meta_data( '_vat_validation_result', array( 'valid' => true ) );
		$order->save();

		$this->validator->validate_order_vat( $order->get_id() );

		$order = wc_get_order( $order->get_id() );
		$this->assertSame( '', $order->get_meta( '_vat_number_validated' ) );
		$this->assertSame( '', $order->get_meta( '_vat_validation_result' ) );
	}

	/**
	 * A non-EU VAT is not checked and leaves no status.
	 */
	public function test_non_eu_vat_is_skipped() {
		$this->mock_vies( '123456789' );
		$order = $this->create_order( '123456789', 'CH' );

		$this->validator->validate_order_vat( $order->get_id() );

		$order = wc_get_order( $order->get_id() );
		$this->assertSame( '', $order->get_meta( '_vat_number_validated' ) );
	}

	/**
	 * A VAT written only in shipping is validated with the shipping country.
	 */
	public function test_shipping_vat_uses_shipping_country() {
		$this->mock_vies( '811128135' );
		$order = wc_create_order();
		$order->set_billing_country( 'ES' );
		$order->set_shipping_country( 'DE' );
		$order->update_meta_data( '_shipping_vat', 'DE811128135' );
		$order->save();

		$this->validator->validate_order_vat( $order->get_id() );

		$order = wc_get_order( $order->get_id() );
		$this->assertSame( 'yes', $order->get_meta( '_vat_number_validated' ) );
	}

	/**
	 * Nothing is stored when VIES validation is disabled.
	 */
	public function test_disabled_validation_does_nothing() {
		update_option( 'connect_ecommerce_public', array( 'vat_vies_enabled' => 'no' ) );
		$order = $this->create_order( 'ESA28015865', 'ES' );

		$this->validator->validate_order_vat( $order->get_id() );

		$order = wc_get_order( $order->get_id() );
		$this->assertSame( '', $order->get_meta( '_vat_number_validated' ) );
	}

	/**
	 * Creates a manual order with a VAT already validated by VIES.
	 *
	 * @param string $country Billing country.
	 * @return \WC_Order
	 */
	private function create_validated_order( $country ) {
		update_option( 'woocommerce_default_country', 'ES' );
		$this->mock_vies( '811128135' );
		$order = $this->create_order( $country . '811128135', $country );
		$this->validator->validate_order_vat( $order->get_id() );

		return wc_get_order( $order->get_id() );
	}

	/**
	 * A manual order with a valid EU VAT number from another country is exempt.
	 */
	public function test_manual_order_with_valid_eu_vat_is_exempt() {
		$order = $this->create_validated_order( 'DE' );

		$this->assertTrue( $this->validator->maybe_exempt_order_vat( false, $order ) );
	}

	/**
	 * A domestic order keeps VAT even with a valid number.
	 */
	public function test_manual_domestic_order_is_not_exempt() {
		$order = $this->create_validated_order( 'ES' );

		$this->assertFalse( $this->validator->maybe_exempt_order_vat( false, $order ) );
	}

	/**
	 * An order whose VAT is not valid keeps VAT.
	 */
	public function test_manual_order_with_invalid_vat_is_not_exempt() {
		update_option( 'woocommerce_default_country', 'ES' );
		$this->mock_vies( '000000000' );
		$order = $this->create_order( 'DE811128135', 'DE' );
		$this->validator->validate_order_vat( $order->get_id() );
		$order = wc_get_order( $order->get_id() );

		$this->assertFalse( $this->validator->maybe_exempt_order_vat( false, $order ) );
	}

	/**
	 * Orders that already carry is_vat_exempt (checkout or manual override) are not changed.
	 */
	public function test_existing_is_vat_exempt_meta_is_respected() {
		$order = $this->create_validated_order( 'DE' );
		$order->update_meta_data( 'is_vat_exempt', 'no' );
		$order->save();

		$this->assertFalse( $this->validator->maybe_exempt_order_vat( false, $order ) );
	}

	/**
	 * Recalculating taxes on a manual order with a valid EU VAT leaves no tax.
	 */
	public function test_recalculate_taxes_charges_no_vat_when_exempt() {
		$order = $this->create_validated_order( 'DE' );
		$item  = new \WC_Order_Item_Fee();
		$item->set_name( 'Fee' );
		$item->set_total( 100 );
		$item->set_tax_status( 'taxable' );
		$order->add_item( $item );
		add_filter( 'woocommerce_order_is_vat_exempt', array( $this->validator, 'maybe_exempt_order_vat' ), 10, 2 );

		$order->calculate_taxes();

		$this->assertEquals( 0, $order->get_total_tax() );
	}
}
