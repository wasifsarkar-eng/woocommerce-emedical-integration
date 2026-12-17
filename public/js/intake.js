/**
 * WooCommerce eMedical Health Integration — intake form helpers.
 *
 * Progressive enhancement only. The form is fully functional without it, and
 * all validation is repeated server-side. No patient data is sent anywhere by
 * this script.
 */
( function () {
	'use strict';

	document.addEventListener( 'DOMContentLoaded', function () {
		var openedModal = null;

		function closeModal() {
			if ( ! openedModal ) {
				return;
			}
			openedModal.setAttribute( 'hidden', 'hidden' );
			document.body.classList.remove( 'wc-emed-modal-open' );
			openedModal = null;
		}

		document.addEventListener( 'click', function ( event ) {
			var opener = event.target.closest ? event.target.closest( '[data-wc-emed-open]' ) : null;
			if ( opener ) {
				var modal = document.getElementById( opener.getAttribute( 'data-wc-emed-open' ) );
				if ( modal ) {
					modal.removeAttribute( 'hidden' );
					document.body.classList.add( 'wc-emed-modal-open' );
					openedModal = modal;
				}
			}

			if ( event.target.closest && event.target.closest( '[data-wc-emed-close]' ) ) {
				closeModal();
			}
		} );

		document.addEventListener( 'keydown', function ( event ) {
			if ( 'Escape' === event.key ) {
				closeModal();
			}
		} );

		var form = document.querySelector( '.wc-emed-intake__form' );

		if ( ! form ) {
			return;
		}

		// Guard against a double submit creating two intake writes.
		form.addEventListener( 'submit', function () {
			var button = form.querySelector( '.wc-emed-intake__submit' );

			if ( ! button || ! form.checkValidity() ) {
				return;
			}

			window.setTimeout( function () {
				button.setAttribute( 'disabled', 'disabled' );
				button.classList.add( 'is-busy' );
			}, 0 );
		} );

		// Surface an oversized file before the upload starts.
		var limit = parseInt( form.getAttribute( 'data-max-bytes' ) || '0', 10 );

		if ( ! limit ) {
			return;
		}

		Array.prototype.forEach.call( form.querySelectorAll( 'input[type="file"]' ), function ( input ) {
			input.addEventListener( 'change', function () {
				var oversized = Array.prototype.filter.call( input.files || [], function ( file ) {
					return file.size > limit;
				} );

				if ( oversized.length ) {
					input.setCustomValidity( input.getAttribute( 'data-size-error' ) || 'This file is too large.' );
				} else {
					input.setCustomValidity( '' );
				}
			} );
		} );
	} );
}() );
