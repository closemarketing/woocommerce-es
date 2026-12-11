<?php
/**
 * Class ShippingZeroTaxTest
 *
 * Command: composer test -- --filter=ShippingZeroTaxTest
 *
 * @package Connect_Ecommerce
 */

use CLOSE\ConnectEcommerce\Helpers\ORDER;
use CLOSE\ConnectEcommerce\Helpers\TAXES;

/**
 * Verifies the opt-in `shipping_zero_tax` setting: a shipping line without tax
 * is sent with the ERP 0% tax (taken from a linked 0% WooCommerce tax rate)
 * only when the setting is enabled.
 *
 * @group woocommerce
 */
class ShippingZeroTaxTest extends WP_UnitTestCase {

	/**
	 * Connector settings.
	 *
	 * @var array
	 */
	protected $settings = array();

	/**
	 * Tax rate ids created during a test, cleaned up in tearDown().
	 *
	 * @var int[]
	 */
	protected $tax_rate_ids = array();

	/**
	 * Set up test environment.
	 */
	public function setUp(): void {
		parent::setUp();

		$this->assertTrue( class_exists( 'WooCommerce' ), 'WooCommerce is not active' );

		$this->settings = array(
			'doctype'   => 'invoice',
			'freeorder' => 'no',
			'ecstatus'  => 'all',
		);
	}

	/**
	 * Clean up any tax rates created during the test.
	 */
	public function tearDown(): void {
		foreach ( $this->tax_rate_ids as $tax_rate_id ) {
			\WC_Tax::_delete_tax_rate( $tax_rate_id );
		}
		$this->tax_rate_ids = array();

		parent::tearDown();
	}

	/**
	 * Creates a tax rate linked to an ERP tax key and tracks it for cleanup.
	 *
	 * @param string $rate         Percentage, e.g. '21.0000'.
	 * @param string $erp_tax_type ERP tax key.
	 * @return int Tax rate id.
	 */
	protected function create_mapped_tax_rate( $rate, $erp_tax_type ) {
		$tax_rate_id = \WC_Tax::_insert_tax_rate(
			array(
				'tax_rate_country'  => 'ES',
				'tax_rate_state'    => '',
				'tax_rate'          => $rate,
				'tax_rate_name'     => 'IVA ' . $rate,
				'tax_rate_priority' => 1,
				'tax_rate_compound' => 0,
				'tax_rate_shipping' => 1,
				'tax_rate_order'    => 0,
				'tax_rate_class'    => '',
			)
		);

		TAXES::update_tax_type( $tax_rate_id, $erp_tax_type );

		$this->tax_rate_ids[] = $tax_rate_id;

		return $tax_rate_id;
	}

	/**
	 * Builds the ERP shipping line of an order with one shipping item.
	 *
	 * @param array $taxes Shipping item taxes (as in WC_Order_Item::get_taxes()), empty for no tax.
	 * @param string $zero_tax_setting Value of the shipping_zero_tax setting, null to leave it unset.
	 * @return array Shipping line sent to the ERP.
	 */
	protected function get_shipping_line( $taxes = array(), $zero_tax_setting = null ) {
		$order = new WC_Order();
		$order->set_billing_email( 'test@example.com' );
		$order->set_billing_country( 'ES' );

		$item = new WC_Order_Item_Shipping();
		$item->set_method_title( 'Test shipping' );
		$item->set_method_id( 'flat_rate' );
		$item->set_total( 5 );
		if ( ! empty( $taxes ) ) {
			$item->set_taxes( array( 'total' => $taxes ) );
		}
		$order->add_item( $item );
		$order->save();

		$settings = $this->settings;
		if ( null !== $zero_tax_setting ) {
			$settings['shipping_zero_tax'] = $zero_tax_setting;
		}

		$order_data = ORDER::generate_order_data( $settings, $order, 'conecom-test' );

		foreach ( $order_data['items'] as $line ) {
			if ( isset( $line['sku'] ) && 'shipping' === $line['sku'] ) {
				return $line;
			}
		}

		$this->fail( 'Shipping line not found in the order data' );
	}

	/**
	 * Default behaviour is unchanged: no tax is sent when the setting is not defined.
	 */
	public function test_untaxed_shipping_sends_no_tax_by_default() {
		$this->create_mapped_tax_rate( '0.0000', 's_iva_0' );

		$line = $this->get_shipping_line();

		$this->assertArrayNotHasKey( 'taxes', $line );
		$this->assertArrayNotHasKey( 'tax', $line );
	}

	/**
	 * Setting explicitly disabled behaves like the default.
	 */
	public function test_untaxed_shipping_sends_no_tax_when_disabled() {
		$this->create_mapped_tax_rate( '0.0000', 's_iva_0' );

		$line = $this->get_shipping_line( array(), 'no' );

		$this->assertArrayNotHasKey( 'taxes', $line );
		$this->assertArrayNotHasKey( 'tax', $line );
	}

	/**
	 * Enabled: the ERP tax linked to the 0% rate is sent.
	 */
	public function test_untaxed_shipping_sends_zero_tax_when_enabled() {
		$this->create_mapped_tax_rate( '21.0000', 's_iva_21' );
		$this->create_mapped_tax_rate( '0.0000', 's_iva_0' );

		$line = $this->get_shipping_line( array(), 'yes' );

		$this->assertSame( array( 's_iva_0' ), $line['taxes'] );
	}

	/**
	 * Enabled but no 0% rate linked: nothing is invented.
	 */
	public function test_untaxed_shipping_sends_no_tax_when_no_zero_rate_is_linked() {
		$this->create_mapped_tax_rate( '21.0000', 's_iva_21' );

		$line = $this->get_shipping_line( array(), 'yes' );

		$this->assertArrayNotHasKey( 'taxes', $line );
		$this->assertArrayNotHasKey( 'tax', $line );
	}

	/**
	 * Enabled: a shipping line that already has tax keeps its own tax.
	 */
	public function test_taxed_shipping_is_not_modified_when_enabled() {
		$rate_21 = $this->create_mapped_tax_rate( '21.0000', 's_iva_21' );
		$this->create_mapped_tax_rate( '0.0000', 's_iva_0' );

		$line = $this->get_shipping_line( array( $rate_21 => '1.05' ), 'yes' );

		$this->assertSame( array( 's_iva_21' ), $line['taxes'] );
	}

	/**
	 * Only a 0% rate is used, whatever the order of the mapped rates.
	 */
	public function test_get_zero_rate_erp_type_ignores_non_zero_rates() {
		$this->assertSame( '', TAXES::get_zero_rate_erp_type() );

		$this->create_mapped_tax_rate( '10.0000', 's_iva_10' );
		$this->assertSame( '', TAXES::get_zero_rate_erp_type() );

		$this->create_mapped_tax_rate( '0.0000', 's_iva_0' );
		$this->assertSame( 's_iva_0', TAXES::get_zero_rate_erp_type() );
	}
}
