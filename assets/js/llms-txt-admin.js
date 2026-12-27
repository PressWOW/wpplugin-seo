/**
 * LLMs.txt AI generation button handler.
 *
 * @package
 */
( function () {
	'use strict';

	/**
	 * Request confirmation through the browser's native confirmation dialog.
	 *
	 * @param {string} message Confirmation message.
	 * @return {boolean} Whether the user confirmed the action.
	 */
	function requestConfirmation( message ) {
		const confirmation = window.confirm.bind( window );
		return confirmation( message );
	}

	document.addEventListener( 'DOMContentLoaded', function () {
		const button = document.getElementById( 'pwseo-llms-txt-generate' );
		const textarea = document.getElementById( 'pwseo-llms-txt-content' );

		if ( ! button || ! textarea ) {
			return;
		}

		const spinner = document.getElementById( 'pwseo-llms-txt-spinner' );

		/**
		 * Show an error beside the textarea using native form validation.
		 *
		 * @param {string} message Error message.
		 */
		function showError( message ) {
			textarea.setCustomValidity( message );
			textarea.reportValidity();
		}

		button.addEventListener( 'click', function () {
			if (
				textarea.value.trim() &&
				! requestConfirmation( pwseoLlmsTxt.i18n.confirm )
			) {
				return;
			}

			textarea.setCustomValidity( '' );
			button.disabled = true;

			if ( spinner ) {
				spinner.classList.add( 'is-active' );
			}

			const data = new FormData();
			data.append( 'action', 'pwseo_generate_llms_txt' );
			data.append( 'nonce', pwseoLlmsTxt.nonce );

			fetch( pwseoLlmsTxt.ajaxUrl, {
				method: 'POST',
				credentials: 'same-origin',
				body: data,
			} )
				.then( function ( response ) {
					return response.json();
				} )
				.then( function ( result ) {
					if (
						result.success &&
						result.data &&
						result.data.content
					) {
						textarea.value = result.data.content;
					} else {
						const message =
							result.data && typeof result.data === 'string'
								? result.data
								: pwseoLlmsTxt.i18n.error;
						showError( message );
					}
				} )
				.catch( function () {
					showError( pwseoLlmsTxt.i18n.error );
				} )
				.finally( function () {
					button.disabled = false;

					if ( spinner ) {
						spinner.classList.remove( 'is-active' );
					}
				} );
		} );
	} );
} )();
