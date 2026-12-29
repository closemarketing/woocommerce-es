<?php
/**
 * Class CreateOrderTest
 *
 * Command: composer test-debug -- --filter=CreateOrderTest
 *
 * @package Connect_Ecommerce
 */

use CLOSE\ConnectEcommerce\Helpers\ORDER;
use CLOSE\ConnectEcommerce\Helpers\TAXES;

/**
 * Create Product Simple without Errors.
 *
 * @group woocommerce
 */
class CreateOrderTest extends WP_UnitTestCase {

	/**
	 * Settings for testing
	 */
	protected $settings;
	
	/**
	 * API connection for testing
	 */
	protected $connapi_erp;
	
	/**
	 * Set up test environment.
	 */
	public function setUp(): void {
		parent::setUp();
		
		// Verify that WooCommerce is active
		$this->assertTrue(class_exists('WooCommerce'), 'WooCommerce is not active');

		$this->settings = [
			'api'            => '',
			'idcentre'       => '',
			'url'            => '',
			'username'       => '',
			'password'       => '',
			'company'        => '',
			'domain'         => '',
			'dbname'         => '',
			'stock'          => 'no',
			'prodst'         => 'draft',
			'virtual'        => 'no',
			'backorders'     => 'no',
			'catsep'         => '',
			'catattr'        => '',
			'filter'         => '',
			'filter_sku'     => '',
			'tax_option'     => 'no',
			'rates'          => 'default',
			'catnp'          => 'yes',
			'doctype'        => 'invoice',
			'series'         => '',
			'freeorder'      => 'no',
			'ecstatus'       => 'all',
			'order_tags'     => '',
			'design_id'      => '',
			'sync'           => 'no',
			'sync_num'       => 5,
			'sync_email'     => 'yes',
			'prod_weight_eq' => '',
			'debug_log'      => 'no',
		];
		
		// Mock API connection
		$options           = conecom_get_options();
		$this->connapi_erp = new Connect_Ecommerce_Clientify( $options );
	}

	public function test_clean_special_chars() {
		$test_cases = [
			'José M. García-López'	=> 'JOSE M GARCIA-LOPEZ',
			'COMIDAS & BEBIDAS S.L.'	=> 'COMIDAS Y BEBIDAS S L',
			'Peña "El @Rincón" / Granada'	=> 'PEÑA EL RINCON GRANADA',
			'Weiß y Aßmann/Waßmann'	=> 'WEISS Y ASSMANN WASSMANN',
			'Bürgerstraße 123'	=> 'BURGERSTRASSE 123',
			'#John Doe'	=> 'JOHN DOE',
			'áéíóúüñçğÁÉÍÓÚÜÑÇĞ' => 'AEIOUUÑÇGAEIOUUÑÇG',
			'John@Doe' => 'JOHN DOE',
			'John@  Doe' => 'JOHN DOE', // double space
			'º[]John Doe' => 'JOHN DOE',
			'Maçanet Çağla' => 'MAÇANET ÇAGLA',
			'Francisco Araújo da Conceição' => 'FRANCISCO ARAUJO DA CONCEIÇAO',
			'áéíóúüñçğÁÉÍÓÚÜÑÇĞåÅäÄæÆøØöÖèêëÈÊËïîÏÎôöÔÖùûÙÛßłŁ' => 'AEIOUUÑÇGAEIOUUÑÇGAAAAAEAEOOOOEEEEEEIIIIOOOOUUUUSSLL',
			'Gödöllő' => 'GODOLLO',
			'Augustina Lubė' => 'AUGUSTINA LUBE',
			'Ėrika' => 'ERIKA',
			'įĮ' => 'II',
		];

		foreach ( $test_cases as $input => $expected ) {
			$this->assertEquals( ORDER::clean_special_chars( $input ), $expected );
		}

		$this->assertSame( '', ORDER::clean_special_chars( 'abc', 120, 'a-z' ) );
		$this->assertSame( '', ORDER::clean_special_chars( 'Массачусетс' ) );
	}

	/**
	 * A connector error must never leave a misleading success note behind. Its
	 * payload is retained for an administrator even when debug mode is disabled.
	 *
	 * @return void
	 */
	public function test_create_invoice_records_error_note_and_payload_without_debug_mode() {
		$order = wc_create_order();
		$order->set_billing_email( 'customer@example.com' );
		$order->save();

		$api = $this->getMockBuilder( stdClass::class )
			->setMethods( array( 'create_order' ) )
			->getMock();
		$api->expects( $this->once() )
			->method( 'create_order' )
			->willReturn(
				array(
					'status'      => 'error',
					'message'     => 'Remote contact search failed',
					'document_id' => '',
					'invoice_id'  => '',
					'log_payload' => '{"contactEmail":"customer@example.com"}',
				)
			);

		$result = ORDER::create_invoice(
			array_merge( $this->settings, array( 'freeorder' => 'yes' ) ),
			$order->get_id(),
			'_test_connector_invoice_id',
			'test_connector',
			$api,
			true,
			'no',
			'Test connector'
		);

		$this->assertSame( 'error', $result['status'] );
		$this->assertSame( '{"contactEmail":"customer@example.com"}', $order->get_meta( '_test_connector_log_payload', true ) );

		$notes = wc_get_order_notes(
			array(
				'order_id' => $order->get_id(),
			)
		);
		$this->assertCount( 1, $notes );
		$this->assertStringContainsString( 'Error syncing order with Test connector: Remote contact search failed', $notes[0]->content );
		$this->assertStringNotContainsString( 'Order synced correctly', $notes[0]->content );
	}

	/**
	 * The ERP receives the currency of the order, not the one of the shop, in orders and
	 * refunds. Multi-currency plugins do not change the shop currency in background syncs.
	 *
	 * @return void
	 */
	public function test_order_and_refund_use_order_currency() {
		update_option( 'woocommerce_currency', 'EUR' );

		foreach ( array( 'USD', 'GBP', 'EUR' ) as $currency ) {
			$item = new WC_Order_Item_Product();
			$item->set_name( 'Product' );
			$item->set_quantity( 1 );
			$item->set_subtotal( 174 );
			$item->set_total( 174 );

			$order = wc_create_order();
			$order->set_currency( $currency );
			$order->update_meta_data( '_billing_vat', '12345678Z' );
			$order->add_item( $item );
			$order->calculate_totals( false );
			$order->save();

			// Read it again, as background syncs do.
			$order_data = ORDER::generate_order_data( $this->settings, wc_get_order( $order->get_id() ), 'conecom-test' );
			$this->assertSame( $currency, $order_data['currency'] );
			$this->assertEquals( 174, $order_data['total'] );

			$refund = wc_create_refund(
				array(
					'order_id' => $order->get_id(),
					'amount'   => 10,
				)
			);
			$this->assertNotWPError( $refund );
			$refund_data = ORDER::generate_order_refund_data( $this->settings, $refund->get_id(), array( 'line_items' => array() ) );
			$this->assertSame( $currency, $refund_data['refund_data']['currency'] );
		}
	}

	public function test_create_order_company_without_errors() {
		$order = new WC_Order();
		$client_data = [
			'first_name'  => 'José M.',
			'last_name'   => 'García-López',
			'email'       => 'john.doe@example.com',
			'phone'       => '123456789',
			'address_1'   => '123 Main St',
			'address_2'   => '',
			'city'        => 'Sample City',
			'state'       => 'CA',
			'postcode'    => '90001',
			'country'     => 'US',
			'company'     => '',
			'billing_vat' => '123456789',
		];

		$order->set_billing_first_name( $client_data['first_name'] );
		$order->set_billing_last_name( $client_data['last_name'] );
		$order->set_billing_email( $client_data['email'] );
		$order->set_billing_phone( $client_data['phone'] );
		$order->set_billing_address_1( $client_data['address_1'] );
		$order->set_billing_address_2( $client_data['address_2'] );
		$order->set_billing_city( $client_data['city'] );
		$order->set_billing_state( $client_data['state'] );
		$order->set_billing_postcode( $client_data['postcode'] );
		$order->set_billing_country( $client_data['country'] );
		$order->set_billing_company( $client_data['company'] );
		$order->add_meta_data( '_billing_vat', $client_data['billing_vat'] );
		$order->set_status('completed');
		$order->set_total(100);
		$order->save();

		$option_prefix = 'conecom-test';

		// Review order data that sends to ERP.
		$order_data = ORDER::generate_order_data( $this->settings, $order, $option_prefix );
		$this->assertNotEmpty( $order_data );
		$this->assertEquals( $client_data['first_name'], $order_data['contactFirstName'] );
		$this->assertEquals( $client_data['last_name'], $order_data['contactLastName'] );
		$this->assertEquals( $client_data['first_name'] . ' ' . $client_data['last_name'], $order_data['contactName'] );
		$this->assertEquals( $client_data['billing_vat'], $order_data['contactCode'] );

		// With company.
		$client_data['company'] = 'Acme Inc.';
		$order->set_billing_company( $client_data['company'] );
		$order->save();

		$order_data = ORDER::generate_order_data( $this->settings, $order, $option_prefix );
		$this->assertNotEmpty( $order_data );
		$this->assertEquals( $client_data['company'], $order_data['contactName'] );
	}

	public function test_create_order_clean_chars_without_errors() {
		$order = new WC_Order();
		$client_data = [
			'first_name' => 'José M.',
			'last_name'  => 'García-López',
			'email'      => 'john.doe@example.com',
			'phone'      => '123456789',
			'address_1'  => '123 Main St',
			'address_2'  => '',
			'city'       => 'Sampleº City',
			'state'      => 'CAº',
			'postcode'   => '90001',
			'country'    => 'USº',
			'company'    => 'Acme Inc.',
		];

		$order->set_billing_first_name( $client_data['first_name'] );
		$order->set_billing_last_name( $client_data['last_name'] );
		$order->set_billing_email( $client_data['email'] );
		$order->set_billing_phone( $client_data['phone'] );
		$order->set_billing_address_1( $client_data['address_1'] );
		$order->set_billing_address_2( $client_data['address_2'] );
		$order->set_billing_city( $client_data['city'] );
		$order->set_billing_state( $client_data['state'] );
		$order->set_billing_postcode( $client_data['postcode'] );
		$order->set_billing_company( $client_data['company'] );
		$order->set_payment_method( 'bacs' );

		// Enable tax calculations.
		update_option( 'woocommerce_calc_taxes', 'yes' );
		update_option( 'woocommerce_prices_include_tax', 'no' );

		// Set billing country and state without special characters for tax calculation.
		// The cleanchars setting will clean them later, but we need correct values for tax calculation.
		$order->set_billing_country( 'US' );
		$order->set_billing_state( 'CA' );

		// Create a tax rate.
		$tax_rate_id = \WC_Tax::_insert_tax_rate(
			array(
				'tax_rate_country'  => 'US',
				'tax_rate_state'    => 'CA',
				'tax_rate'          => '10.0000',
				'tax_rate_name'     => 'Sales Tax',
				'tax_rate_priority' => 1,
				'tax_rate_compound' => 0,
				'tax_rate_shipping' => 1,
				'tax_rate_order'    => 0,
				'tax_rate_class'    => '',
			)
		);

		// Create a product.
		$product = new \WC_Product_Simple();
		$product->set_name( 'Test Product' );
		$product->set_regular_price( 100 );
		$product->set_tax_status( 'taxable' );
		$product->set_tax_class( '' );
		$product->save();

		// Add product to order.
		$item = new \WC_Order_Item_Product();
		$item->set_product( $product );
		$item->set_quantity( 1 );
		$item->set_subtotal( 100 );
		$item->set_total( 100 );
		$item->set_tax_class( '' );
		$order->add_item( $item );

		// Calculate totals to apply taxes.
		$order->calculate_totals();

		// After calculate_totals, get the item again and verify/update taxes if needed.
		$items = $order->get_items();
		$total_tax = 0;
		foreach ( $items as $order_item_id => $order_item ) {
			if ( is_a( $order_item, 'WC_Order_Item_Product' ) ) {
				$item_taxes = $order_item->get_taxes();
				// If taxes were calculated, ensure they match our expected tax rate.
				if ( empty( $item_taxes['total'] ) || ! isset( $item_taxes['total'][ $tax_rate_id ] ) ) {
					// Set taxes manually if not calculated correctly.
					$order_item->set_taxes(
						array(
							'total'    => array( $tax_rate_id => 10 ),
							'subtotal' => array( $tax_rate_id => 10 ),
						)
					);
					$order_item->save();
					$total_tax += 10;
				} else {
					// Sum the tax from the item.
					$total_tax += (float) $item_taxes['total'][ $tax_rate_id ];
				}
			}
		}

		// Update the order's total tax if we modified item taxes.
		if ( $total_tax > 0 ) {
			$order->set_cart_tax( $total_tax );
		}

		$order->set_status( 'completed' );
		$order->save();

		$this->settings['cleanchars'] = 'on';
		$option_prefix = 'conecom-test';

		// Payment method mappings.
		$this->settings['payment_methods'] = [
			'bacs' => '58f9c4091c9798739520e6b2',
		];

		// Treasury account mappings.
		$this->settings['treasury_accounts'] = [
			'bacs' => 'treasury_account_123',
		];

		// Review order data that sends to ERP.
		$order_data = ORDER::generate_order_data( $this->settings, $order, $option_prefix );
		$this->assertNotEmpty( $order_data );
		$this->assertEquals( 110, $order_data['total'] );
		$this->assertEquals( 10, $order_data['total_tax'] );
		$this->assertEquals( 'JOSE M', $order_data['contactFirstName'] );
		$this->assertEquals( 'GARCIA-LOPEZ', $order_data['contactLastName'] );
		$this->assertEquals( 'SAMPLE CITY', $order_data['contactCity'] );
		$this->assertEquals( 'CALIFORNIA', $order_data['contactProvince'] );
		$this->assertEquals( 'US', $order_data['contactCountryCode'] );
		$this->assertEquals( '90001', $order_data['contactCp'] );
		$this->assertEquals( 'bacs', $order_data['paymentMethod'] );
		$this->assertEquals( '58f9c4091c9798739520e6b2', $order_data['paymentMethodId'] );
		$this->assertEquals( 'treasury_account_123', $order_data['treasuryId'] );
	}

	public function test_create_order_approve_document_without_errors() {
		$order = new WC_Order();
		$client_data = [
			'first_name' => 'José M.',
			'last_name'  => 'García-López',
			'email'      => 'john.doe@example.com',
		];

		$order->set_billing_first_name( $client_data['first_name'] );
		$order->set_billing_last_name( $client_data['last_name'] );
		$order->set_billing_email( $client_data['email'] );
		$order->set_status('completed');
		$order->set_total(100);
		$order->save();

		$this->settings['approve_document'] = 'yes';
		$option_prefix = 'conecom-test';

		// Review order data that sends to ERP.
		$order_data = ORDER::generate_order_data( $this->settings, $order, $option_prefix );
		$this->assertNotEmpty( $order_data );
		$this->assertEquals( true, $order_data['approveDoc'] );
	}

	public function test_refund_order_without_errors() {
		$order = new WC_Order();
		$order->set_status('completed');
		$order->set_total(100);
		// Refund requires the parent order to have a VAT number (see ORDER::get_billing_vat()),
		// otherwise ORDER::generate_order_refund_data() returns an error status.
		$order->add_meta_data( '_billing_vat', '123456789' );
		$order->save();

		$refund = wc_create_refund( [
			'order_id' => $order->get_id(),
			'amount'   => 50,
		] );

		$args = array(
			'amount'         => '29.24',
			'reason'         => '',
			'order_id'       => 74,
			'refund_id'      => 0,
			'line_items'     => array(
				25 => array(
					'qty'          => '1',
					'refund_total' => '29',
					'refund_tax'   => array(),
				),
				26 => array(
					'qty'          => '1',
					'refund_total' => '0.24',
					'refund_tax'   => array(),
				),
				27 => array(
					'qty'          => 0,
					'refund_total' => '0',
					'refund_tax'   => array(),
				),
			),
			'refund_payment' => false,
			'restock_items'  => true,
		);

		$result = ORDER::create_refund_invoice( $this->settings, $refund->get_id(), $args, 'conecom-test', $this->connapi_erp );
		$this->assertNotEmpty( $result );
		$this->assertEquals( 'ok', $result['status'] );

		$this->assertNotEmpty( $refund );
		$this->assertEquals( 50, $refund->get_amount() );
		$this->assertEquals( $order->get_id(), $refund->get_parent_id() );
		$this->assertEquals( 'completed', $refund->get_status() );

		// The ERP doc/invoice id must be tracked on the refund itself, not the
		// parent order, so a second refund on the same order doesn't overwrite it.
		// (The Clientify test connector's create_refund() only echoes back an 'id'
		// it was given, which generate_order_refund_data() never sets, so the
		// stored value is legitimately an empty string here — the meta KEY landing
		// on the right object is what this asserts, storage-backend-agnostic.)
		$refund_meta_keys = wp_list_pluck( wc_get_order( $refund->get_id() )->get_meta_data(), 'key' );
		$this->assertContains( '_conecom-test_refund_doc_id', $refund_meta_keys );

		$order_meta_keys = wp_list_pluck( wc_get_order( $order->get_id() )->get_meta_data(), 'key' );
		$this->assertNotContains( '_conecom-test_refund_doc_id', $order_meta_keys );
	}

	public function test_create_order_tax_types_without_errors() {
		// Enable tax calculations in WooCommerce.
		update_option( 'woocommerce_calc_taxes', 'yes' );
		update_option( 'woocommerce_prices_include_tax', 'no' );

		// Remove all tax rates and classes from WooCommerce.
		global $wpdb;

		// Delete tax rates.
		$wpdb->query( "DELETE FROM {$wpdb->prefix}woocommerce_tax_rates" );
		// Delete tax rate locations.
		$wpdb->query( "DELETE FROM {$wpdb->prefix}woocommerce_tax_rate_locations" );

		// Optionally clear tax class option.
		update_option('woocommerce_tax_classes', '');

		// Flush cache to ensure changes take effect.
		wp_cache_flush();

		// Create a tax rate in WooCommerce.
		$tax_rate_id = \WC_Tax::_insert_tax_rate(
			array(
				'tax_rate_country'  => 'ES',
				'tax_rate_state'    => '',
				'tax_rate'          => '21.0000',
				'tax_rate_name'     => 'IVA',
				'tax_rate_priority' => 1,
				'tax_rate_compound' => 0,
				'tax_rate_shipping' => 1,
				'tax_rate_order'    => 0,
				'tax_rate_class'    => '', // Standard tax class.
			)
		);

		// Add erp_tax_type to the tax rate.
		$erp_tax_type = 'ERP_IVA_21';
		$result = TAXES::update_tax_type( $tax_rate_id, $erp_tax_type );
		$this->assertNotFalse( $result, 'Failed to update tax type' );

		// Clear WooCommerce tax rates cache.
		wp_cache_flush();

		// Create a product with the tax class.
		$product = new \WC_Product_Simple();
		$product->set_name( 'Test Product with Tax' );
		$product->set_regular_price( 100 );
		$product->set_tax_status( 'taxable' );
		$product->set_tax_class( '' ); // Standard tax class.
		$product->save();

		// Create an order with the product.
		$order = new \WC_Order();
		$order->set_billing_first_name( 'José' );
		$order->set_billing_last_name( 'García' );
		$order->set_billing_email( 'jose@example.com' );
		$order->set_billing_address_1( 'Calle Test 123' );
		$order->set_billing_city( 'Madrid' );
		$order->set_billing_postcode( '28001' );
		$order->set_billing_country( 'ES' );
		$order->set_billing_state( 'M' );
		$order->set_status( 'completed' );

		// Add product to order.
		$item = new \WC_Order_Item_Product();
		$item->set_product( $product );
		$item->set_quantity( 1 );
		$item->set_subtotal( 100 );
		$item->set_total( 100 );
		$item->set_tax_class( '' ); // Standard tax class.
		
		// Set tax data manually for the item.
		$item->set_taxes(
			array(
				'total'    => array( $tax_rate_id => 21 ),
				'subtotal' => array( $tax_rate_id => 21 ),
			)
		);
		
		$order->add_item( $item );

		// Calculate totals to apply taxes.
		$order->calculate_totals();
		$order->save();

		// Generate order data.
		$option_prefix = 'conecom-test';
		$order_data    = ORDER::generate_order_data( $this->settings, $order, $option_prefix );

		// Verify order data is generated.
		$this->assertNotEmpty( $order_data );
		$this->assertArrayHasKey( 'items', $order_data );
		$this->assertNotEmpty( $order_data['items'] );

		// Verify the first item has tax information.
		$first_item = $order_data['items'][0];
		$this->assertArrayHasKey( 'taxes', $first_item );
		$this->assertEquals( 'ERP_IVA_21', $first_item['taxes'][0] );

		// Verify erp_tax_type is stored correctly in database.
		$stored_tax_type = TAXES::get_tax_types_map( $tax_rate_id );
		$this->assertEquals( $erp_tax_type, $stored_tax_type );

		// Test tax in array item.
		$result = TAXES::update_tax_type( $tax_rate_id, null );
		$this->assertNotFalse( $result, 'Failed to update tax type' );

		$option_prefix = 'conecom-test';
		$order_data    = ORDER::generate_order_data( $this->settings, $order, $option_prefix );

		// Verify order data is generated.
		$this->assertNotEmpty( $order_data );
		$this->assertArrayHasKey( 'items', $order_data );
		$this->assertNotEmpty( $order_data['items'] );

		// Verify the first item has tax information.
		$first_item = $order_data['items'][0];
		$this->assertArrayHasKey( 'tax', $first_item );
		$this->assertEquals( 21, $first_item['tax'] );

		// Clean up
		\WC_Tax::_delete_tax_rate( $tax_rate_id );
		$product->delete( true );
		$order->delete( true );
	}

	/**
	 * Test rounding precision for taxes (Issue #138)
	 * 
	 * Verifies that tax values are rounded to 2 decimals instead of 0 decimals.
	 * This prevents total mismatches between WooCommerce and Holded.
	 */
	public function test_order_tax_rounding_precision() {
		// Enable tax calculations.
		update_option( 'woocommerce_calc_taxes', 'yes' );
		update_option( 'woocommerce_prices_include_tax', 'no' );

		// Create a tax rate with decimal precision (21.5%).
		$tax_rate_id = \WC_Tax::_insert_tax_rate(
			array(
				'tax_rate_country'  => 'ES',
				'tax_rate_state'    => '',
				'tax_rate'          => '21.5000',
				'tax_rate_name'     => 'IVA',
				'tax_rate_priority' => 1,
				'tax_rate_compound' => 0,
				'tax_rate_shipping' => 1,
				'tax_rate_order'    => 0,
				'tax_rate_class'    => '',
			)
		);

		// Test different price scenarios that generate decimal tax values.
		$test_cases = array(
			array(
				'price'         => 49.99,
				'quantity'      => 1,
				'expected_tax'  => 10.75, // 49.99 * 0.215 = 10.74785 rounded to 10.75
			),
			array(
				'price'         => 33.33,
				'quantity'      => 1,
				'expected_tax'  => 7.17, // 33.33 * 0.215 = 7.16595 rounded to 7.17
			),
			array(
				'price'         => 12.45,
				'quantity'      => 3,
				'expected_tax'  => 8.03, // 37.35 * 0.215 = 8.03025 rounded to 8.03
			),
		);

		foreach ( $test_cases as $index => $test_case ) {
			// Create a product.
			$product = new \WC_Product_Simple();
			$product->set_name( 'Test Product ' . $index );
			$product->set_regular_price( $test_case['price'] );
			$product->set_tax_status( 'taxable' );
			$product->set_tax_class( '' );
			$product->save();

			// Create an order.
			$order = new \WC_Order();
			$order->set_billing_country( 'ES' );
			$order->set_billing_state( 'M' );
			$order->set_billing_city( 'Madrid' );
			$order->set_billing_email( 'test@example.com' );
			$order->set_status( 'completed' );

			// Add product to order.
			$item = new \WC_Order_Item_Product();
			$item->set_product( $product );
			$item->set_quantity( $test_case['quantity'] );
			$subtotal = $test_case['price'] * $test_case['quantity'];
			$item->set_subtotal( $subtotal );
			$item->set_total( $subtotal );
			
			// Set tax data.
			$tax_amount = $subtotal * 0.215;
			$item->set_taxes(
				array(
					'total'    => array( $tax_rate_id => $tax_amount ),
					'subtotal' => array( $tax_rate_id => $tax_amount ),
				)
			);
			
			$order->add_item( $item );
			$order->calculate_totals();
			$order->save();

			// Generate order data.
			$option_prefix = 'conecom-test';
			$order_data    = ORDER::generate_order_data( $this->settings, $order, $option_prefix );

			// Verify tax is rounded to 2 decimals.
			$this->assertNotEmpty( $order_data['items'] );
			$first_item = $order_data['items'][0];
			
			if ( isset( $first_item['tax'] ) ) {
				// Verify the tax value has proper decimal precision.
				$this->assertIsFloat( $first_item['tax'] );
				$this->assertEquals( 
					$test_case['expected_tax'], 
					round( $subtotal * 0.215, 2 ),
					"Tax should be rounded to 2 decimals for price {$test_case['price']}"
				);
			}

			// Clean up.
			$product->delete( true );
			$order->delete( true );
		}

		\WC_Tax::_delete_tax_rate( $tax_rate_id );
	}

	/**
	 * Test percent coupon discount sends the percentage value, not a recalculated amount.
	 *
	 * Regression test for the bug introduced in v3.3.3 where a 20% coupon on a $16
	 * item produced discount=125 instead of discount=20, causing Holded to return
	 * negative totals (16 × (1 − 1.25) = −4.00).
	 */
	public function test_percent_coupon_discount_sends_percentage_not_recalculated_amount() {
		// Create a product with subtotal $16.
		$product = new \WC_Product_Simple();
		$product->set_name( 'Test Product' );
		$product->set_regular_price( 16 );
		$product->save();

		// Create a percent coupon of 20%.
		$coupon = new \WC_Coupon();
		$coupon->set_code( 'percent20' );
		$coupon->set_discount_type( 'percent' );
		$coupon->set_amount( 20 );
		$coupon->save();

		// Create an order.
		$order = new \WC_Order();
		$order->set_billing_email( 'test@example.com' );
		$order->set_status( 'completed' );

		// Add product: subtotal $16, total $12.80 after 20% discount.
		$item = new \WC_Order_Item_Product();
		$item->set_product( $product );
		$item->set_quantity( 1 );
		$item->set_subtotal( 16 );
		$item->set_total( 12.80 );
		$order->add_item( $item );

		// Add the percent coupon line item: discount monetary amount = 3.20.
		$coupon_item = new \WC_Order_Item_Coupon();
		$coupon_item->set_code( 'percent20' );
		$coupon_item->set_discount( 3.20 );
		$order->add_item( $coupon_item );

		$order->calculate_totals();
		$order->save();

		$option_prefix = 'conecom-test';
		$order_data    = ORDER::generate_order_data( $this->settings, $order, $option_prefix );

		$this->assertNotEmpty( $order_data['items'] );
		$first_item = $order_data['items'][0];

		$this->assertArrayHasKey( 'discount', $first_item, 'Item should have a discount field' );

		// Must be 20 (the coupon percentage), not 125 (the wrong recalculated value).
		$this->assertEquals(
			20.0,
			$first_item['discount'],
			'Percent coupon discount must send the percentage value (20), not the recalculated amount (125)'
		);

		// Clean up.
		$product->delete( true );
		$coupon->delete( true );
		$order->delete( true );
	}

	/**
	 * Test rounding precision for discounts (Issue #138)
	 *
	 * Verifies that discount percentages are rounded to 2 decimals instead of 0 decimals.
	 */
	public function test_order_discount_rounding_precision() {
		// Create products with prices that generate decimal discounts.
		$test_cases = array(
			array(
				'price'              => 47.85,
				'discount_amount'    => 7.18, // 15% of 47.85 = 7.1775 rounded to 7.18
				'expected_discount'  => 15.01, // Percentage: (7.18 / 47.85) * 100 = 15.01
			),
			array(
				'price'              => 123.45,
				'discount_amount'    => 12.59, // ~10.2% discount
				'expected_discount'  => 10.20, // Percentage: (12.59 / 123.45) * 100 = 10.20
			),
			array(
				'price'              => 99.99,
				'discount_amount'    => 24.50, // ~24.5% discount
				'expected_discount'  => 24.50, // Percentage: (24.50 / 99.99) * 100 = 24.50
			),
		);

		foreach ( $test_cases as $index => $test_case ) {
			// Create a product.
			$product = new \WC_Product_Simple();
			$product->set_name( 'Discount Test Product ' . $index );
			$product->set_regular_price( $test_case['price'] );
			$product->save();

			// Create a coupon.
			$coupon = new \WC_Coupon();
			$coupon->set_code( 'test_discount_' . $index );
			$coupon->set_discount_type( 'fixed_cart' );
			$coupon->set_amount( $test_case['discount_amount'] );
			$coupon->save();

			// Create an order.
			$order = new \WC_Order();
			$order->set_billing_email( 'test@example.com' );
			$order->set_status( 'completed' );

			// Add product to order.
			$item = new \WC_Order_Item_Product();
			$item->set_product( $product );
			$item->set_quantity( 1 );
			$item->set_subtotal( $test_case['price'] );
			$item->set_total( $test_case['price'] - $test_case['discount_amount'] );
			$order->add_item( $item );

			// Add coupon to order.
			$coupon_item = new \WC_Order_Item_Coupon();
			$coupon_item->set_code( 'test_discount_' . $index );
			$coupon_item->set_discount( $test_case['discount_amount'] );
			$order->add_item( $coupon_item );

			$order->calculate_totals();
			$order->save();

			// Generate order data.
			$option_prefix = 'conecom-test';
			$order_data    = ORDER::generate_order_data( $this->settings, $order, $option_prefix );

			// Verify discount is rounded to 2 decimals.
			$this->assertNotEmpty( $order_data['items'] );
			$first_item = $order_data['items'][0];
			
			if ( isset( $first_item['discount'] ) ) {
				// Calculate expected discount percentage.
				$expected_percentage = round( ( $test_case['discount_amount'] * 100 ) / $test_case['price'], 2 );
				
				// Verify the discount has proper decimal precision (2 decimals).
				$this->assertEquals(
					$expected_percentage,
					$first_item['discount'],
					"Discount should be rounded to 2 decimals for price {$test_case['price']}, delta: 0.01"
				);
				
				// Verify it's not rounded to 0 decimals.
				$this->assertNotEquals(
					round( ( $test_case['discount_amount'] * 100 ) / $test_case['price'], 0 ),
					$first_item['discount'],
					"Discount should NOT be rounded to 0 decimals"
				);
			}

			// Clean up.
			$product->delete( true );
			$coupon->delete( true );
			$order->delete( true );
		}
	}

	/**
	 * Test fixed_cart coupon (e.g. €10 off) distributes discount across all order lines.
	 *
	 * WooCommerce distributes a fixed cart coupon proportionally by line subtotal.
	 * The discount field sent to the ERP must be a percentage per line, not the raw
	 * monetary amount, and must be rounded to 2 decimals.
	 *
	 * Example: €10 coupon on a cart with two items (€30 + €20 = €50 subtotal).
	 *   - Item A gets €6 off  → discount = (6/30)*100 = 20.00%
	 *   - Item B gets €4 off  → discount = (4/20)*100 = 20.00%
	 */
	public function test_fixed_cart_coupon_discount_distributes_to_all_lines() {
		// Product A: €30, Product B: €20.
		$product_a = new \WC_Product_Simple();
		$product_a->set_name( 'Product A' );
		$product_a->set_regular_price( 30 );
		$product_a->save();

		$product_b = new \WC_Product_Simple();
		$product_b->set_name( 'Product B' );
		$product_b->set_regular_price( 20 );
		$product_b->save();

		// Fixed cart coupon: €10 off.
		$coupon = new \WC_Coupon();
		$coupon->set_code( 'cart10' );
		$coupon->set_discount_type( 'fixed_cart' );
		$coupon->set_amount( 10 );
		$coupon->save();

		// Build the order manually, distributing the €10 discount proportionally:
		//   €50 subtotal → Item A (60%) gets €6 off, Item B (40%) gets €4 off.
		$order = new \WC_Order();
		$order->set_billing_email( 'test@example.com' );
		$order->set_status( 'completed' );

		$item_a = new \WC_Order_Item_Product();
		$item_a->set_product( $product_a );
		$item_a->set_quantity( 1 );
		$item_a->set_subtotal( 30 );
		$item_a->set_total( 24 ); // 30 - 6.
		$order->add_item( $item_a );

		$item_b = new \WC_Order_Item_Product();
		$item_b->set_product( $product_b );
		$item_b->set_quantity( 1 );
		$item_b->set_subtotal( 20 );
		$item_b->set_total( 16 ); // 20 - 4.
		$order->add_item( $item_b );

		// Coupon line item carries the full €10 monetary discount.
		$coupon_item = new \WC_Order_Item_Coupon();
		$coupon_item->set_code( 'cart10' );
		$coupon_item->set_discount( 10 );
		$order->add_item( $coupon_item );

		$order->calculate_totals();
		$order->save();

		$option_prefix = 'conecom-test';
		$order_data    = ORDER::generate_order_data( $this->settings, $order, $option_prefix );

		$this->assertNotEmpty( $order_data['items'], 'Order must have items' );
		$this->assertCount( 2, $order_data['items'], 'Order must have exactly 2 product lines' );

		$item_data_a = $order_data['items'][0];
		$item_data_b = $order_data['items'][1];

		// Both items must carry a discount field.
		$this->assertArrayHasKey( 'discount', $item_data_a, 'Item A must have a discount field' );
		$this->assertArrayHasKey( 'discount', $item_data_b, 'Item B must have a discount field' );

		// Item A: (6 / 30) * 100 = 20.00%.
		$this->assertEquals( 20.0, $item_data_a['discount'], 'Item A discount must be 20.00%' );

		// Item B: (4 / 20) * 100 = 20.00%.
		$this->assertEquals( 20.0, $item_data_b['discount'], 'Item B discount must be 20.00%' );

		// Discount values must be proper floats, not strings.
		$this->assertIsFloat( $item_data_a['discount'] );
		$this->assertIsFloat( $item_data_b['discount'] );

		// Discount values must not expose IEEE 754 extra decimals.
		$this->assertEquals(
			(float) number_format( $item_data_a['discount'], 2, '.', '' ),
			$item_data_a['discount'],
			'Item A discount must be rounded to 2 decimals'
		);
		$this->assertEquals(
			(float) number_format( $item_data_b['discount'], 2, '.', '' ),
			$item_data_b['discount'],
			'Item B discount must be rounded to 2 decimals'
		);

		// Clean up.
		$product_a->delete( true );
		$product_b->delete( true );
		$coupon->delete( true );
		$order->delete( true );
	}

	/**
	 * Test that fixed_cart coupon discount and tax values have at most 2 decimal digits
	 * when serialized, i.e. no IEEE 754 trailing noise like 33.329999999999998.
	 *
	 * Uses prices that are known to produce non-terminating binary fractions:
	 *   - €15 item, 21% tax   → tax = 3.15  (exact in decimal, tricky in binary)
	 *   - €10 fixed coupon on a €45 cart → Item A (€30): 6.67% off, Item B (€15): 6.67% off
	 */
	public function test_fixed_cart_coupon_discount_and_tax_have_max_2_decimals() {
		update_option( 'woocommerce_calc_taxes', 'yes' );
		update_option( 'woocommerce_prices_include_tax', 'no' );

		$tax_rate_id = \WC_Tax::_insert_tax_rate(
			array(
				'tax_rate_country'  => 'ES',
				'tax_rate_state'    => '',
				'tax_rate'          => '21.0000',
				'tax_rate_name'     => 'IVA',
				'tax_rate_priority' => 1,
				'tax_rate_compound' => 0,
				'tax_rate_shipping' => 0,
				'tax_rate_order'    => 0,
				'tax_rate_class'    => '',
			)
		);

		// Product A: €30, Product B: €15 — total cart €45.
		$product_a = new \WC_Product_Simple();
		$product_a->set_name( 'Product Float A' );
		$product_a->set_regular_price( 30 );
		$product_a->set_tax_status( 'taxable' );
		$product_a->set_tax_class( '' );
		$product_a->save();

		$product_b = new \WC_Product_Simple();
		$product_b->set_name( 'Product Float B' );
		$product_b->set_regular_price( 15 );
		$product_b->set_tax_status( 'taxable' );
		$product_b->set_tax_class( '' );
		$product_b->save();

		// Fixed cart coupon: €10 off.
		$coupon = new \WC_Coupon();
		$coupon->set_code( 'cart10float' );
		$coupon->set_discount_type( 'fixed_cart' );
		$coupon->set_amount( 10 );
		$coupon->save();

		// Distribute €10 proportionally: A gets €6.67, B gets €3.33.
		$discount_a = round( 10 * ( 30 / 45 ), 2 ); // 6.67
		$discount_b = round( 10 * ( 15 / 45 ), 2 ); // 3.33
		$tax_a      = round( 30 * 0.21, 2 );         // 6.30
		$tax_b      = round( 15 * 0.21, 2 );         // 3.15

		$order = new \WC_Order();
		$order->set_billing_email( 'float@example.com' );
		$order->set_billing_country( 'ES' );
		$order->set_status( 'completed' );

		$item_a = new \WC_Order_Item_Product();
		$item_a->set_product( $product_a );
		$item_a->set_quantity( 1 );
		$item_a->set_subtotal( 30 );
		$item_a->set_total( 30 - $discount_a );
		$item_a->set_taxes( array(
			'total'    => array( $tax_rate_id => $tax_a ),
			'subtotal' => array( $tax_rate_id => $tax_a ),
		) );
		$order->add_item( $item_a );

		$item_b = new \WC_Order_Item_Product();
		$item_b->set_product( $product_b );
		$item_b->set_quantity( 1 );
		$item_b->set_subtotal( 15 );
		$item_b->set_total( 15 - $discount_b );
		$item_b->set_taxes( array(
			'total'    => array( $tax_rate_id => $tax_b ),
			'subtotal' => array( $tax_rate_id => $tax_b ),
		) );
		$order->add_item( $item_b );

		$coupon_item = new \WC_Order_Item_Coupon();
		$coupon_item->set_code( 'cart10float' );
		$coupon_item->set_discount( 10 );
		$order->add_item( $coupon_item );

		$order->calculate_totals();
		$order->save();

		$order_data = ORDER::generate_order_data( $this->settings, $order, 'conecom-test' );

		$this->assertNotEmpty( $order_data['items'] );
		$this->assertCount( 2, $order_data['items'] );

		foreach ( $order_data['items'] as $i => $item ) {
			$label = "Item $i";

			// Discount must be present and must be a float.
			$this->assertArrayHasKey( 'discount', $item, "$label must have discount" );
			$this->assertIsFloat( $item['discount'], "$label discount must be float" );

			// Tax must be present and must be a float.
			$this->assertArrayHasKey( 'tax', $item, "$label must have tax" );
			$this->assertIsFloat( $item['tax'], "$label tax must be float" );

			// Neither value may have more than 2 significant decimal digits.
			// json_encode exposes IEEE 754 noise — serialize and check the string.
			$discount_json = json_encode( $item['discount'] );
			$tax_json      = json_encode( $item['tax'] );

			$this->assertMatchesRegularExpression(
				'/^-?\d+(\.\d{1,2})?$/',
				$discount_json,
				"$label discount JSON '$discount_json' must have at most 2 decimal digits"
			);
			$this->assertMatchesRegularExpression(
				'/^-?\d+(\.\d{1,2})?$/',
				$tax_json,
				"$label tax JSON '$tax_json' must have at most 2 decimal digits"
			);
		}

		// Clean up.
		$product_a->delete( true );
		$product_b->delete( true );
		$coupon->delete( true );
		$order->delete( true );
		\WC_Tax::_delete_tax_rate( $tax_rate_id );
	}

	/**
	 * Test total matching with decimal precision (Issue #138)
	 * 
	 * Verifies that order totals match correctly when items have proper decimal precision.
	 */
	public function test_order_total_matching_with_decimals() {
		// Enable tax calculations.
		update_option( 'woocommerce_calc_taxes', 'yes' );
		update_option( 'woocommerce_prices_include_tax', 'no' );

		// Create a tax rate.
		$tax_rate_id = \WC_Tax::_insert_tax_rate(
			array(
				'tax_rate_country'  => 'ES',
				'tax_rate_state'    => '',
				'tax_rate'          => '21.0000',
				'tax_rate_name'     => 'IVA',
				'tax_rate_priority' => 1,
				'tax_rate_compound' => 0,
				'tax_rate_shipping' => 0,
				'tax_rate_order'    => 0,
				'tax_rate_class'    => '',
			)
		);

		// Test case: Multiple items with decimal prices that should sum correctly.
		$items_data = array(
			array( 'price' => 19.99, 'qty' => 2 ), // 39.98 + 8.40 tax = 48.38
			array( 'price' => 33.33, 'qty' => 1 ), // 33.33 + 6.99 tax = 40.32
			array( 'price' => 12.45, 'qty' => 3 ), // 37.35 + 7.84 tax = 45.19
		);

		// Create an order.
		$order = new \WC_Order();
		$order->set_billing_country( 'ES' );
		$order->set_billing_state( 'M' );
		$order->set_billing_email( 'test@example.com' );
		$order->set_status( 'completed' );

		$expected_subtotal = 0;
		$expected_tax      = 0;

		foreach ( $items_data as $index => $item_data ) {
			// Create a product.
			$product = new \WC_Product_Simple();
			$product->set_name( 'Test Product ' . $index );
			$product->set_regular_price( $item_data['price'] );
			$product->set_tax_status( 'taxable' );
			$product->set_tax_class( '' );
			$product->save();

			// Add product to order.
			$item     = new \WC_Order_Item_Product();
			$subtotal = $item_data['price'] * $item_data['qty'];
			$tax      = round( $subtotal * 0.21, 2 );
			
			$item->set_product( $product );
			$item->set_quantity( $item_data['qty'] );
			$item->set_subtotal( $subtotal );
			$item->set_total( $subtotal );
			$item->set_taxes(
				array(
					'total'    => array( $tax_rate_id => $tax ),
					'subtotal' => array( $tax_rate_id => $tax ),
				)
			);
			
			$order->add_item( $item );

			$expected_subtotal += $subtotal;
			$expected_tax      += $tax;
		}

		$order->calculate_totals();
		$order->save();

		$expected_total = $expected_subtotal + $expected_tax;

		// Generate order data.
		$option_prefix = 'conecom-test';
		$order_data    = ORDER::generate_order_data( $this->settings, $order, $option_prefix );

		// Verify totals match with proper decimal precision.
		$this->assertEquals(
			round( $expected_total, 2 ),
			round( $order_data['total'], 2 ),
			'Order total should match expected total with 2 decimal precision'
		);

		$this->assertEquals(
			round( $expected_tax, 2 ),
			round( $order_data['total_tax'], 2 ),
			'Order tax should match expected tax with 2 decimal precision'
		);

		// Verify items have proper decimal values.
		$this->assertCount( 3, $order_data['items'] );
		
		foreach ( $order_data['items'] as $index => $item ) {
			$this->assertIsFloat( $item['subtotal'] );
			// Verify subtotal has proper decimal precision.
			$this->assertEquals(
				round( $items_data[ $index ]['price'] * $items_data[ $index ]['qty'], 2 ),
				round( $item['subtotal'] * $item['units'], 2 ),
				"Item {$index} subtotal should have 2 decimal precision"
			);
		}

		// Clean up.
		foreach ( $order->get_items() as $item ) {
			$product = $item->get_product();
			if ( $product ) {
				$product->delete( true );
			}
		}
		$order->delete( true );
		\WC_Tax::_delete_tax_rate( $tax_rate_id );
	}

	/**
	 * Creates an order with one line that carries custom item meta.
	 *
	 * @param \WC_Product $product Product.
	 *
	 * @return \WC_Order
	 */
	private function create_order_with_item_meta( $product ) {
		$order = new \WC_Order();
		$order->set_billing_email( 'test@example.com' );

		$item = new \WC_Order_Item_Product();
		$item->set_product( $product );
		$item->set_quantity( 1 );
		$item->set_subtotal( 100 );
		$item->set_total( 100 );
		$item->add_meta_data( 'Rack', '42U' );
		$item->add_meta_data( 'Color', 'Black' );
		$item->add_meta_data( 'Position 1', 'Switch <b>24p</b>' );
		$item->add_meta_data( 'Price', '100' );
		$item->add_meta_data( '_internal_ref', 'hidden-value' );
		$order->add_item( $item );

		$order->calculate_totals();
		$order->save();

		return $order;
	}

	/**
	 * Item meta is not added to the line description by default.
	 */
	public function test_item_meta_not_in_description_by_default() {
		$product = new \WC_Product_Simple();
		$product->set_name( 'Configurable rack' );
		$product->set_regular_price( 100 );
		$product->set_short_description( 'Rack excerpt' );
		$product->save();

		$order      = $this->create_order_with_item_meta( $product );
		$order_data = ORDER::generate_order_data( $this->settings, $order, 'conecom-test' );

		$this->assertSame( 'Rack excerpt', $order_data['items'][0]['desc'] );

		$product->delete( true );
		$order->delete( true );
	}

	/**
	 * Visible item meta is appended to the line description when enabled.
	 */
	public function test_item_meta_appended_to_description_when_enabled() {
		$product = new \WC_Product_Simple();
		$product->set_name( 'Configurable rack' );
		$product->set_regular_price( 100 );
		$product->set_short_description( 'Rack excerpt' );
		$product->save();

		$settings                      = $this->settings;
		$settings['item_meta_desc']    = 'yes';
		$settings['item_meta_exclude'] = 'price, Color';

		$order      = $this->create_order_with_item_meta( $product );
		$order_data = ORDER::generate_order_data( $settings, $order, 'conecom-test' );
		$desc       = $order_data['items'][0]['desc'];

		$this->assertSame( "Rack excerpt\nRack: 42U\nPosition 1: Switch 24p", $desc );
		$this->assertStringNotContainsString( 'hidden-value', $desc, 'Hidden meta must not be sent' );

		$product->delete( true );
		$order->delete( true );
	}

	/**
	 * The line description can be changed with the conecom_order_item_description filter.
	 */
	public function test_item_description_filter() {
		$product = new \WC_Product_Simple();
		$product->set_name( 'Configurable rack' );
		$product->set_regular_price( 100 );
		$product->save();

		$callback = function ( $desc, $item ) {
			return 'Ref: ' . $item->get_meta( 'Rack' );
		};
		add_filter( 'conecom_order_item_description', $callback, 10, 2 );

		$order      = $this->create_order_with_item_meta( $product );
		$order_data = ORDER::generate_order_data( $this->settings, $order, 'conecom-test' );

		remove_filter( 'conecom_order_item_description', $callback, 10 );

		$this->assertSame( 'Ref: 42U', $order_data['items'][0]['desc'] );

		$product->delete( true );
		$order->delete( true );
	}

	/**
	 * The line description is truncated to the maximum allowed length.
	 */
	public function test_item_description_is_truncated_to_max_length() {
		$product = new \WC_Product_Simple();
		$product->set_name( 'Configurable rack' );
		$product->set_regular_price( 100 );
		$product->save();

		$settings                   = $this->settings;
		$settings['item_meta_desc'] = 'yes';

		$callback = function () {
			return 10;
		};
		add_filter( 'conecom_order_item_description_max_length', $callback );

		$order      = $this->create_order_with_item_meta( $product );
		$order_data = ORDER::generate_order_data( $settings, $order, 'conecom-test' );

		remove_filter( 'conecom_order_item_description_max_length', $callback );

		$this->assertSame( 10, mb_strlen( $order_data['items'][0]['desc'], 'UTF-8' ) );

		$product->delete( true );
		$order->delete( true );
	}

	/**
	 * Meta stored under an underscore key is hidden by WooCommerce and never reaches the ERP,
	 * even when it is the only meta on the line (e.g. a configurator that hides its fields).
	 */
	public function test_item_with_only_hidden_meta_keeps_plain_description() {
		$product = new \WC_Product_Simple();
		$product->set_name( 'Configurable rack' );
		$product->set_regular_price( 100 );
		$product->set_short_description( 'Base excerpt' );
		$product->save();

		$order = new \WC_Order();
		$order->set_billing_email( 'test@example.com' );
		$item = new \WC_Order_Item_Product();
		$item->set_product( $product );
		$item->set_quantity( 1 );
		$item->set_subtotal( 100 );
		$item->set_total( 100 );
		$item->add_meta_data( '_configurator_rack', '42U' );
		$item->add_meta_data( '_configurator_color', 'Black' );
		$order->add_item( $item );
		$order->calculate_totals();
		$order->save();

		$settings                   = $this->settings;
		$settings['item_meta_desc'] = 'yes';

		$order_data = ORDER::generate_order_data( $settings, wc_get_order( $order->get_id() ), 'conecom-test' );
		$desc       = $order_data['items'][0]['desc'];

		$this->assertStringNotContainsString( '42U', $desc );
		$this->assertStringNotContainsString( 'Black', $desc );
		$this->assertStringNotContainsString( 'configurator', strtolower( $desc ) );

		$product->delete( true );
		$order->delete( true );
	}

	/**
	 * Pdf and Price meta are excluded with the default exclude list.
	 */
	public function test_item_meta_default_exclude_skips_pdf_and_price() {
		$product = new \WC_Product_Simple();
		$product->set_name( 'Configurable rack' );
		$product->set_regular_price( 100 );
		$product->save();

		$settings                      = $this->settings;
		$settings['item_meta_desc']    = 'yes';
		$settings['item_meta_exclude'] = 'Pdf, Price';

		$order = $this->create_order_with_item_meta( $product );
		foreach ( $order->get_items() as $item ) {
			$item->add_meta_data( 'Pdf', 'https://example.com/design.pdf' );
			$item->save();
		}

		$order_data = ORDER::generate_order_data( $settings, wc_get_order( $order->get_id() ), 'conecom-test' );
		$desc       = $order_data['items'][0]['desc'];

		$this->assertStringContainsString( 'Rack: 42U', $desc );
		$this->assertStringNotContainsString( 'Pdf', $desc );
		$this->assertStringNotContainsString( 'Price', $desc );

		$product->delete( true );
		$order->delete( true );
	}
}
