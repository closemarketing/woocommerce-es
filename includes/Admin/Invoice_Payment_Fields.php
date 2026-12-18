<?php
/**
 * Invoice payment fields on products, product categories and orders.
 *
 * @package    WordPress
 * @author     Closetechnology
 */

namespace CLOSE\ConnectEcommerce\Admin;

use CLOSE\ConnectEcommerce\Helpers\INVOICE_PAYMENT;

defined( 'ABSPATH' ) || exit;

/**
 * Class Invoice_Payment_Fields.
 */
class Invoice_Payment_Fields {
	/**
	 * Construct of class.
	 */
	public function __construct() {
		// Product: Advanced tab, after "Available for POS".
		add_action( 'woocommerce_product_options_advanced', array( $this, 'product_fields' ), 99 );
		add_action( 'woocommerce_admin_process_product_object', array( $this, 'save_product_fields' ) );

		// Product category.
		add_action( 'product_cat_add_form_fields', array( $this, 'category_add_fields' ) );
		add_action( 'product_cat_edit_form_fields', array( $this, 'category_edit_fields' ) );
		add_action( 'created_product_cat', array( $this, 'save_category_fields' ) );
		add_action( 'edited_product_cat', array( $this, 'save_category_fields' ) );

		// Order: payment terms.
		add_action( 'woocommerce_admin_order_data_after_order_details', array( $this, 'order_fields' ) );
		add_action( 'woocommerce_process_shop_order_meta', array( $this, 'save_order_fields' ), 50 );
	}

	/**
	 * Mode options.
	 *
	 * @param string $inherit_label Label of the inherit option.
	 *
	 * @return array
	 */
	private function get_mode_options( $inherit_label ) {
		return array(
			'inherit' => $inherit_label,
			'allow'   => __( 'Allow', 'woocommerce-es' ),
			'deny'    => __( 'Do not allow', 'woocommerce-es' ),
		);
	}

	/**
	 * Render product fields.
	 *
	 * @return void
	 */
	public function product_fields() {
		global $product_object;

		$product_id = $product_object instanceof \WC_Product ? $product_object->get_id() : get_the_ID();
		$settings   = INVOICE_PAYMENT::get_settings();

		echo '<div class="options_group conecom-invoice-payment">';
		echo '<p class="form-field"><strong>' . esc_html__( 'Invoice payment', 'woocommerce-es' ) . '</strong></p>';

		woocommerce_wp_select(
			array(
				'id'          => INVOICE_PAYMENT::META_MODE,
				'label'       => __( 'Invoice payment', 'woocommerce-es' ),
				'value'       => INVOICE_PAYMENT::normalize_mode( get_post_meta( $product_id, INVOICE_PAYMENT::META_MODE, true ) ),
				'options'     => $this->get_mode_options( __( 'Inherit (category / global)', 'woocommerce-es' ) ),
				'desc_tip'    => true,
				'description' => __( 'Whether this product can be paid by invoice. Variations use this setting.', 'woocommerce-es' ),
			)
		);

		woocommerce_wp_text_input(
			array(
				'id'                => INVOICE_PAYMENT::META_DAYS,
				'label'             => __( 'Payment days', 'woocommerce-es' ),
				'type'              => 'number',
				'value'             => get_post_meta( $product_id, INVOICE_PAYMENT::META_DAYS, true ),
				'placeholder'       => sprintf(
					/* translators: %d: default payment days. */
					__( 'Inherit (%d)', 'woocommerce-es' ),
					absint( $settings['default_days'] )
				),
				'custom_attributes' => array(
					'min'  => '1',
					'step' => '1',
				),
				'desc_tip'          => true,
				'description'       => __( 'Leave empty to use the category or global days.', 'woocommerce-es' ),
			)
		);

		if ( $product_id ) {
			$rule = INVOICE_PAYMENT::get_product_rule( $product_id );
			echo '<p class="form-field"><span class="description">';
			if ( $rule['allowed'] ) {
				printf(
					/* translators: %d: payment days. */
					esc_html__( 'Effective for this product: allowed, %d days.', 'woocommerce-es' ),
					absint( $rule['days'] )
				);
			} else {
				esc_html_e( 'Effective for this product: not allowed.', 'woocommerce-es' );
			}
			echo '</span></p>';
		}

		echo '</div>';
	}

	/**
	 * Save product fields.
	 *
	 * @param \WC_Product $product Product.
	 *
	 * @return void
	 */
	public function save_product_fields( $product ) {
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- WooCommerce verifies the product nonce before this hook.
		$mode = isset( $_POST[ INVOICE_PAYMENT::META_MODE ] ) ? sanitize_key( wp_unslash( $_POST[ INVOICE_PAYMENT::META_MODE ] ) ) : 'inherit';
		$days = isset( $_POST[ INVOICE_PAYMENT::META_DAYS ] ) ? sanitize_text_field( wp_unslash( $_POST[ INVOICE_PAYMENT::META_DAYS ] ) ) : '';
		// phpcs:enable WordPress.Security.NonceVerification.Missing

		$this->save_meta(
			function ( $key, $value ) use ( $product ) {
				if ( null === $value ) {
					$product->delete_meta_data( $key );
				} else {
					$product->update_meta_data( $key, $value );
				}
			},
			$mode,
			$days
		);
	}

	/**
	 * Store mode and days through a setter; "inherit" and empty days delete the meta.
	 *
	 * @param callable $set  Setter ( key, value|null ).
	 * @param string   $mode Mode.
	 * @param string   $days Days.
	 *
	 * @return void
	 */
	private function save_meta( $set, $mode, $days ) {
		$mode = INVOICE_PAYMENT::normalize_mode( $mode );
		$days = INVOICE_PAYMENT::normalize_days( $days );

		$set( INVOICE_PAYMENT::META_MODE, 'inherit' === $mode ? null : $mode );
		$set( INVOICE_PAYMENT::META_DAYS, $days ? $days : null );
	}

	/**
	 * Render category fields on the add screen.
	 *
	 * @return void
	 */
	public function category_add_fields() {
		wp_nonce_field( 'conecom_invoice_term', 'conecom_invoice_term_nonce' );
		?>
		<div class="form-field">
			<label for="conecom-invoice-mode"><?php esc_html_e( 'Invoice payment', 'woocommerce-es' ); ?></label>
			<select id="conecom-invoice-mode" name="<?php echo esc_attr( INVOICE_PAYMENT::META_MODE ); ?>">
				<?php foreach ( $this->get_mode_options( __( 'Inherit (global)', 'woocommerce-es' ) ) as $value => $label ) : ?>
					<option value="<?php echo esc_attr( $value ); ?>"><?php echo esc_html( $label ); ?></option>
				<?php endforeach; ?>
			</select>
			<p class="description"><?php esc_html_e( 'Applies to every product in this category whose own setting is “Inherit”.', 'woocommerce-es' ); ?></p>
		</div>
		<div class="form-field">
			<label for="conecom-invoice-days"><?php esc_html_e( 'Payment days', 'woocommerce-es' ); ?></label>
			<input type="number" min="1" step="1" id="conecom-invoice-days" name="<?php echo esc_attr( INVOICE_PAYMENT::META_DAYS ); ?>" value="">
			<p class="description"><?php esc_html_e( 'Empty uses the global default. If a product is in several categories, the highest days apply.', 'woocommerce-es' ); ?></p>
		</div>
		<?php
	}

	/**
	 * Render category fields on the edit screen.
	 *
	 * @param \WP_Term $term Term.
	 *
	 * @return void
	 */
	public function category_edit_fields( $term ) {
		$mode     = INVOICE_PAYMENT::normalize_mode( get_term_meta( $term->term_id, INVOICE_PAYMENT::META_MODE, true ) );
		$days     = get_term_meta( $term->term_id, INVOICE_PAYMENT::META_DAYS, true );
		$settings = INVOICE_PAYMENT::get_settings();
		$global   = 'yes' === $settings['allow_all'] ? __( 'Inherit (global: allowed)', 'woocommerce-es' ) : __( 'Inherit (global: not allowed)', 'woocommerce-es' );
		?>
		<tr class="form-field">
			<th scope="row"><label for="conecom-invoice-mode"><?php esc_html_e( 'Invoice payment', 'woocommerce-es' ); ?></label></th>
			<td>
				<?php wp_nonce_field( 'conecom_invoice_term', 'conecom_invoice_term_nonce' ); ?>
				<select id="conecom-invoice-mode" name="<?php echo esc_attr( INVOICE_PAYMENT::META_MODE ); ?>">
					<?php foreach ( $this->get_mode_options( $global ) as $value => $label ) : ?>
						<option value="<?php echo esc_attr( $value ); ?>" <?php selected( $mode, $value ); ?>><?php echo esc_html( $label ); ?></option>
					<?php endforeach; ?>
				</select>
				<p class="description"><?php esc_html_e( 'Applies to every product in this category whose own setting is “Inherit”.', 'woocommerce-es' ); ?></p>
			</td>
		</tr>
		<tr class="form-field">
			<th scope="row"><label for="conecom-invoice-days"><?php esc_html_e( 'Payment days', 'woocommerce-es' ); ?></label></th>
			<td>
				<input type="number" min="1" step="1" id="conecom-invoice-days" name="<?php echo esc_attr( INVOICE_PAYMENT::META_DAYS ); ?>" value="<?php echo esc_attr( $days ); ?>" placeholder="<?php echo esc_attr( (string) absint( $settings['default_days'] ) ); ?>" style="width: 100px">
				<p class="description"><?php esc_html_e( 'Empty uses the global default. If a product is in several categories, the highest days apply.', 'woocommerce-es' ); ?></p>
			</td>
		</tr>
		<?php
	}

	/**
	 * Save category fields.
	 *
	 * @param int $term_id Term ID.
	 *
	 * @return void
	 */
	public function save_category_fields( $term_id ) {
		if ( ! isset( $_POST['conecom_invoice_term_nonce'] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['conecom_invoice_term_nonce'] ) ), 'conecom_invoice_term' ) ) {
			return;
		}
		if ( ! current_user_can( 'manage_product_terms' ) ) {
			return;
		}

		$mode = isset( $_POST[ INVOICE_PAYMENT::META_MODE ] ) ? sanitize_key( wp_unslash( $_POST[ INVOICE_PAYMENT::META_MODE ] ) ) : 'inherit';
		$days = isset( $_POST[ INVOICE_PAYMENT::META_DAYS ] ) ? sanitize_text_field( wp_unslash( $_POST[ INVOICE_PAYMENT::META_DAYS ] ) ) : '';

		$this->save_meta(
			function ( $key, $value ) use ( $term_id ) {
				if ( null === $value ) {
					delete_term_meta( $term_id, $key );
				} else {
					update_term_meta( $term_id, $key, $value );
				}
			},
			$mode,
			$days
		);
	}

	/**
	 * Render the payment terms of an invoice order.
	 *
	 * @param \WC_Order $order Order.
	 *
	 * @return void
	 */
	public function order_fields( $order ) {
		if ( ! $order instanceof \WC_Order || INVOICE_PAYMENT::GATEWAY_ID !== $order->get_payment_method() ) {
			return;
		}

		$days = $order->get_meta( INVOICE_PAYMENT::ORDER_DAYS );
		$due  = $order->get_meta( INVOICE_PAYMENT::ORDER_DUE_DATE );
		?>
		<p class="form-field form-field-wide conecom-invoice-terms">
			<label for="conecom-invoice-order-days"><?php esc_html_e( 'Invoice payment days', 'woocommerce-es' ); ?></label>
			<input type="number" min="1" step="1" id="conecom-invoice-order-days" name="conecom_invoice_order_days" value="<?php echo esc_attr( $days ); ?>" style="width: 100px">
			<?php if ( '' !== $due ) : ?>
				<span class="description">
					<?php
					printf(
						/* translators: %s: due date. */
						esc_html__( 'Due date: %s. Saving recalculates it from the order date.', 'woocommerce-es' ),
						esc_html( date_i18n( get_option( 'date_format' ), absint( $due ) ) )
					);
					?>
				</span>
			<?php endif; ?>
		</p>
		<?php
	}

	/**
	 * Save the payment days of an invoice order and recalculate the due date.
	 *
	 * @param int $order_id Order ID.
	 *
	 * @return void
	 */
	public function save_order_fields( $order_id ) {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- WooCommerce verifies the order nonce before this hook.
		if ( ! isset( $_POST['conecom_invoice_order_days'] ) || ! current_user_can( 'edit_shop_orders' ) ) {
			return;
		}

		$order = wc_get_order( $order_id );
		if ( ! $order || INVOICE_PAYMENT::GATEWAY_ID !== $order->get_payment_method() ) {
			return;
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- See above.
		$days = absint( wp_unslash( $_POST['conecom_invoice_order_days'] ) );
		if ( $days < 1 || absint( $order->get_meta( INVOICE_PAYMENT::ORDER_DAYS ) ) === $days ) {
			return;
		}

		INVOICE_PAYMENT::set_order_terms( $order, $days );
		$order->save();
	}
}
