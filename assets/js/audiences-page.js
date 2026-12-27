/**
 * Audiences management page interactions.
 *
 * Handles audience card accordion, add new audience, delete confirmation,
 * live name updates, and incremental audience generation progress.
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

	/**
	 * Toggle an audience card open or closed.
	 *
	 * @param {HTMLElement} audience The audience card element.
	 * @param {boolean}     open     Whether to open or close.
	 */
	function toggleAudience( audience, open ) {
		const header = audience.querySelector( '.pwseo-audience__header' );
		const panel = audience.querySelector( '.pwseo-audience__panel' );

		if ( ! header || ! panel ) {
			return;
		}

		header.setAttribute( 'aria-expanded', open ? 'true' : 'false' );

		if ( open ) {
			panel.removeAttribute( 'hidden' );
		} else {
			panel.setAttribute( 'hidden', '' );
		}
	}

	/**
	 * Initialize audience card accordion behavior.
	 */
	function initAudienceAccordion() {
		document.addEventListener( 'click', function ( e ) {
			const header = e.target.closest( '.pwseo-audience__header' );
			if ( ! header ) {
				return;
			}

			const audience = header.closest( '.pwseo-audience' );
			if ( ! audience ) {
				return;
			}

			const isExpanded =
				header.getAttribute( 'aria-expanded' ) === 'true';
			toggleAudience( audience, ! isExpanded );
		} );

		// Scroll to hash on load.
		const hash = window.location.hash.replace( '#', '' );
		if ( hash ) {
			const target = document.getElementById( hash );
			if ( target && target.classList.contains( 'pwseo-audience' ) ) {
				toggleAudience( target, true );
				target.scrollIntoView( { behavior: 'smooth', block: 'start' } );
			}
		}
	}

	/**
	 * Clone the audience template and append it to the list (or show it standalone).
	 */
	function addAudience() {
		const template = document.getElementById( 'pwseo-audience-template' );
		if ( ! template ) {
			return;
		}

		const clone = template.content.cloneNode( true );
		const card = clone.querySelector( '.pwseo-audience' );

		// Append to existing list, or create one if empty state is shown.
		let list = document.querySelector( '.pwseo-audiences-list' );
		if ( ! list ) {
			// Replace the empty-state container with a new list.
			const empty = document.querySelector( '.pwseo-audiences-empty' );
			list = document.createElement( 'div' );
			list.className = 'pwseo-audiences-list';

			if ( empty ) {
				empty.replaceWith( list );
			} else {
				// Insert before the template element.
				template.parentNode.insertBefore( list, template );
			}
		}

		list.appendChild( clone );

		// Ensure the new card is visible and scroll to it now that it is in the live DOM.
		if ( card ) {
			toggleAudience( card, true );
			card.scrollIntoView( { behavior: 'smooth', block: 'start' } );
		}
	}

	/**
	 * Initialize the "Add Audience" button.
	 */
	function initAddAudience() {
		document.addEventListener( 'click', function ( e ) {
			const btn = e.target.closest( '#pwseo-add-audience' );
			if ( ! btn ) {
				return;
			}

			e.preventDefault();
			addAudience();
		} );
	}

	/**
	 * Initialize delete confirmation for audience delete links.
	 */
	function initDeleteConfirm() {
		document.addEventListener( 'click', function ( e ) {
			const deleteLink = e.target.closest( '.pwseo-audience__delete' );
			if ( ! deleteLink ) {
				return;
			}

			const message = deleteLink.getAttribute( 'data-confirm' );
			if ( message && ! requestConfirmation( message ) ) {
				e.preventDefault();
			}
		} );
	}

	/**
	 * Update the audience card header name in real time as the user types.
	 */
	function initLiveNameUpdate() {
		document.addEventListener( 'input', function ( e ) {
			const input = e.target.closest( '.pwseo-audience__name-input' );
			if ( ! input ) {
				return;
			}

			const card = input.closest( '.pwseo-audience' );
			const nameEl =
				card && card.querySelector( '.pwseo-audience__name' );

			if ( nameEl ) {
				nameEl.textContent = input.value || 'New Audience';
			}
		} );
	}

	/**
	 * Replace numbered placeholders in a localized string.
	 *
	 * @param {string} template Localized template.
	 * @param {Array}  values   Replacement values.
	 * @return {string} Formatted string.
	 */
	function formatTemplate( template, values ) {
		let formatted = template || '';

		values.forEach( function ( value, index ) {
			formatted = formatted.replace(
				new RegExp( '%' + ( index + 1 ) + '\\$[sd]', 'g' ),
				String( value )
			);
		} );

		return formatted;
	}

	/**
	 * Update a generator summary value.
	 *
	 * @param {HTMLElement} shell Generator shell.
	 * @param {string}      key   Progress key.
	 * @param {number}      value Progress value.
	 */
	function setProgressValue( shell, key, value ) {
		const el = shell.querySelector( '[data-pwseo-progress="' + key + '"]' );

		if ( el ) {
			el.textContent = String( value );
		}
	}

	/**
	 * Set the generator status message.
	 *
	 * @param {HTMLElement} shell   Generator shell.
	 * @param {string}      message Status message.
	 */
	function setGeneratorStatus( shell, message ) {
		const status = shell.querySelector( '[data-pwseo-generator-status]' );

		if ( status ) {
			status.textContent = message;
		}
	}

	/**
	 * Surface an API error within the generator result area.
	 *
	 * @param {HTMLElement} shell   Generator shell.
	 * @param {string}      message Error message.
	 */
	function setGeneratorError( shell, message ) {
		const errorBox = shell.querySelector( '[data-pwseo-generator-error]' );

		if ( ! errorBox ) {
			return;
		}

		if ( message ) {
			errorBox.textContent = message;
			errorBox.removeAttribute( 'hidden' );
		} else {
			errorBox.textContent = '';
			errorBox.setAttribute( 'hidden', '' );
		}
	}

	/**
	 * Get the current generator i18n config.
	 *
	 * @return {Object} Localized generator strings.
	 */
	function getGeneratorI18n() {
		return (
			( window.pwseoAudiencesPage && window.pwseoAudiencesPage.i18n ) ||
			{}
		);
	}

	/**
	 * Build result details text for a response row.
	 *
	 * @param {Object} row Result row payload.
	 * @return {string} Result details text.
	 */
	function getRowDetails( row ) {
		const i18n = getGeneratorI18n();

		if ( 'success' === row.status ) {
			return formatTemplate(
				i18n.savedAudienceDetails || 'Saved "%1$s" as %2$s.',
				[ row.name || '', row.audience_id || '' ]
			);
		}

		if ( 'failed' === row.status ) {
			return (
				row.message ||
				i18n.requestFailed ||
				'Could not continue audience generation.'
			);
		}

		return i18n.pendingDetails || 'Waiting to generate…';
	}

	/**
	 * Update a single result row in the UI.
	 *
	 * @param {HTMLElement} shell Generator shell.
	 * @param {Object}      row   Result row payload.
	 */
	function updateResultRow( shell, row ) {
		const rowEl = shell.querySelector(
			'[data-pwseo-result-row][data-index="' + row.index + '"]'
		);
		const i18n = getGeneratorI18n();
		let statusText = i18n.queued || 'Queued';

		if ( ! rowEl ) {
			return;
		}

		rowEl.classList.remove( 'is-pending', 'is-success', 'is-failed' );

		if ( 'success' === row.status ) {
			rowEl.classList.add( 'is-success' );
			statusText = i18n.created || 'Created';
		} else if ( 'failed' === row.status ) {
			rowEl.classList.add( 'is-failed' );
			statusText = i18n.failed || 'Failed';
		} else {
			rowEl.classList.add( 'is-pending' );
		}

		const statusEl = rowEl.querySelector( '[data-pwseo-row-status]' );
		const detailsEl = rowEl.querySelector( '[data-pwseo-row-details]' );

		if ( statusEl ) {
			statusEl.textContent = statusText;
		}

		if ( detailsEl ) {
			detailsEl.textContent = getRowDetails( row );
		}
	}

	/**
	 * Update generator counts and status after a REST step.
	 *
	 * @param {HTMLElement} shell    Generator shell.
	 * @param {Object}      progress Progress payload.
	 */
	function updateGeneratorProgress( shell, progress ) {
		const i18n = getGeneratorI18n();
		const requested = progress.requested || 0;
		const nextIndex = progress.next_index || progress.completed + 1;

		setProgressValue( shell, 'requested', requested );
		setProgressValue( shell, 'completed', progress.completed || 0 );
		setProgressValue( shell, 'created', progress.created || 0 );
		setProgressValue( shell, 'failed', progress.failed || 0 );

		if ( progress.is_complete ) {
			shell.setAttribute( 'data-is-complete', '1' );
			setGeneratorStatus(
				shell,
				i18n.completeStatus || 'Audience generation complete.'
			);
			return;
		}

		setGeneratorStatus(
			shell,
			formatTemplate(
				i18n.processingStatus || 'Generating audience %1$s of %2$s…',
				[
					String(
						Math.min(
							Math.max( nextIndex, 1 ),
							Math.max( requested, 1 )
						)
					),
					String( Math.max( requested, 1 ) ),
				]
			)
		);
	}

	/**
	 * Extract a user-facing error message from a failed REST response.
	 *
	 * @param {unknown} error Error payload.
	 * @return {string} User-facing error message.
	 */
	function getGeneratorErrorMessage( error ) {
		if ( error && 'object' === typeof error ) {
			if ( error.message ) {
				return error.message;
			}

			if ( error.data && error.data.message ) {
				return error.data.message;
			}
		}

		if ( 'string' === typeof error && error ) {
			return error;
		}

		const i18n = getGeneratorI18n();

		return (
			i18n.unexpectedError ||
			'An unexpected error occurred while generating audiences.'
		);
	}

	/**
	 * Request and process one generator step.
	 *
	 * @param {HTMLElement} shell Generator shell.
	 */
	function processGeneratorStep( shell ) {
		const config = window.pwseoAudiencesPage || {};
		const token = shell.getAttribute( 'data-run-token' );

		if ( ! token || ! config.stepEndpoint || ! config.restNonce ) {
			return;
		}

		if (
			'1' === shell.getAttribute( 'data-is-complete' ) ||
			'1' === shell.getAttribute( 'data-is-processing' )
		) {
			return;
		}

		shell.setAttribute( 'data-is-processing', '1' );
		setGeneratorError( shell, '' );

		window
			.fetch( config.stepEndpoint, {
				method: 'POST',
				credentials: 'same-origin',
				headers: {
					'Content-Type': 'application/json',
					'X-WP-Nonce': config.restNonce,
				},
				body: JSON.stringify( { token } ),
			} )
			.then( function ( response ) {
				return response
					.json()
					.catch( function () {
						return {};
					} )
					.then( function ( data ) {
						if ( ! response.ok ) {
							throw data;
						}

						return data;
					} );
			} )
			.then( function ( data ) {
				if ( data.progress ) {
					updateGeneratorProgress( shell, data.progress );
				}

				if ( Array.isArray( data.latest_rows ) ) {
					data.latest_rows.forEach( function ( row ) {
						updateResultRow( shell, row );
					} );
				}

				if ( data.progress && ! data.progress.is_complete ) {
					window.setTimeout( function () {
						processGeneratorStep( shell );
					}, 0 );
				}
			} )
			.catch( function ( error ) {
				setGeneratorError( shell, getGeneratorErrorMessage( error ) );
			} )
			.finally( function () {
				shell.setAttribute( 'data-is-processing', '0' );
			} );
	}

	/**
	 * Bootstrap the live generator screen.
	 */
	function initGenerator() {
		const shell = document.querySelector(
			'[data-pwseo-audience-generator]'
		);

		if ( ! shell ) {
			return;
		}

		if ( '1' === shell.getAttribute( 'data-is-complete' ) ) {
			return;
		}

		processGeneratorStep( shell );
	}

	// Bootstrap.
	document.addEventListener( 'DOMContentLoaded', function () {
		initAudienceAccordion();
		initAddAudience();
		initDeleteConfirm();
		initLiveNameUpdate();
		initGenerator();
	} );
} )();
