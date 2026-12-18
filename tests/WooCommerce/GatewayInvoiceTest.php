<?php
/**
 * Integration tests for the invoice payment gateway.
 *
 * Command: composer test -- --filter=GatewayInvoiceTest
 *
 * @package Connect_Ecommerce
 */

use CLOSE\ConnectEcommerce\Helpers\INVOICE_PAYMENT;
use CLOSE\ConnectEcommerce\Payments\Gateway_Invoice;

/**
 * Class GatewayInvoiceTest.
 */
class GatewayInvoiceTest extends WP_UnitTestCase {

	/**
	 * Set up test environment.
	 *
	 * @return void
	 */
	public function setUp(): void {
		parent::setUp();
		update_option(
			INVOICE_PAYMENT::OPTION,
			array_merge(
				INVOICE_PAYMENT::get_defaults(),
				array(
					'enabled'      => 'yes',
					'default_days' => 30,
					'instructions' => 'Due on {due_date} ({days} days).',
				)
			)
		);
	}

	/**
	 * Tear down environment.
	 *
	 * @return void
	 */
	public function tearDown(): void {
		delete_option( INVOICE_PAYMENT::OPTION );
		parent::tearDown();
	}

	/**
	 * Create an order with the given products, paid by invoice.
	 *
	 * @param array $products Products.
	 *
	 * @return WC_Order
	 */
	private function make_order( $products ) {
		$order = wc_create_order();
		foreach ( $products as $product ) {
			$order->add_product( $product, 1 );
		}
		$order->set_payment_method( INVOICE_PAYMENT::GATEWAY_ID );
		$order->calculate_totals();
		$order->save();

		return $order;
	}

	/**
	 * Create a simple product with invoice meta.
	 *
	 * @param string $mode Mode.
	 * @param int    $days Days.
	 *
	 * @return WC_Product_Simple
	 */
	private function make_product( $mode, $days ) {
		$product = new WC_Product_Simple();
		$product->set_name( 'Invoice product ' . $days );
		$product->set_regular_price( '10' );
		$product->update_meta_data( INVOICE_PAYMENT::META_MODE, $mode );
		$product->update_meta_data( INVOICE_PAYMENT::META_DAYS, $days );
		$product->save();

		return $product;
	}

	/**
	 * The gateway is registered in WooCommerce.
	 *
	 * @return void
	 */
	public function test_gateway_is_registered(): void {
		$gateways = WC()->payment_gateways()->payment_gateways();
		$this->assertArrayHasKey( INVOICE_PAYMENT::GATEWAY_ID, $gateways );
		$this->assertInstanceOf( Gateway_Invoice::class, $gateways[ INVOICE_PAYMENT::GATEWAY_ID ] );
	}

	/**
	 * Processing stores the highest allowed days, the due date and the status.
	 *
	 * @return void
	 */
	public function test_process_payment_sets_terms_and_status(): void {
		$order = $this->make_order(
			array(
				$this->make_product( 'allow', 45 ),
				$this->make_product( 'allow', 30 ),
				$this->make_product( 'deny', 90 ),
			)
		);

		$gateway = new Gateway_Invoice();
		$result  = $gateway->process_payment( $order->get_id() );
		$order   = wc_get_order( $order->get_id() );

		$this->assertSame( 'success', $result['result'] );
		$this->assertSame( 'on-hold', $order->get_status() );
		$this->assertSame( 45, absint( $order->get_meta( INVOICE_PAYMENT::ORDER_DAYS ) ) );

		$expected_due = $order->get_date_created()->getTimestamp() + 45 * DAY_IN_SECONDS;
		$this->assertSame( $expected_due, absint( $order->get_meta( INVOICE_PAYMENT::ORDER_DUE_DATE ) ) );

		$this->assertStringContainsString( '(45 days)', $gateway->get_order_instructions( $order ) );
	}

	/**
	 * Sync data carries paymentDays and dueDate for invoice orders only.
	 *
	 * @return void
	 */
	public function test_order_sync_data(): void {
		$order = $this->make_order( array( $this->make_product( 'allow', 60 ) ) );
		( new Gateway_Invoice() )->process_payment( $order->get_id() );
		$order = wc_get_order( $order->get_id() );

		$data = INVOICE_PAYMENT::get_order_sync_data( $order );
		$this->assertSame( 60, $data['paymentDays'] );
		$this->assertSame( absint( $order->get_meta( INVOICE_PAYMENT::ORDER_DUE_DATE ) ), $data['dueDate'] );

		$order->set_payment_method( 'bacs' );
		$this->assertSame( array(), INVOICE_PAYMENT::get_order_sync_data( $order ) );
	}

	/**
	 * Not available when disabled.
	 *
	 * @return void
	 */
	public function test_not_available_when_disabled(): void {
		update_option( INVOICE_PAYMENT::OPTION, array_merge( INVOICE_PAYMENT::get_defaults(), array( 'enabled' => 'no' ) ) );
		$this->assertFalse( ( new Gateway_Invoice() )->is_available() );
	}
}
