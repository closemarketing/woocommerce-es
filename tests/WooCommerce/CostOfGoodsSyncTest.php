<?php
/**
 * Class CostOfGoodsSyncTest
 *
 * Command: composer test -- --filter=CostOfGoodsSyncTest
 *
 * @package Connect_Ecommerce
 */

use CLOSE\ConnectEcommerce\Helpers\PROD;

/**
 * Saves the ERP cost in the WooCommerce Cost of Goods fields.
 *
 * @group woocommerce
 */
class CostOfGoodsSyncTest extends WP_UnitTestCase {

	/**
	 * Settings for testing.
	 *
	 * @var array
	 */
	protected $settings;

	/**
	 * API connection for testing.
	 *
	 * @var object
	 */
	protected $connapi_erp;

	/**
	 * Set up test environment.
	 */
	public function setUp(): void {
		parent::setUp();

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
			'catmode'        => 'replace',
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

		$options           = conecom_get_options();
		$this->connapi_erp = new Connect_Ecommerce_Clientify( $options );
	}

	/**
	 * Tear down.
	 */
	public function tearDown(): void {
		remove_all_filters( 'conecom_cost_of_goods_active' );
		remove_all_filters( 'conecom_product_cost' );
		parent::tearDown();
	}

	/**
	 * Loads a fixture item.
	 *
	 * @param string $file Fixture file name.
	 *
	 * @return array
	 */
	private function get_item( $file ) {
		$item = file_get_contents( UNIT_TESTS_DATA_PLUGIN_DIR . $file );
		return json_decode( $item, true )[0];
	}

	/**
	 * Nothing is saved when the Cost of Goods plugin is not active.
	 */
	public function test_cost_not_saved_when_plugin_inactive() {
		add_filter( 'conecom_cost_of_goods_active', '__return_false' );

		$item        = $this->get_item( 'product-simple.json' );
		$result_sync = PROD::sync_product_item( $this->settings, $item, $this->connapi_erp );

		$this->assertEquals( 'ok', $result_sync['status'] );
		$this->assertSame( '', get_post_meta( $result_sync['post_id'], '_wc_cog_cost', true ) );

		wp_delete_post( $result_sync['post_id'], true );
	}

	/**
	 * Simple product: cost saved, and kept when a later sync sends no cost.
	 */
	public function test_simple_product_cost_saved() {
		add_filter( 'conecom_cost_of_goods_active', '__return_true' );

		$item         = $this->get_item( 'product-simple.json' );
		$item['cost'] = '19.76000';
		$result_sync  = PROD::sync_product_item( $this->settings, $item, $this->connapi_erp );
		$product_id   = $result_sync['post_id'];

		$this->assertEquals( 'ok', $result_sync['status'] );
		$this->assertEquals( 19.76, (float) get_post_meta( $product_id, '_wc_cog_cost', true ) );

		// No cost (empty or zero) does not overwrite the saved cost.
		foreach ( array( '', 0, null ) as $empty_cost ) {
			$item['cost'] = $empty_cost;
			PROD::sync_product_item( $this->settings, $item, $this->connapi_erp, false, $product_id );
			$this->assertEquals( 19.76, (float) get_post_meta( $product_id, '_wc_cog_cost', true ) );
		}

		wp_delete_post( $product_id, true );
	}

	/**
	 * Variable product: cost per variation and min/max on the parent.
	 */
	public function test_variable_product_cost_saved() {
		add_filter( 'conecom_cost_of_goods_active', '__return_true' );

		$item                        = $this->get_item( 'product-variable.json' );
		$item['variants'][0]['cost'] = 8;
		$item['variants'][1]['cost'] = null; // Falls back to the parent item cost.
		$item['cost']                = 12;

		$result_sync = PROD::sync_product_item( $this->settings, $item, $this->connapi_erp );
		$product_id  = $result_sync['post_id'];
		$this->assertEquals( 'ok', $result_sync['status'] );

		$var_zap2 = PROD::find_product( 'zap2', 'product_variation' );
		$var_zap3 = PROD::find_product( 'zap3', 'product_variation' );
		$this->assertEquals( 8, (float) get_post_meta( $var_zap2, '_wc_cog_cost', true ) );
		$this->assertEquals( 'no', get_post_meta( $var_zap2, '_wc_cog_default_cost', true ) );
		$this->assertEquals( 12, (float) get_post_meta( $var_zap3, '_wc_cog_cost', true ) );

		$this->assertEquals( 8, (float) get_post_meta( $product_id, '_wc_cog_cost', true ) );
		$this->assertEquals( 8, (float) get_post_meta( $product_id, '_wc_cog_min_variation_cost', true ) );
		$this->assertEquals( 12, (float) get_post_meta( $product_id, '_wc_cog_max_variation_cost', true ) );

		wp_delete_post( $product_id, true );
	}
}
