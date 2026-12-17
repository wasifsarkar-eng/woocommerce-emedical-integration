/**
 * Send a completed pre-checkout assessment to its secure WooCommerce payment
 * URL. The marker is added only after the plugin has created that order.
 */
( function () {
	'use strict';

	function redirectToPayment() {
		var result = document.querySelector( '[data-wc-emed-payment-url]' );
		var url = result ? result.getAttribute( 'data-wc-emed-payment-url' ) : '';

		if ( url ) {
			window.location.replace( url );
		}
	}

	document.addEventListener( 'DOMContentLoaded', redirectToPayment );
	document.addEventListener( 'gform_confirmation_loaded', redirectToPayment );
}() );
