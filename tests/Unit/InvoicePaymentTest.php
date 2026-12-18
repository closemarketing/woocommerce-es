<?php
/**
 * Tests for the INVOICE_PAYMENT helper.
 *
 * Command: composer test -- --filter=InvoicePaymentTest
 *
 * @package Connect_Ecommerce
 */

use CLOSE\ConnectEcommerce\Helpers\INVOICE_PAYMENT;

/**
 * Class InvoicePaymentTest.
 */
class InvoicePaymentTest extends WP_UnitTestCase {

	/**
	 * Set up test environment.
	 *
	 * @return void
	 */
	public function setUp(): void {
		parent::setUp();
		if ( ! taxonomy_exists( 'product_cat' ) ) {
			register_taxonomy( 'product_cat', 'product' );
		}
		delete_option( INVOICE_PAYMENT::OPTION );
	}

	/**
	 * Tear down environment.
	 *
	 * @return void
	 */
	public function tearDown(): void {
		delete_option( INVOICE_PAYMENT::OPTION );
		wp_set_current_user( 0 );
		parent::tearDown();
	}

	/**
	 * Save module settings.
	 *
	 * @param array $settings Settings to merge over the defaults.
	 *
	 * @return void
	 */
	private function set_settings( $settings ) {
		update_option( INVOICE_PAYMENT::OPTION, array_merge( INVOICE_PAYMENT::get_defaults(), $settings ) );
	}

	/**
	 * Create a product post with optional invoice meta.
	 *
	 * @param string $mode Mode.
	 * @param string $days Days.
	 * @param array  $cats Category term IDs.
	 *
	 * @return int
	 */
	private function make_product( $mode = '', $days = '', $cats = array() ) {
		$id = self::factory()->post->create( array( 'post_type' => 'product' ) );
		if ( '' !== $mode ) {
			update_post_meta( $id, INVOICE_PAYMENT::META_MODE, $mode );
		}
		if ( '' !== $days ) {
			update_post_meta( $id, INVOICE_PAYMENT::META_DAYS, $days );
		}
		if ( $cats ) {
			wp_set_object_terms( $id, $cats, 'product_cat' );
		}

		return $id;
	}

	/**
	 * Create a product category with invoice meta.
	 *
	 * @param string $mode Mode.
	 * @param string $days Days.
	 *
	 * @return int
	 */
	private function make_category( $mode, $days = '' ) {
		$term = wp_insert_term( 'cat-' . wp_generate_password( 6, false ), 'product_cat' );
		update_term_meta( $term['term_id'], INVOICE_PAYMENT::META_MODE, $mode );
		update_term_meta( $term['term_id'], INVOICE_PAYMENT::META_DAYS, $days );

		return (int) $term['term_id'];
	}

	/**
	 * Global level decides when product and categories inherit.
	 *
	 * @return void
	 */
	public function test_global_level_applies_when_all_inherit(): void {
		$this->set_settings( array( 'allow_all' => 'no' ) );
		$product = $this->make_product();
		$this->assertFalse( INVOICE_PAYMENT::get_product_rule( $product )['allowed'] );

		$this->set_settings( array( 'allow_all' => 'yes', 'default_days' => 30 ) );
		$rule = INVOICE_PAYMENT::get_product_rule( $product );
		$this->assertTrue( $rule['allowed'] );
		$this->assertSame( 30, $rule['days'] );
		$this->assertSame( 'global', $rule['source'] );
	}

	/**
	 * Product "deny" wins over an allowed category and global.
	 *
	 * @return void
	 */
	public function test_product_deny_overrides_category_and_global(): void {
		$this->set_settings( array( 'allow_all' => 'yes' ) );
		$cat     = $this->make_category( 'allow', '60' );
		$product = $this->make_product( 'deny', '', array( $cat ) );

		$rule = INVOICE_PAYMENT::get_product_rule( $product );
		$this->assertFalse( $rule['allowed'] );
		$this->assertSame( 'product', $rule['source'] );
	}

	/**
	 * Category "allow" applies over global "off", with its days.
	 *
	 * @return void
	 */
	public function test_category_allow_with_days(): void {
		$cat     = $this->make_category( 'allow', '45' );
		$product = $this->make_product( 'inherit', '', array( $cat ) );

		$rule = INVOICE_PAYMENT::get_product_rule( $product );
		$this->assertTrue( $rule['allowed'] );
		$this->assertSame( 45, $rule['days'] );
		$this->assertSame( 'category', $rule['source'] );
	}

	/**
	 * Several allowing categories give the highest days; empty days use the default.
	 *
	 * @return void
	 */
	public function test_highest_category_days_and_default_fallback(): void {
		$this->set_settings( array( 'default_days' => 20 ) );
		$cat_a = $this->make_category( 'allow', '15' );
		$cat_b = $this->make_category( 'allow', '60' );
		$this->assertSame( 60, INVOICE_PAYMENT::get_product_rule( $this->make_product( '', '', array( $cat_a, $cat_b ) ) )['days'] );

		$cat_c = $this->make_category( 'allow', '' );
		$this->assertSame( 20, INVOICE_PAYMENT::get_product_rule( $this->make_product( '', '', array( $cat_c ) ) )['days'] );
	}

	/**
	 * Product "allow" with empty days inherits the category days.
	 *
	 * @return void
	 */
	public function test_product_allow_with_empty_days_inherits(): void {
		$cat  = $this->make_category( 'inherit', '40' );
		$rule = INVOICE_PAYMENT::get_product_rule( $this->make_product( 'allow', '', array( $cat ) ) );
		$this->assertTrue( $rule['allowed'] );
		$this->assertSame( 40, $rule['days'] );
	}

	/**
	 * Mixed cart: shown if any product allows it; days = highest of allowed.
	 *
	 * @return void
	 */
	public function test_mixed_products_use_highest_allowed_days(): void {
		$allowed_45 = $this->make_product( 'allow', '45' );
		$allowed_30 = $this->make_product( 'allow', '30' );
		$denied_90  = $this->make_product( 'deny', '90' );

		$this->assertSame( 45, INVOICE_PAYMENT::get_days_for_products( array( $allowed_30, $allowed_45, $denied_90 ) ) );
		$this->assertNull( INVOICE_PAYMENT::get_days_for_products( array( $denied_90 ) ) );
		$this->assertNull( INVOICE_PAYMENT::get_days_for_products( array() ) );
	}

	/**
	 * Role rules: empty = logged-in users; guests only when selected.
	 *
	 * @return void
	 */
	public function test_user_roles(): void {
		$customer = self::factory()->user->create_and_get( array( 'role' => 'subscriber' ) );
		$guest    = new WP_User( 0 );

		$this->set_settings( array( 'roles' => array() ) );
		$this->assertTrue( INVOICE_PAYMENT::user_can_use( $customer ) );
		$this->assertFalse( INVOICE_PAYMENT::user_can_use( $guest ) );

		$this->set_settings( array( 'roles' => array( 'administrator' ) ) );
		$this->assertFalse( INVOICE_PAYMENT::user_can_use( $customer ) );

		$this->set_settings( array( 'roles' => array( 'subscriber', 'guest' ) ) );
		$this->assertTrue( INVOICE_PAYMENT::user_can_use( $customer ) );
		$this->assertTrue( INVOICE_PAYMENT::user_can_use( $guest ) );
	}

	/**
	 * Placeholders and due date.
	 *
	 * @return void
	 */
	public function test_placeholders_and_due_date(): void {
		$from = strtotime( '2026-12-15 10:00:00' );
		$due  = INVOICE_PAYMENT::calculate_due_date( 45, $from );
		$this->assertSame( strtotime( '2027-01-29 10:00:00' ), $due );

		$text = INVOICE_PAYMENT::replace_placeholders( 'Pay in {days} days, by {due_date}.', 45, $due );
		$this->assertSame( 'Pay in 45 days, by ' . date_i18n( get_option( 'date_format' ), $due ) . '.', $text );
	}

	/**
	 * Sanitize keeps allowed values only.
	 *
	 * @return void
	 */
	public function test_sanitize_settings(): void {
		$clean = INVOICE_PAYMENT::sanitize_settings(
			array(
				'enabled'      => 'yes',
				'order_status' => 'completed',
				'default_days' => '-5',
				'roles'        => array( 'customer', 'customer', 'guest' ),
				'title'        => '<b>Invoice</b> {days}',
			)
		);

		$this->assertSame( 'yes', $clean['enabled'] );
		$this->assertSame( 'on-hold', $clean['order_status'] );
		$this->assertSame( 5, $clean['default_days'] );
		$this->assertSame( array( 'customer', 'guest' ), $clean['roles'] );
		$this->assertSame( 'Invoice {days}', $clean['title'] );
		$this->assertSame( 'no', $clean['allow_all'] );
	}
}
