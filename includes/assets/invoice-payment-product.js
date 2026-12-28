/**
 * Updates the effective invoice payment terms while the product fields are edited.
 *
 * Follows the same rules as INVOICE_PAYMENT::get_product_rule().
 */
( function () {
	const output = document.getElementById( 'conecom-invoice-effective' );
	const mode = document.getElementById( '_conecom_invoice_mode' );
	const days = document.getElementById( '_conecom_invoice_days' );

	if ( ! output || ! mode || ! days ) {
		return;
	}

	const update = () => {
		const { inheritedAllowed, inheritedDays, allowedText, deniedText } = output.dataset;
		const allowed = 'inherit' === mode.value ? 'yes' === inheritedAllowed : 'allow' === mode.value;
		const ownDays = Math.max( 0, Math.trunc( Number( days.value ) ) || 0 );

		output.textContent = allowed ? allowedText.replace( '%d', ownDays || inheritedDays ) : deniedText;
	};

	mode.addEventListener( 'change', update );
	days.addEventListener( 'input', update );
	update();
}() );
