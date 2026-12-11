<?php
/**
 * Tests the product webhook parsing and routing.
 *
 * Command: composer test -- --filter=WebhookTest
 *
 * @package Connect_Ecommerce
 */

use CLOSE\ConnectEcommerce\Connector\CONECOM_Abstract_Connector_API;
use CLOSE\ConnectEcommerce\Helpers\WEBHOOK;

require_once UNIT_TESTS_DATA_PLUGIN_DIR . 'webhook-test-connectors.php';

/**
 * Class WebhookTest.
 */
class WebhookTest extends WP_UnitTestCase {
	/**
	 * Tear down.
	 */
	public function tearDown(): void {
		delete_option( WEBHOOK::OPTION_TOKENS );
		delete_option( WEBHOOK::OPTION_SECRETS );
		delete_option( WEBHOOK::OPTION_LOGS );
		parent::tearDown();
	}

	/**
	 * Builds a connector context like HELPER::get_connector_by_id().
	 *
	 * @param object $connapi_erp Connector API.
	 * @param array  $meta        Connector meta.
	 * @return array
	 */
	private function connector( $connapi_erp, $meta = array() ) {
		return array(
			'id'          => 'holded',
			'connector'   => 'holded',
			'meta'        => array_merge(
				array(
					'type'      => 'holded',
					'status'    => 'active',
					'workflows' => array(
						'products' => 'yes',
						'orders'   => 'yes',
					),
				),
				$meta
			),
			'settings'    => array(),
			'connapi_erp' => $connapi_erp,
		);
	}

	/**
	 * Loads the Holded webhook fixture.
	 *
	 * @return array
	 */
	private function holded_payload() {
		return json_decode( file_get_contents( UNIT_TESTS_DATA_PLUGIN_DIR . 'webhook-holded-product.json' ), true );
	}

	/**
	 * The generic parser supports ?id=N, {"id": N} and nested payloads.
	 */
	public function test_extract_product_id_formats() {
		$this->assertSame( '15', WEBHOOK::extract_product_id( array( 'id' => 15 ) ) );
		$this->assertSame( 'abc', WEBHOOK::extract_product_id( array( 'product_id' => 'abc' ) ) );
		$this->assertSame( '7', WEBHOOK::extract_product_id( array( 'data' => array( 'id' => 7 ) ) ) );
		$this->assertSame(
			'product-42',
			WEBHOOK::extract_product_id(
				array(
					'id'   => 'delivery-7',
					'data' => array( 'id' => 'product-42' ),
				)
			)
		);
		$this->assertSame( '', WEBHOOK::extract_product_id( array( 'foo' => 'bar' ) ) );
		$this->assertSame( 'erp%2F42', WEBHOOK::extract_product_id( array( 'id' => 'erp%2F42' ) ) );
	}

	/**
	 * Only an explicit complete => true is trusted; undeclared completeness asks the API.
	 */
	public function test_is_item_complete() {
		$item = array(
			'id'   => '1',
			'name' => 'Product',
			'sku'  => 'SKU',
		);
		$this->assertFalse( WEBHOOK::is_item_complete( array( 'name' => 'No ID' ), true ) );
		$this->assertFalse( WEBHOOK::is_item_complete( $item ) );
		$this->assertFalse( WEBHOOK::is_item_complete( $item, false ) );
		$this->assertTrue( WEBHOOK::is_item_complete( $item, true ) );
	}

	/**
	 * A sparse item without declared completeness is fetched from the API.
	 */
	public function test_undeclared_completeness_requests_api() {
		$connapi = new Webhook_Test_Connector();
		add_filter(
			'conecom_webhook_parse_request',
			$parse = function () {
				return array(
					'action' => 'upsert',
					'id'     => 'erp-7',
					'item'   => array(
						'id'   => 'erp-7',
						'name' => 'Renamed',
						'sku'  => 'SKU-7',
					),
				);
			}
		);
		$result = WEBHOOK::process( $this->connector( $connapi ), array( 'id' => 'erp-7' ) );
		remove_filter( 'conecom_webhook_parse_request', $parse );

		$this->assertSame( 'api', $result['source'] );
		$this->assertSame( array( 'erp-7' ), $connapi->requested );
	}

	/**
	 * Image URLs keep their percent-encoding and signatures.
	 */
	public function test_sanitize_item_keeps_encoded_image_urls() {
		$signed = 'https://cdn.example.com/img/caf%C3%A9%20negro.jpg?X-Amz-Signature=ab%2Fcd&X-Amz-Expires=60';
		$item   = WEBHOOK::sanitize_item(
			array(
				'images'   => array( $signed, array( 'url' => $signed ) ),
				'variants' => array( array( 'image' => $signed ) ),
				'name'     => 'Caf%C3%A9',
			)
		);

		$this->assertSame( $signed, $item['images'][0] );
		$this->assertSame( $signed, $item['images'][1]['url'] );
		$this->assertSame( $signed, $item['variants'][0]['image'] );
	}

	/**
	 * Descriptions keep their HTML, other strings are sanitized and types are kept.
	 */
	public function test_sanitize_item_keeps_description_html() {
		$item = WEBHOOK::sanitize_item(
			array(
				'name'  => '<b>Name</b>',
				'desc'  => '<p>Text</p><script>alert(1)</script>',
				'price' => 10.5,
				'sku'   => null,
			)
		);
		$this->assertSame( 'Name', $item['name'] );
		// Recent WordPress versions also drop the contents of <script>, older ones keep the text.
		$this->assertStringStartsWith( '<p>Text</p>', $item['desc'] );
		$this->assertStringNotContainsString( '<script', $item['desc'] );
		$this->assertSame( 10.5, $item['price'] );
		$this->assertNull( $item['sku'] );
	}

	/**
	 * A connector with a translator turns the Holded webhook into the universal item.
	 */
	public function test_holded_translator_returns_universal_item() {
		$parsed = WEBHOOK::parse_payload( $this->connector( new Webhook_Test_Holded_Connector() ), $this->holded_payload() );

		$this->assertSame( 'upsert', $parsed['action'] );
		$this->assertSame( '6ac0c0726e2bde0e6408ad90', $parsed['id'] );
		$this->assertArrayHasKey( 'desc', $parsed['item'] );
		$this->assertArrayNotHasKey( 'description', $parsed['item'] );
		$this->assertSame( array(), $parsed['item']['variants'] );
		$this->assertTrue( WEBHOOK::is_item_complete( $parsed['item'], $parsed['complete'] ) );
	}

	/**
	 * Without a translator, the core falls back to requesting the product by ID.
	 */
	public function test_generic_connector_requests_product_by_id() {
		$connapi = new Webhook_Test_Connector();
		$result  = WEBHOOK::process( $this->connector( $connapi ), array( 'id' => 'erp-42' ) );

		$this->assertSame( array( 'erp-42' ), $connapi->requested );
		$this->assertSame( 'error', $result['status'] );
		$this->assertSame( 'api', $result['source'] );

		$logs = WEBHOOK::get_logs( 'holded' );
		$this->assertCount( 1, $logs );
		$this->assertSame( 'webhook', $logs[0]['type'] );
		$this->assertSame( 'erp-42', $logs[0]['id'] );
	}

	/**
	 * A payload without a product ID is rejected.
	 */
	public function test_missing_product_id_is_rejected() {
		$result = WEBHOOK::process( $this->connector( new Webhook_Test_Connector() ), array( 'foo' => 'bar' ) );

		$this->assertSame( 'error', $result['status'] );
		$this->assertSame( 400, $result['code'] );
	}

	/**
	 * Connectors with the products workflow disabled ignore webhooks.
	 */
	public function test_products_workflow_disabled_is_ignored() {
		$connapi = new Webhook_Test_Connector();
		$result  = WEBHOOK::process(
			$this->connector(
				$connapi,
				array(
					'workflows' => array(
						'products' => 'no',
						'orders'   => 'yes',
					),
				)
			),
			array( 'id' => 'erp-42' )
		);

		$this->assertSame( 'ignored', $result['status'] );
		$this->assertSame( array(), $connapi->requested );
	}

	/**
	 * The endpoint rejects requests without the right token.
	 */
	public function test_permission_check_validates_token() {
		$token = WEBHOOK::get_token( 'holded' );

		$request = new WP_REST_Request( 'POST', '/conecom/v1/webhooks/products/holded' );
		$request->set_url_params( array( 'connector_id' => 'holded' ) );
		$request->set_query_params( array( 'token' => 'wrong' ) );
		$this->assertWPError( WEBHOOK::permission_check( $request ) );

		$request->set_query_params( array( 'token' => $token ) );
		$this->assertTrue( WEBHOOK::permission_check( $request ) );

		// The connector comes from the route, never from a payload/query field.
		$request->set_query_params(
			array(
				'token'        => $token,
				'connector_id' => 'odoo',
			)
		);
		$this->assertTrue( WEBHOOK::permission_check( $request ) );
		$request->set_query_params( array( 'token' => $token ) );

		$request->set_query_params( array() );
		$request->set_header( 'X-Conecom-Token', $token );
		$this->assertTrue( WEBHOOK::permission_check( $request ) );

		WEBHOOK::regenerate_token( 'holded' );
		$this->assertWPError( WEBHOOK::permission_check( $request ) );
	}

	/**
	 * The token is not part of the payload passed to the connector.
	 */
	public function test_payload_excludes_token() {
		$request = new WP_REST_Request( 'POST', '/conecom/v1/webhooks/products/holded' );
		$request->set_query_params(
			array(
				'token' => 'secret',
				'id'    => '5',
			)
		);
		$payload = WEBHOOK::get_payload( $request );

		$this->assertSame( array( 'id' => '5' ), $payload );
	}

	/**
	 * Loads a JSON fixture.
	 *
	 * @param string $file File name in tests/Data.
	 * @return array
	 */
	private function fixture( $file ) {
		return json_decode( file_get_contents( UNIT_TESTS_DATA_PLUGIN_DIR . $file ), true );
	}

	/**
	 * The generic parser detects deletions from the event header or the payload.
	 */
	public function test_detect_action() {
		$this->assertSame( 'delete', WEBHOOK::detect_action( array( 'id' => '1' ), array( 'x_holded_webhook_event' => 'product.delete' ) ) );
		$this->assertSame( 'upsert', WEBHOOK::detect_action( array( 'id' => '1' ), array( 'x_holded_webhook_event' => 'product.update' ) ) );
		$this->assertSame( 'upsert', WEBHOOK::detect_action( array( 'id' => '1' ), array( 'x_holded_webhook_event' => 'product.create' ) ) );
		$this->assertSame( 'delete', WEBHOOK::detect_action( $this->fixture( 'webhook-holded-product-delete.json' ) ) );
		$this->assertSame( 'delete', WEBHOOK::detect_action( array( 'event' => 'product_deleted' ) ) );
		$this->assertSame(
			'delete',
			WEBHOOK::detect_action(
				array(
					'id'   => 'delivery-1',
					'data' => array(
						'id'        => '42',
						'deletedAt' => '2026-10-03T10:08:38+00:00',
					),
				)
			)
		);
		$this->assertSame( 'upsert', WEBHOOK::detect_action( array( 'event' => 'undeleted_flag' ) ) );
	}

	/**
	 * A Holded delete webhook never requests the (already deleted) product to the API.
	 */
	public function test_holded_delete_does_not_request_api() {
		$headers = array( 'x_holded_webhook_event' => 'product.delete' );
		foreach ( array( new Webhook_Test_Connector(), new Webhook_Test_Holded_Connector() ) as $connapi ) {
			$result = WEBHOOK::process( $this->connector( $connapi ), $this->fixture( 'webhook-holded-product-delete.json' ), $headers );

			$this->assertSame( 'delete', $result['action'] );
			$this->assertSame( '6ac0d41e5da01d285801216c', $result['id'] );
			$this->assertSame( 'ignored', $result['status'] );
			$this->assertSame( array(), $connapi->requested );
		}
	}

	/**
	 * A Holded product created without SKU is ignored until an update brings the SKU.
	 */
	public function test_holded_create_without_sku_is_ignored() {
		$connapi = new Webhook_Test_Holded_Connector();
		$result  = WEBHOOK::process(
			$this->connector( $connapi ),
			$this->fixture( 'webhook-holded-product-create.json' ),
			array( 'x_holded_webhook_event' => 'product.create' )
		);

		$this->assertSame( 'upsert', $result['action'] );
		$this->assertSame( 'ignored', $result['status'] );
		$this->assertSame( 'payload', $result['source'] );
		$this->assertSame( array(), $connapi->requested );
	}

	/**
	 * HMAC signatures are verified with or without the algorithm prefix.
	 */
	public function test_verify_hmac_signature() {
		$body      = '{"id":"6ac0d41e5da01d285801216c","kind":"simple","deletedAt":"2026-10-03T10:08:38+00:00"}';
		$signature = hash_hmac( 'sha256', $body, 'secret' );

		$this->assertTrue( WEBHOOK::verify_hmac_signature( $body, 'sha256=' . $signature, 'secret' ) );
		$this->assertTrue( WEBHOOK::verify_hmac_signature( $body, strtoupper( $signature ), 'secret' ) );
		$this->assertFalse( WEBHOOK::verify_hmac_signature( $body . ' ', 'sha256=' . $signature, 'secret' ) );
		$this->assertFalse( WEBHOOK::verify_hmac_signature( $body, 'sha256=' . $signature, 'other' ) );
		$this->assertFalse( WEBHOOK::verify_hmac_signature( $body, '', 'secret' ) );
	}

	/**
	 * The signing secret configured in the Webhooks tab is checked against the Holded signature.
	 */
	public function test_holded_signature_with_configured_secret() {
		$body    = file_get_contents( UNIT_TESTS_DATA_PLUGIN_DIR . 'webhook-holded-product-delete.json' );
		$payload = json_decode( $body, true );
		$secret  = 'whsec_' . str_repeat( 'ab', 32 );
		$headers = array(
			'x_holded_webhook_event'     => 'product.delete',
			'x_holded_webhook_signature' => 'sha256=' . hash_hmac( 'sha256', $body, $secret ),
		);
		$connector = $this->connector( new Webhook_Test_Holded_Connector() );

		// Without secret only the URL token protects the endpoint.
		$this->assertSame( 'ignored', WEBHOOK::process( $connector, $payload, array( 'x_holded_webhook_signature' => 'sha256=bad' ), $body )['status'] );

		WEBHOOK::save_signing_secret( 'holded', $secret );
		$this->assertSame( $secret, WEBHOOK::get_signing_secret( 'holded' ) );

		// Valid signature.
		$this->assertSame( 'ignored', WEBHOOK::process( $connector, $payload, $headers, $body )['status'] );

		// Tampered body or wrong signature.
		$result = WEBHOOK::process( $connector, $payload, $headers, $body . ' ' );
		$this->assertSame( 'error', $result['status'] );
		$this->assertSame( 401, $result['code'] );

		WEBHOOK::save_signing_secret( 'holded', '' );
		$this->assertSame( '', WEBHOOK::get_signing_secret( 'holded' ) );
	}

	/**
	 * With a signing secret the URL token is not needed; the signature is mandatory instead.
	 */
	public function test_signing_secret_replaces_url_token() {
		$options = array( 'webhookstub' => array( 'name' => 'Webhookstub' ) );
		update_option(
			'connect_ecommerce',
			array(
				'connector'       => 'webhookstub',
				'connectors_meta' => array(
					'webhookstub' => array(
						'type'      => 'webhookstub',
						'status'    => 'active',
						'workflows' => array(
							'products' => 'yes',
							'orders'   => 'yes',
						),
					),
				),
			)
		);
		WEBHOOK::init( $options );

		$body    = file_get_contents( UNIT_TESTS_DATA_PLUGIN_DIR . 'webhook-holded-product-delete.json' );
		$secret  = 'whsec_' . str_repeat( 'cd', 32 );
		$request = new WP_REST_Request( 'POST', '/conecom/v1/webhooks/products/webhookstub' );
		$request->set_url_params( array( 'connector_id' => 'webhookstub' ) );
		$request->set_header( 'Content-Type', 'application/json' );
		$request->set_header( 'X-Holded-Webhook-Event', 'product.delete' );
		$request->set_body( $body );

		// Without secret (e.g. Odoo): the token is required and the URL carries it.
		$this->assertWPError( WEBHOOK::permission_check( $request ) );
		$this->assertStringContainsString( 'token=', WEBHOOK::get_webhook_url( 'webhookstub' ) );

		// With secret (e.g. Holded): no token in the URL, the signature decides.
		WEBHOOK::save_signing_secret( 'webhookstub', $secret );
		$this->assertTrue( WEBHOOK::uses_signature( 'webhookstub' ) );
		$this->assertStringNotContainsString( 'token=', WEBHOOK::get_webhook_url( 'webhookstub' ) );

		// Unsigned request is rejected at the door (real REST flow), without writing a log entry.
		$this->assertWPError( WEBHOOK::permission_check( $request ) );
		global $wp_rest_server;
		$wp_rest_server = new WP_REST_Server(); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
		do_action( 'rest_api_init', $wp_rest_server );
		$this->assertSame( 401, rest_get_server()->dispatch( $request )->get_status() );
		$this->assertSame( array(), WEBHOOK::get_logs( 'webhookstub' ) );
		$wp_rest_server = null; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited

		// Signed request is processed, verifying the signature once per delivery.
		$request->set_header( 'X-Holded-Webhook-Signature', 'sha256=' . hash_hmac( 'sha256', $body, $secret ) );
		Webhook_Test_Holded_Connector::$verify_calls = 0;
		$this->assertTrue( WEBHOOK::permission_check( $request ) );
		$response = WEBHOOK::handle_request( $request );
		$this->assertSame( 1, Webhook_Test_Holded_Connector::$verify_calls );
		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( 'delete', $response->get_data()['action'] );

		// Unsigned query parameters cannot turn a signed update into a deletion.
		$update  = '{"id":"6ac0c0726e2bde0e6408ad90","name":"Signed","kind":"simple","sku":"SIGNED-1","price":"3"}';
		$replay  = new WP_REST_Request( 'POST', '/conecom/v1/webhooks/products/webhookstub' );
		$replay->set_url_params( array( 'connector_id' => 'webhookstub' ) );
		$replay->set_query_params( array( 'deletedAt' => '1' ) );
		$replay->set_header( 'Content-Type', 'application/json' );
		$replay->set_header( 'X-Holded-Webhook-Event', 'product.update' );
		$replay->set_header( 'X-Holded-Webhook-Signature', 'sha256=' . hash_hmac( 'sha256', $update, $secret ) );
		$replay->set_body( $update );
		$this->assertArrayNotHasKey( 'deletedAt', WEBHOOK::get_payload( $replay, true ) );
		$this->assertSame( 'upsert', WEBHOOK::handle_request( $replay )->get_data()['action'] );

		// Unsigned headers cannot turn it into a deletion either.
		$replay->set_query_params( array() );
		$replay->set_header( 'X-Holded-Webhook-Event', 'product.delete' );
		$this->assertSame( 'upsert', WEBHOOK::handle_request( $replay )->get_data()['action'] );

		// A connector that does not verify signatures keeps requiring the token, even with a secret saved.
		$this->assertFalse( WEBHOOK::uses_signature( 'webhookstub', new Webhook_Test_Connector() ) );

		delete_option( 'connect_ecommerce' );
	}

	/**
	 * Identifiers are opaque: percent-encoded-looking sequences are kept, tags and control characters removed.
	 */
	public function test_sanitize_item_keeps_identifiers_verbatim() {
		$item = WEBHOOK::sanitize_item(
			array(
				'id'        => "erp%2F42\n",
				'sku'       => 'SKU%20<b>1</b>',
				'variants'  => array( array( 'id' => 'v%2F1', 'sku' => 'V%2F1' ) ),
				'packItems' => array( array( 'pid' => 'p%2F1#v%2F2' ) ),
			)
		);

		$this->assertSame( 'erp%2F42', $item['id'] );
		$this->assertSame( 'SKU%201', $item['sku'] );
		$this->assertSame( 'v%2F1', $item['variants'][0]['id'] );
		$this->assertSame( 'V%2F1', $item['variants'][0]['sku'] );
		$this->assertSame( 'p%2F1#v%2F2', $item['packItems'][0]['pid'] );
	}

	/**
	 * Signing secrets are opaque: percent-encoded-looking sequences are kept verbatim.
	 */
	public function test_signing_secret_is_kept_verbatim() {
		WEBHOOK::save_signing_secret( 'holded', "  whsec_ab%2Fcd+ef/gh=\n" );

		$this->assertSame( 'whsec_ab%2Fcd+ef/gh=', WEBHOOK::get_signing_secret( 'holded' ) );
	}

	/**
	 * Removing a connector revokes its webhook token, signing secret and logs.
	 */
	public function test_removed_connector_credentials_are_revoked() {
		$meta = array(
			'type'      => 'holded',
			'status'    => 'active',
			'workflows' => array(
				'products' => 'yes',
				'orders'   => 'yes',
			),
		);
		update_option(
			'connect_ecommerce',
			array(
				'connector'       => 'holded',
				'connectors_meta' => array(
					'holded'   => $meta,
					'holded_2' => $meta,
				),
			)
		);
		WEBHOOK::get_token( 'holded' );
		WEBHOOK::get_token( 'holded_2' );
		WEBHOOK::save_signing_secret( 'holded_2', 'whsec_old' );
		WEBHOOK::add_log( 'holded_2', array( 'status' => 'ok' ) );

		update_option(
			'connect_ecommerce',
			array(
				'connector'       => 'holded',
				'connectors_meta' => array( 'holded' => $meta ),
			)
		);

		$this->assertSame( '', WEBHOOK::get_token( 'holded_2', false ) );
		$this->assertSame( '', WEBHOOK::get_signing_secret( 'holded_2' ) );
		$this->assertSame( array(), WEBHOOK::get_logs( 'holded_2' ) );
		$this->assertNotSame( '', WEBHOOK::get_token( 'holded', false ) );

		delete_option( 'connect_ecommerce' );
	}

	/**
	 * forget_connector() (used by the AJAX removal, which writes the option directly) revokes everything.
	 */
	public function test_forget_connector() {
		WEBHOOK::get_token( 'odoo' );
		WEBHOOK::get_token( 'holded' );
		WEBHOOK::save_signing_secret( 'odoo', 'secret' );
		WEBHOOK::add_log( 'odoo', array( 'status' => 'ok' ) );
		WEBHOOK::add_log( 'holded', array( 'status' => 'ok' ) );

		WEBHOOK::forget_connector( 'odoo' );

		$this->assertSame( '', WEBHOOK::get_token( 'odoo', false ) );
		$this->assertSame( '', WEBHOOK::get_signing_secret( 'odoo' ) );
		$this->assertSame( array(), WEBHOOK::get_logs( 'odoo' ) );
		$this->assertNotSame( '', WEBHOOK::get_token( 'holded', false ) );
		$this->assertCount( 1, WEBHOOK::get_logs( 'holded' ) );
	}

	/**
	 * The log limit applies per connector: a busy connector does not evict the others.
	 */
	public function test_log_limit_is_per_connector() {
		WEBHOOK::add_log( 'odoo', array( 'status' => 'ok' ) );
		for ( $i = 0; $i < WEBHOOK::LOG_LIMIT + 10; $i++ ) {
			WEBHOOK::add_log( 'holded', array( 'status' => 'ok' ) );
		}

		$this->assertCount( WEBHOOK::LOG_LIMIT, WEBHOOK::get_logs( 'holded' ) );
		$this->assertCount( 1, WEBHOOK::get_logs( 'odoo' ) );
	}

	/**
	 * Without a signing secret the token fallback applies: verify_webhook() is not called.
	 */
	public function test_verify_webhook_not_called_without_secret() {
		$connapi = new class() extends Webhook_Test_Connector {
			/**
			 * Strict verifier that rejects everything.
			 *
			 * @param string $raw_body Raw body.
			 * @param array  $headers  Headers.
			 * @param string $secret   Secret.
			 * @return bool
			 */
			public function verify_webhook( $raw_body, $headers = array(), $secret = '' ) {
				return false;
			}
		};

		$result = WEBHOOK::process( $this->connector( $connapi ), array( 'id' => 'erp-9' ) );

		$this->assertNotSame( 401, $result['code'] ?? null );
		$this->assertSame( array( 'erp-9' ), $connapi->requested );
	}

	/**
	 * Connectors declaring "product" in disable_modules never sync products by webhook.
	 */
	public function test_connector_without_products_module_is_ignored() {
		$connapi   = new Webhook_Test_Connector();
		$connector = $this->connector( $connapi );

		$connector['options'] = array( 'disable_modules' => array( 'product' ) );
		$result               = WEBHOOK::process( $connector, array( 'id' => 'erp-1' ) );

		$this->assertSame( 'ignored', $result['status'] );
		$this->assertSame( array(), $connapi->requested );
	}

	/**
	 * Locks are released only by their owner, and a stale lock is evicted only if unchanged.
	 */
	public function test_lock_release_is_ownership_aware() {
		global $wpdb;
		$acquire = new ReflectionMethod( WEBHOOK::class, 'acquire_lock' );
		$release = new ReflectionMethod( WEBHOOK::class, 'release_lock' );
		$acquire->setAccessible( true );
		$release->setAccessible( true );
		$read = function ( $name ) use ( $wpdb ) {
			return $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", $name ) );
		};

		$first = $acquire->invoke( null, 'owner-test', 0 );
		$this->assertNotEmpty( $first );
		$this->assertSame( array(), $acquire->invoke( null, 'owner-test', 0 ) );

		// Another request took over the row (e.g. after evicting it): the first owner cannot delete it.
		$wpdb->update( $wpdb->options, array( 'option_value' => time() . ':other' ), array( 'option_name' => $first['name'] ) );
		$release->invoke( null, $first );
		$this->assertSame( time() . ':other', $read( $first['name'] ) );

		// A stale lock is evicted and replaced by a new owner.
		$wpdb->update( $wpdb->options, array( 'option_value' => ( time() - WEBHOOK::LOCK_TTL - 5 ) . ':dead' ), array( 'option_name' => $first['name'] ) );
		$second = $acquire->invoke( null, 'owner-test', 0 );
		$this->assertNotEmpty( $second );
		$this->assertSame( $second['value'], $read( $second['name'] ) );

		$release->invoke( null, $second );
		$this->assertNull( $read( $second['name'] ) );
	}

	/**
	 * The fallback API read runs under the product lock, so a later delete cannot overtake it.
	 */
	public function test_api_fallback_runs_under_product_lock() {
		global $wpdb;
		$connapi = new class() extends Webhook_Test_Connector {
			/**
			 * Whether the product lock was held during the API read.
			 *
			 * @var bool|null
			 */
			public $locked = null;

			/**
			 * Records whether the product lock row exists while fetching.
			 *
			 * @param string|int|null $product_id Remote product ID.
			 * @param string|int|null $period     Period.
			 * @return array
			 */
			public function get_products( $product_id = null, $period = null ) {
				global $wpdb;
				$name         = 'conecom_webhook_lock_' . md5( 'holded|' . $product_id );
				$this->locked = null !== $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", $name ) );
				return parent::get_products( $product_id, $period );
			}
		};

		WEBHOOK::process( $this->connector( $connapi ), array( 'id' => 'erp-7' ) );

		$this->assertTrue( $connapi->locked );
		$name = 'conecom_webhook_lock_' . md5( 'holded|erp-7' );
		$this->assertNull( $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", $name ) ) );
	}

	/**
	 * When the log lock cannot be acquired, the log option is not rewritten without it.
	 */
	public function test_log_is_not_written_without_lock() {
		$acquire = new ReflectionMethod( WEBHOOK::class, 'acquire_lock' );
		$release = new ReflectionMethod( WEBHOOK::class, 'release_lock' );
		$acquire->setAccessible( true );
		$release->setAccessible( true );

		WEBHOOK::add_log( 'holded', array( 'status' => 'ok' ) );
		$busy = $acquire->invoke( null, 'logs', 0 );
		add_filter( 'conecom_webhook_lock_wait', '__return_zero' );

		WEBHOOK::add_log( 'holded', array( 'status' => 'error' ) );

		remove_filter( 'conecom_webhook_lock_wait', '__return_zero' );
		$release->invoke( null, $busy );
		$this->assertCount( 1, WEBHOOK::get_logs( 'holded' ) );
	}

	/**
	 * Signed requests must carry the product in the body: an unsigned query ID is not used.
	 */
	public function test_signed_request_without_body_is_rejected() {
		update_option(
			'connect_ecommerce',
			array(
				'connector'       => 'webhookstub',
				'connectors_meta' => array(
					'webhookstub' => array(
						'type'      => 'webhookstub',
						'status'    => 'active',
						'workflows' => array( 'products' => 'yes' ),
					),
				),
			)
		);
		WEBHOOK::init( array( 'webhookstub' => array( 'name' => 'Webhookstub' ) ) );
		WEBHOOK::save_signing_secret( 'webhookstub', 'whsec_' . str_repeat( 'ef', 32 ) );

		$request = new WP_REST_Request( 'GET', '/conecom/v1/webhooks/products/webhookstub' );
		$request->set_url_params( array( 'connector_id' => 'webhookstub' ) );
		$request->set_query_params( array( 'id' => '42' ) );
		$response = WEBHOOK::handle_request( $request );

		$this->assertSame( 400, $response->get_status() );
		$this->assertStringContainsString( 'body', $response->get_data()['message'] );

		WEBHOOK::save_signing_secret( 'webhookstub', '' );
		delete_option( 'connect_ecommerce' );
	}

	/**
	 * A remote ID 0 is a valid identifier for a complete item.
	 */
	public function test_zero_id_item_can_be_complete() {
		$this->assertTrue( WEBHOOK::is_item_complete( array( 'id' => 0 ), true ) );
		$this->assertTrue( WEBHOOK::is_item_complete( array( 'id' => '0' ), true ) );
		$this->assertFalse( WEBHOOK::is_item_complete( array( 'id' => '' ), true ) );
		$this->assertFalse( WEBHOOK::is_item_complete( array( 'name' => 'No ID' ), true ) );
	}

	/**
	 * Credential writes read the option fresh, so a concurrent change to another connector is kept.
	 */
	public function test_credential_write_keeps_concurrent_change() {
		global $wpdb;
		WEBHOOK::save_signing_secret( 'holded', 'whsec_a' );

		// Another admin saved odoo's secret in a parallel request (this request's cache is stale).
		$wpdb->update(
			$wpdb->options,
			array( 'option_value' => maybe_serialize( array( 'holded' => 'whsec_a', 'odoo' => 'secret_b' ) ) ),
			array( 'option_name' => WEBHOOK::OPTION_SECRETS )
		);

		WEBHOOK::save_signing_secret( 'holded_2', 'whsec_c' );

		wp_cache_delete( WEBHOOK::OPTION_SECRETS, 'options' );
		$this->assertSame( 'secret_b', WEBHOOK::get_signing_secret( 'odoo' ) );
		$this->assertSame( 'whsec_c', WEBHOOK::get_signing_secret( 'holded_2' ) );
		delete_option( WEBHOOK::OPTION_SECRETS );
	}

	/**
	 * Unsupported by default in the connector contract.
	 */
	public function test_contract_defaults() {
		$connector = new class() extends CONECOM_Abstract_Connector_API {};

		$this->assertSame( 'error', $connector->parse_webhook_product( array() )['status'] );
		$this->assertTrue( $connector->verify_webhook( '', array(), 'whsec_x' ) );
		$this->assertSame( '', $connector->get_webhook_instructions( 'https://example.com' ) );
		$this->assertFalse( $connector->supports_capability( 'parse_webhook_product' ) );
		$this->assertTrue( ( new Webhook_Test_Holded_Connector() )->supports_capability( 'parse_webhook_product' ) );
	}
}
