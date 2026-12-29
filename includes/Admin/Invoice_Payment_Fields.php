<?php
/**
 * Invoice payment fields in products, product categories and orders.
 *
 * @package    WordPress
 * @author     Closetechnology
 */

namespace CLOSE\ConnectEcommerce\Admin;

use CLOSE\ConnectEcommerce\Helpers\HELPER;
use CLOSE\ConnectEcommerce\Helpers\INVOICE_PAYMENT;

defined( 'ABSPATH' ) || exit;

/**
 * Class Invoice_Payment_Fields.
 */
class Invoice_Payment_Fields {
	/**
	 * Configured connectors (id => connector data).
	 *
	 * @var array
	 */
	private $connectors;

	/**
	 * Construct of class.
	 *
	 * Product and category fields only show when the module is enabled. Existing invoice
	 * orders keep their terms editable in any case.
	 *
	 * @param array $connectors_data Connectors payload from HELPER::get_connectors().
	 */
	public function __construct( $connectors_data = array() ) {
		$this->connectors = $connectors_data['items'] ?? array();

		add_action( 'woocommerce_admin_order_data_after_order_details', array( $this, 'render_order_fields' ) );
		// After WooCommerce saves the order data (40), which may change its date or payment method.
		add_action( 'woocommerce_process_shop_order_meta', array( $this, 'save_order_fields' ), 50 );

		if ( ! INVOICE_PAYMENT::is_enabled() ) {
			return;
		}
		add_action( 'woocommerce_product_options_advanced', array( $this, 'render_product_fields' ), 99 );
		add_action( 'woocommerce_admin_process_product_object', array( $this, 'save_product_fields' ) );
		add_action( 'product_cat_add_form_fields', array( $this, 'render_new_category_fields' ), 20 );
		add_action( 'product_cat_edit_form_fields', array( $this, 'render_category_fields' ), 20 );
		add_action( 'created_product_cat', array( $this, 'save_category_fields' ) );
		add_action( 'edited_product_cat', array( $this, 'save_category_fields' ) );
	}

	/**
	 * Mode options.
	 *
	 * @param string $inherit Label of the inherit option.
	 * @return array
	 */
	private function get_mode_options( $inherit ) {
		return array(
			'inherit' => $inherit,
			'allow'   => __( 'Allow', 'woocommerce-es' ),
			'deny'    => __( 'Do not allow', 'woocommerce-es' ),
		);
	}

	/**
	 * Submitted mode and days, ready to save. Empty values mean "delete".
	 *
	 * @return array|null Meta key => value, or null when the fields were not in the form.
	 */
	private function get_submitted_values() {
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- Checked by the callers.
		if ( ! isset( $_POST[ INVOICE_PAYMENT::META_MODE ], $_POST[ INVOICE_PAYMENT::META_DAYS ] ) ) {
			return null;
		}
		$mode = INVOICE_PAYMENT::normalize_mode( sanitize_key( wp_unslash( $_POST[ INVOICE_PAYMENT::META_MODE ] ) ) );
		$days = INVOICE_PAYMENT::normalize_days( sanitize_text_field( wp_unslash( $_POST[ INVOICE_PAYMENT::META_DAYS ] ) ) );
		// phpcs:enable WordPress.Security.NonceVerification.Missing

		return array(
			INVOICE_PAYMENT::META_MODE => 'inherit' === $mode ? '' : $mode,
			INVOICE_PAYMENT::META_DAYS => $days ? $days : '',
		);
	}

	/**
	 * Renders the product fields, in the Advanced tab.
	 *
	 * @return void
	 */
	public function render_product_fields() {
		$product_id = (int) get_the_ID();
		$days       = INVOICE_PAYMENT::normalize_days( get_post_meta( $product_id, INVOICE_PAYMENT::META_DAYS, true ) );
		$rule       = INVOICE_PAYMENT::get_product_rule( $product_id );

		echo '<div class="options_group hide_if_external hide_if_grouped conecom-invoice-product">';
		echo '<h4>' . esc_html__( 'Invoice payment', 'woocommerce-es' ) . '</h4>';
		woocommerce_wp_select(
			array(
				'id'      => INVOICE_PAYMENT::META_MODE,
				'label'   => __( 'Invoice payment', 'woocommerce-es' ),
				'value'   => INVOICE_PAYMENT::normalize_mode( get_post_meta( $product_id, INVOICE_PAYMENT::META_MODE, true ) ),
				'options' => $this->get_mode_options( __( 'Inherit (category or global)', 'woocommerce-es' ) ),
			)
		);
		woocommerce_wp_text_input(
			array(
				'id'                => INVOICE_PAYMENT::META_DAYS,
				'label'             => __( 'Payment days', 'woocommerce-es' ),
				'type'              => 'number',
				'value'             => $days ? $days : '',
				'description'       => __( 'days · empty = inherit', 'woocommerce-es' ),
				'custom_attributes' => array(
					'min'  => 1,
					'step' => 1,
				),
			)
		);

		/* translators: %d: payment days. */
		$allowed_text = __( 'Allowed, %d days', 'woocommerce-es' );
		$denied_text  = __( 'Not allowed', 'woocommerce-es' );
		$inherited    = INVOICE_PAYMENT::get_inherited_rule( $product_id );

		// The script updates the text while the fields above are edited.
		wp_enqueue_script( 'conecom-invoice-payment-product', CONECOM_PLUGIN_URL . 'includes/assets/invoice-payment-product.js', array(), CONECOM_VERSION, true );
		printf(
			'<p class="form-field"><span class="description">%1$s <strong id="conecom-invoice-effective" data-inherited-allowed="%2$s" data-inherited-days="%3$d" data-allowed-text="%4$s" data-denied-text="%5$s">%6$s</strong>. %7$s</span></p>',
			esc_html__( 'Effective for this product:', 'woocommerce-es' ),
			$inherited['allowed'] ? 'yes' : 'no',
			(int) $inherited['days'],
			esc_attr( $allowed_text ),
			esc_attr( $denied_text ),
			esc_html( $rule['allowed'] ? sprintf( $allowed_text, $rule['days'] ) : $denied_text ),
			esc_html__( 'Variations use this setting.', 'woocommerce-es' )
		);
		echo '</div>';
	}

	/**
	 * Saves the product fields. WooCommerce checks the nonce and saves the product.
	 *
	 * @param \WC_Product $product Product.
	 * @return void
	 */
	public function save_product_fields( $product ) {
		foreach ( (array) $this->get_submitted_values() as $key => $value ) {
			if ( '' === $value ) {
				$product->delete_meta_data( $key );
			} else {
				$product->update_meta_data( $key, $value );
			}
		}
	}

	/**
	 * Renders the category mode select.
	 *
	 * @param string $value Mode.
	 * @return void
	 */
	private function print_category_mode( $value ) {
		$inherit = 'yes' === INVOICE_PAYMENT::get_settings()['allow_all']
			? __( 'Inherit (global: allowed)', 'woocommerce-es' )
			: __( 'Inherit (global: not allowed)', 'woocommerce-es' );
		?>
		<select id="conecom-invoice-mode" name="<?php echo esc_attr( INVOICE_PAYMENT::META_MODE ); ?>">
			<?php foreach ( $this->get_mode_options( $inherit ) as $mode => $label ) : ?>
				<option value="<?php echo esc_attr( $mode ); ?>" <?php selected( $value, $mode ); ?>><?php echo esc_html( $label ); ?></option>
			<?php endforeach; ?>
		</select>
		<?php
	}

	/**
	 * Renders the category days input.
	 *
	 * @param int $value Days.
	 * @return void
	 */
	private function print_category_days( $value ) {
		?>
		<input type="number" min="1" step="1" id="conecom-invoice-days" name="<?php echo esc_attr( INVOICE_PAYMENT::META_DAYS ); ?>" value="<?php echo $value ? esc_attr( (string) $value ) : ''; ?>">
		<?php
		esc_html_e( 'days', 'woocommerce-es' );
		echo '<p class="description">';
		printf(
			/* translators: %d: global default payment days. */
			esc_html__( 'Empty uses the global default (%d days). If a product is in several categories, the highest days apply.', 'woocommerce-es' ),
			(int) INVOICE_PAYMENT::get_settings()['default_days']
		);
		echo '</p>';
	}

	/**
	 * Renders the fields in the new category form.
	 *
	 * @return void
	 */
	public function render_new_category_fields() {
		wp_nonce_field( 'conecom_invoice_category', 'conecom_invoice_nonce', false );
		?>
		<div class="form-field conecom-invoice-category">
			<label for="conecom-invoice-mode"><?php esc_html_e( 'Invoice payment', 'woocommerce-es' ); ?></label>
			<?php $this->print_category_mode( 'inherit' ); ?>
		</div>
		<div class="form-field conecom-invoice-category">
			<label for="conecom-invoice-days"><?php esc_html_e( 'Payment days', 'woocommerce-es' ); ?></label>
			<?php $this->print_category_days( 0 ); ?>
		</div>
		<?php
	}

	/**
	 * Renders the fields in the edit category form.
	 *
	 * @param \WP_Term $term Category.
	 * @return void
	 */
	public function render_category_fields( $term ) {
		$mode = INVOICE_PAYMENT::normalize_mode( get_term_meta( $term->term_id, INVOICE_PAYMENT::META_MODE, true ) );
		$days = INVOICE_PAYMENT::normalize_days( get_term_meta( $term->term_id, INVOICE_PAYMENT::META_DAYS, true ) );
		?>
		<tr class="form-field conecom-invoice-category">
			<th scope="row"><label for="conecom-invoice-mode"><?php esc_html_e( 'Invoice payment', 'woocommerce-es' ); ?></label></th>
			<td>
				<?php
				wp_nonce_field( 'conecom_invoice_category', 'conecom_invoice_nonce', false );
				$this->print_category_mode( $mode );
				?>
				<p class="description"><?php esc_html_e( 'Applies to every product in this category whose own setting is “Inherit”.', 'woocommerce-es' ); ?></p>
			</td>
		</tr>
		<tr class="form-field conecom-invoice-category">
			<th scope="row"><label for="conecom-invoice-days"><?php esc_html_e( 'Payment days', 'woocommerce-es' ); ?></label></th>
			<td><?php $this->print_category_days( $days ); ?></td>
		</tr>
		<?php
	}

	/**
	 * Saves the category fields.
	 *
	 * @param int $term_id Category ID.
	 * @return void
	 */
	public function save_category_fields( $term_id ) {
		$nonce = isset( $_POST['conecom_invoice_nonce'] ) ? sanitize_text_field( wp_unslash( $_POST['conecom_invoice_nonce'] ) ) : '';
		if ( ! wp_verify_nonce( $nonce, 'conecom_invoice_category' ) || ! current_user_can( 'edit_term', $term_id ) ) {
			return;
		}
		foreach ( (array) $this->get_submitted_values() as $key => $value ) {
			if ( '' === $value ) {
				delete_term_meta( $term_id, $key );
			} else {
				update_term_meta( $term_id, $key, $value );
			}
		}
	}

	/**
	 * ERP document of the order in each connector that syncs orders.
	 *
	 * @param \WC_Order $order Order.
	 * @return array Connector label => document number (empty when not created yet) and invoice date.
	 */
	private function get_erp_documents( $order ) {
		$documents = array();
		foreach ( $this->connectors as $connector_id => $connector ) {
			$meta = $connector['meta'] ?? array();
			if ( ! HELPER::is_workflow_enabled_for_connector( $meta, 'orders' ) ) {
				continue;
			}
			$prefix = '_' . ( $connector['order_meta_prefix'] ?? $connector['options']['slug'] ?? $connector_id );
			$doc_id = (string) $order->get_meta( $prefix . '_doc_id' );
			$number = (string) $order->get_meta( $prefix . '_invoice_id' );

			// The document number may be empty for a draft that already exists.
			$documents[ $meta['label'] ?? $connector_id ] = array(
				'number' => $doc_id && $number ? $number : $doc_id,
				'date'   => $doc_id ? (string) $order->get_meta( INVOICE_PAYMENT::get_invoice_date_key( substr( $prefix, 1 ) ) ) : '',
			);
		}
		return $documents;
	}

	/**
	 * Renders the payment terms of an invoice order.
	 *
	 * @param \WC_Order $order Order.
	 * @return void
	 */
	public function render_order_fields( $order ) {
		if ( ! INVOICE_PAYMENT::is_invoice_order( $order ) ) {
			return;
		}

		$days      = INVOICE_PAYMENT::get_order_days( $order );
		$due_date  = INVOICE_PAYMENT::get_order_due_date( $order );
		$highest   = INVOICE_PAYMENT::get_order_items_terms( $order );
		$documents = $this->get_erp_documents( $order );
		?>
		<div class="conecom-invoice-box conecom-invoice-order">
			<h3><?php esc_html_e( 'Invoice payment terms', 'woocommerce-es' ); ?></h3>
			<p>
				<label for="conecom-invoice-order-days"><strong><?php esc_html_e( 'Payment days', 'woocommerce-es' ); ?></strong></label><br>
				<input type="number" min="1" step="1" id="conecom-invoice-order-days" name="conecom_invoice_order_days" value="<?php echo esc_attr( (string) $days ); ?>">
				<?php esc_html_e( 'days', 'woocommerce-es' ); ?>
			</p>
			<p class="description">
				<?php
				if ( $highest && $highest['days'] === $days ) {
					/* translators: %s: product name. */
					echo esc_html( sprintf( __( 'Taken from the highest item (%s).', 'woocommerce-es' ), get_the_title( $highest['product_id'] ) ) ) . ' ';
				}
				if ( $due_date ) {
					/* translators: %s: due date. */
					echo esc_html( sprintf( __( 'Due date: %s, counted from the order date.', 'woocommerce-es' ), INVOICE_PAYMENT::format_date( $due_date ) ) );
				} else {
					esc_html_e( 'The due date is counted from the invoice date.', 'woocommerce-es' );
				}
				?>
			</p>
			<?php foreach ( $documents as $label => $document ) : ?>
				<p>
					<strong><?php echo esc_html( $label ); ?>:</strong>
					<?php
					if ( '' === $document['number'] ) {
						esc_html_e( 'invoice pending', 'woocommerce-es' );
					} else {
						/* translators: %s: document number. */
						echo esc_html( sprintf( __( 'already created (%s). If it is still a draft, save the new days and use “Update to ERP”. Once approved, the ERP may not allow changing its due date from here.', 'woocommerce-es' ), $document['number'] ) );
					}
					if ( '' !== $document['date'] ) {
						echo '<br>' . esc_html(
							sprintf(
								/* translators: %1$s: invoice date, %2$s: due date. */
								__( 'Invoice date: %1$s. Due date: %2$s.', 'woocommerce-es' ),
								INVOICE_PAYMENT::format_date( $document['date'] ),
								INVOICE_PAYMENT::format_date( INVOICE_PAYMENT::get_order_due_date( $order, $document['date'] ) )
							)
						);
					}
					?>
				</p>
			<?php endforeach; ?>
		</div>
		<?php
	}

	/**
	 * Saves the payment days of an invoice order.
	 *
	 * @param int $order_id Order ID.
	 * @return void
	 */
	public function save_order_fields( $order_id ) {
		$order = wc_get_order( $order_id );
		if ( ! INVOICE_PAYMENT::is_invoice_order( $order ) ) {
			return;
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- WooCommerce checks the nonce and the capability before this hook.
		$submitted = isset( $_POST['conecom_invoice_order_days'] ) ? INVOICE_PAYMENT::normalize_days( sanitize_text_field( wp_unslash( $_POST['conecom_invoice_order_days'] ) ) ) : 0;
		$previous  = INVOICE_PAYMENT::normalize_days( $order->get_meta( INVOICE_PAYMENT::ORDER_DAYS ) );
		$days      = $submitted ? $submitted : INVOICE_PAYMENT::get_order_days( $order );

		INVOICE_PAYMENT::set_order_days( $order, $days );
		$order->save();

		if ( $previous && $previous !== $days ) {
			$order->add_order_note(
				/* translators: %1$d: previous days, %2$d: new days. */
				sprintf( __( 'Invoice payment days changed from %1$d to %2$d.', 'woocommerce-es' ), $previous, $days ),
				0,
				true
			);
		}
	}
}
