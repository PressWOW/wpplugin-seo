/**
 * Cornerstone Content — admin list table popover & star indicator.
 *
 * @package
 */

( function () {
	'use strict';

	const config = window.pwseoCornerstone;
	if ( ! config ) {
		return;
	}

	let activePopup = null;
	const termMap = new Map( config.terms.map( ( t ) => [ t.id, t.name ] ) );
	const parseTerms = ( raw ) => ( raw ? raw.split( ',' ).map( Number ) : [] );
	const getTermNames = ( ids ) =>
		ids.map( ( id ) => termMap.get( id ) ).filter( Boolean );

	function el( tag, props, ...children ) {
		const node = Object.assign( document.createElement( tag ), props );
		node.append( ...children );
		return node;
	}

	function renderStar( postId, names ) {
		const row = document.getElementById( `post-${ postId }` );
		if ( ! row ) {
			return;
		}
		row.querySelector( '.pwseo-cornerstone-star' )?.remove();
		const active = names.length > 0;
		row.classList.toggle( 'pwseo-is-cornerstone', active );
		row.classList.toggle( 'pwseo-star-ready', active );
		if ( active ) {
			row.querySelector( '.row-title' )?.after(
				el( 'span', {
					className: 'pwseo-cornerstone-star',
					textContent: ' \u2605',
					title: names.join( ', ' ),
				} )
			);
		}
	}

	function closePopup() {
		activePopup?.hidePopover?.();
		activePopup?.remove();
		activePopup = null;
	}

	async function saveCornerstone( postId, popup, link ) {
		const saveBtn = popup.querySelector( '.pwseo-cornerstone-popup__save' );
		if ( saveBtn ) {
			saveBtn.disabled = true;
			saveBtn.textContent = '\u2026';
		}

		const body = new FormData();
		body.append( 'action', 'pwseo_save_cornerstone' );
		body.append( 'nonce', config.nonce );
		body.append( 'post_id', String( postId ) );
		const checked = popup.querySelectorAll(
			'input[type="checkbox"]:checked'
		);
		checked.forEach( ( cb ) =>
			body.append( 'term_ids[]', String( parseInt( cb.value, 10 ) ) )
		);

		try {
			const res = await fetch( config.ajaxUrl, {
				method: 'POST',
				credentials: 'same-origin',
				body,
			} );
			if ( res.ok ) {
				const data = await res.json();
				if ( data?.success ) {
					link.dataset.terms = data.data.term_ids.join( ',' );
					renderStar( postId, data.data.term_names );
				}
			}
		} catch {
			// Ignore network or JSON errors; popover closes in finally.
		} finally {
			closePopup();
		}
	}

	function showPopup( link, postId ) {
		const current = new Set( parseTerms( link.dataset.terms ) );
		const title = el( 'div', {
			className: 'pwseo-cornerstone-popup__title',
			textContent: config.i18n.title,
		} );
		const items = config.terms.map( ( t ) =>
			el(
				'label',
				{ className: 'pwseo-cornerstone-popup__item' },
				el( 'input', {
					type: 'checkbox',
					value: String( t.id ),
					checked: current.has( t.id ),
				} ),
				` ${ t.name }`
			)
		);
		const list = el(
			'div',
			{ className: 'pwseo-cornerstone-popup__list' },
			...items
		);
		const saveBtn = el( 'button', {
			type: 'button',
			className: 'button button-primary pwseo-cornerstone-popup__save',
			textContent: config.i18n.save,
		} );
		const buttons = el(
			'div',
			{ className: 'pwseo-cornerstone-popup__buttons' },
			saveBtn
		);
		const popup = el(
			'div',
			{ className: 'pwseo-cornerstone-popup', popover: 'manual' },
			title,
			list,
			buttons
		);
		popup.dataset.postId = String( postId );
		saveBtn.addEventListener( 'click', () =>
			saveCornerstone( postId, popup, link )
		);

		if ( current.size ) {
			const rmBtn = el( 'button', {
				type: 'button',
				className:
					'button button-link-delete pwseo-cornerstone-popup__remove',
				textContent: config.i18n.remove,
			} );
			rmBtn.addEventListener( 'click', () => {
				popup
					.querySelectorAll( 'input[type="checkbox"]' )
					.forEach( ( cb ) => {
						cb.checked = false;
					} );
				saveCornerstone( postId, popup, link );
			} );
			buttons.appendChild( rmBtn );
		}

		const rect = link.getBoundingClientRect();
		Object.assign( popup.style, {
			position: 'fixed',
			inset: 'auto',
			left: `${ rect.left }px`,
			bottom: `${ window.innerHeight - rect.top + 4 }px`,
		} );
		document.body.appendChild( popup );
		popup.showPopover();

		const popRect = popup.getBoundingClientRect();
		if ( popRect.top < 0 ) {
			Object.assign( popup.style, {
				bottom: 'auto',
				top: `${ rect.bottom + 4 }px`,
			} );
		}
		if ( popRect.right > window.innerWidth ) {
			Object.assign( popup.style, { left: 'auto', right: '8px' } );
		}
		activePopup = popup;
	}

	function init() {
		document
			.querySelectorAll( '.pwseo-cornerstone-toggle' )
			.forEach( ( link ) => {
				if ( link.dataset.terms ) {
					renderStar(
						link.dataset.postId,
						getTermNames( parseTerms( link.dataset.terms ) )
					);
				}
			} );
		document.addEventListener( 'click', ( event ) => {
			const toggle = event.target.closest( '.pwseo-cornerstone-toggle' );
			if ( toggle ) {
				event.preventDefault();
				const postId = parseInt( toggle.dataset.postId || '0', 10 );
				const wasSame =
					activePopup?.dataset.postId === String( postId );
				closePopup();
				if ( ! wasSame ) {
					showPopup( toggle, postId );
				}
				return;
			}
			if ( activePopup && ! activePopup.contains( event.target ) ) {
				closePopup();
			}
		} );
		document.addEventListener( 'keydown', ( event ) => {
			if ( event.key === 'Escape' && activePopup ) {
				closePopup();
			}
		} );
	}

	if ( document.readyState === 'loading' ) {
		document.addEventListener( 'DOMContentLoaded', init );
	} else {
		init();
	}
} )();
