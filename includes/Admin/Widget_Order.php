<?php
/**
 * Orders Widget
 *
 * @package    WordPress
 * @author     David Perez <david@close.technology>
 * @copyright  2023 Closemarketing
 * @version    1.0
 */

namespace CLOSE\ConnectEcommerce\Admin;

use CLOSE\ConnectEcommerce\Helpers\ORDER;

defined( 'ABSPATH' ) || exit;

use CLOSE\ConnectEcommerce\Helpers\HELPER;

/**
 * Widget in Orders
 *
 * Description.
 *
 * @since 1.0.0
 */
class Widget_Order {
	/**
	 * Options of plugin.
	 *
	 * @var array
	 */
	private $options;

	/**
	 * Settings saved by the user (credentials, debug_log, etc.).
	 *
	 * @var array
	 */
	private $settings;

	/**
	 * API Object
	 *
	 * @var object
	 */
	private $connapi_erp;

	/**
	 * Active connector id (default selection).
	 *
	 * @var string
	 */
	private $connector_id;

	/**
	 * All configured connectors (id => connector data).
	 *
	 * @var array
	 */
	private $connectors;

	/**
	 * Construct of Class
	 *
	 * @param array $connector       Active connector.
	 * @param array $connectors_data Connectors payload from HELPER::get_connectors() (optional).
	 */
	public function __construct( $connector, $connectors_data = array() ) {
		if ( empty( $connector ) || empty( $connector['connector'] ) || empty( $connector['options'] ) || empty( $connector['connapi_erp'] ) ) {
			return;
		}
		$this->options      = $connector['options'];
		$this->settings     = $connector['settings'] ?? array();
		$this->connapi_erp  = $connector['connapi_erp'];
		$this->connector_id = $connectors_data['active'] ?? '';
		$this->connectors   = $connectors_data['items'] ?? array();
		// Register Meta box for post type product.
		add_action( 'add_meta_boxes', array( $this, 'metabox_orders' ) );
	}

	/**
	 * Connectors with the orders workflow enabled, one widget block per connector.
	 *
	 * @return array Id => label.
	 */
	private function get_syncable_connectors() {
		$syncable = array();
		foreach ( $this->connectors as $conn_id => $conn_data ) {
			$conn_meta = $conn_data['meta'] ?? array();
			if ( ! HELPER::is_workflow_enabled_for_connector( $conn_meta, 'orders' ) ) {
				continue;
			}
			$syncable[ $conn_id ] = $conn_meta['label'] ?? $conn_id;
		}
		return $syncable;
	}
	/**
	 * Adds metabox
	 *
	 * @return void
	 */
	public function metabox_orders() {
		$screen = get_current_screen()->id === 'woocommerce_page_wc-orders' ? wc_get_page_screen_id( 'shop-order' ) : 'shop_order';

		add_meta_box(
			'cw-order-checker',
			__( 'Connect', 'woocommerce-es' ),
			array( $this, 'metabox_show_order' ),
			$screen,
			'side',
			'core'
		);

		// Register log payload metaboxes only when an individual connector saved one.
		add_action( 'add_meta_boxes_' . $screen, array( $this, 'maybe_add_log_payload_metabox' ) );
	}

	/**
	 * Metabox inputs for post type.
	 *
	 * @param object $post Post object.
	 * @return void
	 */
	public function metabox_show_order( $post ) {
		$order_id = $post->ID;
		$order    = wc_get_order( $post->ID );
		$syncable = $this->get_syncable_connectors();

		if ( empty( $syncable ) ) {
			$fallback_id = ! empty( $this->connector_id ) ? $this->connector_id : $this->options['slug'];
			$syncable    = array( $fallback_id => $this->options['name'] );
		}

		$this->show_vat_validation_status( $order );

		// One widget block per connector with the "orders" workflow enabled, instead of a
		// single block behind a connector picker, so each connector's own order number and
		// send/update state are visible and actionable at the same time.
		$is_first = true;
		foreach ( $syncable as $conn_id => $conn_label ) {
			if ( ! $is_first ) {
				echo '<hr style="margin:10px 0;border:none;border-top:1px solid #dcdcde;" />';
			}
			$is_first = false;
			$this->show_connector_order_block( $order, $order_id, $conn_id, $conn_label );
		}
	}

	/**
	 * Renders the VAT validation status saved at checkout.
	 *
	 * @param \WC_Order $order Order object.
	 * @return void
	 */
	private function show_vat_validation_status( $order ) {
		$validated = $order->get_meta( '_vat_number_validated', true );
		if ( '' === $validated ) {
			return;
		}

		$result  = $order->get_meta( '_vat_validation_result', true );
		$result  = is_array( $result ) ? $result : array();
		$is_ok   = 'yes' === $validated;
		$is_warn = 'unverified' === $validated;
		$date    = $order->get_meta( '_vat_validation_date', true );
		$service = isset( $result['service_used'] ) ? strtoupper( $result['service_used'] ) : '';

		// Heroicons mini (solid 20px): check-circle and x-circle.
		$icon_ok  = '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 20 20" fill="currentColor" width="20" height="20" aria-hidden="true"><path fill-rule="evenodd" d="M10 18a8 8 0 1 0 0-16 8 8 0 0 0 0 16Zm3.857-9.809a.75.75 0 0 0-1.214-.882l-3.483 4.79-1.88-1.88a.75.75 0 1 0-1.06 1.061l2.5 2.5a.75.75 0 0 0 1.137-.089l4-5.5Z" clip-rule="evenodd"/></svg>';
		$icon_bad = '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 20 20" fill="currentColor" width="20" height="20" aria-hidden="true"><path fill-rule="evenodd" d="M10 18a8 8 0 1 0 0-16 8 8 0 0 0 0 16ZM8.28 7.22a.75.75 0 0 0-1.06 1.06L8.94 10l-1.72 1.72a.75.75 0 1 0 1.06 1.06L10 11.06l1.72 1.72a.75.75 0 1 0 1.06-1.06L11.06 10l1.72-1.72a.75.75 0 0 0-1.06-1.06L10 8.94 8.28 7.22Z" clip-rule="evenodd"/></svg>';

		$icon_warn = '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 20 20" fill="currentColor" width="20" height="20" aria-hidden="true"><path fill-rule="evenodd" d="M8.485 2.495c.673-1.167 2.357-1.167 3.03 0l6.28 10.875c.673 1.167-.17 2.625-1.516 2.625H3.72c-1.347 0-2.189-1.458-1.515-2.625L8.485 2.495ZM10 5a.75.75 0 0 1 .75.75v3.5a.75.75 0 0 1-1.5 0v-3.5A.75.75 0 0 1 10 5Zm0 9a1 1 0 1 0 0-2 1 1 0 0 0 0 2Z" clip-rule="evenodd"/></svg>';

		if ( $is_warn ) {
			$color = '#996800';
			$label = __( 'Not verified', 'woocommerce-es' );
			$icon  = $icon_warn;
		} elseif ( $is_ok ) {
			$color = '#00a32a';
			$label = __( 'Valid', 'woocommerce-es' );
			$icon  = $icon_ok;
		} else {
			$color = '#d63638';
			$label = __( 'Not valid', 'woocommerce-es' );
			$icon  = $icon_bad;
		}
		$meta  = array_filter( array( $service, $date ) );

		echo '<div style="margin-bottom:10px;">';
		echo '<div style="display:flex;align-items:center;flex-wrap:wrap;gap:6px;">';
		echo '<strong>' . esc_html__( 'VAT validation', 'woocommerce-es' ) . '</strong>';
		echo '<span style="display:inline-flex;align-items:center;gap:4px;color:' . esc_attr( $color ) . ';font-weight:600;">';
		echo wp_kses(
			$icon,
			array(
				'svg'  => array(
					'xmlns'       => true,
					'viewbox'     => true,
					'fill'        => true,
					'width'       => true,
					'height'      => true,
					'aria-hidden' => true,
				),
				'path' => array(
					'fill-rule' => true,
					'd'         => true,
					'clip-rule' => true,
				),
			)
		);
		echo esc_html( $label ) . '</span>';
		if ( ! empty( $meta ) ) {
			echo '<span style="color:#646970;font-size:12px;">' . esc_html( implode( ' · ', $meta ) ) . '</span>';
		}
		echo '</div>';
		if ( ! $is_ok && ! empty( $result['message'] ) ) {
			echo '<div style="color:#646970;font-size:12px;"><em>' . esc_html( $result['message'] ) . '</em></div>';
		}
		echo '</div><hr style="margin:10px 0;border:none;border-top:1px solid #dcdcde;" />';
	}

	/**
	 * Renders one connector's order sync row: web/ERP order numbers and send/update button.
	 *
	 * @param \WC_Order $order      Order object.
	 * @param int       $order_id   Order id.
	 * @param string    $conn_id    Connector id.
	 * @param string    $conn_label Connector label.
	 * @return void
	 */
	private function show_connector_order_block( $order, $order_id, $conn_id, $conn_label ) {
		$conn_data   = $this->connectors[ $conn_id ] ?? array();
		$options     = $conn_data['options'] ?? $this->options;
		$connapi_erp = $conn_data['connapi_erp'] ?? $this->connapi_erp;
		$meta_prefix = $conn_data['order_meta_prefix'] ?? $options['slug'];
		$select_id   = 'connwoo-widget-connector-order-' . $order_id . '-' . $conn_id;

		echo '<table>';
		echo '<tr><td colspan="2"><strong>' . esc_html( $conn_label ) . '</strong></td></tr>';
		echo '<tr><td><strong>' . esc_html__( 'Order', 'woocommerce-es' ) . '</strong></td>';

		$order_key  = '_' . $meta_prefix . '_invoice_id';
		$invoice_id = $order->get_meta( $order_key, true );
		echo '<td>Web: #' . esc_html( $order_id ) . '<br/>';
		echo 'ERP: ';

		$edit_url = ! empty( $connapi_erp ) ? $connapi_erp->get_url_link_api( $order ) : '';
		if ( $edit_url ) {
			echo '<a href="' . esc_url( $edit_url ) . '" target="_blank">';
		}
		echo esc_html( $invoice_id );
		if ( $edit_url ) {
			echo '</a>';
		}

		$label = $invoice_id ? __( 'Update to ERP', 'woocommerce-es' ) : __( 'Send to ERP', 'woocommerce-es' );

		// A hidden select carrying the connector id keeps syncOrderERP()'s existing
		// (order_id, element_id, type, connector_select_id) JS signature unchanged.
		echo '<select id="' . esc_attr( $select_id ) . '" style="display:none;">';
		echo '<option value="' . esc_attr( $conn_id ) . '" selected>' . esc_html( $conn_label ) . '</option>';
		echo '</select>';

		echo '<br/><br/><div name="sync-erp-orders" id="sync-erp-orders-' . esc_html( $order_id ) . '-' . esc_attr( $conn_id ) . '" ';
		echo 'class="button button-primary" onclick="syncOrderERP(' . esc_html( $order_id );
		echo ',this.id,\'erp-post\',\'' . esc_js( $select_id ) . '\')">' . esc_html( $label ) . '</div>';
		echo '</td></tr>';

		if ( ! empty( $connapi_erp ) ) {
			$this->show_document_download_row( $order, $options, $connapi_erp, $meta_prefix );
		}

		// Show refunds if exist and the connector supports sending them to the ERP.
		$refunds = $order->get_refunds();
		if ( ! empty( $refunds ) && HELPER::connector_supports( $connapi_erp, 'create_refund' ) ) {
			echo '<tr><td colspan="2"><hr/></td></tr>';
			echo '<tr><td colspan="2"><strong>' . esc_html__( 'Refunds', 'woocommerce-es' ) . '</strong></td></tr>';

			// Check if order has VAT number.
			$contact_vat = ORDER::get_billing_vat( $order );
			$has_vat     = ! empty( $contact_vat );

			if ( ! $has_vat ) {
				echo '<tr><td colspan="2" style="background:#fff3cd;padding:10px;border-left:4px solid #ffc107;">';
				echo '<strong>⚠️ ' . esc_html__( 'Warning', 'woocommerce-es' ) . ':</strong> ';
				echo esc_html__( 'Contact does not have a VAT number. Cannot send refund to ERP.', 'woocommerce-es' );
				echo '</td></tr>';
			}

			foreach ( $refunds as $refund ) {
				$refund_id     = $refund->get_id();
				$refund_key    = '_' . $meta_prefix . '_refund_doc_id';
				$refund_doc_id = $refund->get_meta( $refund_key, true );

				echo '<tr><td>';
				echo esc_html__( 'Refund', 'woocommerce-es' ) . ' #' . esc_html( $refund_id );
				echo '</td><td>';
				echo esc_html__( 'Amount', 'woocommerce-es' ) . ': ' . wp_kses_post( wc_price( $refund->get_amount() ) ) . '<br/>';

				if ( $refund_doc_id ) {
					echo 'ERP: ';
					$refund_edit_url = ! empty( $connapi_erp ) ? $connapi_erp->get_url_link_api( $refund ) : '';
					if ( $refund_edit_url ) {
						echo '<a href="' . esc_url( $refund_edit_url ) . '" target="_blank">';
					}
					echo esc_html( $refund_doc_id );
					if ( $refund_edit_url ) {
						echo '</a>';
					}
					echo '<br/>';
				}

				$refund_label = $refund_doc_id ? __( 'Resend Refund', 'woocommerce-es' ) : __( 'Send Refund', 'woocommerce-es' );

				echo '<div name="connect-ecommerce-sync-refund" id="sync-erp-refund-' . esc_html( $refund_id ) . '" ';
				echo 'class="button button-secondary' . ( ! $has_vat ? ' disabled' : '' ) . '" style="margin-top:5px;"';
				if ( $has_vat ) {
					echo ' onclick="syncOrderERP(' . esc_html( $refund_id ) . ',this.id,\'erp-refund\',\'' . esc_js( $select_id ) . '\')"';
				}
				echo '>' . esc_html( $refund_label ) . '</div>';
				echo '</td></tr>';
			}
		}

		echo '</table>';
	}

	/**
	 * Shows the document download link row, when a PDF document is available for the order.
	 *
	 * @param \WC_Order $order       Order object.
	 * @param array     $options     Connector options (falls back to the active connector's).
	 * @param object    $connapi_erp Connector API object (falls back to the active connector's).
	 * @param string    $meta_prefix Connector-specific metadata prefix.
	 * @return void
	 */
	private function show_document_download_row( $order, $options = null, $connapi_erp = null, $meta_prefix = '' ) {
		$options     = $options ?? $this->options;
		$connapi_erp = $connapi_erp ?? $this->connapi_erp;
		$meta_prefix = ! empty( $meta_prefix ) ? $meta_prefix : $options['slug'];
		$api_doc_id  = $order->get_meta( '_' . $meta_prefix . '_doc_id' );

		if ( empty( $api_doc_id ) || ! HELPER::connector_supports( $connapi_erp, 'get_order_pdf' ) ) {
			return;
		}

		$nonce        = wp_create_nonce( 'cwc-document-nonce' );
		$download_url = admin_url( 'admin-ajax.php?action=cwc_document_download&order_id=' . $order->get_id() . '&nonce=' . $nonce );

		echo '<tr><td><strong>' . esc_html__( 'Document', 'woocommerce-es' ) . '</strong></td>';
		echo '<td><a href="' . esc_url( $download_url ) . '" class="button button-primary" target="_blank">';
		echo esc_html__( 'Download', 'woocommerce-es' ) . '</a></td></tr>';
	}

	/**
	 * Conditionally registers the log payload metabox when the meta is not empty.
	 *
	 * @param \WP_Post $post Post object.
	 * @return void
	 */
	public function maybe_add_log_payload_metabox( $post ) {
		$order = wc_get_order( $post->ID );
		if ( empty( $order ) ) {
			return;
		}

		$screen = get_current_screen()->id === 'woocommerce_page_wc-orders' ? wc_get_page_screen_id( 'shop-order' ) : 'shop_order';

		foreach ( $this->get_log_payload_connectors( $order ) as $connector_id => $payload_data ) {
			add_meta_box(
				'cw-order-log-payload-' . sanitize_html_class( $connector_id ),
				sprintf(
					/* translators: %s: connector label. */
					__( 'Connect Log Payload — %s', 'woocommerce-es' ),
					$payload_data['label']
				),
				array( $this, 'metabox_show_log_payload' ),
				$screen,
				'normal',
				'low',
				$payload_data
			);
		}
	}

	/**
	 * Gets every connector payload stored on an order.
	 *
	 * Error payloads are saved even when debug mode is disabled, so the order
	 * screen must not depend on the currently selected connector or its current
	 * debug setting to make that diagnostic data available.
	 *
	 * @param \WC_Order $order Order instance.
	 * @return array<string, array{label: string, payload: string}>
	 */
	private function get_log_payload_connectors( $order ) {
		$payloads = array();
		foreach ( $this->connectors as $connector_id => $connector_data ) {
			$options     = $connector_data['options'] ?? array();
			$meta_prefix = $connector_data['order_meta_prefix'] ?? $options['slug'] ?? '';
			$log_payload = $meta_prefix ? $order->get_meta( '_' . $meta_prefix . '_log_payload', true ) : '';
			if ( empty( $log_payload ) ) {
				continue;
			}

			$payloads[ $connector_id ] = array(
				'label'   => $connector_data['meta']['label'] ?? $options['name'] ?? $connector_id,
				'payload' => $log_payload,
			);
		}

		if ( ! empty( $payloads ) ) {
			return $payloads;
		}

		$slug        = $this->options['slug'] ?? '';
		$log_payload = ! empty( $slug ) ? $order->get_meta( '_' . $slug . '_log_payload', true ) : '';
		if ( ! empty( $log_payload ) ) {
			$connector_id              = ! empty( $this->connector_id ) ? $this->connector_id : $slug;
			$payloads[ $connector_id ] = array(
				'label'   => $this->options['name'] ?? $slug,
				'payload' => $log_payload,
			);
		}

		return $payloads;
	}

	/**
	 * Metabox showing the log payload JSON for the order.
	 *
	 * @param object $post    Post object.
	 * @param array  $metabox Metabox configuration and payload data.
	 * @return void
	 */
	public function metabox_show_log_payload( $post, $metabox = array() ) {
		$log_payload = $metabox['args']['payload'] ?? '';

		if ( empty( $log_payload ) ) {
			return;
		}

		$decoded = json_decode( $log_payload, true );
		$json    = null !== $decoded ? wp_json_encode( $decoded, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE ) : $log_payload;

		echo '<pre style="overflow:auto;max-height:300px;font-size:11px;background:#f6f7f7;padding:8px;border:1px solid #ddd;border-radius:3px;white-space:pre-wrap;word-break:break-all;">';
		echo esc_html( $json );
		echo '</pre>';
	}
}
