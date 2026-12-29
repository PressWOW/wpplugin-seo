/**
 * Audiences management page interactions.
 *
 * @package
 */

( function () {
	'use strict';

	const ui =
		( typeof window !== 'undefined' && window.pwseoAdminUi ) ||
		( typeof require === 'function' ? require( './admin-ui.js' ) : null );
	if ( ! ui ) {
		return;
	}

	const getI18n = () => window.pwseoAudiencesPage?.i18n || {};
	const format = ( tpl, vals ) =>
		vals.reduce(
			( out, val, idx ) =>
				out.replace(
					new RegExp( `%${ idx + 1 }\\$[sd]`, 'g' ),
					String( val )
				),
			tpl || ''
		);

	function updateResultRow( shell, row ) {
		const rowEl = shell.querySelector(
			`[data-pwseo-result-row][data-index="${ row.index }"]`
		);
		if ( ! rowEl ) {
			return;
		}
		const i18n = getI18n();
		const meta = {
			success: [
				'is-success',
				i18n.created || 'Created',
				format( i18n.savedAudienceDetails || 'Saved "%1$s" as %2$s.', [
					row.name || '',
					row.audience_id || '',
				] ),
			],
			failed: [
				'is-failed',
				i18n.failed || 'Failed',
				row.message ||
					i18n.requestFailed ||
					'Could not continue audience generation.',
			],
		}[ row.status ] || [
			'is-pending',
			i18n.queued || 'Queued',
			i18n.pendingDetails || 'Waiting to generate…',
		];

		rowEl.classList.remove( 'is-pending', 'is-success', 'is-failed' );
		rowEl.classList.add( meta[ 0 ] );
		const setText = ( sel, text ) => {
			const node = rowEl.querySelector( sel );
			if ( node ) {
				node.textContent = text;
			}
		};
		setText( '[data-pwseo-row-status]', meta[ 1 ] );
		setText( '[data-pwseo-row-details]', meta[ 2 ] );
	}

	function updateProgress( shell, progress ) {
		const i18n = getI18n();
		const req = Math.max( progress.requested || 0, 1 );
		const next = Math.min(
			Math.max( progress.next_index || progress.completed + 1, 1 ),
			req
		);

		for ( const key of [ 'requested', 'completed', 'created', 'failed' ] ) {
			const node = shell.querySelector(
				`[data-pwseo-progress="${ key }"]`
			);
			if ( node ) {
				node.textContent = String( progress[ key ] || 0 );
			}
		}

		if ( progress.is_complete ) {
			shell.dataset.isComplete = '1';
		}
		const statusEl = shell.querySelector( '[data-pwseo-generator-status]' );
		if ( statusEl ) {
			statusEl.textContent = progress.is_complete
				? i18n.completeStatus || 'Audience generation complete.'
				: format(
						i18n.processingStatus ||
							'Generating audience %1$s of %2$s…',
						[ next, req ]
					);
		}
	}

	function setError( shell, message ) {
		const box = shell.querySelector( '[data-pwseo-generator-error]' );
		if ( box ) {
			box.textContent = message || '';
			box.hidden = ! message;
		}
	}

	async function processStep( shell ) {
		const cfg = window.pwseoAudiencesPage || {};
		const token = shell.dataset.runToken;
		if (
			! token ||
			! cfg.stepEndpoint ||
			! cfg.restNonce ||
			shell.dataset.isComplete === '1' ||
			shell.dataset.isProcessing === '1'
		) {
			return;
		}

		shell.dataset.isProcessing = '1';
		setError( shell, '' );
		try {
			const res = await window.fetch( cfg.stepEndpoint, {
				method: 'POST',
				credentials: 'same-origin',
				headers: {
					'Content-Type': 'application/json',
					'X-WP-Nonce': cfg.restNonce,
				},
				body: JSON.stringify( { token } ),
			} );
			const data = await res.json().catch( () => ( {} ) );
			if ( ! res.ok ) {
				throw data;
			}
			if ( data.progress ) {
				updateProgress( shell, data.progress );
			}
			data.latest_rows?.forEach( ( r ) => updateResultRow( shell, r ) );
			if ( data.progress && ! data.progress.is_complete ) {
				window.setTimeout( () => processStep( shell ), 0 );
			}
		} catch ( error ) {
			setError(
				shell,
				error?.message ||
					error?.data?.message ||
					( typeof error === 'string' && error ) ||
					getI18n().unexpectedError ||
					'An unexpected error occurred while generating audiences.'
			);
		} finally {
			shell.dataset.isProcessing = '0';
		}
	}

	let cloneSeq = 0;

	function initAudienceCard( card ) {
		const tempId = `new_${ Date.now() }_${ ++cloneSeq }`;
		card.id = `aud-${ tempId }`;
		card.dataset.pwseoAudience = '';
		card.querySelectorAll( '[id*="-new-"], [for*="-new-"]' ).forEach(
			( node ) => {
				for ( const attr of [ 'id', 'for' ] ) {
					const val = node.getAttribute( attr );
					if ( val?.includes( '-new-' ) ) {
						node.setAttribute(
							attr,
							val.replace( '-new-', `-${ tempId }-` )
						);
					}
				}
			}
		);
		ui.togglePanel( card, 'pwseo-audience', true );
	}

	function init() {
		ui.bindAccordion( 'pwseo-audience', { hash: true } );
		ui.bindDeleteConfirm( '.pwseo-audience__delete' );
		ui.bindTemplateAdd(
			'#pwseo-add-audience',
			'pwseo-audience-template',
			'audience',
			initAudienceCard
		);

		ui.on( 'audiences-input', 'input', ( { target } ) => {
			const input = target.closest( '.pwseo-audience__name-input' );
			const name = input
				?.closest( '.pwseo-audience' )
				?.querySelector( '.pwseo-audience__name' );
			if ( name ) {
				name.textContent = input.value || 'New Audience';
			}
		} );

		const shell = document.querySelector(
			'[data-pwseo-audience-generator]'
		);
		if ( shell && shell.dataset.isComplete !== '1' ) {
			processStep( shell );
		}
	}

	ui.onReady( init );
} )();
