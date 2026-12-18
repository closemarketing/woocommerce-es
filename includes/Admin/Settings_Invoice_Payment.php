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
	/**
	 * Settings group.
	 *
	 * @var string
	 */
	const GROUP = 'connect_ecommerce_settings_invoice';

	/**
	 * Settings page slug.
	 *
	 * @var string
	 */
	const PAGE = 'connect_ecommerce_invoice';

	/**
	 * Construct of class.
	 */
	public function __construct() {
		add_action( 'admin_init', array( $this, 'register' ) );
	}

	/**
	 * Register setting, sections and fields.
	 *
	 * @return void
	 */
	public function register() {
		register_setting(
			self::GROUP,
			INVOICE_PAYMENT::OPTION,
			array(
				'type'              => 'array',
				'sanitize_callback' => array( INVOICE_PAYMENT::class, 'sanitize_settings' ),
			)
		);

		add_settings_section(
			'conecom_invoice_general',
			__( 'Invoice payment', 'woocommerce-es' ),
			function () {
				echo '<p>' . esc_html__( 'Let customers pay by invoice with payment terms. The order is created with the chosen status and its due date is sent to your ERP, which issues the invoice.', 'woocommerce-es' ) . '</p>';
			},
			self::PAGE
		);
		add_settings_section(
			'conecom_invoice_terms',
			__( 'Payment terms', 'woocommerce-es' ),
			function () {
				echo '<p>' . esc_html__( 'Global level. Product categories and products can override it.', 'woocommerce-es' ) . '</p>';
			},
			self::PAGE
		);
		add_settings_section(
			'conecom_invoice_roles',
			__( 'Who can use it', 'woocommerce-es' ),
			'__return_false',
			self::PAGE
		);

		$fields = array(
			'enabled'      => array( __( 'Enable invoice payment', 'woocommerce-es' ), 'conecom_invoice_general' ),
			'title'        => array( __( 'Title', 'woocommerce-es' ), 'conecom_invoice_general' ),
			'description'  => array( __( 'Description', 'woocommerce-es' ), 'conecom_invoice_general' ),
			'instructions' => array( __( 'Instructions', 'woocommerce-es' ), 'conecom_invoice_general' ),
			'order_status' => array( __( 'Order status', 'woocommerce-es' ), 'conecom_invoice_general' ),
			'allow_all'    => array( __( 'Allow on all products', 'woocommerce-es' ), 'conecom_invoice_terms' ),
			'default_days' => array( __( 'Default payment days', 'woocommerce-es' ), 'conecom_invoice_terms' ),
			'roles'        => array( __( 'User roles', 'woocommerce-es' ), 'conecom_invoice_roles' ),
		);

		foreach ( $fields as $key => $field ) {
			add_settings_field(
				'conecom_invoice_' . $key,
				$field[0],
				array( $this, 'render_field' ),
				self::PAGE,
				$field[1],
				array(
					'key'       => $key,
					'label_for' => in_array( $key, array( 'title', 'description', 'instructions', 'order_status', 'default_days' ), true ) ? 'conecom_invoice_' . $key : '',
				)
			);
		}
	}

	/**
	 * Field name attribute.
	 *
	 * @param string $key Setting key.
	 *
	 * @return string
	 */
	private function name( $key ) {
		return INVOICE_PAYMENT::OPTION . '[' . $key . ']';
	}

	/**
	 * Render one field.
	 *
	 * @param array $args Field args.
	 *
	 * @return void
	 */
	public function render_field( $args ) {
		$settings = INVOICE_PAYMENT::get_settings();
		$key      = $args['key'];
		$id       = 'conecom_invoice_' . $key;
		$value    = $settings[ $key ];

		switch ( $key ) {
			case 'enabled':
			case 'allow_all':
				printf(
					'<input type="hidden" name="%1$s" value="no"><label><input type="checkbox" id="%2$s" name="%1$s" value="yes" %3$s> %4$s</label>',
					esc_attr( $this->name( $key ) ),
					esc_attr( $id ),
					checked( 'yes', $value, false ),
					esc_html__( 'Enabled', 'woocommerce-es' )
				);
				$help = 'enabled' === $key
					? __( 'Adds “Invoice payment” to WooCommerce → Payments. It only shows at checkout when the rules below are met.', 'woocommerce-es' )
					: __( 'Off: only products or categories set to “Allow” offer invoice payment.', 'woocommerce-es' );
				echo '<p class="description">' . esc_html( $help ) . '</p>';
				break;

			case 'title':
				printf( '<input type="text" class="regular-text" id="%s" name="%s" value="%s">', esc_attr( $id ), esc_attr( $this->name( $key ) ), esc_attr( $value ) );
				echo '<p class="description">' . esc_html__( 'Shown at checkout. Placeholders: {days} {due_date}', 'woocommerce-es' ) . '</p>';
				break;

			case 'description':
			case 'instructions':
				printf( '<textarea class="large-text" rows="2" id="%s" name="%s">%s</textarea>', esc_attr( $id ), esc_attr( $this->name( $key ) ), esc_textarea( $value ) );
				if ( 'instructions' === $key ) {
					echo '<p class="description">' . esc_html__( 'Added to the thank-you page and customer emails.', 'woocommerce-es' ) . '</p>';
				}
				break;

			case 'order_status':
				$statuses = wc_get_order_statuses();
				echo '<select id="' . esc_attr( $id ) . '" name="' . esc_attr( $this->name( $key ) ) . '">';
				foreach ( INVOICE_PAYMENT::ORDER_STATUSES as $status ) {
					$label = $statuses[ 'wc-' . $status ] ?? $status;
					printf( '<option value="%s" %s>%s</option>', esc_attr( $status ), selected( $value, $status, false ), esc_html( $label ) );
				}
				echo '</select>';
				echo '<p class="description">' . esc_html__( 'Status of the order after checkout, before it is sent to the ERP.', 'woocommerce-es' ) . '</p>';
				break;

			case 'default_days':
				printf( '<input type="number" min="1" step="1" class="small-text" id="%s" name="%s" value="%s"> %s', esc_attr( $id ), esc_attr( $this->name( $key ) ), esc_attr( (string) absint( $value ) ), esc_html__( 'days', 'woocommerce-es' ) );
				echo '<p class="description">' . esc_html__( 'Used when a product or category allows invoice payment but leaves days empty.', 'woocommerce-es' ) . '</p>';
				echo '<p class="description"><strong>' . esc_html__( 'How it is resolved:', 'woocommerce-es' ) . '</strong> ' . esc_html__( 'each product uses its own setting, then its categories, then this global level (the first that is not “Inherit”). At checkout, invoice payment shows if any product allows it, and the payment days are the highest among those products.', 'woocommerce-es' ) . '</p>';
				break;

			case 'roles':
				$checked = (array) $value;
				$roles   = wp_roles()->get_names();

				$roles[ INVOICE_PAYMENT::GUEST_ROLE ] = __( 'Guest (no account)', 'woocommerce-es' );
				echo '<fieldset><legend class="screen-reader-text">' . esc_html__( 'User roles', 'woocommerce-es' ) . '</legend>';
				printf( '<input type="hidden" name="%s[]" value="">', esc_attr( $this->name( $key ) ) );
				foreach ( $roles as $role => $label ) {
					printf(
						'<label style="display:block;margin-bottom:4px"><input type="checkbox" name="%s[]" value="%s" %s> %s</label>',
						esc_attr( $this->name( $key ) ),
						esc_attr( $role ),
						checked( in_array( $role, $checked, true ), true, false ),
						esc_html( translate_user_role( $label ) )
					);
				}
				echo '</fieldset>';
				echo '<p class="description">' . esc_html__( 'Leave all unchecked to allow every logged-in role. Guests are never allowed unless checked.', 'woocommerce-es' ) . '</p>';
				break;
		}
	}

	/**
	 * Render the subtab form.
	 *
	 * @return void
	 */
	public static function render_page() {
		?>
		<form method="post" action="options.php" class="connwoo-settings-form connwoo-panel-form">
			<?php
			settings_fields( self::GROUP );
			do_settings_sections( self::PAGE );
			submit_button( __( 'Save invoice payment', 'woocommerce-es' ), 'primary', 'submit_invoice' );
			?>
		</form>
		<?php
	}
}
