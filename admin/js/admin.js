/**
 * WooCommerce eMedical Health Integration — admin behaviour.
 *
 * Only a nonce and UI strings are available to this script. No API credential
 * is ever localized into the page.
 */
( function ( $ ) {
	'use strict';

	var config = window.wcEmedAdmin || {};
	var i18n = config.i18n || {};

	function post( data ) {
		return $.post( config.ajaxUrl, $.extend( { nonce: config.nonce }, data ) );
	}

	function messageFrom( response ) {
		if ( response && response.data && response.data.message ) {
			return response.data.message;
		}

		return i18n.genericError || 'Request failed.';
	}

	$( function () {
		var $test = $( '#wc-emed-test-connection' );
		var $testResult = $( '#wc-emed-test-result' );

		$test.on( 'click', function () {
			$test.prop( 'disabled', true );
			$testResult.removeClass( 'is-error is-success' ).text( i18n.testing || 'Testing…' );

			post( { action: 'wc_emed_test_connection' } )
				.done( function ( response ) {
					if ( response && response.success && response.data && response.data.lines ) {
						$testResult.addClass( 'is-success' ).empty();

						response.data.lines.forEach( function ( line ) {
							$testResult.append( $( '<span/>' ).text( line ) );
						} );

						return;
					}

					$testResult.addClass( 'is-error' ).text( messageFrom( response ) );
				} )
				.fail( function () {
					$testResult.addClass( 'is-error' ).text( i18n.genericError || 'Request failed.' );
				} )
				.always( function () {
					$test.prop( 'disabled', false );
				} );
		} );

		var $panel = $( '.wc-emed-panel' );

		$panel.on( 'click', '.wc-emed-action', function () {
			var $button = $( this );
			var $status = $( '#wc-emed-panel-status' );
			var action = $button.data( 'action' );
			var confirmKey = $button.data( 'confirm' );
			var promptKey = $button.data( 'prompt' );
			var payload = {
				action: 'wc_emed_order_action',
				emed_action: action,
				order_id: $panel.data( 'order-id' )
			};

			if ( confirmKey && ! window.confirm( i18n[ confirmKey ] || 'Are you sure?' ) ) {
				return;
			}

			if ( promptKey ) {
				var value = window.prompt( i18n[ promptKey ] || '' );

				if ( ! value ) {
					return;
				}

				payload.visit_id = value;
			}

			if ( $panel.find( '.wc-emed-override-paid' ).is( ':checked' ) ) {
				payload.override_paid = '1';
			}

			$panel.find( '.wc-emed-action' ).prop( 'disabled', true );
			$status.removeClass( 'is-error is-success' ).text( i18n.working || 'Working…' );

			post( payload )
				.done( function ( response ) {
					if ( response && response.success ) {
						$status.addClass( 'is-success' ).text( messageFrom( response ) );
						window.setTimeout( function () {
							window.location.reload();
						}, 900 );
						return;
					}

					$status.addClass( 'is-error' ).text( messageFrom( response ) );
					$panel.find( '.wc-emed-action' ).prop( 'disabled', false );
				} )
				.fail( function () {
					$status.addClass( 'is-error' ).text( i18n.genericError || 'Request failed.' );
					$panel.find( '.wc-emed-action' ).prop( 'disabled', false );
				} );
		} );
	} );
}( jQuery ) );
