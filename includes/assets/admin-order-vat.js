/**
 * Live VAT validation on the WooCommerce order edit screen.
 */
( function () {
	'use strict';

	var cfg = window.conecomAdminVat;
	if ( ! cfg ) {
		return;
	}

	var ICONS = {
		valid: '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 20 20" fill="currentColor" width="16" height="16" aria-hidden="true"><path fill-rule="evenodd" d="M10 18a8 8 0 1 0 0-16 8 8 0 0 0 0 16Zm3.857-9.809a.75.75 0 0 0-1.214-.882l-3.483 4.79-1.88-1.88a.75.75 0 1 0-1.06 1.061l2.5 2.5a.75.75 0 0 0 1.137-.089l4-5.5Z" clip-rule="evenodd"/></svg>',
		invalid: '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 20 20" fill="currentColor" width="16" height="16" aria-hidden="true"><path fill-rule="evenodd" d="M10 18a8 8 0 1 0 0-16 8 8 0 0 0 0 16ZM8.28 7.22a.75.75 0 0 0-1.06 1.06L8.94 10l-1.72 1.72a.75.75 0 1 0 1.06 1.06L10 11.06l1.72 1.72a.75.75 0 1 0 1.06-1.06L11.06 10l1.72-1.72a.75.75 0 0 0-1.06-1.06L10 8.94 8.28 7.22Z" clip-rule="evenodd"/></svg>'
	};
	ICONS.unverified = '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 20 20" fill="currentColor" width="16" height="16" aria-hidden="true"><path fill-rule="evenodd" d="M8.485 2.495c.673-1.167 2.357-1.167 3.03 0l6.28 10.875c.673 1.167-.17 2.625-1.516 2.625H3.72c-1.347 0-2.189-1.458-1.515-2.625L8.485 2.495ZM10 5a.75.75 0 0 1 .75.75v3.5a.75.75 0 0 1-1.5 0v-3.5A.75.75 0 0 1 10 5Zm0 9a1 1 0 1 0 0-2 1 1 0 0 0 0 2Z" clip-rule="evenodd"/></svg>';
	var COLORS = { valid: '#00a32a', invalid: '#d63638', unverified: '#996800', checking: '#646970', unsupported: '#646970', error: '#d63638' };

	// Address type => country field id.
	var GROUPS = [
		{ suffix: 'billing_vat', country: '_billing_country' },
		{ suffix: 'shipping_vat', country: '_shipping_country' }
	];

	function getFeedback( input ) {
		var el = input.parentNode.querySelector( '.conecom-vat-feedback' );
		if ( ! el ) {
			el = document.createElement( 'div' );
			el.className = 'conecom-vat-feedback';
			el.style.cssText = 'display:flex;align-items:center;gap:4px;margin-top:4px;font-size:12px;';
			input.parentNode.appendChild( el );
		}
		return el;
	}

	function render( input, state, text ) {
		var el = getFeedback( input );
		if ( 'empty' === state ) {
			el.innerHTML = '';
			return;
		}
		el.style.color = COLORS[ state ] || COLORS.error;
		el.innerHTML = ( ICONS[ state ] || '' ) + '<span></span>';
		el.lastChild.textContent = text;
	}

	function validate( input, countryEl ) {
		var vat = input.value.trim();
		var seq = ( input._conecomSeq || 0 ) + 1;
		input._conecomSeq = seq;

		if ( '' === vat ) {
			render( input, 'empty', '' );
			return;
		}

		render( input, 'checking', cfg.i18n.checking );

		var body = new URLSearchParams();
		body.append( 'action', 'conecom_admin_validate_vat' );
		body.append( 'security', cfg.nonce );
		body.append( 'vat_number', vat );
		body.append( 'country_code', countryEl ? countryEl.value : '' );

		fetch( cfg.ajaxUrl, { method: 'POST', credentials: 'same-origin', body: body } )
			.then( function ( r ) { return r.json(); } )
			.then( function ( res ) {
				// Ignore stale responses.
				if ( seq !== input._conecomSeq ) {
					return;
				}
				if ( ! res || ! res.success ) {
					render( input, 'error', cfg.i18n.error );
					return;
				}
				var d = res.data;
				if ( 'valid' === d.status ) {
					render( input, 'valid', cfg.i18n.valid );
				} else if ( 'unsupported' === d.status ) {
					render( input, 'unsupported', cfg.i18n.unsupported );
				} else if ( 'unverified' === d.status ) {
					render( input, 'unverified', cfg.i18n.unverified );
				} else if ( 'invalid' === d.status ) {
					render( input, 'invalid', d.message || cfg.i18n.invalid );
				} else {
					render( input, 'empty', '' );
				}
			} )
			.catch( function () {
				if ( seq === input._conecomSeq ) {
					render( input, 'error', cfg.i18n.error );
				}
			} );
	}

	/**
	 * Calls back when the country select changes its value.
	 *
	 * The country select uses selectWoo, which only triggers jQuery events, so a native
	 * change listener is not enough. Watching the DOM it renders next to the select covers it.
	 */
	function onCountryChange( countryEl, callback ) {
		var last = countryEl.value;
		var check = function () {
			if ( countryEl.value !== last ) {
				last = countryEl.value;
				callback();
			}
		};

		countryEl.addEventListener( 'change', check );
		new MutationObserver( check ).observe( countryEl.parentNode, { childList: true, subtree: true, characterData: true } );
	}

	GROUPS.forEach( function ( group ) {
		// Classic and Blocks VAT fields can be displayed together, so bind every match.
		var inputs = document.querySelectorAll( 'input[id$="' + group.suffix + '"]' );
		if ( ! inputs.length ) {
			return;
		}
		var countryEl = document.getElementById( group.country );

		Array.prototype.forEach.call( inputs, function ( input ) {
			var run = function () { validate( input, countryEl ); };

			// The change event fires when leaving the field after editing it.
			input.addEventListener( 'change', run );
			if ( countryEl ) {
				onCountryChange( countryEl, function () {
					if ( input.value.trim() ) {
						run();
					}
				} );
			}
		} );
	} );
}() );
