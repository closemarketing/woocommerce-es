/**
 * Invoice payment method for the WooCommerce Checkout block.
 *
 * @package WordPress
 */
( function () {
	const registry = window.wc && window.wc.wcBlocksRegistry;
	const settingsApi = window.wc && window.wc.wcSettings;
	if ( ! registry || ! settingsApi ) {
		return;
	}

	const { createElement } = window.wp.element;
	const { decodeEntities } = window.wp.htmlEntities;
	const data = settingsApi.getSetting( 'conecom_invoice_data', {} );
	const title = decodeEntities( data.title || '' );
	const description = decodeEntities( data.description || '' );

	const Content = function () {
		return description ? createElement( 'p', null, description ) : null;
	};

	const Label = function ( props ) {
		const PaymentMethodLabel = props.components.PaymentMethodLabel;
		return createElement( PaymentMethodLabel, { text: title } );
	};

	registry.registerPaymentMethod( {
		name: 'conecom_invoice',
		label: createElement( Label ),
		content: createElement( Content ),
		edit: createElement( Content ),
		canMakePayment: function () {
			return true;
		},
		ariaLabel: title,
		supports: {
			features: data.supports || [ 'products' ],
		},
	} );
} )();
