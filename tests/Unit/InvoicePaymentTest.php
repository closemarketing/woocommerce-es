<?php
/**
 * Tests for the invoice payment rules.
 *
 * @package Connect_Ecommerce
 */

use CLOSE\ConnectEcommerce\Helpers\INVOICE_PAYMENT;

/**
 * Class InvoicePaymentTest.
 */
class InvoicePaymentTest extends WP_UnitTestCase {
	/**
	 * Saves the module settings.
	 *
	 * @param array $settings Settings.
	 * @return void
	 */
	private function set_settings( $settings = array() ) {
		update_option( INVOICE_PAYMENT::OPTION, $settings + array( 'enabled' => 'yes' ) );
	}

	/**
	 * Creates a product.
	 *
	 * @param string $mode       Mode, or empty to inherit.
	 * @param int    $days       Days, or 0 to inherit.
	 * @param int[]  $categories Category IDs.
	 * @return int
	 */
	private function create_product( $mode = '', $days = 0, $categories = array() ) {
		$product = new WC_Product_Simple();
		$product->set_name( 'Product' );
		$product->set_regular_price( '10' );
		$product->set_category_ids( $categories );
		$product->update_meta_data( INVOICE_PAYMENT::META_MODE, $mode );
		$product->update_meta_data( INVOICE_PAYMENT::META_DAYS, $days ? $days : '' );
		return $product->save();
	}

	/**
	 * Creates a product category.
	 *
	 * @param string $mode Mode, or empty to inherit.
	 * @param int    $days Days, or 0 to inherit.
	 * @return int
	 */
	private function create_category( $mode = '', $days = 0 ) {
		$term_id = self::factory()->term->create( array( 'taxonomy' => 'product_cat' ) );
		update_term_meta( $term_id, INVOICE_PAYMENT::META_MODE, $mode );
		update_term_meta( $term_id, INVOICE_PAYMENT::META_DAYS, $days ? $days : '' );
		return $term_id;
	}

	/**
	 * Asserts the rule of a product.
	 *
	 * @param bool $allowed    Allowed.
	 * @param int  $days       Days.
	 * @param int  $product_id Product ID.
	 * @return void
	 */
	private function assert_rule( $allowed, $days, $product_id ) {
		$this->assertSame(
			array(
				'allowed' => $allowed,
				'days'    => $days,
			),
			INVOICE_PAYMENT::get_product_rule( $product_id )
		);
	}

	public function test_is_disabled_by_default(): void {
		delete_option( INVOICE_PAYMENT::OPTION );
		$this->assertFalse( INVOICE_PAYMENT::is_enabled() );
	}

	public function test_global_level_decides_when_everything_inherits(): void {
		$product_id = $this->create_product();
		$this->set_settings();
		$this->assert_rule( false, 30, $product_id );
		$this->set_settings( array( 'allow_all' => 'yes', 'default_days' => 15 ) );
		$this->assert_rule( true, 15, $product_id );
	}

	public function test_category_overrides_global(): void {
		$this->set_settings( array( 'allow_all' => 'yes' ) );
		$this->assert_rule( false, 30, $this->create_product( '', 0, array( $this->create_category( 'deny', 90 ) ) ) );
		$this->set_settings();
		$this->assert_rule( true, 60, $this->create_product( '', 0, array( $this->create_category( 'allow', 60 ) ) ) );
	}

	public function test_product_overrides_category(): void {
		$this->set_settings();
		$category = $this->create_category( 'allow', 60 );
		$this->assert_rule( false, 60, $this->create_product( 'deny', 0, array( $category ) ) );
		$this->assert_rule( true, 45, $this->create_product( 'allow', 45, array( $category ) ) );
		$this->assert_rule( true, 60, $this->create_product( 'allow', 0, array( $category ) ) );
	}

	public function test_several_categories_use_allow_and_highest_days(): void {
		$this->set_settings();
		$categories = array( $this->create_category( 'allow', 30 ), $this->create_category( 'deny', 120 ), $this->create_category( 'allow', 60 ) );
		$this->assert_rule( true, 60, $this->create_product( '', 0, $categories ) );
	}

	public function test_variation_uses_its_parent(): void {
		$this->set_settings();
		$parent = new WC_Product_Variable();
		$parent->update_meta_data( INVOICE_PAYMENT::META_MODE, 'allow' );
		$parent->update_meta_data( INVOICE_PAYMENT::META_DAYS, 45 );
		$variation = new WC_Product_Variation();
		$variation->set_parent_id( $parent->save() );
		$this->assert_rule( true, 45, $variation->save() );
	}

	public function test_highest_terms_ignore_products_not_allowed(): void {
		$this->set_settings();
		$denied = $this->create_product( 'deny', 90 );
		$long   = $this->create_product( 'allow', 45 );
		$short  = $this->create_product( 'allow', 30 );
		$this->assertSame( array( 'product_id' => $long, 'days' => 45 ), INVOICE_PAYMENT::get_highest_terms( array( $denied, $short, $long ) ) );
		$this->assertNull( INVOICE_PAYMENT::get_highest_terms( array( $denied ) ) );
	}

	public function test_roles(): void {
		$customer = self::factory()->user->create_and_get( array( 'role' => 'customer' ) );
		$other    = self::factory()->user->create_and_get( array( 'role' => 'subscriber' ) );
		$guest    = new WP_User();

		$this->set_settings();
		$this->assertTrue( INVOICE_PAYMENT::user_can_use( $customer ) );
		$this->assertFalse( INVOICE_PAYMENT::user_can_use( $guest ) );

		$this->set_settings( array( 'roles' => array( 'customer' ) ) );
		$this->assertTrue( INVOICE_PAYMENT::user_can_use( $customer ) );
		$this->assertFalse( INVOICE_PAYMENT::user_can_use( $other ) );

		$this->set_settings( array( 'roles' => array( 'guest' ) ) );
		$this->assertTrue( INVOICE_PAYMENT::user_can_use( $guest ) );
	}

	public function test_due_date_and_texts(): void {
		update_option( 'timezone_string', 'Europe/Madrid' );
		update_option( 'date_format', 'Y-m-d' );
		$this->assertSame( '2027-01-29', INVOICE_PAYMENT::calculate_due_date( 45, '2026-12-15' ) );
		// Across the daylight saving change.
		$this->assertSame( '2026-04-14', INVOICE_PAYMENT::calculate_due_date( 30, '2026-03-15' ) );

		$this->assertSame( '2027-01-29', gmdate( 'Y-m-d', INVOICE_PAYMENT::get_day_timestamp( '2027-01-29' ) ) );
		$this->assertSame( '45 / 45 days from invoice date', INVOICE_PAYMENT::replace_placeholders( '{days} / {due_date}', 45 ) );
		$this->assertSame( '45 / 2027-01-29', INVOICE_PAYMENT::replace_placeholders( '{days} / {due_date}', 45, '2027-01-29' ) );
	}

	public function test_sanitize_settings(): void {
		$result = INVOICE_PAYMENT::sanitize_settings(
			array(
				'enabled'      => 'yes',
				'title'        => '',
				'order_status' => 'completed',
				'default_days' => '-5',
				'roles'        => array( 'customer', 'guest', 'unknown' ),
			)
		);
		$this->assertSame( 'yes', $result['enabled'] );
		$this->assertSame( 'Invoice payment ({days} days)', $result['title'] );
		$this->assertSame( 'on-hold', $result['order_status'] );
		$this->assertSame( 30, $result['default_days'] );
		$this->assertSame( 'invoice', $result['due_from'] );
		$this->assertSame( 'order', INVOICE_PAYMENT::sanitize_settings( array( 'due_from' => 'order' ) )['due_from'] );
		$this->assertEqualsCanonicalizing( array( 'customer', 'guest' ), $result['roles'] );
	}
}
