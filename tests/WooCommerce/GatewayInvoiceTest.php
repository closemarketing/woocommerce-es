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
		$this->assertStringContainsString( '45 days from invoice date', $gateway->get_description() );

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
		$this->assertSame( 45, INVOICE_PAYMENT::get_order_days( $order ) );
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
		INVOICE_PAYMENT::set_order_days( $order, 45 );
		$order->set_status( 'completed' );
		// 00:30 in Madrid is still the previous day in UTC.
		update_option( 'timezone_string', 'Europe/Madrid' );
		$order->set_date_completed( strtotime( '2027-02-28 23:30:00 UTC' ) );
		$order->save();

		$settings = array( 'treasury_accounts' => array( INVOICE_PAYMENT::GATEWAY_ID => 'bank1' ) );
		$data     = ORDER::generate_order_data( $settings, $order, 'holded' );

		$this->assertTrue( $order->is_paid() );
		$this->assertFalse( $data['is_paid'] );
		$this->assertArrayNotHasKey( 'treasuryId', $data );
		$this->assertSame( 45, $data['paymentDays'] );
		$this->assertSame( '2027-03-01', gmdate( 'Y-m-d', $data['date'] ) );
		$this->assertSame( '2027-04-15', gmdate( 'Y-m-d', $data['dueDate'] ) );
	}

	/**
	 * Syncs an order with a connector that records what it receives.
	 *
	 * @param WC_Order $order  Order.
	 * @param object   $api    Connector.
	 * @param bool     $force  Manual sync.
	 * @param string   $prefix Connector meta prefix.
	 * @return array Invoice date, due date and saved invoice date.
	 */
	private function sync( $order, $api, $force, $prefix = 'test' ) {
		ORDER::create_invoice( array(), $order->get_id(), "_{$prefix}_invoice_id", $prefix, $api, $force, 'yes', 'Test', $prefix );
		return array(
			wp_date( 'Y-m-d', $api->data['date'] ),
			wp_date( 'Y-m-d', $api->data['dueDate'] ),
			wc_get_order( $order->get_id() )->get_meta( "_{$prefix}_invoice_date" ),
		);
	}

	/**
	 * The due date counts from the day the invoice was created, also when it is updated later.
	 */
	public function test_due_date_counts_from_the_invoice_date(): void {
		$api = new class() {
			public $data   = array();
			public $doc_id = 'doc1';

			public function create_order( $data, $doc_id, $invoice_id, $force ) {
				$this->data = $data;
				return array(
					'status'      => $this->doc_id ? 'ok' : 'error',
					'message'     => '',
					'document_id' => $this->doc_id,
					'invoice_id'  => '',
				);
			}
		};

		$order = $this->create_order( $this->create_product( 'allow', 30 ) );
		INVOICE_PAYMENT::set_order_days( $order, 30 );
		$order->save();

		// Another connector created its document before the order was shipped.
		$this->assertSame( array( '2026-12-15', '2027-01-14', '2026-12-15' ), $this->sync( $order, $api, false, 'crm' ) );

		$order = wc_get_order( $order->get_id() );
		$order->set_status( 'completed' );
		$order->set_date_completed( '2027-03-01T10:00:00' );
		$order->save();
		$this->assertSame( array( '2027-03-01', '2027-03-31', '2027-03-01' ), $this->sync( $order, $api, false ) );

		// Update with other days.
		$order = wc_get_order( $order->get_id() );
		INVOICE_PAYMENT::set_order_days( $order, 10 );
		$order->save();
		$this->assertSame( array( '2027-03-01', '2027-03-11', '2027-03-01' ), $this->sync( $order, $api, true ) );

		// The document was deleted in the ERP and is created again by hand: it has today's date.
		$api->doc_id = '';
		$this->sync( $order, $api, true );
		$api->doc_id = 'doc2';
		$today       = wp_date( 'Y-m-d' );
		$this->assertSame( array( $today, INVOICE_PAYMENT::calculate_due_date( 10, $today ), $today ), $this->sync( $order, $api, true ) );
	}

	/**
	 * With "Order date" the due date is known when the order is placed, and changing the
	 * setting later does not move it.
	 */
	public function test_due_date_can_count_from_the_order_date(): void {
		update_option( 'date_format', 'Y-m-d' );
		update_option( INVOICE_PAYMENT::OPTION, array( 'enabled' => 'yes', 'due_from' => 'order' ) );

		$product = $this->create_product( 'allow', 45 );
		WC()->cart->add_to_cart( $product->get_id() );
		$this->assertStringContainsString( INVOICE_PAYMENT::calculate_due_date( 45, wp_date( 'Y-m-d' ) ), INVOICE_PAYMENT::get_checkout_texts()['description'] );

		$order = $this->create_order( $product );
		( new Gateway_Invoice() )->process_payment( $order->get_id() );
		update_option( INVOICE_PAYMENT::OPTION, array( 'enabled' => 'yes', 'due_from' => 'invoice' ) );

		$order = wc_get_order( $order->get_id() );
		$order->set_status( 'completed' );
		$order->set_date_completed( '2027-03-01T10:00:00' );
		$order->save();
		$this->assertSame( '2027-01-29', INVOICE_PAYMENT::get_order_due_date( $order ) );

		$data = ORDER::generate_order_data( array(), $order, 'holded' );
		$this->assertSame( '2027-03-01', gmdate( 'Y-m-d', $data['date'] ) );
		$this->assertSame( '2027-01-29', gmdate( 'Y-m-d', $data['dueDate'] ) );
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
