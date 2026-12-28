<?php
/**
 * Tests for the invoice payment gateway and the order data sent to the ERP.
 *
 * @package Connect_Ecommerce
 */

use CLOSE\ConnectEcommerce\Helpers\INVOICE_PAYMENT;
use CLOSE\ConnectEcommerce\Helpers\ORDER;
use CLOSE\ConnectEcommerce\Payments\Gateway_Invoice;
use CLOSE\ConnectEcommerce\Payments\Invoice_Payment_Module;

/**
 * Class GatewayInvoiceTest.
 */
class GatewayInvoiceTest extends WP_UnitTestCase {
	public function set_up(): void {
		parent::set_up();
		update_option( INVOICE_PAYMENT::OPTION, array( 'enabled' => 'yes' ) );
		wc_load_cart();
		WC()->cart->empty_cart();
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'customer' ) ) );
	}

	/**
	 * Creates a product.
	 *
	 * @param string $mode    Mode.
	 * @param int    $days    Days.
	 * @param bool   $virtual Virtual product.
	 * @return WC_Product
	 */
	private function create_product( $mode, $days = 0, $virtual = false ) {
		$product = new WC_Product_Simple();
		$product->set_name( 'Product ' . $days );
		$product->set_regular_price( '10' );
		$product->set_virtual( $virtual );
		$product->update_meta_data( INVOICE_PAYMENT::META_MODE, $mode );
		$product->update_meta_data( INVOICE_PAYMENT::META_DAYS, $days );
		$product->save();
		return $product;
	}

	/**
	 * Creates an order.
	 *
	 * @param WC_Product $product Product.
	 * @param string     $method  Payment method.
	 * @return WC_Order
	 */
	private function create_order( $product, $method = INVOICE_PAYMENT::GATEWAY_ID ) {
		$order = wc_create_order();
		$order->add_product( $product );
		$order->set_payment_method( $method );
		$order->set_date_created( '2026-12-15T10:00:00' );
		$order->calculate_totals();
		$order->save();
		return $order;
	}

	public function test_gateway_is_only_registered_when_enabled(): void {
		$this->assertContains( Gateway_Invoice::class, Invoice_Payment_Module::add_gateway( array() ) );
		update_option( INVOICE_PAYMENT::OPTION, array( 'enabled' => 'no' ) );
		$this->assertSame( array(), Invoice_Payment_Module::add_gateway( array() ) );
	}

	public function test_texts_and_availability_follow_the_cart(): void {
		$gateway = new Gateway_Invoice();
		$this->assertFalse( $gateway->is_available() );

		WC()->cart->add_to_cart( $this->create_product( 'deny' )->get_id() );
		$this->assertFalse( $gateway->is_available() );

		WC()->cart->add_to_cart( $this->create_product( 'allow', 30 )->get_id() );
		$key = WC()->cart->add_to_cart( $this->create_product( 'allow', 45 )->get_id() );
		$this->assertTrue( $gateway->is_available() );
		$this->assertSame( 'Invoice payment (45 days)', $gateway->get_title() );
		$this->assertStringContainsString( 'Due date: ', $gateway->get_description() );

		WC()->cart->remove_cart_item( $key );
		$this->assertSame( 'Invoice payment (30 days)', $gateway->get_title() );

		wp_set_current_user( 0 );
		$this->assertFalse( $gateway->is_available() );
	}

	public function test_process_payment_saves_terms_and_status(): void {
		$order  = $this->create_order( $this->create_product( 'allow', 45 ) );
		$result = ( new Gateway_Invoice() )->process_payment( $order->get_id() );
		$order  = wc_get_order( $order->get_id() );

		$this->assertSame( 'success', $result['result'] );
		$this->assertSame( 'on-hold', $order->get_status() );
		$this->assertSame( 'Invoice payment (45 days)', $order->get_payment_method_title() );
		$this->assertSame( array( 'days' => 45, 'due_date' => '2027-01-29' ), INVOICE_PAYMENT::get_order_terms( $order ) );
	}

	/**
	 * "Processing" must not be treated as a completed payment, not even for virtual products.
	 */
	public function test_processing_status_does_not_complete_the_payment(): void {
		update_option( INVOICE_PAYMENT::OPTION, array( 'enabled' => 'yes', 'order_status' => 'processing' ) );
		$before = did_action( 'woocommerce_payment_complete' );
		$order  = $this->create_order( $this->create_product( 'allow', 45, true ) );
		( new Gateway_Invoice() )->process_payment( $order->get_id() );

		$this->assertSame( 'processing', wc_get_order( $order->get_id() )->get_status() );
		$this->assertSame( $before, did_action( 'woocommerce_payment_complete' ) );
	}

	public function test_process_payment_rejects_products_not_allowed(): void {
		$order = $this->create_order( $this->create_product( 'deny' ) );
		$this->expectException( Exception::class );
		( new Gateway_Invoice() )->process_payment( $order->get_id() );
	}

	/**
	 * A completed invoice order reaches the ERP unpaid and with its due date.
	 */
	public function test_completed_invoice_order_is_sent_unpaid_with_due_date(): void {
		$order = $this->create_order( $this->create_product( 'allow', 45 ) );
		INVOICE_PAYMENT::set_order_terms( $order, 45 );
		$order->set_status( 'completed' );
		$order->save();

		$settings = array( 'treasury_accounts' => array( INVOICE_PAYMENT::GATEWAY_ID => 'bank1' ) );
		$data     = ORDER::generate_order_data( $settings, $order, 'holded' );

		$this->assertTrue( $order->is_paid() );
		$this->assertFalse( $data['is_paid'] );
		$this->assertArrayNotHasKey( 'treasuryId', $data );
		$this->assertSame( 45, $data['paymentDays'] );
		$this->assertSame( '2027-01-29', wp_date( 'Y-m-d', $data['dueDate'] ) );
	}

	public function test_other_payment_methods_are_not_changed(): void {
		$order = $this->create_order( $this->create_product( 'allow', 45 ), 'bacs' );
		$order->set_status( 'completed' );
		$order->save();

		$data = ORDER::generate_order_data( array( 'treasury_accounts' => array( 'bacs' => 'bank1' ) ), $order, 'holded' );

		$this->assertTrue( $data['is_paid'] );
		$this->assertSame( 'bank1', $data['treasuryId'] );
		$this->assertArrayNotHasKey( 'paymentDays', $data );
		$this->assertArrayNotHasKey( 'dueDate', $data );
	}

	public function test_only_invoice_orders_skip_the_unpaid_cancellation(): void {
		$product = $this->create_product( 'allow' );
		$this->assertFalse( Invoice_Payment_Module::keep_unpaid_order( true, $this->create_order( $product ) ) );
		$this->assertTrue( Invoice_Payment_Module::keep_unpaid_order( true, $this->create_order( $product, 'bacs' ) ) );
	}
}
