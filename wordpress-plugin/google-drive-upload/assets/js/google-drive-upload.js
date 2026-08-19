/*
 * Google Drive Upload — vanilla JavaScript.
 *
 * Flow:
 *   1. Visitor enters email and clicks Continue.
 *   2. We validate the email (basic check + server check) and open the modal.
 *   3. Visitor chooses a file and clicks Upload File.
 *   4. We send the file to WordPress over AJAX and show the result.
 *
 * No jQuery, no frameworks. The email and file are always re-validated on the
 * server; this script only handles the user experience.
 */
( function () {
	'use strict';

	// A simple email pattern for a quick front-end check.
	var EMAIL_RE = /^[^\s@]+@[^\s@]+\.[^\s@]+$/;

	// Set up every [google-drive-upload] instance on the page.
	document.addEventListener( 'DOMContentLoaded', function () {
		var containers = document.querySelectorAll( '.gdu-container' );
		containers.forEach( setupContainer );
	} );

	function setupContainer( container ) {
		// Each instance keeps its own copy of the visitor's email.
		var visitorEmail = '';

		var emailForm  = container.querySelector( '.gdu-email-form' );
		var emailInput = container.querySelector( '.gdu-email' );
		var emailMsg   = container.querySelector( '.gdu-message' );
		var continueBtn = container.querySelector( '.gdu-continue' );

		var modal     = container.querySelector( '.gdu-modal' );
		var closeBtn  = container.querySelector( '.gdu-close' );
		var fileForm  = container.querySelector( '.gdu-file-form' );
		var fileInput = container.querySelector( '.gdu-file' );
		var uploadBtn = container.querySelector( '.gdu-upload-btn' );
		var uploadMsg = container.querySelector( '.gdu-upload-message' );

		// --- Step 1: email form submitted --------------------------------
		emailForm.addEventListener( 'submit', function ( e ) {
			e.preventDefault();
			setMessage( emailMsg, '', '' );

			var email = emailInput.value.trim();

			if ( ! EMAIL_RE.test( email ) ) {
				setMessage( emailMsg, 'Please enter a valid email address.', 'gdu-error' );
				return;
			}

			// Ask the server to validate too, then open the modal.
			continueBtn.disabled = true;

			var data = new FormData();
			data.append( 'action', 'gdu_validate_email' );
			data.append( 'nonce', gduData.nonce );
			data.append( 'email', email );

			fetch( gduData.ajaxUrl, { method: 'POST', body: data, credentials: 'same-origin' } )
				.then( function ( r ) { return r.json(); } )
				.then( function ( res ) {
					continueBtn.disabled = false;
					if ( res && res.success ) {
						visitorEmail = email;
						openModal();
					} else {
						var msg = ( res && res.data && res.data.message ) || 'Please enter a valid email address.';
						setMessage( emailMsg, msg, 'gdu-error' );
					}
				} )
				.catch( function () {
					continueBtn.disabled = false;
					setMessage( emailMsg, 'Something went wrong. Please try again.', 'gdu-error' );
				} );
		} );

		// --- Modal open / close ------------------------------------------
		function openModal() {
			modal.hidden = false;
			// Move focus into the modal for keyboard users.
			if ( fileInput ) {
				fileInput.focus();
			}
		}

		function closeModal() {
			modal.hidden = true;
			setMessage( uploadMsg, '', '' );
			fileForm.reset();
			// Return focus to the email field.
			if ( emailInput ) {
				emailInput.focus();
			}
		}

		closeBtn.addEventListener( 'click', closeModal );

		// Close when clicking the dark area outside the modal box.
		modal.addEventListener( 'click', function ( e ) {
			if ( e.target === modal ) {
				closeModal();
			}
		} );

		// Close on the Escape key.
		document.addEventListener( 'keydown', function ( e ) {
			if ( 'Escape' === e.key && ! modal.hidden ) {
				closeModal();
			}
		} );

		// --- Step 3: file form submitted ---------------------------------
		fileForm.addEventListener( 'submit', function ( e ) {
			e.preventDefault();
			setMessage( uploadMsg, '', '' );

			if ( ! fileInput.files || ! fileInput.files.length ) {
				setMessage( uploadMsg, 'Please select a file.', 'gdu-error' );
				return;
			}

			// Prevent duplicate submissions while uploading.
			uploadBtn.disabled = true;
			setMessage( uploadMsg, 'Uploading...', 'gdu-loading' );

			var data = new FormData();
			data.append( 'action', 'gdu_upload_file' );
			data.append( 'nonce', gduData.nonce );
			data.append( 'email', visitorEmail );
			data.append( 'file', fileInput.files[0] );

			fetch( gduData.ajaxUrl, { method: 'POST', body: data, credentials: 'same-origin' } )
				.then( function ( r ) { return r.json(); } )
				.then( function ( res ) {
					uploadBtn.disabled = false;
					if ( res && res.success ) {
						setMessage( uploadMsg, res.data.message || 'File uploaded successfully.', 'gdu-success' );
						fileForm.reset();
						// Close the modal shortly after a successful upload.
						setTimeout( closeModal, 1500 );
					} else {
						var msg = ( res && res.data && res.data.message ) || 'Unable to upload the file. Please try again.';
						setMessage( uploadMsg, msg, 'gdu-error' );
					}
				} )
				.catch( function () {
					uploadBtn.disabled = false;
					setMessage( uploadMsg, 'Unable to upload the file. Please try again.', 'gdu-error' );
				} );
		} );
	}

	// Helper: set a message element's text and style class.
	function setMessage( el, text, cls ) {
		if ( ! el ) {
			return;
		}
		el.textContent = text;
		el.className = el.className.replace( /\bgdu-(error|success|loading)\b/g, '' ).trim();
		if ( cls ) {
			el.className = ( el.className + ' ' + cls ).trim();
		}
	}
} )();
