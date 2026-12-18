<?php
/**
 * Library for Connect WooCommerce
 *
 * @package    WordPress
 * @author     David Perez <david@closemarketing.es>
 * @copyright  2022 Closemarketing
 * @version    1.5.10
 */

namespace CLOSE\ConnectEcommerce;

defined( 'ABSPATH' ) || exit;

use CLOSE\ConnectEcommerce\Admin\Settings;
use CLOSE\ConnectEcommerce\Admin\Settings_Payment_Methods;
use CLOSE\ConnectEcommerce\Admin\Settings_Invoice_Payment;
use CLOSE\ConnectEcommerce\Admin\Invoice_Payment_Fields;
use CLOSE\ConnectEcommerce\Admin\Setup_Wizard;
use CLOSE\ConnectEcommerce\Admin\Import_Products;
use CLOSE\ConnectEcommerce\Admin\Widget_Order;
use CLOSE\ConnectEcommerce\Admin\Widget_Product;
use CLOSE\ConnectEcommerce\Admin\Orders;
use CLOSE\ConnectEcommerce\Admin\Notices;
use CLOSE\ConnectEcommerce\Admin\Taxes_Rates;
use CLOSE\ConnectEcommerce\Admin\Taxes_Types_ERP;
use CLOSE\ConnectEcommerce\Admin\Webhooks;
use CLOSE\ConnectEcommerce\Helpers\HELPER;
use CLOSE\ConnectEcommerce\Helpers\WEBHOOK;
use CLOSE\ConnectEcommerce\Frontend\Checkout;
use CLOSE\ConnectEcommerce\Frontend\MyAccount;

/**
 * Class Wrapper.
 *
 * @since Version 3 digits
 */
class Base {

	/**
	 * Options of plugin.
	 *
	 * @var array
	 */
	private $options = array();

	/**
	 * Construct of class
	 *
	 * @param array $options Options of plugin.
	 */
	public function __construct( $options = array() ) {
		$this->options   = $options;
		$connectors_data = HELPER::get_connectors( $options );
		$connector       = HELPER::get_connector( $options );

		add_action( 'update_option_woocommerce_prices_include_tax', array( HELPER::class, 'sync_tax_option_with_woocommerce' ) );

		// The recurring sync callbacks must exist outside the admin too: Action Scheduler runs them from WP-Cron / WP-CLI.
		if ( ! is_admin() && ( wp_doing_cron() || ( defined( 'WP_CLI' ) && WP_CLI ) ) ) {
			new Import_Products( $connector, $connectors_data );
		}

		if ( is_admin() ) {
			// Register the form handler on every admin request, including admin-post.php.
			new Settings_Payment_Methods();
			new Settings( $connectors_data );
			new Settings_Invoice_Payment();
			new Invoice_Payment_Fields();
			new Setup_Wizard( $options );
			new Import_Products( $connector, $connectors_data );
			new Widget_Product( $connector, $connectors_data );
			new Widget_Order( $connector, $connectors_data );
			new Notices();
			new Taxes_Rates( $connector );
			new Taxes_Types_ERP( $connector );
			new Webhooks();
		} else {
			// Cron callbacks must exist outside the admin too: WP Cron and WP-CLI run Action Scheduler there.
			new Import_Products( $connector, $connectors_data, false );
		}

		// Product webhooks endpoint (REST API).
		WEBHOOK::init( $options );

		new Orders( $connector, $connectors_data );
		new Checkout( $connector );
		new MyAccount( $connector );
	}

	/**
	 * Get options of plugin.
	 *
	 * @return array
	 */
	public function get_options() {
		return $this->options;
	}
}
