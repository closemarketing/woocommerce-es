<?php
/**
 * Invoice payment settings subtab.
 *
 * @package    WordPress
 * @author     Closetechnology
 */

namespace CLOSE\ConnectEcommerce\Admin;

use CLOSE\ConnectEcommerce\Helpers\INVOICE_PAYMENT;

defined( 'ABSPATH' ) || exit;

/**
 * Class Settings_Invoice_Payment.
 */
class Settings_Invoice_Payment {
	const GROUP = 'connect_ecommerce_settings_invoice_payment';
	const PAGE  = 'connect_ecommerce_invoice_payment';

	/**
	 * Construct of class.
	 */
	public function __construct() {
		add_action( 'admin_init', array( $this, 'register_settings' ) );
	}

	/**
	 * Registers the setting, sections and fields.
	 *
	 * @return void
	 */
	public function register_settings() {
		register_setting(
			self::GROUP,
			INVOICE_PAYMENT::OPTION,
			array( 'sanitize_callback' => array( INVOICE_PAYMENT::class, 'sanitize_settings' ) )
		);

		$sections = array(
			'general' => array(
				'title'       => __( 'Invoice payment', 'woocommerce-es' ),
				'description' => __( 'Let customers pay by invoice with payment terms. The order is created with the chosen status and its due date is sent to your ERP, which issues the invoice.', 'woocommerce-es' ),
				'fields'      => array(
					'enabled'      => __( 'Enable invoice payment', 'woocommerce-es' ),
					'title'        => __( 'Title', 'woocommerce-es' ),
					'description'  => __( 'Description', 'woocommerce-es' ),
					'instructions' => __( 'Instructions', 'woocommerce-es' ),
					'order_status' => __( 'Order status', 'woocommerce-es' ),
				),
			),
			'terms'   => array(
				'title'       => __( 'Payment terms', 'woocommerce-es' ),
				'description' => __( 'Global level. Categories and products can override it.', 'woocommerce-es' ),
				'fields'      => array(
					'allow_all'    => __( 'Allow on all products', 'woocommerce-es' ),
					'default_days' => __( 'Default payment days', 'woocommerce-es' ),
					'due_from'     => __( 'Count payment days from', 'woocommerce-es' ),
					'help'         => __( 'How it is resolved', 'woocommerce-es' ),
				),
			),
			'roles'   => array(
				'title'       => __( 'Who can use it', 'woocommerce-es' ),
				'description' => '',
				'fields'      => array(
					'roles' => __( 'User roles', 'woocommerce-es' ),
				),
			),
		);

		foreach ( $sections as $section_id => $section ) {
			add_settings_section(
				'conecom_invoice_' . $section_id,
				$section['title'],
				function () use ( $section ) {
					if ( $section['description'] ) {
						echo '<p>' . esc_html( $section['description'] ) . '</p>';
					}
				},
				self::PAGE
			);
			foreach ( $section['fields'] as $field => $label ) {
				$has_input = ! in_array( $field, array( 'help', 'roles' ), true );
				add_settings_field(
					'conecom_invoice_' . $field,
					$label,
					array( $this, 'render_' . $field ),
					self::PAGE,
					'conecom_invoice_' . $section_id,
					$has_input ? array( 'label_for' => 'conecom_invoice_' . $field ) : array()
				);
			}
		}
	}

	/**
	 * Renders the subtab.
	 *
	 * @return void
	 */
	public static function render_page() {
		?>
		<form method="post" action="options.php" class="connwoo-settings-form connwoo-panel-form">
			<?php
			settings_fields( self::GROUP );
			do_settings_sections( self::PAGE );
			submit_button( __( 'Save changes', 'woocommerce-es' ), 'primary', 'submit_invoice_payment' );
			?>
		</form>
		<?php
	}

	/**
	 * Prints the id and name attributes of a field.
	 *
	 * @param string $field Field.
	 * @return void
	 */
	private function print_attributes( $field ) {
		printf( 'id="%s" name="%s"', esc_attr( 'conecom_invoice_' . $field ), esc_attr( INVOICE_PAYMENT::OPTION . '[' . $field . ']' ) );
	}

	/**
	 * Prints the help text of a field.
	 *
	 * @param string $text Text.
	 * @return void
	 */
	private function print_help( $text ) {
		echo '<p class="description">' . esc_html( $text ) . '</p>';
	}

	/**
	 * Renders a yes/no select, displayed as a switch by settings-ui.js.
	 *
	 * @param string $field Field.
	 * @return void
	 */
	private function print_switch( $field ) {
		$value = INVOICE_PAYMENT::get_settings()[ $field ];
		?>
		<select <?php $this->print_attributes( $field ); ?>>
			<option value="no" <?php selected( $value, 'no' ); ?>><?php esc_html_e( 'Disabled', 'woocommerce-es' ); ?></option>
			<option value="yes" <?php selected( $value, 'yes' ); ?>><?php esc_html_e( 'Enabled', 'woocommerce-es' ); ?></option>
		</select>
		<?php
	}

	/**
	 * Renders a textarea.
	 *
	 * @param string $field Field.
	 * @return void
	 */
	private function print_textarea( $field ) {
		?>
		<textarea class="regular-text" rows="2" <?php $this->print_attributes( $field ); ?>><?php echo esc_textarea( INVOICE_PAYMENT::get_settings()[ $field ] ); ?></textarea>
		<?php
	}

	/**
	 * Enable field.
	 *
	 * @return void
	 */
	public function render_enabled() {
		$this->print_switch( 'enabled' );
		$this->print_help( __( 'Adds “Invoice payment” to WooCommerce → Payments. It only shows at checkout when the rules below are met.', 'woocommerce-es' ) );
	}

	/**
	 * Title field.
	 *
	 * @return void
	 */
	public function render_title() {
		?>
		<input type="text" class="regular-text" value="<?php echo esc_attr( INVOICE_PAYMENT::get_settings()['title'] ); ?>" <?php $this->print_attributes( 'title' ); ?>>
		<p class="description"><?php esc_html_e( 'Shown at checkout. Placeholders:', 'woocommerce-es' ); ?> <code>{days}</code> <code>{due_date}</code></p>
		<?php
	}

	/**
	 * Description field.
	 *
	 * @return void
	 */
	public function render_description() {
		$this->print_textarea( 'description' );
	}

	/**
	 * Instructions field.
	 *
	 * @return void
	 */
	public function render_instructions() {
		$this->print_textarea( 'instructions' );
		$this->print_help( __( 'Added to the thank-you page and order emails.', 'woocommerce-es' ) );
	}

	/**
	 * Order status field.
	 *
	 * @return void
	 */
	public function render_order_status() {
		$value = INVOICE_PAYMENT::get_settings()['order_status'];
		?>
		<select <?php $this->print_attributes( 'order_status' ); ?>>
			<?php foreach ( INVOICE_PAYMENT::ORDER_STATUSES as $status ) : ?>
				<option value="<?php echo esc_attr( $status ); ?>" <?php selected( $value, $status ); ?>><?php echo esc_html( wc_get_order_status_name( $status ) ); ?></option>
			<?php endforeach; ?>
		</select>
		<?php
		$this->print_help( __( 'Status of the order after checkout, before it is sent to the ERP. WooCommerce sends no order emails for “Pending payment”.', 'woocommerce-es' ) );
	}

	/**
	 * Global level field.
	 *
	 * @return void
	 */
	public function render_allow_all() {
		$this->print_switch( 'allow_all' );
		$this->print_help( __( 'Off: only products or categories set to “Allow” offer invoice payment.', 'woocommerce-es' ) );
	}

	/**
	 * Default days field.
	 *
	 * @return void
	 */
	public function render_default_days() {
		?>
		<input type="number" min="1" step="1" class="small-text" value="<?php echo esc_attr( (string) INVOICE_PAYMENT::get_settings()['default_days'] ); ?>" <?php $this->print_attributes( 'default_days' ); ?>>
		<?php
		esc_html_e( 'days', 'woocommerce-es' );
		$this->print_help( __( 'Used when a product or category allows invoice payment but leaves days empty.', 'woocommerce-es' ) );
	}

	/**
	 * Start date field.
	 *
	 * @return void
	 */
	public function render_due_from() {
		$value = INVOICE_PAYMENT::get_settings()['due_from'];
		?>
		<select <?php $this->print_attributes( 'due_from' ); ?>>
			<option value="<?php echo esc_attr( INVOICE_PAYMENT::FROM_INVOICE ); ?>" <?php selected( $value, INVOICE_PAYMENT::FROM_INVOICE ); ?>><?php esc_html_e( 'Invoice date', 'woocommerce-es' ); ?></option>
			<option value="<?php echo esc_attr( INVOICE_PAYMENT::FROM_ORDER ); ?>" <?php selected( $value, INVOICE_PAYMENT::FROM_ORDER ); ?>><?php esc_html_e( 'Order date', 'woocommerce-es' ); ?></option>
		</select>
		<?php
		$this->print_help( __( 'Invoice date: the due date is set when the invoice is created; until then customers see “N days from invoice date”. Order date: customers see the due date at checkout, but if you invoice much later the invoice may already be overdue. Existing orders keep the option they were placed with.', 'woocommerce-es' ) );
	}

	/**
	 * Explanation of the levels.
	 *
	 * @return void
	 */
	public function render_help() {
		?>
		<div class="conecom-invoice-box">
			<?php esc_html_e( 'Each product: Product setting › Category › Global (the first that is not “Inherit”).', 'woocommerce-es' ); ?><br>
			<?php esc_html_e( 'Cart: invoice payment shows if any product allows it. Payment days = the highest among those products.', 'woocommerce-es' ); ?>
		</div>
		<?php
	}

	/**
	 * Roles field.
	 *
	 * @return void
	 */
	public function render_roles() {
		$selected = (array) INVOICE_PAYMENT::get_settings()['roles'];
		$roles    = array_map( 'translate_user_role', wp_roles()->get_names() );

		$roles[ INVOICE_PAYMENT::GUEST_ROLE ] = __( 'Guest (no account)', 'woocommerce-es' );
		?>
		<fieldset class="conecom-invoice-roles">
			<legend class="screen-reader-text"><?php esc_html_e( 'User roles', 'woocommerce-es' ); ?></legend>
			<?php foreach ( $roles as $role => $label ) : ?>
				<label>
					<input type="checkbox" name="<?php echo esc_attr( INVOICE_PAYMENT::OPTION ); ?>[roles][]" value="<?php echo esc_attr( $role ); ?>" <?php checked( in_array( (string) $role, $selected, true ) ); ?>>
					<?php echo esc_html( $label ); ?>
				</label>
			<?php endforeach; ?>
		</fieldset>
		<?php
		$this->print_help( __( 'Leave all unchecked to allow every logged-in role. Guests are never allowed unless checked.', 'woocommerce-es' ) );
	}
}
