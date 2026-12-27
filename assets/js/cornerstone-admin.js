/**
 * Cornerstone Content — admin list table integration.
 *
 * Handles the popup for assigning cornerstone categories and the
 * red star indicator next to cornerstone post titles.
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

	/**
	 * Initialise once the DOM is ready.
	 */
	function init() {
		addStarsToRows();
		document.addEventListener( 'click', handleDocumentClick );
	}

	/* ------------------------------------------------------------------
	 * Star indicator
	 * ----------------------------------------------------------------*/

	/**
	 * Walk every cornerstone toggle link on the page and inject a star
	 * element next to the post title when terms are assigned.
	 */
	function addStarsToRows() {
		const links = document.querySelectorAll( '.pwseo-cornerstone-toggle' );

		for ( let i = 0; i < links.length; i++ ) {
			const link = links[ i ];
			const termStr = link.getAttribute( 'data-terms' );

			if ( termStr ) {
				const ids = termStr.split( ',' ).map( Number );
				const names = getTermNames( ids );

				renderStar( link.getAttribute( 'data-post-id' ), names );
			}
		}
	}

	/**
	 * Resolve an array of term IDs to their human-readable names.
	 *
	 * @param {number[]} ids Term IDs.
	 * @return {string[]} Matching term names.
	 */
	function getTermNames( ids ) {
		const names = [];

		for ( let i = 0; i < config.terms.length; i++ ) {
			if ( ids.indexOf( config.terms[ i ].id ) !== -1 ) {
				names.push( config.terms[ i ].name );
			}
		}

		return names;
	}

	/**
	 * Insert (or remove) the star element next to a post title.
	 *
	 * @param {string|number} postId    Post ID.
	 * @param {string[]}      termNames Assigned term names (empty = remove).
	 */
	function renderStar( postId, termNames ) {
		const row = document.getElementById( 'post-' + postId );

		if ( ! row ) {
			return;
		}

		// Remove any existing star.
		const existing = row.querySelector( '.pwseo-cornerstone-star' );

		if ( existing ) {
			existing.remove();
		}

		if ( ! termNames.length ) {
			row.classList.remove( 'pwseo-is-cornerstone', 'pwseo-star-ready' );
			return;
		}

		row.classList.add( 'pwseo-is-cornerstone', 'pwseo-star-ready' );

		const titleLink = row.querySelector( '.row-title' );

		if ( ! titleLink ) {
			return;
		}

		const star = document.createElement( 'span' );
		star.className = 'pwseo-cornerstone-star';
		star.textContent = ' \u2605';
		star.title = termNames.join( ', ' );

		titleLink.parentNode.insertBefore( star, titleLink.nextSibling );
	}

	/* ------------------------------------------------------------------
	 * Document click handler
	 * ----------------------------------------------------------------*/

	/**
	 * Central click handler: opens / closes the popup and handles
	 * outside-click dismissal.
	 *
	 * @param {MouseEvent} e
	 */
	function handleDocumentClick( e ) {
		const toggle = e.target.closest( '.pwseo-cornerstone-toggle' );

		if ( toggle ) {
			e.preventDefault();
			togglePopup( toggle );
			return;
		}

		// Click outside the popup — close it.
		if ( activePopup && ! activePopup.contains( e.target ) ) {
			closePopup();
		}
	}

	/* ------------------------------------------------------------------
	 * Popup
	 * ----------------------------------------------------------------*/

	/**
	 * Open the popup for the given toggle link, or close the currently
	 * open one if it belongs to the same post.
	 *
	 * @param {HTMLElement} link Row-action toggle link.
	 */
	function togglePopup( link ) {
		const postId = parseInt( link.getAttribute( 'data-post-id' ), 10 );

		if ( activePopup && activePopup._pwseoPostId === postId ) {
			closePopup();
			return;
		}

		closePopup();
		showPopup( link, postId );
	}

	/**
	 * Build and display the cornerstone category popup.
	 *
	 * @param {HTMLElement} link   The toggle link element.
	 * @param {number}      postId Post ID.
	 */
	function showPopup( link, postId ) {
		const currentTerms = link.getAttribute( 'data-terms' )
			? link.getAttribute( 'data-terms' ).split( ',' ).map( Number )
			: [];

		const popup = document.createElement( 'div' );
		popup.className = 'pwseo-cornerstone-popup';
		popup._pwseoPostId = postId;

		// Title.
		const title = document.createElement( 'div' );
		title.className = 'pwseo-cornerstone-popup__title';
		title.textContent = config.i18n.title;
		popup.appendChild( title );

		// Term checkboxes.
		const list = document.createElement( 'div' );
		list.className = 'pwseo-cornerstone-popup__list';

		for ( let i = 0; i < config.terms.length; i++ ) {
			const term = config.terms[ i ];
			const label = document.createElement( 'label' );
			label.className = 'pwseo-cornerstone-popup__item';

			const checkbox = document.createElement( 'input' );
			checkbox.type = 'checkbox';
			checkbox.value = term.id;

			if ( currentTerms.indexOf( term.id ) !== -1 ) {
				checkbox.checked = true;
			}

			label.appendChild( checkbox );
			label.appendChild( document.createTextNode( ' ' + term.name ) );
			list.appendChild( label );
		}

		popup.appendChild( list );

		// Buttons.
		const buttons = document.createElement( 'div' );
		buttons.className = 'pwseo-cornerstone-popup__buttons';

		const saveBtn = document.createElement( 'button' );
		saveBtn.type = 'button';
		saveBtn.className =
			'button button-primary pwseo-cornerstone-popup__save';
		saveBtn.textContent = config.i18n.save;
		saveBtn.addEventListener( 'click', function () {
			saveCornerstone( postId, popup, link );
		} );
		buttons.appendChild( saveBtn );

		if ( currentTerms.length ) {
			const removeBtn = document.createElement( 'button' );
			removeBtn.type = 'button';
			removeBtn.className =
				'button button-link-delete pwseo-cornerstone-popup__remove';
			removeBtn.textContent = config.i18n.remove;
			removeBtn.addEventListener( 'click', function () {
				const cbs = popup.querySelectorAll( 'input[type="checkbox"]' );

				for ( let j = 0; j < cbs.length; j++ ) {
					cbs[ j ].checked = false;
				}

				saveCornerstone( postId, popup, link );
			} );
			buttons.appendChild( removeBtn );
		}

		popup.appendChild( buttons );

		// Position: fixed, anchored above the toggle link.
		const rect = link.getBoundingClientRect();

		popup.style.position = 'fixed';
		popup.style.left = rect.left + 'px';
		popup.style.bottom = window.innerHeight - rect.top + 4 + 'px';

		document.body.appendChild( popup );

		// Ensure popup is visible within the viewport.
		const popupRect = popup.getBoundingClientRect();

		if ( popupRect.top < 0 ) {
			// Not enough space above — show below instead.
			popup.style.bottom = 'auto';
			popup.style.top = rect.bottom + 4 + 'px';
		}

		if ( popupRect.right > window.innerWidth ) {
			popup.style.left = 'auto';
			popup.style.right = '8px';
		}

		activePopup = popup;
	}

	/**
	 * Close and remove the active popup.
	 */
	function closePopup() {
		if ( activePopup ) {
			activePopup.remove();
			activePopup = null;
		}
	}

	/* ------------------------------------------------------------------
	 * AJAX save
	 * ----------------------------------------------------------------*/

	/**
	 * Persist cornerstone term assignments via AJAX.
	 *
	 * @param {number}      postId Post ID.
	 * @param {HTMLElement} popup  The popup element.
	 * @param {HTMLElement} link   The original toggle link.
	 */
	function saveCornerstone( postId, popup, link ) {
		const checkboxes = popup.querySelectorAll(
			'input[type="checkbox"]:checked'
		);
		const termIds = [];

		for ( let i = 0; i < checkboxes.length; i++ ) {
			termIds.push( parseInt( checkboxes[ i ].value, 10 ) );
		}

		const saveBtn = popup.querySelector( '.pwseo-cornerstone-popup__save' );

		if ( saveBtn ) {
			saveBtn.disabled = true;
			saveBtn.textContent = '\u2026';
		}

		const formData = new FormData();
		formData.append( 'action', 'pwseo_save_cornerstone' );
		formData.append( 'nonce', config.nonce );
		formData.append( 'post_id', postId );

		for ( let j = 0; j < termIds.length; j++ ) {
			formData.append( 'term_ids[]', termIds[ j ] );
		}

		fetch( config.ajaxUrl, {
			method: 'POST',
			credentials: 'same-origin',
			body: formData,
		} )
			.then( function ( response ) {
				return response.json();
			} )
			.then( function ( data ) {
				if ( data.success ) {
					const d = data.data;

					// Update the data attribute on the toggle link.
					link.setAttribute( 'data-terms', d.term_ids.join( ',' ) );

					// Update the star.
					renderStar( postId, d.term_names );
				}

				closePopup();
			} )
			.catch( function () {
				closePopup();
			} );
	}

	/* ------------------------------------------------------------------
	 * Boot
	 * ----------------------------------------------------------------*/

	if ( 'loading' === document.readyState ) {
		document.addEventListener( 'DOMContentLoaded', init );
	} else {
		init();
	}
} )();
