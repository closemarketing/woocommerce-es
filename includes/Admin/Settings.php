<?php
/**
 * Library for admin settings
 *
 * @package    WordPress
 * @author     David Perez <david@closemarketing.es>
 * @copyright  2019 Closemarketing
 * @version    1.0
 */

namespace CLOSE\ConnectEcommerce\Admin;

defined( 'ABSPATH' ) || exit;

use CLOSE\ConnectEcommerce\Helpers\PROD;
use CLOSE\ConnectEcommerce\Helpers\TAX;
use CLOSE\ConnectEcommerce\Helpers\HELPER;
use CLOSE\ConnectEcommerce\Helpers\AI;
use CLOSE\ConnectEcommerce\Helpers\CRON;
use CLOSE\ConnectEcommerce\Helpers\ALERT;
use CLOSE\ConnectEcommerce\Helpers\WEBHOOK;
use CLOSE\ConnectEcommerce\Connector\CONECOM_Abstract_Connector_API;

/**
 * Library for WooCommerce Settings
 *
 * Settings in order to sync products
 *
 * @package    WordPress
 * @author     David Perez <david@closemarketing.es>
 * @copyright  2019 Closemarketing
 * @version    0.1
 */

/**
 * Class Admin Connect WooCommerce.
 */
class Settings {
	/**
	 * Settings
	 *
	 * @var array
	 */
	private $settings;

	/**
	 * Settings
	 *
	 * @var array
	 */
	private $settings_public;

	/**
	 * Settings
	 *
	 * @var array
	 */
	private $settings_prod_mergevars;

	/**
	 * Options name for getting settings
	 *
	 * @var array
	 */
	private $options;

	/**
	 * API Object
	 *
	 * @var object
	 */
	private $connapi_erp;

	/**
	 * Settings AI
	 *
	 * @var string
	 */
	private $settings_ai;

	/**
	 * Settings slug
	 *
	 * @var string
	 */
	private $is_mergevars;

	/**
	 * Settings slug
	 *
	 * @var string
	 */
	private $is_disabled_orders;

	/**
	 * Connector
	 *
	 * @var string
	 */
	private $connector;

	/**
	 * All options
	 *
	 * @var array
	 */
	private $all_options;

	/**
	 * Connector type slug.
	 *
	 * @var string
	 */
	private $connector_type = '';

	/**
	 * Connector identifier.
	 *
	 * @var string
	 */
	private $connector_id = '';

	/**
	 * All configured connectors.
	 *
	 * @var array
	 */
	private $connectors = array();

	/**
	 * Connectors metadata.
	 *
	 * @var array
	 */
	private $connectors_meta = array();

	/**
	 * Workflow keys.
	 *
	 * @var array
	 */
	private $workflows = array();

	/**
	 * Settings slug
	 *
	 * @var string
	 */
	private $settings_all;

	/**
	 * Settings slug
	 *
	 * @var string
	 */
	private $is_disabled_ai;


	/**
	 * Whether the active connector does not manage a product catalog.
	 *
	 * @var bool
	 */
	private $is_disabled_products;

	/**
	 * Whether the active connector has payment method mappings available.
	 *
	 * @var bool
	 */
	private $have_payments_methods;

	/**
	 * Available connector definitions.
	 *
	 * @var array
	 */
	private $connector_definitions = array();

	/**
	 * Construct of class
	 *
	 * @param array $connectors_data Connectors payload from HELPER.
	 * @return void
	 */
	public function __construct( $connectors_data ) {
		$this->settings_all    = $connectors_data['settings_all'] ?? get_option( 'connect_ecommerce' );
		$this->connectors      = $connectors_data['items'] ?? array();
		$this->connectors_meta = $connectors_data['meta'] ?? array();
		$this->workflows       = array_fill_keys( HELPER::get_workflows(), true );

		$this->connector_id = $connectors_data['active'] ?? '';
		if ( empty( $this->connector_id ) && ! empty( $this->connectors ) ) {
			$this->connector_id = array_key_first( $this->connectors );
		}

		$current_connector    = $this->connectors[ $this->connector_id ] ?? array();
		$this->connector      = $current_connector['id'] ?? $this->connector_id;
		$this->connector_type = $current_connector['connector'] ?? '';
		$this->settings       = $current_connector['settings'] ?? array();
		$this->all_options    = $current_connector['all_options'] ?? array();

		$this->connector_definitions = $this->all_options;
		if ( empty( $this->connector_definitions ) && function_exists( 'conecom_get_options' ) ) {
			$this->connector_definitions = conecom_get_options();
		}

		$this->options              = $current_connector['options'] ?? array();
		$this->connapi_erp          = $current_connector['connapi_erp'] ?? null;
		$this->is_mergevars         = $current_connector['is_mergevars'] ?? false;
		$this->is_disabled_orders   = $current_connector['is_disabled_orders'] ?? false;
		$this->is_disabled_ai       = $current_connector['is_disabled_ai'] ?? false;
		$this->is_disabled_products = in_array( 'product', $this->options['disable_modules'] ?? array(), true );

		$payment_methods_enabled     = ! array_key_exists( 'payment_methods', $this->options ) || ! empty( $this->options['payment_methods'] );
		$this->have_payments_methods = $payment_methods_enabled && ! empty( $this->connapi_erp ) && HELPER::connector_supports( $this->connapi_erp, 'get_payment_methods' );

		add_action( 'admin_menu', array( $this, 'add_plugin_page' ) );
		add_action( 'admin_init', array( $this, 'page_init' ) );
		add_action( 'wp_ajax_conecom_remove_connector', array( $this, 'ajax_remove_connector' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'register_scripts' ) );

		// If connector is saved but the plugin is no longer active (no options/api loaded), still register the admin page so the user can change the connector.
		if ( ! empty( $this->connector ) && empty( $this->options ) && ! empty( $this->connapi_erp ) ) {
			return;
		}

		add_action( 'wp_ajax_connect_ecommerce_test_alert', array( $this, 'test_alert_callback' ) );
	}

	/**
	 * Whether the saved connector is fully active (plugin loaded and options available).
	 *
	 * Returns false when a connector slug is saved but the corresponding plugin is
	 * no longer active, so settings can still be shown to allow changing the connector.
	 *
	 * @return bool
	 */
	private function is_connector_active() {
		return ! empty( $this->connector ) && ! empty( $this->options );
	}

	/**
	 * Test whether a connector can currently authenticate with its remote API.
	 *
	 * Connector add-ons historically return either a boolean or an array with an
	 * `ok`/`error` status, so both contracts must be supported here.
	 *
	 * @param string $conn_id   Connector ID.
	 * @param array  $connector Connector context.
	 * @return bool
	 */
	private function is_connector_connected( $conn_id, $connector ) {
		$status = $this->get_connection_status( (string) $conn_id, $connector );

		return $status['connected'];
	}

	/**
	 * Returns the cached result of the connector connection test.
	 *
	 * The test is a remote request, so it is cached to avoid stalling every settings page load.
	 *
	 * @param string $connector_id Connector ID, used as cache key.
	 * @param array  $connector    Connector payload.
	 * @return array{connected: bool, message: string}
	 */
	private function get_connection_status( $connector_id, $connector ) {
		$api = $connector['connapi_erp'] ?? null;

		if ( empty( $api ) || ! is_callable( array( $api, 'check_can_sync' ) ) ) {
			return array(
				'connected' => false,
				'message'   => '',
			);
		}

		$transient_key = '' !== $connector_id ? 'conecom_conn_status_' . md5( $connector_id ) : '';
		if ( '' !== $transient_key ) {
			$cached = get_transient( $transient_key );
			if ( is_array( $cached ) && isset( $cached['connected'] ) ) {
				return $cached;
			}
		}

		$status = array(
			'connected' => false,
			'message'   => '',
		);
		try {
			$result = $api->check_can_sync();
			if ( is_array( $result ) ) {
				$status['connected'] = 'ok' === ( $result['status'] ?? '' );
				$status['message']   = (string) ( $result['message'] ?? '' );
			} else {
				$status['connected'] = (bool) $result;
				$status['message']   = $result ? '' : __( 'We couldn\'t connect to the API', 'woocommerce-es' );
			}
		} catch ( \Throwable $exception ) {
			unset( $exception );
		}

		if ( '' !== $transient_key ) {
			// Failures are cached for less time so a fixed connection is picked up quickly.
			set_transient( $transient_key, $status, $status['connected'] ? 5 * MINUTE_IN_SECONDS : MINUTE_IN_SECONDS );
		}

		return $status;
	}

	/**
	 * Adds plugin page.
	 *
	 * @return void
	 */
	public function add_plugin_page() {
		add_submenu_page(
			'woocommerce',
			__( 'Connect Ecommerce', 'woocommerce-es' ),
			__( 'Connect Ecommerce', 'woocommerce-es' ),
			'manage_options',
			'connect_ecommerce',
			array( $this, 'create_admin_page' )
		);
	}

	/**
	 * Create admin page.
	 *
	 * @return void
	 */
	public function create_admin_page() {
		$special_tabs = array();
		if ( $this->is_connector_active() ) {
			$this->settings_public         = get_option( 'connect_ecommerce_public' );
			$this->settings_prod_mergevars = get_option( 'connect_ecommerce_prod_mergevars' );
			$this->settings_ai             = get_option( 'connect_ecommerce_ai' );
			$special_tabs                  = ! empty( $this->options['settings_special_tabs'] ) ? $this->options['settings_special_tabs'] : array();
		}
		$plugin_logo = CONECOM_PLUGIN_URL . 'includes/assets/logo.png';
		$docs_url    = 'https://close.technology/wordpress-plugins/connect-ecommerce/';
		?>
		<div class="connect-ecommerce-settings">
			<div class="header-wrap">
				<div class="wrapper">
					<h2 style="display: none;"></h2>
					<div id="nag-container"></div>
					<div class="header connwoo-header">
						<div class="logo connwoo-brand">
							<img src="<?php echo esc_url( $plugin_logo ); ?>" height="47" width="154" alt="<?php esc_attr_e( 'Connect Ecommerce', 'woocommerce-es' ); ?>"/>
							<span class="connwoo-header-divider" aria-hidden="true"></span>
							<h2>
								<?php
								esc_html_e( 'Connect Ecommerce & EU VAT Compliance', 'woocommerce-es' );
								?>
							</h2>
							<span class="connwoo-version"><?php echo esc_html( 'v' . CONECOM_VERSION ); ?></span>
						</div>
						<div class="connwoo-header-actions">
							<a href="<?php echo esc_url( $docs_url ); ?>" target="_blank" rel="noopener noreferrer" class="connwoo-docs-link">
								<?php esc_html_e( 'Documentation', 'woocommerce-es' ); ?>
							</a>
							<a href="<?php echo esc_url( wp_nonce_url( admin_url( 'admin.php?conecom_reset_wizard=1' ), 'conecom_reset_wizard' ) ); ?>" class="button button-secondary connwoo-header-btn">
								<?php esc_html_e( 'Run setup wizard', 'woocommerce-es' ); ?>
							</a>
						</div>
					</div>
				</div>
			</div>
			<div class="wrap">
				<?php
				// Main tabs. Default to first connector tab, or Settings when no connector plugin is active.
				$default_tab = 'general';
				if ( $this->is_connector_active() && ! empty( $this->connector_id ) ) {
					$default_tab = 'connector_' . $this->connector_id;
				}
				$active_tab = isset( $_GET['tab'] ) ? sanitize_text_field( wp_unslash( $_GET['tab'] ) ) : $default_tab;

				// Detect if active tab is a connector tab (prefix 'connector_').
				$active_connector_tab = '';
				if ( 0 === strpos( $active_tab, 'connector_' ) ) {
					$active_connector_tab = substr( $active_tab, strlen( 'connector_' ) );
				}

				// Detect if active tab is a license tab (custom tab with slug ending in '-license').
				$active_license_tab = ( '-license' === substr( $active_tab, -8 ) ) ? $active_tab : '';

				// Subtabs.
				$active_subtab = isset( $_GET['subtab'] ) ? sanitize_text_field( wp_unslash( $_GET['subtab'] ) ) : '';

				// Set default subtabs.
				if ( ! empty( $active_connector_tab ) && empty( $active_subtab ) ) {
					$conn_for_default = $this->connectors[ $active_connector_tab ] ?? array();
					$is_products_off  = $conn_for_default['is_disabled_products'] ?? false;
					$active_subtab    = $is_products_off ? 'sync_orders' : 'sync_products';
				}
				// Connectors without a product catalog only expose the Orders subtab.
				if ( ! empty( $active_connector_tab ) && 'sync_products' === $active_subtab ) {
					$conn_for_default = $this->connectors[ $active_connector_tab ] ?? array();
					if ( $conn_for_default['is_disabled_products'] ?? false ) {
						$active_subtab = 'sync_orders';
					}
				}
				if ( 'general' === $active_tab && empty( $active_subtab ) ) {
					$active_subtab = 'connectors';
				}
				// Backwards compatibility: redirect old tab slugs.
				if ( 'settings' === $active_tab ) {
					$active_tab    = 'general';
					$active_subtab = 'connectors';
				}
				if ( 'synchronization' === $active_tab && ! empty( $this->connector_id ) ) {
					$active_tab           = 'connector_' . $this->connector_id;
					$active_connector_tab = $this->connector_id;
					if ( empty( $active_subtab ) || 'automate' === $active_subtab ) {
						$active_subtab = 'sync_products';
					}
				}
				?>
				<?php
				// Support for connect_ecommerce_settings_tabs (custom tabs). License tabs (slug ending in
				// '-license') are grouped under a single "License" parent tab instead of listed individually.
				$custom_tabs  = apply_filters( 'connect_ecommerce_settings_tabs', array() );
				$license_tabs = array();
				$other_tabs   = array();
				foreach ( $custom_tabs as $custom_tab ) {
					$tab_slug = isset( $custom_tab['tab'] ) ? $custom_tab['tab'] : '';
					if ( '-license' === substr( $tab_slug, -8 ) ) {
						$license_tabs[] = $custom_tab;
					} else {
						$other_tabs[] = $custom_tab;
					}
				}
				?>
				<h2 class="nav-tab-wrapper">
					<?php
					// One tab per active configured connector.
					foreach ( $this->connectors as $conn_id => $conn_data ) {
						$conn_meta   = $conn_data['meta'] ?? array();
						$conn_status = $conn_meta['status'] ?? 'active';
						if ( 'active' !== $conn_status ) {
							continue;
						}
						$conn_tab_slug     = 'connector_' . $conn_id;
						$conn_tab_label    = $conn_meta['label'] ?? $conn_id;
						$conn_is_active    = $conn_tab_slug === $active_tab ? 'nav-tab-active' : '';
						$conn_no_products  = $conn_data['is_disabled_products'] ?? false;
						$conn_tab_subtab   = $conn_no_products ? 'sync_orders' : 'sync_products';
						$conn_is_connected = $this->is_connector_connected( $conn_id, $conn_data );
						$conn_dot_class    = $conn_is_connected ? 'is-ready' : 'is-unavailable';
						$conn_status_label = $conn_is_connected ? __( 'Connected', 'woocommerce-es' ) : __( 'Connection failed', 'woocommerce-es' );
						printf(
							'<a href="?page=connect_ecommerce&tab=%s&subtab=%s" class="nav-tab %s"><span class="connwoo-status-dot %s" role="img" aria-label="%s" title="%s"></span>%s</a>',
							esc_attr( $conn_tab_slug ),
							esc_attr( $conn_tab_subtab ),
							esc_attr( $conn_is_active ),
							esc_attr( $conn_dot_class ),
							esc_attr( $conn_status_label ),
							esc_attr( $conn_status_label ),
							esc_html( $conn_tab_label )
						);
					}

					// Settings tab (VAT, AI, Alerts, Connector Manager).
					?>
					<span class="connwoo-nav-divider" aria-hidden="true"></span>
					<a href="?page=connect_ecommerce&tab=general&subtab=connectors" class="nav-tab <?php echo 'general' === $active_tab ? 'nav-tab-active' : ''; ?>"><?php esc_html_e( 'Settings', 'woocommerce-es' ); ?></a>
					<?php
					if ( $this->is_connector_active() && in_array( 'subscriptions', $special_tabs, true ) ) {
						?>
						<a href="?page=connect_ecommerce&tab=subscriptions" class="nav-tab <?php echo 'subscriptions' === $active_tab ? 'nav-tab-active' : ''; ?>"><?php esc_html_e( 'Subscriptions', 'woocommerce-es' ); ?></a>
						<?php
					}

					// License tab (groups each connector's license custom tab as a submenu).
					if ( ! empty( $license_tabs ) ) {
						?>
						<a href="?page=connect_ecommerce&tab=<?php echo esc_attr( $license_tabs[0]['tab'] ); ?>" class="nav-tab <?php echo ! empty( $active_license_tab ) ? 'nav-tab-active' : ''; ?>"><?php esc_html_e( 'License', 'woocommerce-es' ); ?></a>
						<?php
					}

					// Remaining custom tabs (not license tabs).
					foreach ( $other_tabs as $custom_tab ) {
						$tab_slug  = isset( $custom_tab['tab'] ) ? $custom_tab['tab'] : '';
						$tab_label = isset( $custom_tab['label'] ) ? $custom_tab['label'] : '';
						if ( ! empty( $tab_slug ) && ! empty( $tab_label ) ) {
							?>
							<a href="?page=connect_ecommerce&tab=<?php echo esc_attr( $tab_slug ); ?>" class="nav-tab <?php echo esc_attr( $tab_slug ) === $active_tab ? 'nav-tab-active' : ''; ?>"><?php echo esc_html( $tab_label ); ?></a>
							<?php
						}
					}

					do_action( 'connect_ecommerce_settings_tabs', $active_tab );
					?>
				</h2>
				<div class="connwoo-page-content">
					<?php settings_errors(); ?>

				<?php
				// Subtabs for connector tab: Products, Orders, Connection, Merge Vars, Payment Methods.
				if ( ! empty( $active_connector_tab ) && isset( $this->connectors[ $active_connector_tab ] ) ) {
					$tab_conn_data        = $this->connectors[ $active_connector_tab ];
					$tab_is_mergevars     = $tab_conn_data['is_mergevars'] ?? false;
					$tab_is_disabled_ord  = $tab_conn_data['is_disabled_orders'] ?? false;
					$tab_is_disabled_prd  = $tab_conn_data['is_disabled_products'] ?? false;
					$tab_connapi          = $tab_conn_data['connapi_erp'] ?? null;
					$tab_conn_options     = $tab_conn_data['options'] ?? array();
					$tab_payments_enabled = ! array_key_exists( 'payment_methods', $tab_conn_options ) || ! empty( $tab_conn_options['payment_methods'] );
					$tab_has_payments     = $tab_payments_enabled && ! empty( $tab_connapi ) && HELPER::connector_supports( $tab_connapi, 'get_payment_methods' );
					$tab_conn_prefix      = '?page=connect_ecommerce&tab=' . esc_attr( 'connector_' . $active_connector_tab );
					?>
					<ul class="subsubsub">
						<?php if ( ! $tab_is_disabled_prd ) : ?>
						<li><a href="<?php echo esc_attr( $tab_conn_prefix ); ?>&subtab=sync_products" class="<?php echo 'sync_products' === $active_subtab ? 'current' : ''; ?>"><?php esc_html_e( 'Products', 'woocommerce-es' ); ?></a></li>
						<?php endif; ?>
						<?php
						if ( ! $tab_is_disabled_ord ) {
							?>
							<li><a href="<?php echo esc_attr( $tab_conn_prefix ); ?>&subtab=sync_orders" class="<?php echo 'sync_orders' === $active_subtab ? 'current' : ''; ?>"><?php esc_html_e( 'Orders', 'woocommerce-es' ); ?></a></li>
							<?php
						}
						?>
						<li><a href="<?php echo esc_attr( $tab_conn_prefix ); ?>&subtab=connection" class="<?php echo 'connection' === $active_subtab ? 'current' : ''; ?>"><?php esc_html_e( 'Connection & options', 'woocommerce-es' ); ?></a></li>
						<?php
						if ( $tab_is_mergevars ) {
							?>
							<li><a href="<?php echo esc_attr( $tab_conn_prefix ); ?>&subtab=merge_vars" class="<?php echo 'merge_vars' === $active_subtab ? 'current' : ''; ?>"><?php esc_html_e( 'Merge vars', 'woocommerce-es' ); ?></a></li>
							<?php
						}
						if ( $tab_has_payments ) {
							?>
							<li><a href="<?php echo esc_attr( $tab_conn_prefix ); ?>&subtab=payment_methods" class="<?php echo 'payment_methods' === $active_subtab ? 'current' : ''; ?>"><?php esc_html_e( 'Payment Methods', 'woocommerce-es' ); ?></a></li>
							<?php
						}
						?>
					</ul>
					<br class="clear">
					<?php
				}

				// Subtabs for License tab: one per connector license custom tab.
				if ( ! empty( $active_license_tab ) && ! empty( $license_tabs ) ) {
					?>
					<ul class="subsubsub">
						<?php
						foreach ( $license_tabs as $license_tab ) {
							$lt_slug  = $license_tab['tab'] ?? '';
							$lt_label = $license_tab['label'] ?? $lt_slug;
							// Strip a trailing " License" from the label since it repeats under the License parent tab.
							$lt_label = preg_replace( '/\s*License$/i', '', $lt_label );
							?>
							<li><a href="?page=connect_ecommerce&tab=<?php echo esc_attr( $lt_slug ); ?>" class="<?php echo $lt_slug === $active_tab ? 'current' : ''; ?>"><?php echo esc_html( $lt_label ); ?></a></li>
							<?php
						}
						?>
					</ul>
					<br class="clear">
					<?php
				}

				// Subtabs for General tab.
				if ( 'general' === $active_tab ) {
					?>
					<ul class="subsubsub">
						<li><a href="?page=connect_ecommerce&tab=general&subtab=connectors" class="<?php echo 'connectors' === $active_subtab ? 'current' : ''; ?>"><?php esc_html_e( 'Connectors', 'woocommerce-es' ); ?></a></li>
						<li><a href="?page=connect_ecommerce&tab=general&subtab=vat_compliance" class="<?php echo 'vat_compliance' === $active_subtab ? 'current' : ''; ?>"><?php esc_html_e( 'EU VAT compliance', 'woocommerce-es' ); ?></a></li>
						<?php
						if ( ! $this->is_disabled_ai && $this->is_connector_active() ) {
							?>
							<li><a href="?page=connect_ecommerce&tab=general&subtab=ai_products" class="<?php echo 'ai_products' === $active_subtab ? 'current' : ''; ?>"><?php esc_html_e( 'AI products', 'woocommerce-es' ); ?></a></li>
							<?php
						}
						if ( $this->is_connector_active() ) {
							?>
							<li><a href="?page=connect_ecommerce&tab=general&subtab=alerts" class="<?php echo 'alerts' === $active_subtab ? 'current' : ''; ?>"><?php esc_html_e( 'Alerts', 'woocommerce-es' ); ?></a></li>
							<?php
						}
						?>
						<li><a href="?page=connect_ecommerce&tab=general&subtab=invoice_payment" class="<?php echo 'invoice_payment' === $active_subtab ? 'current' : ''; ?>"><?php esc_html_e( 'Invoice payment', 'woocommerce-es' ); ?></a></li>
					</ul>
					<br class="clear">
					<?php
				}
				?>
				<?php
				// Connector tab content.
				if ( ! empty( $active_connector_tab ) && isset( $this->connectors[ $active_connector_tab ] ) ) {
					// Temporarily switch context to the selected connector tab.
					$prev_connector    = $this->connector;
					$prev_connector_id = $this->connector_id;
					$prev_settings     = $this->settings;
					$prev_options      = $this->options;
					$prev_connapi      = $this->connapi_erp;
					$prev_is_mergevars = $this->is_mergevars;

					$tab_conn_data      = $this->connectors[ $active_connector_tab ];
					$this->connector    = $tab_conn_data['id'] ?? $active_connector_tab;
					$this->connector_id = $active_connector_tab;
					$this->settings     = $tab_conn_data['settings'] ?? array();
					$this->options      = $tab_conn_data['options'] ?? array();
					$this->connapi_erp  = $tab_conn_data['connapi_erp'] ?? null;
					$this->is_mergevars = $tab_conn_data['is_mergevars'] ?? false;

					if ( 'sync_products' === $active_subtab || 'sync_orders' === $active_subtab ) {
						$this->page_get_sync( $active_subtab, $active_connector_tab );
					}

					if ( 'connection' === $active_subtab ) {
						?>
						<form method="post" action="options.php" class="connwoo-settings-form">
							<?php
							settings_fields( 'connect_ecommerce_settings' );
							// Hidden field to ensure this connector's settings are saved.
							echo '<input type="hidden" name="connect_ecommerce[connector]" value="' . esc_attr( $active_connector_tab ) . '">';
							echo '<div class="connwoo-connector-settings">';
							do_settings_sections( 'connect_ecommerce_admin' );
							echo '</div>';
							submit_button(
								__( 'Save settings', 'woocommerce-es' ),
								'primary',
								'submit_settings'
							);
							?>
						</form>
						<?php
					}

					if ( 'merge_vars' === $active_subtab && $this->is_mergevars ) {
						?>
						<form method="post" action="options.php" class="connwoo-settings-form connwoo-panel-form">
							<?php
							settings_fields( 'connect_ecommerce_settings_prod_mergevars' );
							do_settings_sections( 'connect_ecommerce_prod_mergevars' );
							submit_button(
								__( 'Save merge vars', 'woocommerce-es' ),
								'primary',
								'submit_prod_mergevars'
							);
							?>
						</form>
						<?php
					}

					if ( 'payment_methods' === $active_subtab ) {
						$tab_payments_enabled = ! array_key_exists( 'payment_methods', $this->options ) || ! empty( $this->options['payment_methods'] );
						$tab_has_payments     = $tab_payments_enabled && ! empty( $this->connapi_erp ) && HELPER::connector_supports( $this->connapi_erp, 'get_payment_methods' );
						if ( $tab_has_payments ) {
							$tab_payment_page = new Settings_Payment_Methods(
								$this->connapi_erp,
								(string) $this->connector,
								is_array( $this->options ) ? $this->options : array(),
								(string) ( $tab_conn_data['connector'] ?? '' )
							);
							$tab_payment_page->render_page();
						}
					}

					// Restore previous connector context.
					$this->connector    = $prev_connector;
					$this->connector_id = $prev_connector_id;
					$this->settings     = $prev_settings;
					$this->options      = $prev_options;
					$this->connapi_erp  = $prev_connapi;
					$this->is_mergevars = $prev_is_mergevars;
				}

				// General Tab Content (Connectors manager, VAT, AI, Alerts).
				if ( 'general' === $active_tab ) {
					if ( 'connectors' === $active_subtab ) {
						?>
							<form method="post" action="options.php" class="connwoo-settings-form">
							<?php
							settings_fields( 'connect_ecommerce_settings' );
							$this->render_connector_manager();
							submit_button(
								__( 'Save connectors', 'woocommerce-es' ),
								'secondary',
								'submit_connectors'
							);
							?>
						</form>
						<?php
					}

					if ( 'vat_compliance' === $active_subtab ) {
						?>
							<form method="post" action="options.php" class="connwoo-settings-form connwoo-panel-form">
							<?php
							settings_fields( 'connect_ecommerce_settings_public' );
							do_settings_sections( 'connect_ecommerce_public' );
							submit_button(
								__( 'Save VAT Compliance', 'woocommerce-es' ),
								'primary',
								'submit_public'
							);
							?>
						</form>
						<?php
					}

					if ( 'invoice_payment' === $active_subtab ) {
						Settings_Invoice_Payment::render_page();
					}

					if ( 'ai_products' === $active_subtab ) {
						?>
							<form method="post" action="options.php" class="connwoo-settings-form connwoo-panel-form">
							<?php
							settings_fields( 'connect_ecommerce_settings_ai' );
							do_settings_sections( 'connect_ecommerce_ai' );
							submit_button(
								__( 'Save AI', 'woocommerce-es' ),
								'primary',
								'submit_ai'
							);
							?>
						</form>
						<?php
					}

					if ( 'alerts' === $active_subtab ) {
						?>
							<form method="post" action="options.php" class="connwoo-settings-form connwoo-panel-form">
							<?php
							settings_fields( 'connect_ecommerce_settings_alerts' );
							do_settings_sections( 'connect_ecommerce_alerts' );
							?>
							<p>
								<button type="button" id="test-alert" class="button button-secondary">
									<?php esc_html_e( 'Send Test Alert', 'woocommerce-es' ); ?>
								</button>
								<span id="test-alert-result"></span>
							</p>
							<?php
							submit_button(
								__( 'Save Alerts Settings', 'woocommerce-es' ),
								'primary',
								'submit_alerts'
							);
							?>
						</form>
						<script>
						document.getElementById('test-alert').addEventListener('click', function() {
							var btn = this;
							var resultSpan = document.getElementById('test-alert-result');
							btn.disabled = true;
							btn.textContent = '<?php esc_html_e( 'Sending...', 'woocommerce-es' ); ?>';
							resultSpan.textContent = '';
							
							fetch('<?php echo esc_url( admin_url( 'admin-ajax.php' ) ); ?>', {
								method: 'POST',
								headers: {
									'Content-Type': 'application/x-www-form-urlencoded',
								},
								body: 'action=connect_ecommerce_test_alert&nonce=<?php echo esc_js( wp_create_nonce( 'test_alert_nonce' ) ); ?>'
							})
							.then(response => response.json())
							.then(data => {
								btn.disabled = false;
								btn.textContent = '<?php esc_html_e( 'Send Test Alert', 'woocommerce-es' ); ?>';
								if (data.success) {
									resultSpan.innerHTML = '<span style="color: green;">✓ <?php esc_html_e( 'Test alert sent successfully!', 'woocommerce-es' ); ?></span>';
								} else {
									resultSpan.innerHTML = '<span style="color: red;">✗ <?php esc_html_e( 'Failed to send test alert.', 'woocommerce-es' ); ?></span>';
								}
								setTimeout(function() {
									resultSpan.textContent = '';
								}, 5000);
							})
							.catch(error => {
								btn.disabled = false;
								btn.textContent = '<?php esc_html_e( 'Send Test Alert', 'woocommerce-es' ); ?>';
								resultSpan.innerHTML = '<span style="color: red;">✗ <?php esc_html_e( 'Error sending test alert.', 'woocommerce-es' ); ?></span>';
							});
						});
						</script>
						<?php
					}
				}

				// Subscriptions Tab (kept separate as it's not part of the two main tabs).
				if ( 'subscriptions' === $active_tab ) {
					$this->page_get_subscriptions();
				}

				// Render content of customized tabs.
				$conecom_tabs = apply_filters( 'connect_ecommerce_settings_tabs', array() );
				if ( ! empty( $conecom_tabs ) ) {
					foreach ( $conecom_tabs as $conecom_tab ) {
						$tab_slug    = isset( $conecom_tab['tab'] ) ? $conecom_tab['tab'] : '';
						$action_hook = isset( $conecom_tab['action'] ) ? $conecom_tab['action'] : '';

						if ( $tab_slug === $active_tab && ! empty( $action_hook ) ) {
							do_action( $action_hook );
						}
					}
				}

				do_action( 'connect_ecommerce_settings_tabs_content', $active_tab, $active_subtab );
				?>
				</div>
			</div>
		</div>
		<?php
	}

	/**
	 * Init for page
	 *
	 * @return void
	 */
	public function page_init() {
		// admin_init runs before create_admin_page(), so $this->options still reflects
		// the globally active connector rather than the one whose "Connection and
		// Options" tab is actually being viewed. Re-resolve it from the requested tab
		// here so per-connector capability checks below (e.g. product_option_stock)
		// use the right connector instead of always the active one.
		if ( isset( $_GET['tab'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			$requested_tab = sanitize_text_field( wp_unslash( $_GET['tab'] ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			if ( 0 === strpos( $requested_tab, 'connector_' ) ) {
				$requested_connector_id = substr( $requested_tab, strlen( 'connector_' ) );
				if ( isset( $this->connectors[ $requested_connector_id ] ) ) {
					$tab_connector              = $this->connectors[ $requested_connector_id ];
					$this->connector_id         = $requested_connector_id;
					$this->connector            = $tab_connector['id'] ?? $requested_connector_id;
					$this->connector_type       = $tab_connector['connector'] ?? '';
					$this->settings             = $tab_connector['settings'] ?? array();
					$this->all_options          = $tab_connector['all_options'] ?? array();
					$this->options              = $tab_connector['options'] ?? array();
					$this->connapi_erp          = $tab_connector['connapi_erp'] ?? null;
					$this->is_mergevars         = $tab_connector['is_mergevars'] ?? false;
					$this->is_disabled_orders   = $tab_connector['is_disabled_orders'] ?? false;
					$this->is_disabled_ai       = $tab_connector['is_disabled_ai'] ?? false;
					$this->is_disabled_products = in_array( 'product', $this->options['disable_modules'] ?? array(), true );

					$payment_methods_enabled     = ! array_key_exists( 'payment_methods', $this->options ) || ! empty( $this->options['payment_methods'] );
					$this->have_payments_methods = $payment_methods_enabled && ! empty( $this->connapi_erp ) && HELPER::connector_supports( $this->connapi_erp, 'get_payment_methods' );
				}
			}
		}

		$settings_fields = ! empty( $this->options['settings_fields'] ) ? $this->options['settings_fields'] : array();

		register_setting(
			'connect_ecommerce_settings',
			'connect_ecommerce',
			array( $this, 'sanitize_fields_settings' )
		);

		// Repeats the form's own submit_button() after each section so long
		// connector settings pages don't force a full scroll back down just to save.
		add_settings_section(
			'connect_woocommerce_setting_section',
			__( 'Connection', 'woocommerce-es' ),
			array( $this, 'connect_woocommerce_section_info' ),
			'connect_ecommerce_admin',
			array( 'after_section' => $this->get_inline_save_button_html() )
		);

		add_settings_section(
			'connect_woocommerce_setting_section_products',
			__( 'Products synchronization options', 'woocommerce-es' ),
			'__return_false',
			'connect_ecommerce_admin',
			array( 'after_section' => $this->get_inline_save_button_html() )
		);

		add_settings_section(
			'connect_woocommerce_setting_section_orders',
			__( 'Orders synchronization options', 'woocommerce-es' ),
			'__return_false',
			'connect_ecommerce_admin'
		);

		add_settings_field(
			'conecom_connector',
			__( 'Connector', 'woocommerce-es' ),
			array( $this, 'connector_callback' ),
			'connect_ecommerce_admin',
			'connect_woocommerce_setting_section'
		);

		if ( $this->connector && ! empty( $this->options ) ) {
			if ( 'connwoo_neo' === $this->options['slug'] ) {
				add_settings_field(
					'wcpimh_idcentre',
					__( 'NEO ID Centre', 'woocommerce-es' ),
					array( $this, 'idcentre_callback' ),
					'connect_ecommerce_admin',
					'connect_woocommerce_setting_section'
				);
			}

			// URL.
			if ( in_array( 'url', $settings_fields, true ) ) {
				add_settings_field(
					'wcpimh_url',
					__( 'URL', 'woocommerce-es' ),
					array( $this, 'url_callback' ),
					'connect_ecommerce_admin',
					'connect_woocommerce_setting_section'
				);
			}

			// DB Name.
			if ( in_array( 'dbname', $settings_fields, true ) ) {
				add_settings_field(
					'wcpimh_dbname',
					__( 'DB Name', 'woocommerce-es' ),
					array( $this, 'dbname_callback' ),
					'connect_ecommerce_admin',
					'connect_woocommerce_setting_section'
				);
			}

			// Username.
			if ( in_array( 'username', $settings_fields, true ) ) {
				add_settings_field(
					'wcpimh_username',
					__( 'Username', 'woocommerce-es' ),
					array( $this, 'username_callback' ),
					'connect_ecommerce_admin',
					'connect_woocommerce_setting_section'
				);
			}

			// Password.
			if ( in_array( 'password', $settings_fields, true ) ) {
				add_settings_field(
					'wcpimh_password',
					__( 'Password', 'woocommerce-es' ),
					array( $this, 'password_callback' ),
					'connect_ecommerce_admin',
					'connect_woocommerce_setting_section'
				);
			}

			// Company.
			if ( in_array( 'company', $settings_fields, true ) ) {
				add_settings_field(
					'wcpimh_company',
					__( 'Company', 'woocommerce-es' ),
					array( $this, 'company_callback' ),
					'connect_ecommerce_admin',
					'connect_woocommerce_setting_section'
				);
			}

			// Domain.
			if ( in_array( 'domain', $settings_fields, true ) ) {
				add_settings_field(
					'wcpimh_domain',
					__( 'domain', 'woocommerce-es' ),
					array( $this, 'domain_callback' ),
					'connect_ecommerce_admin',
					'connect_woocommerce_setting_section'
				);
			}

			// API Password.
			if ( in_array( 'apipassword', $settings_fields, true ) ) {
				add_settings_field(
					'wcpimh_api',
					__( 'API Key', 'woocommerce-es' ),
					array( $this, 'api_callback' ),
					'connect_ecommerce_admin',
					'connect_woocommerce_setting_section'
				);
			}

			// Manufacturer Code.
			if ( in_array( 'manufacturer_code', $settings_fields, true ) ) {
				add_settings_field(
					'wcpimh_manufacturer_code',
					__( 'Manufacturer Code', 'woocommerce-es' ),
					array( $this, 'manufacturer_code_callback' ),
					'connect_ecommerce_admin',
					'connect_woocommerce_setting_section'
				);
			}

			// Customer Code.
			if ( in_array( 'customer_code', $settings_fields, true ) ) {
				add_settings_field(
					'wcpimh_customer_code',
					__( 'Customer Code', 'woocommerce-es' ),
					array( $this, 'customer_code_callback' ),
					'connect_ecommerce_admin',
					'connect_woocommerce_setting_section'
				);
			}

			// Company Select.
			if ( in_array( 'company_id', $settings_fields, true ) ) {
				add_settings_field(
					'wcpimh_company_select',
					__( 'Company', 'woocommerce-es' ),
					array( $this, 'company_select_callback' ),
					'connect_ecommerce_admin',
					'connect_woocommerce_setting_section'
				);
			}

			// API Connection Status.
			add_settings_field(
				'wcpimh_api_status',
				__( 'Connection Status', 'woocommerce-es' ),
				array( $this, 'api_status_callback' ),
				'connect_ecommerce_admin',
				'connect_woocommerce_setting_section'
			);

			$short_field = array( 'class' => 'connwoo-field-short' );

			if ( ! $this->is_disabled_products ) {
				if ( ! empty( $this->options['product_option_stock'] ) ) {
					add_settings_field(
						'wcpimh_stock',
						__( 'Import stock?', 'woocommerce-es' ),
						array( $this, 'stock_callback' ),
						'connect_ecommerce_admin',
						'connect_woocommerce_setting_section_products',
						$short_field
					);

					add_settings_field(
						'wcpimh_stock_visibility',
						__( 'Hide out-of-stock products?', 'woocommerce-es' ),
						array( $this, 'stock_visibility_callback' ),
						'connect_ecommerce_admin',
						'connect_woocommerce_setting_section_products',
						$short_field
					);
				}

				add_settings_field(
					'wcpimh_prodst',
					__( 'Default status for new products?', 'woocommerce-es' ),
					array( $this, 'prodst_callback' ),
					'connect_ecommerce_admin',
					'connect_woocommerce_setting_section_products',
					$short_field
				);

				add_settings_field(
					'wcpimh_virtual',
					__( 'Virtual products?', 'woocommerce-es' ),
					array( $this, 'virtual_callback' ),
					'connect_ecommerce_admin',
					'connect_woocommerce_setting_section_products',
					$short_field
				);

				add_settings_field(
					'wcpimh_backorders',
					__( 'Allow backorders?', 'woocommerce-es' ),
					array( $this, 'backorders_callback' ),
					'connect_ecommerce_admin',
					'connect_woocommerce_setting_section_products',
					$short_field
				);

				add_settings_field(
					'wcpimh_catsep',
					__( 'Category separator', 'woocommerce-es' ),
					array( $this, 'catsep_callback' ),
					'connect_ecommerce_admin',
					'connect_woocommerce_setting_section_products',
					$short_field
				);

				if ( ! empty( $this->connapi_erp ) && HELPER::connector_supports( $this->connapi_erp, 'get_attributes' ) ) {
					add_settings_field(
						'wcpimh_catattr',
						__( 'Attribute to use as category', 'woocommerce-es' ),
						array( $this, 'catattr_callback' ),
						'connect_ecommerce_admin',
						'connect_woocommerce_setting_section_products',
						$short_field
					);
					if ( taxonomy_exists( 'product_brand' ) ) {
						add_settings_field(
							'wcpimh_catattr_brand',
							__( 'Attribute to use as brand', 'woocommerce-es' ),
							array( $this, 'catattr_brand_callback' ),
							'connect_ecommerce_admin',
							'connect_woocommerce_setting_section_products',
							$short_field
						);
					}
				}

				add_settings_field(
					'wcpimh_catnp',
					__( 'Import category only in new products?', 'woocommerce-es' ),
					array( $this, 'catnp_callback' ),
					'connect_ecommerce_admin',
					'connect_woocommerce_setting_section_products',
					$short_field
				);

				add_settings_field(
					'wcpimh_catmode',
					__( 'Category synchronization mode', 'woocommerce-es' ),
					array( $this, 'catmode_callback' ),
					'connect_ecommerce_admin',
					'connect_woocommerce_setting_section_products',
					$short_field
				);

				add_settings_field(
					'wcpimh_filter',
					__( 'Filter products by tags? Only import this tags (separated by comma and no space)', 'woocommerce-es' ),
					array( $this, 'filter_callback' ),
					'connect_ecommerce_admin',
					'connect_woocommerce_setting_section_products'
				);

				add_settings_field(
					'wcpimh_filter_sku',
					__( 'Filter products by SKU? Only the products that complies these formula (use * for formula)', 'woocommerce-es' ),
					array( $this, 'filter_sku_callback' ),
					'connect_ecommerce_admin',
					'connect_woocommerce_setting_section_products'
				);

				if ( ! empty( $this->options['product_price_tax_option'] ) ) {
					add_settings_field(
						'wcpimh_tax_option',
						__( 'Get prices with Tax?', 'woocommerce-es' ),
						array( $this, 'tax_option_callback' ),
						'connect_ecommerce_admin',
						'connect_woocommerce_setting_section_products',
						$short_field
					);
				}

				add_settings_field(
					'wcpimh_make_discount',
					__( 'Percentage to Make a discount from prices and save in sale price?', 'woocommerce-es' ),
					array( $this, 'pricesale_discount_option_callback' ),
					'connect_ecommerce_admin',
					'connect_woocommerce_setting_section_products',
					$short_field
				);

				if ( ! empty( $this->options['product_price_rate_option'] ) ) {
					add_settings_field(
						'wcpimh_rates',
						__( 'Product price rate for this eCommerce', 'woocommerce-es' ),
						array( $this, 'rates_callback' ),
						'connect_ecommerce_admin',
						'connect_woocommerce_setting_section_products',
						$short_field
					);
				}
			}

			if ( ( ! empty( $this->options['order_series_number'] ) && ! empty( $this->options['order_series_number'] ) ) && ! empty( $this->options['name'] ) && 'Holded' === $this->options['name'] ) {
				add_settings_field(
					'wcpimh_serie_number',
					__( 'Serie number', 'woocommerce-es' ),
					array( $this, 'serie_number_callback' ),
					'connect_ecommerce_admin',
					'connect_woocommerce_setting_section_products',
					$short_field
				);
			}

			add_settings_field(
				'wcpimh_cleanchars',
				__( 'Clean special characters for Verifactu?', 'woocommerce-es' ),
				array( $this, 'cleanchars_callback' ),
				'connect_ecommerce_admin',
				'connect_woocommerce_setting_section_orders',
				$short_field
			);

			if ( in_array( 'approve_document', $settings_fields, true ) ) {
				add_settings_field(
					'wcpimh_approve_document',
					__( 'Approve document by default for validations?', 'woocommerce-es' ),
					array( $this, 'approve_document_callback' ),
					'connect_ecommerce_admin',
					'connect_woocommerce_setting_section_orders',
					$short_field
				);
			}

			if ( in_array( 'invoice_phase', $settings_fields, true ) ) {
				add_settings_field(
					'wcpimh_invoice_phase',
					__( 'Invoice handling', 'woocommerce-es' ),
					array( $this, 'invoice_phase_callback' ),
					'connect_ecommerce_admin',
					'connect_woocommerce_setting_section_orders',
					$short_field
				);
			}

			if ( in_array( 'attach_pdf', $settings_fields, true ) ) {
				add_settings_field(
					'wcpimh_attach_pdf',
					__( 'Attach the document PDF to the WooCommerce completed order email?', 'woocommerce-es' ),
					array( $this, 'attach_pdf_callback' ),
					'connect_ecommerce_admin',
					'connect_woocommerce_setting_section_orders',
					$short_field
				);
			}

			if ( ( ! empty( $this->options['name'] ) && 'Holded' === $this->options['name'] ) || in_array( 'doctype', $settings_fields, true ) ) {
				add_settings_field(
					'wcpimh_doctype',
					__( 'Document to create after order completed?', 'woocommerce-es' ),
					array( $this, 'doctype_callback' ),
					'connect_ecommerce_admin',
					'connect_woocommerce_setting_section_orders',
					$short_field
				);
			}

			if ( ! empty( $this->options['name'] ) && 'Holded' === $this->options['name'] ) {
				add_settings_field(
					'wcpimh_design_id',
					__( 'ID Holded design for document', 'woocommerce-es' ),
					array( $this, 'wcpimh_design_id_callback' ),
					'connect_ecommerce_admin',
					'connect_woocommerce_setting_section_orders',
					$short_field
				);
			}

			if ( ! $this->is_disabled_orders ) {
				add_settings_field(
					'wcpimh_freeorder',
					__( 'Create document for free Orders?', 'woocommerce-es' ),
					array( $this, 'freeorder_callback' ),
					'connect_ecommerce_admin',
					'connect_woocommerce_setting_section_orders',
					$short_field
				);

				add_settings_field(
					'wcpimh_ecstatus',
					__( 'Status to sync Orders?', 'woocommerce-es' ),
					array( $this, 'ecstatus_callback' ),
					'connect_ecommerce_admin',
					'connect_woocommerce_setting_section_orders',
					$short_field
				);

				add_settings_field(
					'wcpimh_order_sync_from_date',
					__( 'Sync orders from this date?', 'woocommerce-es' ),
					array( $this, 'order_sync_from_date_callback' ),
					'connect_ecommerce_admin',
					'connect_woocommerce_setting_section_orders',
					$short_field
				);

				add_settings_field(
					'wcpimh_item_meta_desc',
					__( 'Add order item meta to the line description?', 'woocommerce-es' ),
					array( $this, 'item_meta_desc_callback' ),
					'connect_ecommerce_admin',
					'connect_woocommerce_setting_section_orders',
					$short_field
				);

				add_settings_field(
					'wcpimh_item_meta_exclude',
					__( 'Item meta keys to exclude', 'woocommerce-es' ),
					array( $this, 'item_meta_exclude_callback' ),
					'connect_ecommerce_admin',
					'connect_woocommerce_setting_section_orders'
				);

				add_settings_field(
					'wcpimh_shipping_zero_tax',
					__( 'Send 0% tax on shipping lines without tax?', 'woocommerce-es' ),
					array( $this, 'shipping_zero_tax_callback' ),
					'connect_ecommerce_admin',
					'connect_woocommerce_setting_section_orders',
					$short_field
				);
			}

			if ( ! empty( $this->options['order_tags'] ) ) {
				add_settings_field(
					'wcpimh_order_tags',
					__( 'Order Tag by default (separated by coma)?', 'woocommerce-es' ),
					array( $this, 'order_tags_callback' ),
					'connect_ecommerce_admin',
					'connect_woocommerce_setting_section_orders'
				);
			}

			if ( ! $this->is_disabled_products && ! empty( $this->options['product_weight_equivalence'] ) && HELPER::connector_supports( $this->connapi_erp, 'get_product_attributes' ) ) {
				$attributes = get_transient( 'conecom_query_attributes' );
				if ( false === $attributes ) { // Query attributes.
					$attributes = $this->connapi_erp->get_product_attributes();
					set_transient( 'conecom_query_attributes', $attributes, HOUR_IN_SECONDS * 3 );
				}
				if ( ! empty( $attributes ) ) {
					add_settings_field(
						'wcpimh_product_weight_equivalence',
						__( 'Custom field for Equivalence with weight', 'woocommerce-es' ),
						array( $this, 'product_weight_equivalence_callback' ),
						'connect_ecommerce_admin',
						'connect_woocommerce_setting_section_orders',
						$short_field
					);
				}
			}
			add_settings_field(
				'wcpimh_debug_log',
				__( 'Debug Mode', 'woocommerce-es' ),
				array( $this, 'debug_log_callback' ),
				'connect_ecommerce_admin',
				'connect_woocommerce_setting_section_orders',
				$short_field
			);

			// Connector-specific custom fields, declared by the connector itself instead
			// of hardcoded here. See get_custom_settings_fields() for the filter contract.
			foreach ( $this->get_custom_settings_fields() as $custom_field ) {
				if ( empty( $custom_field['key'] ) || empty( $custom_field['label'] ) ) {
					continue;
				}

				$section = isset( $custom_field['section'] ) && in_array( $custom_field['section'], array( 'products', 'orders' ), true )
					? $custom_field['section']
					: 'orders';

				add_settings_field(
					'wcpimh_' . $custom_field['key'],
					$custom_field['label'],
					array( $this, 'custom_field_callback' ),
					'connect_ecommerce_admin',
					'connect_woocommerce_setting_section_' . $section,
					array_merge( $short_field, array( 'custom_field' => $custom_field ) )
				);
			}
		}

		/**
		 * ## Merge Vars
		 * --------------------------- */

		register_setting(
			'connect_ecommerce_settings_prod_mergevars',
			'connect_ecommerce_prod_mergevars',
			array( $this, 'sanitize_fields_prod_mergevars' )
		);

		add_settings_section(
			'connect_ecommerce_prod_mergevars_section',
			__( 'Merge variables from ERP to WooCommerce', 'woocommerce-es' ),
			array( $this, 'section_info_prod_mergevars' ),
			'connect_ecommerce_prod_mergevars'
		);

		add_settings_field(
			'wcpimh_prod_mergevars',
			__( 'Merge fields', 'woocommerce-es' ),
			array( $this, 'prod_mergevars_callback' ),
			'connect_ecommerce_prod_mergevars',
			'connect_ecommerce_prod_mergevars_section'
		);

		/**
		 * ## Public
		 * --------------------------- */

		register_setting(
			'connect_ecommerce_settings_public',
			'connect_ecommerce_public',
			array( $this, 'sanitize_fields_public' )
		);

		add_settings_section(
			'imhset_pub_setting_section',
			__( 'Settings for Woocommerce Shop', 'woocommerce-es' ),
			array( $this, 'section_info_public' ),
			'connect_ecommerce_public'
		);

		add_settings_field(
			'wcpimh_vat_show',
			__( 'Ask for VAT in Checkout?', 'woocommerce-es' ),
			array( $this, 'vat_show_callback' ),
			'connect_ecommerce_public',
			'imhset_pub_setting_section'
		);
		add_settings_field(
			'wcpimh_vat_mandatory',
			__( 'VAT info mandatory?', 'woocommerce-es' ),
			array( $this, 'vat_mandatory_callback' ),
			'connect_ecommerce_public',
			'imhset_pub_setting_section'
		);

		add_settings_field(
			'wcpimh_vat_priority',
			__( 'Priority VAT field', 'woocommerce-es' ),
			array( $this, 'vat_priority_callback' ),
			'connect_ecommerce_public',
			'imhset_pub_setting_section'
		);

		add_settings_field(
			'wcpimh_company_field',
			__( 'Show Company field?', 'woocommerce-es' ),
			array( $this, 'company_field_callback' ),
			'connect_ecommerce_public',
			'imhset_pub_setting_section'
		);

		add_settings_field(
			'wcpimh_remove_free_others',
			__( 'Remove other shipping methods when free is possible?', 'woocommerce-es' ),
			array( $this, 'remove_free_others_callback' ),
			'connect_ecommerce_public',
			'imhset_pub_setting_section'
		);

		add_settings_field(
			'wcpimh_terms_registration',
			__( 'Adds terms and conditions in registration page?', 'woocommerce-es' ),
			array( $this, 'terms_registration_callback' ),
			'connect_ecommerce_public',
			'imhset_pub_setting_section'
		);

		add_settings_field(
			'wcpimh_vat_vies_enabled',
			__( 'Enable VAT validation via VIES?', 'woocommerce-es' ),
			array( $this, 'vat_vies_enabled_callback' ),
			'connect_ecommerce_public',
			'imhset_pub_setting_section'
		);

		add_settings_field(
			'wcpimh_vatsense_api_key',
			__( 'VATSense API Key (Optional)', 'woocommerce-es' ),
			array( $this, 'vatsense_api_key_callback' ),
			'connect_ecommerce_public',
			'imhset_pub_setting_section'
		);

		add_settings_field(
			'wcpimh_vat_vies_mandatory',
			__( 'Mandatory VAT validation for checkout?', 'woocommerce-es' ),
			array( $this, 'vat_vies_mandatory_callback' ),
			'connect_ecommerce_public',
			'imhset_pub_setting_section'
		);

		/**
		 * ## AI
		 * --------------------------- */

		register_setting(
			'connect_ecommerce_settings_ai',
			'connect_ecommerce_ai',
			array( $this, 'sanitize_fields_ai' )
		);

		add_settings_section(
			'imhset_ai_setting_section',
			__( 'Options to Use AI generating description for products', 'woocommerce-es' ),
			array( $this, 'section_info_ai' ),
			'connect_ecommerce_ai'
		);

		add_settings_field(
			'connect_ecommerce_ai_model',
			__( 'Model', 'woocommerce-es' ),
			array( $this, 'ai_model_callback' ),
			'connect_ecommerce_ai',
			'imhset_ai_setting_section'
		);

		add_settings_field(
			'connect_ecommerce_ai_prompt',
			__( 'Prompt', 'woocommerce-es' ),
			array( $this, 'ai_prompt_callback' ),
			'connect_ecommerce_ai',
			'imhset_ai_setting_section'
		);

		/**
		 * ## Alerts
		 * --------------------------- */

		register_setting(
			'connect_ecommerce_settings_alerts',
			'connect_ecommerce_alerts',
			array( $this, 'sanitize_fields_alerts' )
		);

		add_settings_section(
			'connect_ecommerce_alerts_section',
			__( 'Configure Alert Notifications for Errors', 'woocommerce-es' ),
			array( $this, 'section_info_alerts' ),
			'connect_ecommerce_alerts'
		);

		add_settings_field(
			'connect_ecommerce_alert_enabled',
			__( 'Enable Alerts', 'woocommerce-es' ),
			array( $this, 'alert_enabled_callback' ),
			'connect_ecommerce_alerts',
			'connect_ecommerce_alerts_section'
		);

		add_settings_field(
			'connect_ecommerce_alert_method',
			__( 'Alert Method', 'woocommerce-es' ),
			array( $this, 'alert_method_callback' ),
			'connect_ecommerce_alerts',
			'connect_ecommerce_alerts_section'
		);

		add_settings_field(
			'connect_ecommerce_alert_email',
			__( 'Email Address', 'woocommerce-es' ),
			array( $this, 'alert_email_callback' ),
			'connect_ecommerce_alerts',
			'connect_ecommerce_alerts_section'
		);

		add_settings_field(
			'connect_ecommerce_slack_webhook',
			__( 'Slack Webhook URL', 'woocommerce-es' ),
			array( $this, 'slack_webhook_callback' ),
			'connect_ecommerce_alerts',
			'connect_ecommerce_alerts_section'
		);
	}

	/**
	 * Renders a "Save settings" button, for repeating after each settings
	 * section so long connector pages don't force a full scroll back down.
	 *
	 * Do_settings_sections() runs after_section through wp_kses_post(), which
	 * strips <input> (it only allows form-only tags when the context also
	 * allows <form>) — so this uses a <button type="submit"> instead of
	 * get_submit_button()'s <input>, which would otherwise be silently dropped.
	 *
	 * @return string
	 */
	private function get_inline_save_button_html() {
		static $count = 0;
		++$count;

		return '<p class="submit"><button type="submit" name="submit_settings" id="submit_settings_' . esc_attr( $count ) . '" class="button button-secondary">' . esc_html__( 'Save settings', 'woocommerce-es' ) . '</button></p>';
	}

	/**
	 * Page get Merge Product variables
	 *
	 * @param string $type         Type of page.
	 * @param string $connector_id Connector identifier.
	 * @return void
	 */
	public function page_get_sync( $type = 'sync_products', $connector_id = '' ) {
		$ajax_action = 'connect_ecommerce_' . $type;
		$workflow    = 'sync_orders' === $type ? 'orders' : 'products';

		// Build list of connectors enabled for this workflow.
		$available_connectors = array();
		foreach ( $this->connectors_meta as $id => $meta ) {
			if ( ! empty( $connector_id ) && $id !== $connector_id ) {
				continue;
			}
			if ( ! HELPER::is_workflow_enabled_for_connector( $meta, $workflow ) ) {
				continue;
			}
			$available_connectors[ $id ] = $meta;
		}

		$is_orders = 'sync_orders' === $type;
		$item_type = $is_orders ? __( 'Orders', 'woocommerce-es' ) : __( 'Products', 'woocommerce-es' );
		$site_name = get_bloginfo( 'name' );
		$multiple  = empty( $connector_id ) && count( $available_connectors ) > 1;

		// Determine selected connector (forced connector, URL param, or first available).
		if ( ! empty( $connector_id ) ) {
			$selected_id = $connector_id;
		} else {
			$selected_id = isset( $_GET['connector_id'] ) ? sanitize_key( wp_unslash( $_GET['connector_id'] ) ) : '';
			if ( empty( $selected_id ) || ! isset( $available_connectors[ $selected_id ] ) ) {
				$selected_id = (string) array_key_first( $available_connectors );
			}
		}

		$selected_conn    = $this->connectors[ $selected_id ] ?? array();
		$selected_connapi = $selected_conn['connapi_erp'] ?? null;
		$selected_no_ai   = $selected_conn['is_disabled_ai'] ?? true;
		$can_sync         = false;
		$message          = '';
		if ( ! empty( $selected_connapi ) ) {
			$connection_status = $this->get_connection_status( (string) $selected_id, $selected_conn );
			$can_sync          = $connection_status['connected'];
			$message           = $connection_status['message'];
		}

		$tab_url = add_query_arg(
			array(
				'page'   => 'connect_ecommerce',
				'tab'    => empty( $connector_id ) ? 'synchronization' : 'connector_' . $connector_id,
				'subtab' => $type,
			),
			admin_url( 'admin.php' )
		);
		?>
		<div class="connwoo-sync-engine">
			<?php if ( $multiple ) : ?>
				<div class="connwoo-flow-header">
					<div class="connwoo-flow-origin">
						<span class="connwoo-flow-label"><?php esc_html_e( 'Origin', 'woocommerce-es' ); ?></span>
						<div class="connwoo-flow-selector">
							<select id="connwoo-connector-select" name="connwoo-connector-select" onchange="window.location.href='<?php echo esc_url( $tab_url ); ?>&connector_id='+encodeURIComponent(this.value);">
								<?php foreach ( $available_connectors as $id => $meta ) : ?>
									<?php
									$opt_type  = $meta['type'] ?? $id;
									$opt_label = $meta['label'] ?? $opt_type;
									$opt_name  = $this->connector_definitions[ $opt_type ]['name'] ?? ucfirst( $opt_type );
									?>
									<option value="<?php echo esc_attr( $id ); ?>" <?php selected( $selected_id, $id ); ?>>
										<?php echo esc_html( $opt_label . ' (' . $opt_name . ')' ); ?>
									</option>
								<?php endforeach; ?>
							</select>
						</div>
					</div>
					<div class="connwoo-flow-arrow">
						<span>→</span>
						<small><?php echo esc_html( strtolower( $item_type ) ); ?></small>
					</div>
					<div class="connwoo-flow-destination">
						<span class="connwoo-flow-label"><?php esc_html_e( 'Destination', 'woocommerce-es' ); ?></span>
						<div class="connwoo-flow-site">
							<strong><?php echo esc_html( $site_name ); ?></strong>
							<small>WooCommerce</small>
						</div>
					</div>
				</div>
			<?php else : ?>
				<select name="connwoo-connector-select" id="connwoo-connector-select" style="display:none;">
					<option value="<?php echo esc_attr( $selected_id ); ?>" selected></option>
				</select>
			<?php endif; ?>

			<div class="sync-wrapper">
				<?php if ( ! $can_sync ) : ?>
					<?php
					$connection_url = add_query_arg(
						array(
							'page'   => 'connect_ecommerce',
							'tab'    => 'connector_' . $selected_id,
							'subtab' => 'connection',
						),
						admin_url( 'admin.php' )
					);
					?>
					<div class="connwoo-notice connwoo-notice-error">
						<p><?php esc_html_e( 'You need to set the API settings before importing products.', 'woocommerce-es' ); ?></p>
						<?php if ( ! empty( $message ) ) : ?>
							<p class="connwoo-notice-detail"><?php echo esc_html( $message ); ?></p>
						<?php endif; ?>
						<p>
							<a href="<?php echo esc_url( $connection_url ); ?>" class="button button-primary">
								<?php esc_html_e( 'Go to connection settings', 'woocommerce-es' ); ?>
							</a>
						</p>
					</div>
					<?php if ( ! $is_orders && ! empty( $selected_connapi ) && Webhooks::is_enabled( $selected_conn ) ) : ?>
						<?php // Webhook URL, secret and logs stay available to diagnose API outages. ?>
						<fieldset class="conecom-webhooks-fieldset" style="margin-top: 20px;">
							<legend><strong><?php esc_html_e( 'Webhooks', 'woocommerce-es' ); ?></strong></legend>
							<?php Webhooks::render_panel( $selected_id, $selected_connapi ); ?>
						</fieldset>
					<?php endif; ?>
					<?php else : ?>
						<?php
						$connection_url  = add_query_arg(
							array(
								'page'   => 'connect_ecommerce',
								'tab'    => 'connector_' . $selected_id,
								'subtab' => 'connection',
							),
							admin_url( 'admin.php' )
						);
						$connector_label = $available_connectors[ $selected_id ]['label'] ?? ( $selected_conn['options']['name'] ?? $selected_id );
						?>
					<div class="connwoo-connection-status">
						<span class="connwoo-status-dot is-ready" aria-hidden="true"></span>
						<strong>
							<?php
							printf(
								/* translators: %s: connector display name. */
								esc_html__( 'Connected to %s', 'woocommerce-es' ),
								esc_html( $connector_label )
							);
							?>
						</strong>
						<span><?php echo esc_html( $site_name ); ?> &middot; WooCommerce</span>
						<a href="<?php echo esc_url( $connection_url ); ?>"><?php esc_html_e( 'View connection', 'woocommerce-es' ); ?></a>
					</div>
						<?php
						$has_get_all_product_skus = ! $is_orders && HELPER::connector_supports( $selected_connapi, 'get_all_product_skus' );
						if ( $has_get_all_product_skus ) {
							$this->render_import_stats_and_actions( $ajax_action, $selected_connapi, $selected_conn );
						} elseif ( $is_orders ) {
							$selected_settings = $selected_conn['settings'] ?? array();
							$ecstatus          = isset( $selected_settings['ecstatus'] ) ? $selected_settings['ecstatus'] : 'all';
							$ecstatus_label    = array(
								'all'       => __( 'All status orders', 'woocommerce-es' ),
								'paid'      => __( 'Paid orders', 'woocommerce-es' ),
								'completed' => __( 'Only Completed', 'woocommerce-es' ),
								'manual'    => __( 'Manual (no automatic document creation)', 'woocommerce-es' ),
							);
							?>
						<section class="connwoo-orders-card">
							<div class="connwoo-card-header">
								<div>
									<h2>
										<?php
										printf(
											/* translators: %s: connector display name. */
											esc_html__( 'Export orders to %s', 'woocommerce-es' ),
											esc_html( $connector_label )
										);
										?>
									</h2>
									<p><?php esc_html_e( 'Sends WooCommerce orders in the selected range. Orders already in the connector are skipped.', 'woocommerce-es' ); ?></p>
								</div>
								<span class="connwoo-order-status">
										<?php esc_html_e( 'Statuses synced:', 'woocommerce-es' ); ?>
									<strong><?php echo esc_html( $ecstatus_label[ $ecstatus ] ?? $ecstatus_label['all'] ); ?></strong>
									&middot; <a href="<?php echo esc_url( $connection_url ); ?>"><?php esc_html_e( 'Change', 'woocommerce-es' ); ?></a>
								</span>
							</div>
							<div class="connwoo-card-body">
								<div class="connwoo-date-presets">
									<button type="button" class="connwoo-date-preset" data-days="0"><?php esc_html_e( 'Today', 'woocommerce-es' ); ?></button>
									<button type="button" class="connwoo-date-preset" data-days="7"><?php esc_html_e( 'Last 7 days', 'woocommerce-es' ); ?></button>
									<button type="button" class="connwoo-date-preset is-active" data-days="30"><?php esc_html_e( 'Last 30 days', 'woocommerce-es' ); ?></button>
									<button type="button" class="connwoo-date-preset" data-year-start="1"><?php esc_html_e( 'This year', 'woocommerce-es' ); ?></button>
								</div>
								<div class="import-button-wrapper">
									<label for="orders-date-from"><?php esc_html_e( 'From', 'woocommerce-es' ); ?></label>
									<input type="date" id="orders-date-from" class="orders-date-input" value="<?php echo esc_attr( gmdate( 'Y-m-d', strtotime( '-1 month' ) ) ); ?>" />
									<label for="orders-date-to"><?php esc_html_e( 'To', 'woocommerce-es' ); ?></label>
									<input type="date" id="orders-date-to" class="orders-date-input" value="<?php echo esc_attr( gmdate( 'Y-m-d' ) ); ?>" />
									<button type="button" id="sync-products" name="sync-products" class="button button-large button-primary" onclick="syncManualItemsWithMode(this, '<?php echo esc_attr( $ajax_action ); ?>', 0, 100);"><?php esc_html_e( 'Start export', 'woocommerce-es' ); ?></button>
									<span class="spinner"></span>
								</div>
							</div>
						</section>
							<?php
						} else {
							?>
						<br/>
						<div id="sync-products" name="sync-products" class="button button-large button-primary" onclick="syncManualItems(this, '<?php echo esc_attr( $ajax_action ); ?>', 0);"><?php esc_html_e( 'Start Import', 'woocommerce-es' ); ?></div>
						<?php if ( Webhooks::is_enabled( $selected_conn ) ) : ?>
						<fieldset class="conecom-webhooks-fieldset" style="margin-top: 20px;">
							<legend><strong><?php esc_html_e( 'Webhooks', 'woocommerce-es' ); ?></strong></legend>
							<?php Webhooks::render_panel( $selected_id, $selected_connapi ); ?>
						</fieldset>
						<?php endif; ?>
							<?php
						}
						?>
				<?php endif; ?>
			</div>

			<?php if ( $can_sync ) : ?>
			<section id="logwrapper" class="connwoo-activity-log">
				<h2 class="connwoo-activity-log-title"><?php esc_html_e( 'Activity log', 'woocommerce-es' ); ?></h2>
				<div id="loglist"></div>
			</section>
			<?php endif; ?>
		</div>
		<?php
	}

	/**
	 * Renders import statistics dashboard + manual import controls (only when the connector supports get_all_product_skus).
	 *
	 * @param string $ajax_action    AJAX action name.
	 * @param object $selected_connapi Connector API object for the currently selected connector.
	 * @param array  $selected_conn  Connector data (settings/options) for the currently selected connector.
	 * @return void
	 */
	private function render_import_stats_and_actions( $ajax_action, $selected_connapi, $selected_conn ) {
		$selected_options    = $selected_conn['options'] ?? array();
		$selected_settings   = $selected_conn['settings'] ?? array();
		$api_pagination      = ! empty( $selected_options['api_pagination'] ) ? $selected_options['api_pagination'] : ( defined( 'CONECOM_SYNC_PRODUCTS_PER_BATCH' ) ? CONECOM_SYNC_PRODUCTS_PER_BATCH : 50 );
		$cron_enabled        = ! empty( $selected_settings['sync'] ) && 'no' !== $selected_settings['sync'];
		$has_product_updated = $selected_connapi instanceof CONECOM_Abstract_Connector_API
			? $selected_connapi->has_product_updated()
			: ( ! method_exists( $selected_connapi, 'has_product_updated' ) || $selected_connapi->has_product_updated() );
		$connector_name      = $selected_options['name'] ?? '';
		?>
		<div class="connwoo-sync-with-stats">
		<!-- Import Statistics -->
		<div class="conecom-import-stats">
			<div class="conecom-stat-card">
				<div class="conecom-stat-icon conecom-icon-api">
					<span class="dashicons dashicons-cloud"></span>
				</div>
				<div class="conecom-stat-content">
					<div class="conecom-stat-value" id="stat-available-count">--</div>
					<div class="conecom-stat-label">
						<?php
						printf(
							/* translators: %s: Name of the ERP connector */
							esc_html__( 'Available in %s', 'woocommerce-es' ),
							esc_html( $connector_name )
						);
						?>
					</div>
					<div class="conecom-stat-sublabel" id="stat-available-sublabel" style="display:none;"></div>
				</div>
			</div>

			<div class="conecom-stat-card">
				<div class="conecom-stat-icon conecom-icon-wp">
					<span class="dashicons dashicons-cart"></span>
				</div>
				<div class="conecom-stat-content">
					<div class="conecom-stat-value" id="stat-wp-count">--</div>
					<div class="conecom-stat-label"><?php esc_html_e( 'Products in WooCommerce', 'woocommerce-es' ); ?></div>
					<div class="conecom-stat-sublabel"><?php esc_html_e( 'Synced products', 'woocommerce-es' ); ?></div>
				</div>
			</div>

			<?php if ( $has_product_updated ) : ?>
			<div class="conecom-stat-card conecom-stat-import">
				<div class="conecom-stat-icon conecom-icon-import">
					<span class="dashicons dashicons-download"></span>
				</div>
				<div class="conecom-stat-content">
					<div class="conecom-stat-value" id="stat-import-count">--</div>
					<div class="conecom-stat-label"><?php esc_html_e( 'To Import/Update', 'woocommerce-es' ); ?></div>
					<div class="conecom-stat-sublabel">
						<span id="stat-new-count">--</span> <?php esc_html_e( 'new', 'woocommerce-es' ); ?> +
						<span id="stat-outdated-count">--</span> <?php esc_html_e( 'outdated', 'woocommerce-es' ); ?>
					</div>
				</div>
			</div>
			<?php endif; ?>

			<div class="conecom-stat-card conecom-stat-delete">
				<div class="conecom-stat-icon conecom-icon-delete">
					<span class="dashicons dashicons-trash"></span>
				</div>
				<div class="conecom-stat-content">
					<div class="conecom-stat-value" id="stat-delete-count">--</div>
					<div class="conecom-stat-label"><?php esc_html_e( 'Not in API', 'woocommerce-es' ); ?></div>
				</div>
			</div>
		</div>

		<!-- Log container with tabs -->
		<div class="conecom-log-container">
			<div class="conecom-log-tabs">
				<button type="button" class="conecom-tab-button active" data-tab="automatic">
					<span class="dashicons dashicons-clock" style="vertical-align: middle;"></span>
					<?php esc_html_e( 'Automatic Sync (Cron)', 'woocommerce-es' ); ?>
					<?php if ( $cron_enabled ) : ?>
						<span style="color: green; font-size: 0.8em; font-weight: normal;">● <?php esc_html_e( 'Enabled', 'woocommerce-es' ); ?></span>
					<?php else : ?>
						<span style="color: #999; font-size: 0.8em; font-weight: normal;">○ <?php esc_html_e( 'Disabled', 'woocommerce-es' ); ?></span>
					<?php endif; ?>
				</button>
				<button type="button" class="conecom-tab-button" data-tab="manual">
					<span class="dashicons dashicons-upload" style="vertical-align: middle;"></span>
					<?php esc_html_e( 'Manual Import', 'woocommerce-es' ); ?>
				</button>
				<?php if ( Webhooks::is_enabled( $selected_conn ) ) : ?>
				<button type="button" class="conecom-tab-button" data-tab="webhooks">
					<span class="dashicons dashicons-rss" style="vertical-align: middle;"></span>
					<?php esc_html_e( 'Instant (webhooks)', 'woocommerce-es' ); ?>
				</button>
				<?php endif; ?>
			</div>

			<div class="conecom-tab-content">
				<div class="conecom-tab-pane active" id="tab-automatic">
					<p style="color: #646970; font-size: 14px; margin-top: 10px;">
						<?php esc_html_e( 'Choose when to run automatic sync below.', 'woocommerce-es' ); ?>
					</p>
					<form method="post" action="<?php echo esc_url( admin_url( 'options.php' ) ); ?>" style="margin-top: 12px;">
						<?php settings_fields( 'connect_ecommerce_settings' ); ?>
						<input type="hidden" name="connect_ecommerce[connector]" value="<?php echo esc_attr( $this->connector ); ?>" />
						<p style="display: flex; align-items: center; flex-wrap: wrap; gap: 8px; margin: 0;">
							<label for="wcpimh_sync" style="margin: 0;"><?php esc_html_e( 'When do you want to sync?', 'woocommerce-es' ); ?></label>
							<?php $this->sync_callback(); ?>
							<?php submit_button( __( 'Save', 'woocommerce-es' ), 'secondary', 'submit_sync_frequency', false ); ?>
						</p>
					</form>
					<div id="conecom-as-logs-container">
						<p style="color: #666; font-style: italic; padding: 20px; text-align: center;">
							<?php esc_html_e( 'Loading...', 'woocommerce-es' ); ?>
						</p>
					</div>
				</div>
				<div class="conecom-tab-pane" id="tab-manual">
					<div class="import-button-wrapper">
						<select id="import-mode" class="import-mode-select">
							<?php if ( $has_product_updated ) : ?>
							<option value="updated"><?php esc_html_e( 'Products to update', 'woocommerce-es' ); ?></option>
							<?php endif; ?>
							<option value="all"><?php esc_html_e( 'All products', 'woocommerce-es' ); ?></option>
						</select>
						<button type="button" id="sync-products" name="sync-products" class="button button-large button-primary" onclick="syncManualItemsWithMode(this, '<?php echo esc_attr( $ajax_action ); ?>', 0, <?php echo (int) $api_pagination; ?>);"><?php esc_html_e( 'Start Import', 'woocommerce-es' ); ?></button>
						<button type="button" id="refresh_stats" name="refresh_stats" class="button button-large" onclick="loadImportStats();">
							<span class="dashicons dashicons-update"></span>
							<?php esc_html_e( 'Refresh Statistics', 'woocommerce-es' ); ?>
						</button>
						<span class="spinner"></span>
					</div>
					<?php if ( ! $this->is_disabled_ai ) : ?>
						<p style="margin-top: 10px;">
							<label for="connect_ecommerce_ai_stats"><?php esc_html_e( 'AI generation SEO options for products:', 'woocommerce-es' ); ?></label>
							<select name="connwoo-sync-product-ai" id="connect_ecommerce_ai_stats">
								<option value="none"><?php esc_html_e( 'None', 'woocommerce-es' ); ?></option>
								<option value="new"><?php esc_html_e( 'NEW Products', 'woocommerce-es' ); ?></option>
								<option value="all"><?php esc_html_e( 'ALL Products', 'woocommerce-es' ); ?></option>
							</select>
						</p>
					<?php endif; ?>
				</div>
				<?php if ( Webhooks::is_enabled( $selected_conn ) ) : ?>
				<div class="conecom-tab-pane" id="tab-webhooks">
					<?php Webhooks::render_panel( $selected_conn['id'] ?? '', $selected_connapi ); ?>
				</div>
				<?php endif; ?>
			</div>
		</div>
		</div>
		<script type="text/javascript">
		document.addEventListener('DOMContentLoaded', function() {
			var tabButtons = document.querySelectorAll('.conecom-tab-button');
			var tabPanes = document.querySelectorAll('.conecom-tab-pane');
			tabButtons.forEach(function(btn) {
				btn.addEventListener('click', function() {
					var targetTab = this.getAttribute('data-tab');
					tabButtons.forEach(function(b){ b.classList.remove('active'); });
					tabPanes.forEach(function(p){ p.classList.remove('active'); });
					this.classList.add('active');
					var pane = document.getElementById('tab-' + targetTab);
					if ( pane ) pane.classList.add('active');
					if ( 'automatic' === targetTab ) { loadAsLogs(); }
				});
			});
			loadImportStats();
			loadAsLogs();
		});
		</script>
		<?php
	}

	/**
	 * Page get subscriptions
	 *
	 * @return void
	 */
	public function page_get_subscriptions() {
		?>
		<div id="<?php echo esc_attr( $this->options['slug'] ); ?>-engine-subscriptions">
			<input type="text" id="conwoo-wp-email">						
			<button id="wp-get-user-data" class="button button-primary">
			get WordPress user by email
			</button>
			<div id="wp-user-data">
			</div>
			<input type="text" id="conwoo-sub-id">						
			<button id="conwoo-get-subs" class="button button-primary">
			get subs
			</button>
			<div id="odoo-user-subs">
			</div>
		</div>
		<?php
	}

	/**
	 * Sanitize fiels before saves in DB
	 *
	 * @param array $input Input fields.
	 * @return array
	 */
	public function sanitize_fields_settings( $input ) {
		$input  = is_array( $input ) ? $input : array();
		$stored = get_option( 'connect_ecommerce' );
		$stored = is_array( $stored ) ? $stored : array();

		$updated = $this->sanitize_connector_manager_inputs( $input, $stored );

		$connector_id = isset( $input['connector'] ) ? sanitize_text_field( wp_unslash( $input['connector'] ) ) : ( $updated['connector'] ?? '' );
		if ( empty( $connector_id ) && ! empty( $updated['connectors_meta'] ) ) {
			$connector_id = array_key_first( $updated['connectors_meta'] );
		}
		$updated['connector'] = $connector_id;

		if ( ! empty( $connector_id ) && isset( $input[ $connector_id ] ) ) {
			$current_settings         = $updated[ $connector_id ] ?? array();
			$updated[ $connector_id ] = $this->sanitize_connector_settings_values( $input[ $connector_id ], $current_settings, $connector_id );

			// Get prices with Tax? Resolve "Default" now and store it as a plain 'yes'/'no',
			// so connector add-ons reading `tax_option` directly always get a value they understand.
			if ( isset( $input[ $connector_id ]['tax_option'] ) ) {
				$tax_option_pref = sanitize_text_field( $input[ $connector_id ]['tax_option'] );
			} else {
				$tax_option_pref = HELPER::get_tax_option_pref( $current_settings );
			}
			$updated[ $connector_id ]['tax_option_pref'] = $tax_option_pref;
			$updated[ $connector_id ]['tax_option']      = HELPER::resolve_tax_option( $tax_option_pref );
		}

		return $updated;
	}

	/**
	 * Info for holded automate section.
	 *
	 * @return void
	 */
	public function connect_woocommerce_section_info() {
		$arr = array(
			'a' => array(
				'href'   => array(),
				'target' => array(),
			),
		);

		$message = isset( $this->options['settings_admin_message'] ) && is_string( $this->options['settings_admin_message'] ) ? $this->options['settings_admin_message'] : '';
		if ( '' === $message ) {
			return;
		}

		echo '<p class="connwoo-section-description">' . wp_kses( $message, $arr ) . '</p>';
	}

	/**
	 * Connector type
	 *
	 * @return void
	 */
	public function connector_callback() {
		$connector = isset( $this->connector ) ? $this->connector : '';
		if ( empty( $this->connectors_meta ) ) {
			echo '<p>' . esc_html__( 'Add a connector to configure its settings.', 'woocommerce-es' ) . '</p>';
			return;
		}
		?>
		<select id="wcpimh_connector" disabled="disabled">
			<?php foreach ( $this->connectors_meta as $id => $meta ) : ?>
				<?php
				$type_label = $meta['type'] ?? $id;
				$label      = $meta['label'] ?? $type_label;
				?>
				<option value="<?php echo esc_attr( $id ); ?>" <?php selected( $connector, $id ); ?>>
					<?php echo esc_html( $label . ' (' . $type_label . ')' ); ?>
				</option>
			<?php endforeach; ?>
		</select>
		<?php
	}

	/**
	 * NEO ID Centre
	 *
	 * @return void
	 */
	public function idcentre_callback() {
		printf(
			'<input class="regular-text" type="text" name="connect_ecommerce[' . esc_html( $this->connector ) . '][idcentre]" id="wcpimh_idcentre" value="%s">',
			isset( $this->settings['idcentre'] ) ? esc_attr( $this->settings['idcentre'] ) : ''
		);
	}

	/**
	 * URL input
	 *
	 * @return void
	 */
	public function url_callback() {
		printf(
			'<input class="regular-text" type="url" name="connect_ecommerce[' . esc_html( $this->connector ) . '][url]" id="wcpimh_url" value="%s">',
			isset( $this->settings['url'] ) ? esc_attr( $this->settings['url'] ) : ''
		);
	}

	/**
	 * Username input
	 *
	 * @return void
	 */
	public function username_callback() {
		printf(
			'<input class="regular-text" type="text" name="connect_ecommerce[' . esc_html( $this->connector ) . '][username]" id="wcpimh_username" value="%s">',
			isset( $this->settings['username'] ) ? esc_attr( $this->settings['username'] ) : ''
		);
	}

	/**
	 * DB Name input
	 *
	 * @return void
	 */
	public function dbname_callback() {
		printf(
			'<input class="regular-text" type="text" name="connect_ecommerce[' . esc_html( $this->connector ) . '][dbname]" id="wcpimh_dbname" value="%s">',
			isset( $this->settings['dbname'] ) ? esc_attr( $this->settings['dbname'] ) : ''
		);
	}

	/**
	 * Password input
	 *
	 * @return void
	 */
	public function password_callback() {
		printf(
			'<input class="regular-text" type="password" name="connect_ecommerce[' . esc_html( $this->connector ) . '][password]" id="wcpimh_password" value="%s">',
			isset( $this->settings['password'] ) ? esc_attr( $this->settings['password'] ) : ''
		);
	}

	/**
	 * Domain input
	 *
	 * @return void
	 */
	public function domain_callback() {
		printf(
			'<input class="regular-text" type="text" name="connect_ecommerce[' . esc_html( $this->connector ) . '][domain]" id="wcpimh_domain" value="%s">',
			isset( $this->settings['domain'] ) ? esc_attr( $this->settings['domain'] ) : ''
		);
	}

	/**
	 * Password input
	 *
	 * @return void
	 */
	public function company_callback() {
		printf(
			'<input class="regular-text" type="text" name="connect_ecommerce[' . esc_html( $this->connector ) . '][company]" id="wcpimh_company" value="%s">',
			isset( $this->settings['company'] ) ? esc_attr( $this->settings['company'] ) : ''
		);
	}

	/**
	 * Get companies and select them
	 *
	 * @return void
	 */
	public function company_select_callback() {
		if ( empty( $this->connapi_erp ) || ! HELPER::connector_supports( $this->connapi_erp, 'get_companies' ) ) {
			echo '<p>' . esc_html__( 'By default', 'woocommerce-es' ) . '</p>';
			return;
		}
		$result_companies = $this->connapi_erp->get_companies();
		if ( empty( $result_companies ) || 'error' === $result_companies['status'] || empty( $result_companies['data'] ) ) {
			$message = ! empty( $result_companies['message'] ) ? $result_companies['message'] : '';
			$message = empty( $message ) && ! empty( $result_companies['data'] ) ? $result_companies['data'] : $message;
			$message = empty( $message ) ? esc_html__( 'Error getting companies', 'woocommerce-es' ) : $message;
			echo '<p>' . esc_html__( 'Error', 'woocommerce-es' ) . ': ' . esc_html( $message ) . '</p>';
			return;
		}
		$saved_attr = isset( $this->settings['company_id'] ) ? $this->settings['company_id'] : '';
		?>
		<select name="connect_ecommerce[<?php echo esc_html( $this->connector ); ?>][company_id]" id="wcpimh_company_id">
			<?php
			foreach ( $result_companies['data'] as $value => $label ) {
				echo '<option value="' . esc_html( $value ) . '" ';
				selected( $value, $saved_attr );
				echo '>' . esc_html( $label ) . '</option>';
			}
			?>
		</select>
		<?php
	}

	/**
	 * API input
	 * API field
	 *
	 * @return void
	 */
	public function api_callback() {
		printf(
			'<input class="regular-text" type="password" name="connect_ecommerce[' . esc_html( $this->connector ) . '][api]" id="wcpimh_api" value="%s">',
			isset( $this->settings['api'] ) ? esc_attr( $this->settings['api'] ) : ''
		);
	}

	/**
	 * Manufacturer Code field
	 *
	 * @return void
	 */
	public function manufacturer_code_callback() {
		printf(
			'<input class="regular-text" type="text" name="connect_ecommerce[%s][manufacturer_code]" id="wcpimh_manufacturer_code" value="%s">',
			esc_html( $this->connector ),
			isset( $this->settings['manufacturer_code'] ) ? esc_attr( $this->settings['manufacturer_code'] ) : ''
		);
	}

	/**
	 * Customer Code field
	 *
	 * @return void
	 */
	public function customer_code_callback() {
		printf(
			'<input class="regular-text" type="text" name="connect_ecommerce[%s][customer_code]" id="wcpimh_customer_code" value="%s">',
			esc_html( $this->connector ),
			isset( $this->settings['customer_code'] ) ? esc_attr( $this->settings['customer_code'] ) : ''
		);
	}

	/**
	 * Stock field
	 *
	 * @return void
	 */
	public function stock_callback() {
		$stock_option = isset( $this->settings['stock'] ) ? $this->settings['stock'] : 'no';
		?>
		<select name="connect_ecommerce[<?php echo esc_html( $this->connector ); ?>][stock]" id="wcpimh_stock">
			<option value="yes" <?php selected( $stock_option, 'yes' ); ?>><?php esc_html_e( 'Yes', 'woocommerce-es' ); ?></option>
			<option value="no" <?php selected( $stock_option, 'no' ); ?>><?php esc_html_e( 'No', 'woocommerce-es' ); ?></option>
		</select>
		<?php
	}

	/**
	 * Stock visibility field
	 *
	 * Controls whether the sync is allowed to change a product's catalog
	 * visibility based on stock. Defaults to "hide" to keep the historic
	 * behaviour for existing installs.
	 *
	 * @return void
	 */
	public function stock_visibility_callback() {
		$stock_visibility_option = isset( $this->settings['stock_visibility'] ) ? $this->settings['stock_visibility'] : 'hide';
		?>
		<select name="connect_ecommerce[<?php echo esc_html( $this->connector ); ?>][stock_visibility]" id="wcpimh_stock_visibility">
			<option value="hide" <?php selected( $stock_visibility_option, 'hide' ); ?>><?php esc_html_e( 'Yes, hide out-of-stock products (default)', 'woocommerce-es' ); ?></option>
			<option value="no_change" <?php selected( $stock_visibility_option, 'no_change' ); ?>><?php esc_html_e( 'No, do not change catalog visibility', 'woocommerce-es' ); ?></option>
		</select>
		<p class="description"><?php esc_html_e( 'When set to "No", the sync will still update stock status and quantity, but will not modify the catalog visibility of the product, so manual changes are preserved.', 'woocommerce-es' ); ?></p>
		<?php
	}

	/**
	 * Product status
	 *
	 * @return void
	 */
	public function prodst_callback() {
		$product_status = isset( $this->settings['prodst'] ) ? $this->settings['prodst'] : 'draft';
		?>
		<select name="connect_ecommerce[<?php echo esc_html( $this->connector ); ?>][prodst]" id="wcpimh_prodst">
			<option value="draft" <?php selected( $product_status, 'draft' ); ?>><?php esc_html_e( 'Draft', 'woocommerce-es' ); ?></option>
			<option value="publish" <?php selected( $product_status, 'publish' ); ?>><?php esc_html_e( 'Publish', 'woocommerce-es' ); ?></option>
			<option value="pending" <?php selected( $product_status, 'pending' ); ?>><?php esc_html_e( 'Pending', 'woocommerce-es' ); ?></option>
			<option value="private" <?php selected( $product_status, 'private' ); ?>><?php esc_html_e( 'Private', 'woocommerce-es' ); ?></option>
		</select>
		<?php
	}

	/**
	 * Virtual products
	 *
	 * @return void
	 */
	public function virtual_callback() {
		$virtual_option = isset( $this->settings['virtual'] ) ? $this->settings['virtual'] : 'no';
		?>
		<select name="connect_ecommerce[<?php echo esc_html( $this->connector ); ?>][virtual]" id="wcpimh_virtual">
			<option value="no" <?php selected( $virtual_option, 'no' ); ?>><?php esc_html_e( 'No', 'woocommerce-es' ); ?></option>
			<option value="yes" <?php selected( $virtual_option, 'yes' ); ?>><?php esc_html_e( 'Yes', 'woocommerce-es' ); ?></option>
		</select>
		<?php
	}

	/**
	 * Back orders
	 *
	 * @return void
	 */
	public function backorders_callback() {
		$backorders = isset( $this->settings['backorders'] ) ? $this->settings['backorders'] : 'no';
		?>
		<select name="connect_ecommerce[<?php echo esc_html( $this->connector ); ?>][backorders]" id="wcpimh_backorders">
			<option value="no" <?php selected( $backorders, 'no' ); ?>><?php esc_html_e( 'No', 'woocommerce-es' ); ?></option>
			<option value="yes" <?php selected( $backorders, 'yes' ); ?>><?php esc_html_e( 'Yes', 'woocommerce-es' ); ?></option>
			<option value="notify" <?php selected( $backorders, 'notify' ); ?>><?php esc_html_e( 'Notify', 'woocommerce-es' ); ?></option>
			<option value="keep" <?php selected( $backorders, 'keep' ); ?>><?php esc_html_e( 'Do not change (keep each existing product as it is)', 'woocommerce-es' ); ?></option>
		</select>
		<?php
	}

	/**
	 * Call back for category separation
	 *
	 * @return void
	 */
	public function catsep_callback() {
		$prod_category_fixed = ! empty( $this->options['product_category_fixed'] ) ? $this->options['product_category_fixed'] : '';
		if ( ! empty( $prod_category_fixed ) ) {
			$this->settings['catsep'] = $this->options['product_category_fixed'];
		}
		printf(
			'<input class="regular-text" type="text" name="connect_ecommerce[%s][catsep]" id="wcpimh_catsep" value="%s" %s>',
			esc_html( $this->connector ),
			isset( $this->settings['catsep'] ) ? esc_attr( $this->settings['catsep'] ) : '',
			! empty( $prod_category_fixed ) ? ' readonly' : ''
		);
	}

	/**
	 * Get categories to use as attributes
	 *
	 * @return void
	 */
	public function catattr_callback() {
		if ( ! is_object( $this->connapi_erp ) || ! HELPER::connector_supports( $this->connapi_erp, 'get_attributes' ) ) {
			return;
		}

		$catattr_options = $this->connapi_erp->get_attributes();
		if ( ! is_array( $catattr_options ) || empty( $catattr_options ) ) {
			return;
		}
		$saved_attr = isset( $this->settings['catattr'] ) ? $this->settings['catattr'] : '';
		?>
		<select name="connect_ecommerce[<?php echo esc_html( $this->connector ); ?>][catattr]" id="wcpimh_catattr">
			<?php
			foreach ( $catattr_options as $value => $label ) {
				echo '<option value="' . esc_html( $value ) . '" ';
				selected( $value, $saved_attr );
				echo '>' . esc_html( $label ) . '</option>';
			}
			?>
		</select>
		<?php
	}

	/**
	 * Get the ERP attribute to use as product brand.
	 *
	 * @return void
	 */
	public function catattr_brand_callback() {
		if ( ! is_object( $this->connapi_erp ) || ! HELPER::connector_supports( $this->connapi_erp, 'get_attributes' ) ) {
			return;
		}

		$brand_options = $this->connapi_erp->get_attributes();
		if ( ! is_array( $brand_options ) || empty( $brand_options ) ) {
			return;
		}
		$saved_attr = isset( $this->settings['catattr_brand'] ) ? $this->settings['catattr_brand'] : '';
		?>
		<select name="connect_ecommerce[<?php echo esc_html( $this->connector ); ?>][catattr_brand]" id="wcpimh_catattr_brand">
			<option value=""><?php esc_html_e( 'Do not import brands', 'woocommerce-es' ); ?></option>
			<?php
			foreach ( $brand_options as $value => $label ) {
				echo '<option value="' . esc_html( $value ) . '" ';
				selected( $value, $saved_attr );
				echo '>' . esc_html( $label ) . '</option>';
			}
			?>
		</select>
		<?php
	}

	/**
	 * Filter products
	 *
	 * @return void
	 */
	public function filter_callback() {
		printf(
			'<input class="regular-text" type="text" name="connect_ecommerce[' . esc_html( $this->connector ) . '][filter]" id="wcpimh_filter" value="%s">',
			isset( $this->settings['filter'] ) ? esc_attr( $this->settings['filter'] ) : ''
		);
	}

	/**
	 * Filter products
	 *
	 * @return void
	 */
	public function filter_sku_callback() {
		printf(
			'<input class="regular-text" type="text" name="connect_ecommerce[' . esc_html( $this->connector ) . '][filter_sku]" id="wcpimh_filter_sku" value="%s">',
			isset( $this->settings['filter_sku'] ) ? esc_attr( $this->settings['filter_sku'] ) : ''
		);
	}

	/**
	 * Tax option
	 *
	 * @return void
	 */
	public function tax_option_callback() {
		$tax_option            = isset( $this->settings['tax_option_pref'] ) ? $this->settings['tax_option_pref'] : 'default';
		$wc_prices_include_tax = 'yes' === get_option( 'woocommerce_prices_include_tax' );
		$wc_tax_option_label   = $wc_prices_include_tax ? __( 'Yes, tax included', 'woocommerce-es' ) : __( 'No, tax not included', 'woocommerce-es' );
		?>
		<select name="connect_ecommerce[<?php echo esc_html( $this->connector ); ?>][tax_option]" id="wcsen_tax">
			<option value="default" <?php selected( $tax_option, 'default' ); ?>>
				<?php
				printf(
					/* translators: %s: current value of the WooCommerce "Prices entered with tax" setting. */
					esc_html__( 'Default (use WooCommerce setting: %s)', 'woocommerce-es' ),
					esc_html( $wc_tax_option_label )
				);
				?>
			</option>
			<option value="yes" <?php selected( $tax_option, 'yes' ); ?>><?php esc_html_e( 'Yes, tax included', 'woocommerce-es' ); ?></option>
			<option value="no" <?php selected( $tax_option, 'no' ); ?>><?php esc_html_e( 'No, tax not included', 'woocommerce-es' ); ?></option>
		</select>
		<p class="description">
			<?php
			printf(
				/* translators: %s: link to the WooCommerce tax settings page. */
				esc_html__( 'The current WooCommerce setting can be checked and changed on the %s page.', 'woocommerce-es' ),
				'<a href="' . esc_url( admin_url( 'admin.php?page=wc-settings&tab=tax' ) ) . '" target="_blank">' . esc_html__( 'WooCommerce &gt; Settings &gt; Tax', 'woocommerce-es' ) . '</a>'
			);
			?>
		</p>
		<?php
	}

	/**
	 * Percentage price discount
	 *
	 * @return void
	 */
	public function pricesale_discount_option_callback() {
		printf(
			'<input class="regular-text" type="text" name="connect_ecommerce[' . esc_html( $this->connector ) . '][pricesale_discount]" id="wcpimh_pricesale_discount" value="%s" style="width:60px">%%',
			isset( $this->settings['pricesale_discount'] ) ? esc_attr( $this->settings['pricesale_discount'] ) : ''
		);
	}

	/**
	 * Rates option from API
	 *
	 * @return void
	 */
	public function rates_callback() {
		$rates_options = $this->connapi_erp->get_rates();
		if ( empty( $rates_options ) ) {
			return;
		}
		?>
		<select name="connect_ecommerce[<?php echo esc_html( $this->connector ); ?>][rates]" id="wcpimh_rates">
			<?php
			foreach ( $rates_options as $value => $label ) {
				echo '<option value="' . esc_html( $value ) . '" ';
				selected( $value, $this->settings['rates'] );
				echo '>' . esc_html( $label ) . '</option>';
			}
			?>
		</select>
		<?php
	}

	/**
	 * Rates option from API
	 *
	 * @return void
	 */
	public function serie_number_callback() {
		$type           = ! empty( $this->settings['doctype'] ) ? $this->settings['doctype'] : 'invoice';
		$series_options = $this->connapi_erp->get_series_number( $type );
		if ( empty( $series_options ) ) {
			return;
		}
		?>
		<select name="connect_ecommerce[<?php echo esc_html( $this->connector ); ?>][series]" id="wcpimh_series">
			<?php
			foreach ( $series_options as $value => $label ) {
				echo '<option value="' . esc_html( $value ) . '" ';
				if ( ! empty( $this->settings['series'] ) ) {
					selected( $value, $this->settings['series'] );
				}
				echo '>' . esc_html( $label ) . '</option>';
			}
			?>
		</select>
		<?php
	}

	/**
	 * Category for new products
	 *
	 * @return void
	 */
	public function catnp_callback() {
		$categorynp = isset( $this->settings['catnp'] ) ? $this->settings['catnp'] : 'yes';
		?>
		<select name="connect_ecommerce[<?php echo esc_html( $this->connector ); ?>][catnp]" id="wcpimh_catnp">
			<option value="yes" <?php selected( $categorynp, 'yes' ); ?>><?php esc_html_e( 'Yes, it will import ONLY on new products', 'woocommerce-es' ); ?></option>		<option value="no" <?php selected( $categorynp, 'no' ); ?>><?php esc_html_e( 'No, it will import in ALL products', 'woocommerce-es' ); ?></option>
		</select>
		<?php
	}

	/**
	 * Category synchronization mode.
	 *
	 * @return void
	 */
	public function catmode_callback() {
		$category_mode = isset( $this->settings['catmode'] ) ? $this->settings['catmode'] : 'replace';
		?>
		<select name="connect_ecommerce[<?php echo esc_html( $this->connector ); ?>][catmode]" id="wcpimh_catmode">
			<option value="merge" <?php selected( $category_mode, 'merge' ); ?>><?php esc_html_e( 'Merge ERP categories with manually assigned categories', 'woocommerce-es' ); ?></option>
			<option value="replace" <?php selected( $category_mode, 'replace' ); ?>><?php esc_html_e( 'Replace all categories with ERP categories', 'woocommerce-es' ); ?></option>
		</select>
		<?php
	}

	/**
	 * Call back for clean special characters
	 *
	 * @return void
	 */
	public function cleanchars_callback() {
		$cleanchars = isset( $this->settings['cleanchars'] ) ? $this->settings['cleanchars'] : 'no';
		echo '<input type="checkbox" id="connwoo_cleanchars_checkbox" name="connect_ecommerce[' . esc_html( $this->connector ) . '][cleanchars]" value="on"';
		echo checked( $cleanchars, 'on' );
		echo '/>';
		echo '<label for="connwoo_cleanchars_checkbox" class="description">';
		esc_html_e( 'Clean special characters from firstname, lastname and company name', 'woocommerce-es' );
		echo '</label>';
	}

	/**
	 * Call back for approve document
	 *
	 * @return void
	 */
	public function approve_document_callback() {
		$approve_document = isset( $this->settings['approve_document'] ) ? $this->settings['approve_document'] : 'no';
		?>
		<select name="connect_ecommerce[<?php echo esc_html( $this->connector ); ?>][approve_document]" id="wcpimh_approve_document">
			<option value="no" <?php selected( $approve_document, 'no' ); ?>><?php esc_html_e( 'No', 'woocommerce-es' ); ?></option>
			<option value="yes" <?php selected( $approve_document, 'yes' ); ?>><?php esc_html_e( 'Yes', 'woocommerce-es' ); ?></option>
		</select>
		<?php
	}

	/**
	 * Call back for the invoice phase
	 *
	 * @return void
	 */
	public function invoice_phase_callback() {
		$phase = isset( $this->settings['invoice_phase'] ) ? $this->settings['invoice_phase'] : '';
		if ( ! in_array( $phase, array( 'draft', 'approve_send' ), true ) ) {
			// Never saved: show what the legacy "approve document" setting was already doing.
			$phase = isset( $this->settings['approve_document'] ) && 'yes' === $this->settings['approve_document'] ? 'approve_send' : 'draft';
		}
		$erp_name = ! empty( $this->options['name'] ) ? $this->options['name'] : __( 'the ERP', 'woocommerce-es' );
		?>
		<select name="connect_ecommerce[<?php echo esc_html( $this->connector ); ?>][invoice_phase]" id="wcpimh_invoice_phase">
			<option value="draft" <?php selected( $phase, 'draft' ); ?>><?php esc_html_e( 'Create as draft: nothing is sent to the customer', 'woocommerce-es' ); ?></option>
			<option value="approve_send" <?php selected( $phase, 'approve_send' ); ?>>
				<?php
				printf(
					// translators: %s: ERP name, e.g. Holded.
					esc_html__( 'Approve and send from %s: replaces the WooCommerce invoice', 'woocommerce-es' ),
					esc_html( $erp_name )
				);
				?>
			</option>
		</select>
		<p class="description">
			<?php
			printf(
				// translators: %s: ERP name, e.g. Holded.
				esc_html__( 'Create as draft: the document is left as a draft in %1$s and WooCommerce does not attach any PDF to the completed order email. Approve and send: the document is approved in %1$s and %1$s emails the invoice to the customer, instead of WooCommerce.', 'woocommerce-es' ),
				esc_html( $erp_name )
			);
			?>
		</p>
		<p class="description">
			<strong><?php esc_html_e( 'Fallback:', 'woocommerce-es' ); ?></strong>
			<?php
			printf(
				// translators: %s: ERP name, e.g. Holded.
				esc_html__( 'the WooCommerce completed order email is always sent, without the invoice. If %s fails to approve or send the invoice, the customer only gets that email, the order gets a note and an alert is sent to the administrator.', 'woocommerce-es' ),
				esc_html( $erp_name )
			);
			?>
		</p>
		<?php
	}

	/**
	 * Call back for attach PDF to the completed order email
	 *
	 * @return void
	 */
	public function attach_pdf_callback() {
		$attach_pdf = isset( $this->settings['attach_pdf'] ) ? $this->settings['attach_pdf'] : 'yes';
		?>
		<select name="connect_ecommerce[<?php echo esc_html( $this->connector ); ?>][attach_pdf]" id="wcpimh_attach_pdf">
			<option value="yes" <?php selected( $attach_pdf, 'yes' ); ?>><?php esc_html_e( 'Yes', 'woocommerce-es' ); ?></option>
			<option value="no" <?php selected( $attach_pdf, 'no' ); ?>><?php esc_html_e( 'No', 'woocommerce-es' ); ?></option>
		</select>
		<?php
	}

	/**
	 * Document type
	 *
	 * @return void
	 */
	public function doctype_callback() {
		$documents_type = array(
			'nosync'       => __( 'Not sync', 'woocommerce-es' ),
			'smart'        => __( 'Smart', 'woocommerce-es' ),
			'invoice'      => __( 'Invoice', 'woocommerce-es' ),
			'salesreceipt' => __( 'Sales receipt', 'woocommerce-es' ),
			'salesorder'   => __( 'Sales order', 'woocommerce-es' ),
			'waybill'      => __( 'Waybill', 'woocommerce-es' ),
		);
		$doctype        = isset( $this->settings['doctype'] ) ? $this->settings['doctype'] : 'invoice';
		?>
		<select name="connect_ecommerce[<?php echo esc_html( $this->connector ); ?>][doctype]" id="wcpimh_doctype">
			<?php
			foreach ( $documents_type as $value => $label ) {
				echo '<option value="' . esc_html( $value ) . '" ';
				selected( $value, $doctype );
				echo '>' . esc_html( $label ) . '</option>';
			}
			?>
		</select>
		<?php
	}

	/**
	 * Freeorder option to send API
	 *
	 * @return void
	 */
	public function freeorder_callback() {
		$default_freeorder = ! empty( $this->options['order_import_free_order'] ) ? 'yes' : 'no';
		$freeorder         = isset( $this->settings['freeorder'] ) ? $this->settings['freeorder'] : $default_freeorder;
		?>
		<select name="connect_ecommerce[<?php echo esc_html( $this->connector ); ?>][freeorder]" id="wcpimh_freeorder">
			<option value="no" <?php selected( $freeorder, 'no' ); ?>><?php esc_html_e( 'No', 'woocommerce-es' ); ?></option>		<option value="yes" <?php selected( $freeorder, 'yes' ); ?>><?php esc_html_e( 'Yes', 'woocommerce-es' ); ?></option>

			</select>
		<?php
	}

	/**
	 * Send API depending order status
	 *
	 * @return void
	 */
	public function ecstatus_callback() {
		$ecstatus = isset( $this->settings['ecstatus'] ) ? $this->settings['ecstatus'] : 'all';
		?>
		<select name="connect_ecommerce[<?php echo esc_html( $this->connector ); ?>][ecstatus]" id="wcpimh_ecstatus">
			<option value="all" <?php selected( $ecstatus, 'all' ); ?>><?php esc_html_e( 'All status orders', 'woocommerce-es' ); ?></option>

			<option value="paid" <?php selected( $ecstatus, 'paid' ); ?>><?php esc_html_e( 'Paid orders', 'woocommerce-es' ); ?></option>

			<option value="completed" <?php selected( $ecstatus, 'completed' ); ?>><?php esc_html_e( 'Only Completed', 'woocommerce-es' ); ?></option>

			<option value="manual" <?php selected( $ecstatus, 'manual' ); ?>><?php esc_html_e( 'Manual (no automatic document creation)', 'woocommerce-es' ); ?></option>
		</select>
		<p class="description"><?php esc_html_e( 'With Manual, no document is created automatically when the order status changes. Use the "Send to ERP" button on the order to create it on request.', 'woocommerce-es' ); ?></p>
		<?php
	}

	/**
	 * Filter products
	 *
	 * @return void
	 */
	public function order_tags_callback() {
		printf(
			'<input class="regular-text" type="text" name="connect_ecommerce[' . esc_html( $this->connector ) . '][order_tags]" id="wcpimh_order_tags" value="%s">',
			isset( $this->settings['order_tags'] ) ? esc_attr( $this->settings['order_tags'] ) : ''
		);
	}

	/**
	 * Sync orders from date. Orders created before this date are skipped
	 * by the manual order sync.
	 *
	 * @return void
	 */
	public function order_sync_from_date_callback() {
		printf(
			'<input class="regular-text" type="date" name="connect_ecommerce[' . esc_html( $this->connector ) . '][order_sync_from_date]" id="wcpimh_order_sync_from_date" value="%s">',
			isset( $this->settings['order_sync_from_date'] ) ? esc_attr( $this->settings['order_sync_from_date'] ) : ''
		);
		echo '<p class="description">' . esc_html__( 'Orders created before this date are skipped by the manual order sync. Leave empty to sync all orders.', 'woocommerce-es' ) . '</p>';
	}

	/**
	 * Add order item meta to the line description sent to the ERP.
	 *
	 * @return void
	 */
	public function item_meta_desc_callback() {
		$item_meta_desc = isset( $this->settings['item_meta_desc'] ) ? $this->settings['item_meta_desc'] : 'no';
		?>
		<select name="connect_ecommerce[<?php echo esc_attr( $this->connector ); ?>][item_meta_desc]" id="wcpimh_item_meta_desc">
			<option value="no" <?php selected( $item_meta_desc, 'no' ); ?>><?php esc_html_e( 'No', 'woocommerce-es' ); ?></option>
			<option value="yes" <?php selected( $item_meta_desc, 'yes' ); ?>><?php esc_html_e( 'Yes', 'woocommerce-es' ); ?></option>
		</select>
		<p class="description"><?php esc_html_e( 'Appends the custom data saved on each order line (e.g. product configurator or personalisation fields) to the line description sent to the ERP, one "Key: Value" per line.', 'woocommerce-es' ); ?></p>
		<?php
	}

	/**
	 * Send the ERP 0% tax on shipping lines that have no tax.
	 *
	 * @return void
	 */
	public function shipping_zero_tax_callback() {
		$value = isset( $this->settings['shipping_zero_tax'] ) ? $this->settings['shipping_zero_tax'] : 'no';
		?>
		<select name="connect_ecommerce[<?php echo esc_attr( $this->connector ); ?>][shipping_zero_tax]" id="wcpimh_shipping_zero_tax">
			<option value="no" <?php selected( $value, 'no' ); ?>><?php esc_html_e( 'No', 'woocommerce-es' ); ?></option>
			<option value="yes" <?php selected( $value, 'yes' ); ?>><?php esc_html_e( 'Yes', 'woocommerce-es' ); ?></option>
		</select>
		<p class="description"><?php esc_html_e( 'When a shipping line has no tax, no tax is sent and the ERP may apply its default one. Enable it to send the ERP 0% tax instead. It uses the "ERP Tax Type" of a 0% WooCommerce tax rate (WooCommerce > Settings > Tax), so one 0% rate must be linked.', 'woocommerce-es' ); ?></p>
		<?php
	}

	/**
	 * Item meta keys excluded from the line description.
	 *
	 * @return void
	 */
	public function item_meta_exclude_callback() {
		printf(
			'<input class="regular-text" type="text" name="connect_ecommerce[%s][item_meta_exclude]" id="wcpimh_item_meta_exclude" value="%s">',
			esc_attr( $this->connector ),
			isset( $this->settings['item_meta_exclude'] ) ? esc_attr( $this->settings['item_meta_exclude'] ) : 'Pdf, Price'
		);
		echo '<p class="description">' . esc_html__( 'Comma-separated item meta keys that are not sent to the ERP. Only used when the item meta is added to the line description.', 'woocommerce-es' ) . '</p>';
	}

	/**
	 * Callback Billing nif key
	 *
	 * @return void
	 */
	public function wcpimh_design_id_callback() {
		printf(
			'<input class="regular-text" type="text" name="connect_ecommerce[' . esc_html( $this->connector ) . '][design_id]" id="wcpimh_design_id" value="%s">',
			isset( $this->settings['design_id'] ) ? esc_attr( $this->settings['design_id'] ) : ''
		);
	}

	/**
	 * Callback Billing nif key
	 *
	 * @return void
	 */
	public function product_weight_equivalence_callback() {
		if ( ! HELPER::connector_supports( $this->connapi_erp, 'get_product_attributes' ) ) {
			return;
		}

		$attribute_fields = $this->connapi_erp->get_product_attributes();
		if ( empty( $attribute_fields ) ) {
			return;
		}
		?>
		<select name="connect_ecommerce[<?php echo esc_html( $this->connector ); ?>][prod_weight_eq]" id="wcpimh_prod_weight_eq">
			<?php
			echo '<option value="">' . esc_html__( 'No', 'woocommerce-es' ) . '</option>';
			foreach ( $attribute_fields as $value => $label ) {
				echo '<option value="' . esc_html( $value ) . '" ';
				selected( $value, $this->settings['prod_weight_eq'] );
				echo '>' . esc_html( $label ) . '</option>';
			}
			?>
		</select>
		<?php
	}

	/**
	 * Callback Billing nif key
	 *
	 * @return void
	 */
	public function debug_log_callback() {
		$debug_log = isset( $this->settings['debug_log'] ) ? $this->settings['debug_log'] : 'no';
		echo '<input type="checkbox" id="connwoo_debug_log_checkbox" name="connect_ecommerce[' . esc_html( $this->connector ) . '][debug_log]" value="on"';
		echo checked( $debug_log, 'on' );
		echo '/>';
		echo '<label for="connwoo_debug_log_checkbox" class="description">';
		esc_html_e( 'Activates debug mode to save logs.', 'woocommerce-es' );
		echo '</label>';
	}

	/**
	 * Collects the connector-specific custom settings fields for the currently
	 * loaded connector, via the `connect_ecommerce_connector_custom_settings_fields`
	 * filter. Lets a connector add a field to its own settings screen without
	 * modifying this core file.
	 *
	 * Each field definition is an array with:
	 * - key      (string) Option key, stored under connect_ecommerce[<connector>][<key>].
	 * - label    (string) Field label, already translated by the connector.
	 * - type     (string) 'select' or 'checkbox'. Defaults to 'select'.
	 * - options  (array)  For type 'select': value => translated label pairs.
	 * - default  (string) Default/fallback value. Defaults to 'no'.
	 * - section  (string) Settings section suffix: 'products' or 'orders'. Defaults to 'orders'.
	 *
	 * @return array List of field definitions.
	 */
	private function get_custom_settings_fields() {
		$settings_fields = ! empty( $this->options['settings_fields'] ) ? $this->options['settings_fields'] : array();
		$slug            = ! empty( $this->options['slug'] ) ? $this->options['slug'] : '';

		/**
		 * Filters the custom settings fields a connector wants rendered on its own settings screen.
		 *
		 * @param array  $fields          Field definitions, see get_custom_settings_fields() docblock.
		 * @param string $slug            Connector slug (e.g. 'connwoo_neo').
		 * @param array  $settings_fields Field keys the connector declared in its 'settings_fields' option.
		 */
		$fields = apply_filters( 'connect_ecommerce_connector_custom_settings_fields', array(), $slug, $settings_fields );

		return is_array( $fields ) ? $fields : array();
	}

	/**
	 * Generic callback rendering one connector-declared custom settings field.
	 *
	 * @param array $args Settings field args, including 'custom_field' (see get_custom_settings_fields()).
	 * @return void
	 */
	public function custom_field_callback( $args ) {
		$custom_field = isset( $args['custom_field'] ) ? $args['custom_field'] : null;
		if ( empty( $custom_field['key'] ) ) {
			return;
		}

		$key     = $custom_field['key'];
		$default = isset( $custom_field['default'] ) ? $custom_field['default'] : 'no';
		$value   = isset( $this->settings[ $key ] ) ? $this->settings[ $key ] : $default;
		$name    = 'connect_ecommerce[' . esc_attr( $this->connector ) . '][' . esc_attr( $key ) . ']';
		$type    = isset( $custom_field['type'] ) ? $custom_field['type'] : 'select';

		if ( 'checkbox' === $type ) {
			echo '<input type="hidden" name="' . esc_attr( $name ) . '" value="no" />';
			echo '<input type="checkbox" id="wcpimh_' . esc_attr( $key ) . '" name="' . esc_attr( $name ) . '" value="yes"';
			echo checked( $value, 'yes' );
			echo '/>';
			return;
		}

		$options = ! empty( $custom_field['options'] ) && is_array( $custom_field['options'] )
			? $custom_field['options']
			: array(
				'no'  => __( 'No', 'woocommerce-es' ),
				'yes' => __( 'Yes', 'woocommerce-es' ),
			);
		?>
		<select name="<?php echo esc_attr( $name ); ?>" id="wcpimh_<?php echo esc_attr( $key ); ?>">
			<?php foreach ( $options as $option_value => $option_label ) : ?>
				<option value="<?php echo esc_attr( $option_value ); ?>" <?php selected( $value, $option_value ); ?>><?php echo esc_html( $option_label ); ?></option>
			<?php endforeach; ?>
		</select>
		<?php
	}

	/**
	 * API Status callback
	 *
	 * @return void
	 */
	public function api_status_callback() {
		if ( empty( $this->connapi_erp ) ) {
			echo '<span style="color: #666;">' . esc_html__( 'No connector configured.', 'woocommerce-es' ) . '</span>';
			return;
		}

		// Test the API connection using check_can_sync which uses login internally.
		$login_api = $this->connapi_erp->check_can_sync();

		if ( is_array( $login_api ) ) {
			$message  = $login_api['message'] ?? __( 'Connection successful', 'woocommerce-es' );
			$can_sync = 'ok' === ( $login_api['status'] ?? '' ) ? true : false;

			if ( $can_sync ) {
				if ( ! empty( $login_api['version'] ) ) {
					// translators: %s: API version, e.g. v2.
					$message .= ' (' . sprintf( __( 'API %s', 'woocommerce-es' ), $login_api['version'] ) . ')';
				}
				echo '<span style="color: green; font-weight: bold;">✓ ' . esc_html( $message ) . '</span>';
				if ( ! empty( $login_api['notice'] ) ) {
					echo '<p class="description" style="color: #b26200;">⚠ ' . esc_html( $login_api['notice'] ) . '</p>';
				}
			} else {
				$message = $login_api['message'] ?? __( 'Connection failed. Please check your credentials.', 'woocommerce-es' );
				echo '<span style="color: red; font-weight: bold;">✗ ' . esc_html( $message ) . '</span>';
			}
		} elseif ( true === $login_api ) {
			echo '<span style="color: green; font-weight: bold;">✓ ' . esc_html__( 'Connection successful! Credentials are valid.', 'woocommerce-es' ) . '</span>';
		} else {
			echo '<span style="color: red; font-weight: bold;">✗ ' . esc_html__( 'Connection failed. Please check your credentials.', 'woocommerce-es' ) . '</span>';
		}
	}

	/**
	 * Callback sync field.
	 *
	 * @return void
	 */
	public function sync_callback() {
		$sync = isset( $this->settings['sync'] ) ? $this->settings['sync'] : 'no';
		?>
		<select name="connect_ecommerce[<?php echo esc_html( $this->connector ); ?>][sync]" id="wcpimh_sync">
			<option value="no" <?php selected( $sync, 'no' ); ?>><?php esc_html_e( 'Never', 'woocommerce-es' ); ?></option>
			<?php
			$periods = CRON::get_cron_periods();
			if ( ! empty( $periods ) ) {
				foreach ( $periods as $period ) {
					echo '<option value="' . esc_html( $period['cron'] ) . '" ';
					selected( $sync, $period['cron'] );
					echo '>' . esc_html( $period['display'] ) . '</option>';
				}
			}
			?>
		</select>
		<?php
	}

	/**
	 * Callback sync field.
	 *
	 * @return void
	 */
	public function sync_num_callback() {
		printf(
			'<input class="regular-text" type="text" name="connect_ecommerce[' . esc_html( $this->connector ) . '][sync_num]" id="wcpimh_sync_num" value="%s">',
			isset( $this->settings['sync_num'] ) ? esc_attr( $this->settings['sync_num'] ) : 5
		);
	}

	/**
	 * Sync email options
	 *
	 * @return void
	 */
	public function sync_email_callback() {
		$sync_email = isset( $this->settings['sync_email'] ) ? $this->settings['sync_email'] : 'no';
		?>
		<select name="connect_ecommerce[<?php echo esc_html( $this->connector ); ?>][sync_email]" id="wcpimh_sync_email">
			<option value="yes" <?php selected( $sync_email, 'yes' ); ?>><?php esc_html_e( 'Yes', 'woocommerce-es' ); ?></option>
			<option value="no" <?php selected( $sync_email, 'no' ); ?>><?php esc_html_e( 'No', 'woocommerce-es' ); ?></option>
		</select>
		<?php
	}

	/**
	 * ## Merge vars
	 * --------------------------- */

	/**
	 * Sanitize fiels before saves in DB
	 *
	 * @param array $input Input fields.
	 * @return array
	 */
	public function sanitize_fields_prod_mergevars( $input ) {
		$sanitary_values = array();

		if ( ! isset( $input['prod_mergevars'] ) ) {
			return $sanitary_values;
		}

		foreach ( $input['prod_mergevars'] as $mergevar ) {
			if ( isset( $mergevar['attrprod'] ) && ! empty( $mergevar['custom_field'] ) ) {
				if ( false === strpos( $mergevar['custom_field'], '|' ) ) {
					$mergevar['custom_field'] = 'cf|' . $mergevar['custom_field'];
				}
				$sanitary_values['prod_mergevars'][ $mergevar['attrprod'] ] = sanitize_text_field( $mergevar['custom_field'] );
			}
		}

		return $sanitary_values;
	}

	/**
	 * Info for holded automate section.
	 *
	 * @return void
	 */
	public function section_info_prod_mergevars() {
		esc_html_e( 'Please select the following settings in order customize your eCommerce. ', 'woocommerce-es' );
	}

	/**
	 * Page get Merge Product variables
	 *
	 * @return void
	 */
	public function prod_mergevars_callback() {
		$product_fields    = PROD::get_all_product_fields();
		$custom_fields     = PROD::get_all_custom_fields();
		$custom_taxonomies = TAX::get_all_custom_taxonomies();
		$product_cat_terms = TAX::get_terms_product_cat();
		$attribute_fields  = $this->connapi_erp->get_product_attributes();

		$settings_mergevars = ! empty( $this->settings_prod_mergevars['prod_mergevars'] ) ? $this->settings_prod_mergevars['prod_mergevars'] : array();

		$saved_attr = array();
		foreach ( $settings_mergevars as $key => $value ) {
			$saved_attr[] = array(
				'attrprod'     => $key,
				'custom_field' => $value,
			);
		}
		?>
		<div id="<?php echo esc_attr( $this->options['slug'] ); ?>-products-mergevars" class="repeater-section">
			<div class="wrap">
				<div class="product-mergevars">
					<div class="save-item"><strong>
					<?php
					esc_html_e( 'Field from ', 'woocommerce-es' );
					echo ' ' . esc_html( $this->options['name'] );
					?>
					</strong></div>
					<div></div>
					<div class="save-item"><strong><?php esc_html_e( 'WooCommerce Field', 'woocommerce-es' ); ?></strong></div>
				</div>
				<?php
				$size = ! empty( $settings_mergevars ) ? count( $settings_mergevars ) : 0;
				for ( $idx = 0, $size; $idx <= $size; ++$idx ) {
					$attrprod       = isset( $saved_attr[ $idx ]['attrprod'] ) ? $saved_attr[ $idx ]['attrprod'] : '';
					$attrprod_label = '';
					?>
					<div class="product-mergevars repeating" style="border: 1px solid #ccc; padding: 10px; margin-bottom: 10px;">
						<div class="save-item">
							<select name='connect_ecommerce_prod_mergevars[prod_mergevars][<?php echo esc_html( $idx ); ?>][attrprod]' class="attrprod-publish" data-row="<?php echo esc_html( $idx ); ?>">
								<option value=''></option>
								<?php
								foreach ( $attribute_fields as $key => $label ) {
									// get_product_attributes() must return a flat field => label
									// map (readme.md); skip any non-scalar label defensively rather
									// than rendering "Array" or triggering a conversion warning.
									if ( ! is_scalar( $label ) ) {
										continue;
									}
									echo '<option value="' . esc_html( $key ) . '" ';
									selected( $key, $attrprod );
									echo '>' . esc_html( $label ) . '</option>';

									if ( $key === $attrprod ) {
										$attrprod_label = $label;
									}
								}
								?>
							</select>
						</div>
						<span class="attrprod-label">
							<?php
							if ( ! empty( $attrprod_label ) ) {
								echo esc_html( $attrprod_label );
							}
							?>
						</span>
						<span class="dashicons dashicons-arrow-right-alt2"></span>
						<div class="save-item">
							<?php
							$saved_custom_field = isset( $saved_attr[ $idx ]['custom_field'] ) ? $saved_attr[ $idx ]['custom_field'] : '';
							$all_fields         = array_merge( $product_fields, $product_cat_terms, $custom_taxonomies, $custom_fields );
							if ( ! array_key_exists( $saved_custom_field, $all_fields ) ) {
								$custom_fields[] = $saved_custom_field;
							}
							?>
							<select name='connect_ecommerce_prod_mergevars[prod_mergevars][<?php echo esc_html( $idx ); ?>][custom_field]' class="source-cf" onchange="chargeother(this)">
								<option value=''></option>
								<optgroup label="<?php esc_html_e( 'Product Fields', 'woocommerce-es' ); ?>">
									<?php
									foreach ( $product_fields as $key => $value ) {
										echo '<option value="' . esc_html( $key ) . '" ';
										selected( $key, $saved_custom_field );
										echo '>' . esc_html( $value ) . '</option>';
									}
									?>
								</optgroup>
								<optgroup label="<?php esc_html_e( 'Product Category values', 'woocommerce-es' ); ?>">
									<?php
									foreach ( $product_cat_terms as $key => $value ) {
										echo '<option value="' . esc_attr( $key ) . '" ';
										selected( $key, $saved_custom_field );
										echo '>' . esc_html( $value ) . '</option>';
									}
									?>
								</optgroup>
								<optgroup label="<?php esc_html_e( 'Taxonomy Fields', 'woocommerce-es' ); ?>">
									<?php
									foreach ( $custom_taxonomies as $key => $value ) {
										echo '<option value="' . esc_html( $key ) . '" ';
										selected( $key, $saved_custom_field );
										echo '>' . esc_html( $value ) . '</option>';
									}
									?>
								</optgroup>
								<optgroup label="<?php esc_html_e( 'Custom Fields', 'woocommerce-es' ); ?>">
								<?php
								foreach ( $custom_fields as $key => $value ) {
									$key = empty( $key ) ? $value : $key;
									echo '<option value="' . esc_html( $key ) . '" ';
									selected( $key, $saved_custom_field );
									echo '>' . esc_html( $value ) . '</option>';
								}
								echo '<option value="custom">' . esc_html__( 'Customized', 'woocommerce-es' ) . '</option>';
								?>
								</optgroup>
							</select>
						</div>
						<div class="save-item">
							<a href="#" class="button alt remove"><span class="dashicons dashicons-remove"></span><?php esc_html_e( 'Remove', 'woocommerce-es' ); ?></a>
						</div>
					</div>
					<?php
				}
				?>
				<a href="#" class="button repeat"><span class="dashicons dashicons-insert"></span><?php esc_html_e( 'Add Another', 'woocommerce-es' ); ?></a>
			</div>
		</div>
		<?php
	}

	/**
	 * ## AI
	 * --------------------------- */

	/**
	 * Sanitize fiels before saves in DB
	 *
	 * @param array $input Input fields.
	 * @return array
	 */
	public function sanitize_fields_ai( $input ) {
		$sanitary_values           = array();
		$sanitary_values['model']  = isset( $input['model'] ) ? sanitize_text_field( $input['model'] ) : '';
		$sanitary_values['prompt'] = isset( $input['prompt'] ) ? sanitize_textarea_field( $input['prompt'] ) : '';
		return $sanitary_values;
	}

	/**
	 * Info for AI section.
	 *
	 * @return void
	 */
	public function section_info_ai() {
		if ( ! AI::has_wp_ai() ) {
			printf(
				'<div class="notice notice-error inline"><p>%s</p></div>',
				esc_html__( 'WordPress AI is not available. Please upgrade to WordPress 7.0 or later and ensure AI support is enabled in your environment.', 'woocommerce-es' )
			);
		}
	}

	/**
	 * Model selection field.
	 *
	 * @return void
	 */
	public function ai_model_callback() {
		$model  = isset( $this->settings_ai['model'] ) ? $this->settings_ai['model'] : '';
		$groups = AI::get_available_models();
		?>
		<select name="connect_ecommerce_ai[model]" id="connect_ecommerce_ai_model">
			<option value=""><?php esc_html_e( '— Auto (best available) —', 'woocommerce-es' ); ?></option>
			<?php foreach ( $groups as $provider_label => $models ) : ?>
				<optgroup label="<?php echo esc_attr( $provider_label ); ?>">
					<?php foreach ( $models as $option ) : ?>
						<option value="<?php echo esc_attr( $option['value'] ); ?>" <?php selected( $model, $option['value'] ); ?>>
							<?php echo esc_html( $option['label'] ); ?>
						</option>
					<?php endforeach; ?>
				</optgroup>
			<?php endforeach; ?>
			<?php if ( empty( $groups ) && '' !== $model ) : ?>
				<option value="<?php echo esc_attr( $model ); ?>" selected="selected"><?php echo esc_html( $model ); ?></option>
			<?php endif; ?>
		</select>
		<p class="description">
			<?php
			/* translators: %s: URL to the WordPress AI connectors settings. */
			$ai_connectors_description = __( 'Models are loaded from your active <a href="%s">WordPress AI connectors</a>.', 'woocommerce-es' );
			printf(
				wp_kses(
					$ai_connectors_description,
					array( 'a' => array( 'href' => array() ) )
				),
				esc_url( admin_url( 'options-connectors.php' ) )
			);
			?>
		</p>
		<?php
	}

	/**
	 * Callback sync field.
	 *
	 * @return void
	 */
	public function ai_prompt_callback() {
		$prompt = isset( $this->settings_ai['prompt'] ) ? $this->settings_ai['prompt'] : __( 'Here is the information about a product. I need you to write a description for an online store, highlighting the main features. Don\'t use prices in the description.', 'woocommerce-es' );
		?>
		<textarea class="regular-text" rows="5" style="width: 100%;" name="connect_ecommerce_ai[prompt]" id="wcpimh_prompt"><?php echo esc_textarea( $prompt ); ?></textarea>
		<p><?php esc_html_e( 'After prompt, we add the format to retrieve the contact', 'woocommerce-es' ); ?></p>
		<?php
	}

	/**
	 * ## Alerts
	 * --------------------------- */

	/**
	 * Section info for alerts
	 *
	 * @return void
	 */
	public function section_info_alerts() {
		?>
		<p><?php esc_html_e( 'Configure how you want to receive alerts when there are errors in order submissions or product imports.', 'woocommerce-es' ); ?></p>
		<?php
	}

	/**
	 * Alert enabled callback
	 *
	 * @return void
	 */
	public function alert_enabled_callback() {
		$settings = get_option( 'connect_ecommerce_alerts' );
		$enabled  = isset( $settings['alert_enabled'] ) ? $settings['alert_enabled'] : 'no';
		?>
		<select name="connect_ecommerce_alerts[alert_enabled]" id="alert_enabled">
			<option value="no" <?php selected( $enabled, 'no' ); ?>><?php esc_html_e( 'No', 'woocommerce-es' ); ?></option>
			<option value="yes" <?php selected( $enabled, 'yes' ); ?>><?php esc_html_e( 'Yes', 'woocommerce-es' ); ?></option>
		</select>
		<?php
	}

	/**
	 * Alert method callback
	 *
	 * @return void
	 */
	public function alert_method_callback() {
		$settings = get_option( 'connect_ecommerce_alerts' );
		$method   = isset( $settings['alert_method'] ) ? $settings['alert_method'] : 'email';
		?>
		<select name="connect_ecommerce_alerts[alert_method]" id="alert_method">
			<option value="email" <?php selected( $method, 'email' ); ?>><?php esc_html_e( 'Email', 'woocommerce-es' ); ?></option>
			<option value="slack" <?php selected( $method, 'slack' ); ?>><?php esc_html_e( 'Slack', 'woocommerce-es' ); ?></option>
		</select>
		<p class="description"><?php esc_html_e( 'Choose how you want to receive alert notifications.', 'woocommerce-es' ); ?></p>
		<?php
	}

	/**
	 * Alert email callback
	 *
	 * @return void
	 */
	public function alert_email_callback() {
		$settings = get_option( 'connect_ecommerce_alerts' );
		$email    = isset( $settings['alert_email'] ) ? $settings['alert_email'] : get_option( 'admin_email' );
		?>
		<input type="email" class="regular-text" name="connect_ecommerce_alerts[alert_email]" id="alert_email" value="<?php echo esc_attr( $email ); ?>">
		<p class="description"><?php esc_html_e( 'Email address to receive alert notifications. Leave empty to use admin email.', 'woocommerce-es' ); ?></p>
		<?php
	}

	/**
	 * Slack webhook callback
	 *
	 * @return void
	 */
	public function slack_webhook_callback() {
		$settings    = get_option( 'connect_ecommerce_alerts' );
		$webhook_url = isset( $settings['slack_webhook'] ) ? $settings['slack_webhook'] : '';
		?>
		<input type="url" class="regular-text" name="connect_ecommerce_alerts[slack_webhook]" id="slack_webhook" value="<?php echo esc_attr( $webhook_url ); ?>" placeholder="https://hooks.slack.com/services/...">
		<p class="description">
			<?php esc_html_e( 'Enter your Slack webhook URL to receive notifications in Slack.', 'woocommerce-es' ); ?>
			<br>
			<?php
			printf(
				// translators: %s is URL to Slack documentation.
				esc_html__( 'Learn how to create a webhook: %s', 'woocommerce-es' ),
				'<a href="https://api.slack.com/messaging/webhooks" target="_blank">https://api.slack.com/messaging/webhooks</a>'
			);
			?>
		</p>
		<?php
	}

	/**
	 * Sanitize alerts fields
	 *
	 * @param array $input Input fields.
	 * @return array
	 */
	public function sanitize_fields_alerts( $input ) {
		$sanitary_values = array();

		if ( isset( $input['alert_enabled'] ) ) {
			$sanitary_values['alert_enabled'] = sanitize_text_field( $input['alert_enabled'] );
		}

		if ( isset( $input['alert_method'] ) ) {
			$sanitary_values['alert_method'] = sanitize_text_field( $input['alert_method'] );
		}

		if ( isset( $input['alert_email'] ) ) {
			$sanitary_values['alert_email'] = sanitize_email( $input['alert_email'] );
		}

		if ( isset( $input['slack_webhook'] ) ) {
			$sanitary_values['slack_webhook'] = esc_url_raw( $input['slack_webhook'] );
		}

		return $sanitary_values;
	}

	/**
	 * Test alert callback
	 *
	 * @return void
	 */
	public function test_alert_callback() {
		if ( ! check_ajax_referer( 'test_alert_nonce', 'nonce', false ) ) {
			wp_send_json_error( array( 'message' => 'Invalid nonce' ) );
			return;
		}

		$result = ALERT::send_test_alert();

		if ( $result ) {
			wp_send_json_success( array( 'message' => __( 'Test alert sent successfully!', 'woocommerce-es' ) ) );
		} else {
			wp_send_json_error( array( 'message' => __( 'Failed to send test alert. Please check your settings.', 'woocommerce-es' ) ) );
		}
	}

	/**
	 * ## Public
	 * --------------------------- */

	/**
	 * Sanitize fiels before saves in DB
	 *
	 * @param array $input Input fields.
	 * @return array
	 */
	public function sanitize_fields_public( $input ) {
		$sanitary_values = array();

		if ( isset( $input['vat_show'] ) ) {
			$sanitary_values['vat_show'] = sanitize_text_field( $input['vat_show'] );
		}

		if ( isset( $input['vat_mandatory'] ) ) {
			$sanitary_values['vat_mandatory'] = $input['vat_mandatory'];
		}

		if ( isset( $input['vat_priority'] ) ) {
			$sanitary_values['vat_priority'] = 'shipping' === $input['vat_priority'] ? 'shipping' : 'billing';
		}

		if ( isset( $input['company_field'] ) ) {
			$sanitary_values['company_field'] = $input['company_field'];
		}

		if ( isset( $input['opt_checkout'] ) ) {
			$sanitary_values['opt_checkout'] = $input['opt_checkout'];
		}

		if ( isset( $input['terms_registration'] ) ) {
			$sanitary_values['terms_registration'] = $input['terms_registration'];
		}

		if ( isset( $input['remove_free'] ) ) {
			$sanitary_values['remove_free'] = $input['remove_free'];
		}

		if ( isset( $input['vat_vies_enabled'] ) ) {
			$sanitary_values['vat_vies_enabled'] = $input['vat_vies_enabled'];
		}

		if ( isset( $input['vatsense_api_key'] ) ) {
			$sanitary_values['vatsense_api_key'] = sanitize_text_field( $input['vatsense_api_key'] );
		}

		if ( isset( $input['vat_vies_mandatory'] ) ) {
			$sanitary_values['vat_vies_mandatory'] = $input['vat_vies_mandatory'];
		}

		return $sanitary_values;
	}

	/**
	 * Info for holded automate section.
	 *
	 * @return void
	 */
	public function section_info_public() {
		echo '<p class="connwoo-section-description">';
		esc_html_e( 'Please select the following settings in order customize your eCommerce. ', 'woocommerce-es' );
		echo '</p>';
	}

	/**
	 * Registers the connector manager and enqueues the settings interactions.
	 *
	 * @param string $hook Current admin page hook.
	 * @return void
	 */
	public function register_scripts( $hook = '' ) {
		wp_register_script(
			'conecom-connector-manager',
			CONECOM_PLUGIN_URL . 'includes/assets/connector-manager.js',
			array(),
			CONECOM_VERSION,
			true
		);

		if ( 'woocommerce_page_connect_ecommerce' !== $hook ) {
			return;
		}

		wp_enqueue_script(
			'conecom-settings-ui',
			CONECOM_PLUGIN_URL . 'includes/assets/settings-ui.js',
			array(),
			CONECOM_VERSION,
			true
		);
		wp_localize_script(
			'conecom-settings-ui',
			'ConecomSettingsUI',
			array(
				'no_changes'      => __( 'No changes', 'woocommerce-es' ),
				'unsaved_change'  => __( '1 unsaved change', 'woocommerce-es' ),
				/* translators: %d: number of unsaved settings. */
				'unsaved_changes' => __( '%d unsaved changes', 'woocommerce-es' ),
				'discard'         => __( 'Discard', 'woocommerce-es' ),
				'enabled'         => __( 'Enabled', 'woocommerce-es' ),
				'disabled'        => __( 'Disabled', 'woocommerce-es' ),
				'status'          => __( 'Status', 'woocommerce-es' ),
				'setting'         => __( 'Setting', 'woocommerce-es' ),
			)
		);
	}

	/**
	 * AJAX handler — removes a connector from the DB.
	 *
	 * @return void
	 */
	public function ajax_remove_connector() {
		check_ajax_referer( 'conecom_remove_connector_nonce', 'nonce' );

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error(
				array( 'message' => '<p>' . esc_html__( 'You do not have permission to perform this action.', 'woocommerce-es' ) . '</p>' )
			);
		}

		$connector_id = isset( $_POST['connector_id'] ) ? sanitize_text_field( wp_unslash( $_POST['connector_id'] ) ) : '';

		if ( empty( $connector_id ) ) {
			wp_send_json_error(
				array( 'message' => '<p>' . esc_html__( 'Invalid connector ID.', 'woocommerce-es' ) . '</p>' )
			);
		}

		global $wpdb;

		// Read directly from DB to bypass WP object cache entirely.
		$raw          = $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s LIMIT 1", 'connect_ecommerce' ) );
		$all_settings = $raw ? maybe_unserialize( $raw ) : array();
		$all_settings = is_array( $all_settings ) ? $all_settings : array();

		if ( ! isset( $all_settings['connectors_meta'][ $connector_id ] ) ) {
			wp_send_json_error(
				array( 'message' => '<p>' . esc_html__( 'Connector not found.', 'woocommerce-es' ) . '</p>' )
			);
		}

		unset( $all_settings['connectors_meta'][ $connector_id ] );
		unset( $all_settings[ $connector_id ] );

		// If this was the active connector, reassign to the first remaining one.
		if ( isset( $all_settings['connector'] ) && $all_settings['connector'] === $connector_id ) {
			$remaining                 = array_keys( $all_settings['connectors_meta'] );
			$all_settings['connector'] = ! empty( $remaining ) ? $remaining[0] : '';
		}

		// Write directly to DB and flush all WP option caches.
		$wpdb->update(
			$wpdb->options,
			array( 'option_value' => maybe_serialize( $all_settings ) ),
			array( 'option_name' => 'connect_ecommerce' )
		);
		wp_cache_delete( 'connect_ecommerce', 'options' );
		wp_cache_delete( 'alloptions', 'options' );

		// The direct DB write skips update_option hooks: revoke the webhook credentials here.
		WEBHOOK::forget_connector( $connector_id );

		wp_send_json_success(
			array(
				'message' => '<p>' . sprintf(
					/* translators: %s: connector ID */
					esc_html__( 'Connector "%s" has been removed successfully.', 'woocommerce-es' ),
					esc_html( $connector_id )
				) . '</p>',
			)
		);
	}

	/**
	 * Outputs the connector management fields.
	 *
	 * @return void
	 */
	private function render_connector_manager() {
		wp_enqueue_script( 'conecom-connector-manager' );
		wp_localize_script(
			'conecom-connector-manager',
			'ConecomConnectorManager',
			array(
				'ajax_url'     => admin_url( 'admin-ajax.php' ),
				'nonce'        => wp_create_nonce( 'conecom_remove_connector_nonce' ),
				'confirm_text' => __( 'Are you sure you want to remove this connector? This action cannot be undone.', 'woocommerce-es' ),
				'error_text'   => __( 'An unexpected error occurred. Please try again.', 'woocommerce-es' ),
				/* translators: 1: number of active connectors, 2: total number of connectors. */
				'active_count' => __( '%1$d of %2$d active', 'woocommerce-es' ),
			)
		);
		$active_connectors = array_filter(
			$this->connectors_meta,
			static function ( $meta ) {
				return 'active' === ( $meta['status'] ?? 'active' );
			}
		);
		?>
		<div class="connector-manager">
			<div class="connector-manager-header">
				<div>
					<h3><?php esc_html_e( 'Connectors', 'woocommerce-es' ); ?></h3>
					<p><?php esc_html_e( 'Each active connector gets its own tab. Disable a workflow to stop syncing products or orders for that connector.', 'woocommerce-es' ); ?></p>
				</div>
				<span class="connector-active-count">
					<?php
					printf(
						/* translators: 1: number of active connectors, 2: total number of connectors. */
						esc_html__( '%1$d of %2$d active', 'woocommerce-es' ),
						count( $active_connectors ),
						count( $this->connectors_meta )
					);
					?>
				</span>
			</div>
			<?php if ( ! empty( $this->connectors_meta ) ) : ?>
				<table class="widefat conecom-connectors-table">
					<thead>
						<tr>
							<th><?php esc_html_e( 'Connector', 'woocommerce-es' ); ?></th>
							<th><?php esc_html_e( 'Type', 'woocommerce-es' ); ?></th>
							<th><?php esc_html_e( 'Workflows', 'woocommerce-es' ); ?></th>
							<th><?php esc_html_e( 'Status', 'woocommerce-es' ); ?></th>
							<th><span class="screen-reader-text"><?php esc_html_e( 'Remove', 'woocommerce-es' ); ?></span></th>
						</tr>
					</thead>
					<tbody>
						<?php foreach ( $this->connectors_meta as $connector_id => $meta ) : ?>
							<?php
							$type                 = $meta['type'] ?? $connector_id;
							$connector_definition = $this->connector_definitions[ $type ] ?? array();
							$type_label           = $connector_definition['name'] ?? ucfirst( $type );
							$settings_logo        = $connector_definition['settings_logo'] ?? '';
							?>
							<tr>
								<td class="conecom-connector-identity">
									<span class="conecom-connector-mark<?php echo $settings_logo ? ' has-logo' : ''; ?>" aria-hidden="true">
										<?php if ( $settings_logo ) : ?>
											<img class="conecom-connector-logo" src="<?php echo esc_url( $settings_logo ); ?>" alt=""/>
										<?php else : ?>
											<?php echo esc_html( strtoupper( substr( $type_label, 0, 1 ) ) ); ?>
										<?php endif; ?>
									</span>
									<div>
										<input type="text" class="regular-text" aria-label="<?php esc_attr_e( 'Connector display name', 'woocommerce-es' ); ?>" name="connect_ecommerce[connectors_meta][<?php echo esc_attr( $connector_id ); ?>][label]" value="<?php echo esc_attr( $meta['label'] ?? '' ); ?>"/>
										<code><?php echo esc_html( $connector_id ); ?></code>
									</div>
									<input type="hidden" name="connect_ecommerce[connectors_meta][<?php echo esc_attr( $connector_id ); ?>][type]" value="<?php echo esc_attr( $meta['type'] ?? $connector_id ); ?>"/>
								</td>
								<td>
									<?php echo esc_html( $type_label ); ?>
								</td>
								<td class="conecom-workflows">
									<?php
									$conn_type         = $meta['type'] ?? $connector_id;
									$conn_type_options = $this->connector_definitions[ $conn_type ] ?? array();
									$disabled_modules  = $conn_type_options['disable_modules'] ?? array();
									?>
									<?php foreach ( HELPER::get_workflows() as $workflow ) : ?>
										<?php
										$workflow_module    = 'products' === $workflow ? 'product' : 'order';
										$workflow_supported = ! in_array( $workflow_module, $disabled_modules, true );
										$workflow_value     = isset( $meta['workflows'][ $workflow ] ) ? $meta['workflows'][ $workflow ] : 'yes';
										// checked() does a strict string comparison — combining $workflow_supported (bool)
										// with $workflow_value (string) via && coerces the result to a bool, so 'yes' would
										// stringify to '1' and never match. Keep $enabled a 'yes'/'no' string throughout.
										$enabled = $workflow_supported ? $workflow_value : 'no';
										?>
										<label class="conecom-workflow-chip" <?php echo $workflow_supported ? '' : 'title="' . esc_attr__( 'Not supported by this connector', 'woocommerce-es' ) . '"'; ?>>
											<input type="hidden" name="connect_ecommerce[connectors_meta][<?php echo esc_attr( $connector_id ); ?>][workflows][<?php echo esc_attr( $workflow ); ?>]" value="no"/>
											<input type="checkbox" name="connect_ecommerce[connectors_meta][<?php echo esc_attr( $connector_id ); ?>][workflows][<?php echo esc_attr( $workflow ); ?>]" value="yes" <?php checked( 'yes', $enabled ); ?> <?php disabled( ! $workflow_supported ); ?>/>
											<span aria-hidden="true">&#10003;</span>
											<?php echo esc_html( $this->get_workflow_label( $workflow ) ); ?>
										</label>
									<?php endforeach; ?>
								</td>
								<td>
									<select name="connect_ecommerce[connectors_meta][<?php echo esc_attr( $connector_id ); ?>][status]">
										<option value="active" <?php selected( 'active', $meta['status'] ?? 'active' ); ?>><?php esc_html_e( 'Active', 'woocommerce-es' ); ?></option>
										<option value="inactive" <?php selected( 'inactive', $meta['status'] ?? 'active' ); ?>><?php esc_html_e( 'Inactive', 'woocommerce-es' ); ?></option>
									</select>
								</td>
								<td>
									<button type="button"
										class="conecom-remove-connector"
										title="<?php esc_attr_e( 'Remove connector', 'woocommerce-es' ); ?>"
										data-connector-id="<?php echo esc_attr( $connector_id ); ?>">
										<span class="dashicons dashicons-trash" aria-hidden="true"></span><span class="screen-reader-text"><?php esc_html_e( 'Remove connector', 'woocommerce-es' ); ?></span>
									</button>
								</td>
							</tr>
						<?php endforeach; ?>
					</tbody>
				</table>
			<?php else : ?>
				<div class="notice notice-info inline">
					<p><?php esc_html_e( 'No connectors have been configured yet.', 'woocommerce-es' ); ?></p>
				</div>
			<?php endif; ?>
			<?php if ( empty( $this->connector_definitions ) ) : ?>
				<div class="notice notice-warning inline connector-manager-empty">
					<p><?php esc_html_e( 'No connector types are available in this installation.', 'woocommerce-es' ); ?></p>
				</div>
				<?php
			else :
				$used_types      = array_column( $this->connectors_meta, 'type' );
				$available_types = array_diff_key( $this->connector_definitions, array_flip( $used_types ) );
				?>
				<?php if ( ! empty( $available_types ) ) : ?>
				<div class="add-connector-wrapper">
					<div class="add-connector-row">
						<div class="add-connector-field">
							<label for="connector-type"><?php esc_html_e( 'Add connector', 'woocommerce-es' ); ?></label>
							<select id="connector-type" name="connect_ecommerce[new_connector][type]">
								<option value=""><?php esc_html_e( 'Select type…', 'woocommerce-es' ); ?></option>
								<?php foreach ( $available_types as $type_key => $definition ) : ?>
									<option value="<?php echo esc_attr( $type_key ); ?>"><?php echo esc_html( $definition['name'] ?? ucfirst( $type_key ) ); ?></option>
								<?php endforeach; ?>
							</select>
						</div>
						<div class="add-connector-field">
							<label for="connector-label"><?php esc_html_e( 'Display name', 'woocommerce-es' ); ?></label>
							<input type="text" id="connector-label" name="connect_ecommerce[new_connector][label]" class="regular-text" placeholder="<?php esc_attr_e( 'e.g. Odoo Production', 'woocommerce-es' ); ?>"/>
						</div>
						<button type="submit" name="submit_connectors" class="button button-secondary conecom-add-connector"><?php esc_html_e( '+ Add connector', 'woocommerce-es' ); ?></button>
					</div>
				</div>
				<?php endif; ?>
			<?php endif; ?>
		</div>
		<?php
	}

	/**
	 * Returns a translated workflow label.
	 *
	 * @param string $workflow Workflow key.
	 * @return string
	 */
	private function get_workflow_label( $workflow ) {
		switch ( $workflow ) {
			case 'orders':
				return __( 'Orders', 'woocommerce-es' );
			case 'products':
				return __( 'Products', 'woocommerce-es' );
			default:
				return ucfirst( $workflow );
		}
	}

	/**
	 * Sanitize connector metadata and handle add/remove operations.
	 *
	 * @param array $input  Raw input.
	 * @param array $stored Stored settings.
	 * @return array
	 */
	private function sanitize_connector_manager_inputs( array $input, array $stored ) {
		$meta = $stored['connectors_meta'] ?? array();

		if ( ! empty( $input['remove_connectors'] ) && is_array( $input['remove_connectors'] ) ) {
			foreach ( $input['remove_connectors'] as $remove_id ) {
				$remove_id = sanitize_text_field( wp_unslash( $remove_id ) );
				if ( empty( $remove_id ) ) {
					continue;
				}
				unset( $meta[ $remove_id ], $stored[ $remove_id ] );
				if ( isset( $stored['connector'] ) && $stored['connector'] === $remove_id ) {
					$stored['connector'] = '';
				}
			}
		}

		if ( isset( $input['connectors_meta'] ) && is_array( $input['connectors_meta'] ) ) {
			foreach ( $input['connectors_meta'] as $connector_id => $meta_input ) {
				$connector_id = sanitize_text_field( wp_unslash( $connector_id ) );
				if ( empty( $connector_id ) || ! isset( $meta[ $connector_id ] ) ) {
					continue;
				}

				$meta[ $connector_id ]['label']  = sanitize_text_field( $meta_input['label'] ?? $meta[ $connector_id ]['label'] );
				$meta[ $connector_id ]['status'] = isset( $meta_input['status'] ) && 'inactive' === $meta_input['status'] ? 'inactive' : 'active';

				$conn_type        = $meta[ $connector_id ]['type'] ?? $connector_id;
				$disabled_modules = $this->connector_definitions[ $conn_type ]['disable_modules'] ?? array();

				foreach ( HELPER::get_workflows() as $workflow ) {
					$workflow_module    = 'products' === $workflow ? 'product' : 'order';
					$workflow_supported = ! in_array( $workflow_module, $disabled_modules, true );
					$value              = $workflow_supported && isset( $meta_input['workflows'][ $workflow ] ) && 'yes' === $meta_input['workflows'][ $workflow ] ? 'yes' : 'no';
					$meta[ $connector_id ]['workflows'][ $workflow ] = $value;
				}
			}
		}

		if ( ! empty( $input['new_connector'] ) && is_array( $input['new_connector'] ) ) {
			$type      = sanitize_key( $input['new_connector']['type'] ?? '' );
			$label     = sanitize_text_field( $input['new_connector']['label'] ?? '' );
			$custom_id = sanitize_key( $input['new_connector']['id'] ?? '' );

			if ( $type && isset( $this->connector_definitions[ $type ] ) ) {
				$new_id = ! empty( $custom_id ) ? $custom_id : $type;
				if ( isset( $meta[ $new_id ] ) ) {
					$new_id = sanitize_key( $type . '-' . uniqid() );
				}

				$meta[ $new_id ] = array(
					'type'      => $type,
					'label'     => ! empty( $label ) ? $label : ( $this->connector_definitions[ $type ]['name'] ?? ucfirst( $type ) ),
					'status'    => 'active',
					'workflows' => array(),
				);

				$new_disabled_modules = $this->connector_definitions[ $type ]['disable_modules'] ?? array();
				foreach ( HELPER::get_workflows() as $workflow ) {
					$workflow_module                           = 'products' === $workflow ? 'product' : 'order';
					$meta[ $new_id ]['workflows'][ $workflow ] = in_array( $workflow_module, $new_disabled_modules, true ) ? 'no' : 'yes';
				}

				$stored[ $new_id ]   = isset( $stored[ $new_id ] ) ? $stored[ $new_id ] : array();
				$stored['connector'] = $new_id;
			}
		}

		$stored['connectors_meta'] = $meta;

		if ( ! empty( $stored['connector'] ) && ! isset( $meta[ $stored['connector'] ] ) ) {
			$stored['connector'] = '';
		}
		if ( empty( $stored['connector'] ) && ! empty( $meta ) ) {
			$stored['connector'] = array_key_first( $meta );
		}

		return $stored;
	}

	/**
	 * Sanitize connector-specific settings.
	 *
	 * @param array  $input        Connector input.
	 * @param array  $existing     Existing values.
	 * @param string $connector_id Connector instance id (key in connectors_meta), used to
	 *                             resolve its slug for connector-declared custom fields.
	 * @return array
	 */
	private function sanitize_connector_settings_values( array $input, array $existing, $connector_id = '' ) {
		$defaults = $this->get_connector_default_settings();

		foreach ( $this->get_custom_field_defaults_for_connector( $connector_id ) as $key => $default_value ) {
			if ( ! array_key_exists( $key, $defaults ) ) {
				$defaults[ $key ] = $default_value;
			}
		}

		$sanitized = $existing;

		foreach ( $defaults as $key => $default_value ) {
			if ( isset( $input[ $key ] ) ) {
				$sanitized[ $key ] = sanitize_text_field( $input[ $key ] );
			} elseif ( ! isset( $sanitized[ $key ] ) ) {
				$sanitized[ $key ] = $default_value;
			}
		}

		return $sanitized;
	}

	/**
	 * Resolves { key => default } for the custom fields a connector declared via the
	 * `connect_ecommerce_connector_custom_settings_fields` filter, so they're included in
	 * the sanitize whitelist even though this core file doesn't know about them upfront.
	 *
	 * @param string $connector_id Connector instance id (key in connectors_meta).
	 * @return array
	 */
	private function get_custom_field_defaults_for_connector( $connector_id ) {
		if ( empty( $connector_id ) ) {
			return array();
		}

		$stored = get_option( 'connect_ecommerce' );
		$type   = is_array( $stored ) ? ( $stored['connectors_meta'][ $connector_id ]['type'] ?? $connector_id ) : $connector_id;
		$slug   = $this->connector_definitions[ $type ]['slug'] ?? '';
		$fields = apply_filters( 'connect_ecommerce_connector_custom_settings_fields', array(), $slug, $this->connector_definitions[ $type ]['settings_fields'] ?? array() );

		$defaults = array();
		foreach ( (array) $fields as $field ) {
			if ( ! empty( $field['key'] ) ) {
				$defaults[ $field['key'] ] = isset( $field['default'] ) ? $field['default'] : 'no';
			}
		}

		return $defaults;
	}

	/**
	 * Default settings for a connector block.
	 *
	 * @return array
	 */
	private function get_connector_default_settings() {
		return array(
			'api'                  => '',
			'idcentre'             => '',
			'url'                  => '',
			'username'             => '',
			'password'             => '',
			'company'              => '',
			'company_id'           => '',
			'domain'               => '',
			'dbname'               => '',
			'stock'                => 'no',
			'stock_visibility'     => 'hide',
			'prodst'               => 'draft',
			'virtual'              => 'no',
			'backorders'           => 'no',
			'catsep'               => '',
			'catattr'              => '',
			'catattr_brand'        => '',
			'filter'               => '',
			'pricesale_discount'   => '',
			'filter_sku'           => '',
			'manufacturer_code'    => '',
			'customer_code'        => '',
			'tax_option'           => 'no',
			'rates'                => 'default',
			'catnp'                => 'yes',
			'catmode'              => 'replace',
			'doctype'              => 'invoice',
			'cleanchars'           => '',
			'approve_document'     => 'no',
			'attach_pdf'           => 'yes',
			'invoice_phase'        => '',
			'series'               => '',
			'freeorder'            => 'no',
			'ecstatus'             => 'all',
			'order_tags'           => '',
			'order_sync_from_date' => '',
			'item_meta_desc'       => 'no',
			'item_meta_exclude'    => 'Pdf, Price',
			'shipping_zero_tax'    => 'no',
			'design_id'            => '',
			'sync'                 => 'no',
			'sync_num'             => 5,
			'sync_email'           => 'yes',
			'prod_weight_eq'       => '',
			'debug_log'            => 'no',
		);
	}

	/**
	 * Vat show setting
	 *
	 * @return void
	 */
	public function vat_show_callback() {
		$vat_show = isset( $this->settings_public['vat_show'] ) ? $this->settings_public['vat_show'] : 'yes';
		?>
		<select name="connect_ecommerce_public[vat_show]" id="vat_show">
			<option value="no" <?php selected( $vat_show, 'no' ); ?>><?php esc_html_e( 'No', 'woocommerce-es' ); ?></option>		<option value="yes" <?php selected( $vat_show, 'yes' ); ?>><?php esc_html_e( 'Yes', 'woocommerce-es' ); ?></option>
		</select>
		<?php
	}

	/**
	 * Vat show mandatory setting
	 *
	 * @return void
	 */
	public function vat_mandatory_callback() {
		$vat_mandatory = isset( $this->settings_public['vat_mandatory'] ) ? $this->settings_public['vat_mandatory'] : 'no';
		?>
		<select name="connect_ecommerce_public[vat_mandatory]" id="vat_mandatory">
			<option value="no" <?php selected( $vat_mandatory, 'no' ); ?>><?php esc_html_e( 'No', 'woocommerce-es' ); ?></option>		<option value="yes" <?php selected( $vat_mandatory, 'yes' ); ?>><?php esc_html_e( 'Yes', 'woocommerce-es' ); ?></option>
		</select>
		<?php
	}

	/**
	 * VAT priority setting: which address VAT is used first.
	 *
	 * @return void
	 */
	public function vat_priority_callback() {
		$vat_priority = isset( $this->settings_public['vat_priority'] ) && 'shipping' === $this->settings_public['vat_priority'] ? 'shipping' : 'billing';
		?>
		<select name="connect_ecommerce_public[vat_priority]" id="vat_priority">
			<option value="billing" <?php selected( $vat_priority, 'billing' ); ?>><?php esc_html_e( 'Billing (default)', 'woocommerce-es' ); ?></option>
			<option value="shipping" <?php selected( $vat_priority, 'shipping' ); ?>><?php esc_html_e( 'Shipping (billing as fallback)', 'woocommerce-es' ); ?></option>
		</select>
		<p class="description"><?php esc_html_e( 'Which VAT number is used first when the checkout has a VAT field in both billing and shipping. Billing is always the fallback.', 'woocommerce-es' ); ?></p>
		<?php
	}

	/**
	 * Vat show company field
	 *
	 * @return void
	 */
	public function company_field_callback() {
		$company_field = isset( $this->settings_public['company_field'] ) ? $this->settings_public['company_field'] : 'no';
		?>
		<select name="connect_ecommerce_public[company_field]" id="company_field">
			<option value="no" <?php selected( $company_field, 'no' ); ?>><?php esc_html_e( 'No', 'woocommerce-es' ); ?></option>		<option value="yes" <?php selected( $company_field, 'yes' ); ?>><?php esc_html_e( 'Yes', 'woocommerce-es' ); ?></option>
		</select>
		<?php
	}

	/**
	 * Vat show term conditions
	 *
	 * @return void
	 */
	public function terms_registration_callback() {
		$terms_registration = isset( $this->settings_public['terms_registration'] ) ? $this->settings_public['terms_registration'] : 'no';
		?>
		<select name="connect_ecommerce_public[terms_registration]" id="terms_registration">
			<option value="no" <?php selected( $terms_registration, 'no' ); ?>><?php esc_html_e( 'No', 'woocommerce-es' ); ?></option>		<option value="yes" <?php selected( $terms_registration, 'yes' ); ?>><?php esc_html_e( 'Yes', 'woocommerce-es' ); ?></option>
		</select>
		<?php
	}

	/**
	 * Vat show free shipping
	 *
	 * @return void
	 */
	public function remove_free_others_callback() {
		$remove_free = isset( $this->settings_public['remove_free'] ) ? $this->settings_public['remove_free'] : 'yes';
		?>
		<select name="connect_ecommerce_public[remove_free]" id="remove_free">
			<option value="no" <?php selected( $remove_free, 'no' ); ?>><?php esc_html_e( 'No', 'woocommerce-es' ); ?></option>		<option value="yes" <?php selected( $remove_free, 'yes' ); ?>><?php esc_html_e( 'Yes', 'woocommerce-es' ); ?></option>
		</select>
		<?php
	}

	/**
	 * VAT VIES validation enabled callback
	 *
	 * @return void
	 */
	public function vat_vies_enabled_callback() {
		$vat_vies_enabled = isset( $this->settings_public['vat_vies_enabled'] ) ? $this->settings_public['vat_vies_enabled'] : 'yes';
		?>
		<select name="connect_ecommerce_public[vat_vies_enabled]" id="vat_vies_enabled">
			<option value="no" <?php selected( $vat_vies_enabled, 'no' ); ?>><?php esc_html_e( 'No', 'woocommerce-es' ); ?></option>
			<option value="yes" <?php selected( $vat_vies_enabled, 'yes' ); ?>><?php esc_html_e( 'Yes', 'woocommerce-es' ); ?></option>
		</select>
		<p class="description">
			<?php esc_html_e( 'Enable VAT number validation through the VIES (VAT Information Exchange System) service. Requires dragonbe/vies library.', 'woocommerce-es' ); ?>
		</p>
		<?php
	}

	/**
	 * VAT VIES validation mandatory callback
	 *
	 * @return void
	 */
	public function vat_vies_mandatory_callback() {
		$vat_vies_mandatory = isset( $this->settings_public['vat_vies_mandatory'] ) ? $this->settings_public['vat_vies_mandatory'] : 'no';
		?>
		<select name="connect_ecommerce_public[vat_vies_mandatory]" id="vat_vies_mandatory">
			<option value="no" <?php selected( $vat_vies_mandatory, 'no' ); ?>><?php esc_html_e( 'No', 'woocommerce-es' ); ?></option>
			<option value="yes" <?php selected( $vat_vies_mandatory, 'yes' ); ?>><?php esc_html_e( 'Yes', 'woocommerce-es' ); ?></option>
		</select>
		<p class="description">
			<?php esc_html_e( 'If enabled, customers will not be able to complete their order if the VAT number is invalid. If disabled, invalid VAT numbers will be accepted with a warning.', 'woocommerce-es' ); ?>
		</p>
		<?php
	}

	/**
	 * VATSense API Key callback
	 *
	 * @return void
	 */
	public function vatsense_api_key_callback() {
		$vatsense_api_key = isset( $this->settings_public['vatsense_api_key'] ) ? $this->settings_public['vatsense_api_key'] : '';
		?>
		<input 
			type="text" 
			name="connect_ecommerce_public[vatsense_api_key]" 
			id="vatsense_api_key" 
			value="<?php echo esc_attr( $vatsense_api_key ); ?>" 
			size="40"
			placeholder="<?php esc_attr_e( 'Enter your VATSense API key', 'woocommerce-es' ); ?>"
		/>
		<p class="description">
			<?php
			echo wp_kses_post(
				sprintf(
					// translators: 1: VATSense link.
					__( 'VATSense is a commercial VAT validation service with higher reliability than VIES. Used as fallback if VIES fails. Also supports Norway and Switzerland. <a href="%s" target="_blank">Sign up for VATSense</a> (free tier available).', 'woocommerce-es' ),
					'https://vatsense.com/signup?referral=CLOSEMARKETING'
				)
			);
			?>
		</p>
		<?php
	}
}
