/**
 * Invoice payment method for the WooCommerce Checkout block.
 *
 * @package WordPress
 */

( function () {
	'use strict';

	const name = 'conecom_invoice';
	const { registerPaymentMethod } = window.wc.wcBlocksRegistry;
	const { getSetting } = window.wc.wcSettings;
	const { createElement } = window.wp.element;
	const { useSelect } = window.wp.data;
	const { decodeEntities } = window.wp.htmlEntities;
	const initial = getSetting( name + '_data', {} );

	/**
	 * Texts for the current cart. They change when the cart does.
	 *
	 * @return {Object} Title and description.
	 */
	function useTexts() {
		const texts = useSelect( function ( select ) {
			const extensions = select( 'wc/store/cart' ).getCartData().extensions;
			return extensions ? extensions[ name ] : undefined;
		}, [] );

		return texts && texts.title ? texts : initial;
	}

	function Label( props ) {
		return createElement( props.components.PaymentMethodLabel, { text: decodeEntities( useTexts().title ) } );
	}

	function Content() {
		return createElement( 'div', { style: { whiteSpace: 'pre-line' } }, decodeEntities( useTexts().description ) );
	}

	registerPaymentMethod( {
		name,
		label: createElement( Label ),
		content: createElement( Content ),
		edit: createElement( Content ),
		canMakePayment: () => true,
		ariaLabel: decodeEntities( initial.title ),
		supports: { features: [ 'products' ] },
	} );
} )();
