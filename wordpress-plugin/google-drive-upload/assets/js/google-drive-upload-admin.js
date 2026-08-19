/*
 * Google Drive Upload — admin "Test connection" button.
 * Sends a small AJAX request and shows whether Google Drive can be reached.
 */
( function () {
	'use strict';

	document.addEventListener( 'DOMContentLoaded', function () {
		var button = document.getElementById( 'gdu-test-button' );
		var result = document.getElementById( 'gdu-test-result' );

		if ( ! button ) {
			return;
		}

		button.addEventListener( 'click', function () {
			button.disabled = true;
			result.textContent = 'Testing...';
			result.style.color = '#555';

			var data = new FormData();
			data.append( 'action', 'gdu_test_connection' );
			data.append( 'nonce', gduAdmin.nonce );

			fetch( gduAdmin.ajaxUrl, { method: 'POST', body: data, credentials: 'same-origin' } )
				.then( function ( r ) { return r.json(); } )
				.then( function ( res ) {
					button.disabled = false;
					if ( res && res.success ) {
						result.textContent = res.data.message || 'Google Drive connection successful.';
						result.style.color = '#0a7d28';
					} else {
						result.textContent = ( res && res.data && res.data.message ) || 'Google Drive connection failed.';
						result.style.color = '#b32d2e';
					}
				} )
				.catch( function () {
					button.disabled = false;
					result.textContent = 'Google Drive connection failed.';
					result.style.color = '#b32d2e';
				} );
		} );
	} );
} )();
