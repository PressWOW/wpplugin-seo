/**
 * Shared admin UI helpers for SEO Settings, Locations, and Audiences pages.
 *
 * @package
 */

( function () {
	'use strict';

	const BOUND = Symbol.for( 'pwseoAdminUiBound' );

	const onReady = ( fn ) =>
		document.readyState === 'loading'
			? document.addEventListener( 'DOMContentLoaded', fn )
			: fn();

	const bindOnce = ( key, fn ) => {
		const bound = ( document[ BOUND ] ||= new Set() );
		if ( ! bound.has( key ) ) {
			bound.add( key );
			fn();
		}
	};

	const on = ( key, type, fn ) =>
		bindOnce( key, () => document.addEventListener( type, fn ) );

	const show = ( node, visible ) => {
		if ( node ) {
			node.style.display = visible ? '' : 'none';
		}
	};

	function el( tag, attrs = {}, ...children ) {
		const node = document.createElement( tag );
		for ( const [ key, val ] of Object.entries( attrs ) ) {
			if ( key === 'dataset' ) {
				Object.assign( node.dataset, val );
			} else if ( key in node ) {
				node[ key ] = val;
			} else {
				node.setAttribute( key, val );
			}
		}
		node.append( ...children );
		return node;
	}

	function togglePanel( container, prefix, open ) {
		const header = container?.querySelector( `.${ prefix }__header` );
		const panel = container?.querySelector( `.${ prefix }__panel` );
		if ( header && panel ) {
			header.setAttribute( 'aria-expanded', open ? 'true' : 'false' );
			panel.hidden = ! open;
		}
	}

	function bindAccordion( prefix, { card, hash, onToggle } = {} ) {
		const cardSel = card || `.${ prefix }`;
		on( `acc:${ prefix }`, 'click', ( event ) => {
			const header = event.target.closest( `.${ prefix }__header` );
			const item = header?.closest( cardSel );
			if ( ! item ) {
				return;
			}
			const open = header.getAttribute( 'aria-expanded' ) !== 'true';
			togglePanel( item, prefix, open );
			onToggle?.( item, open );
		} );

		const id = hash ? window.location.hash.slice( 1 ) : '';
		const target = id ? document.getElementById( id ) : null;
		if ( target?.matches( cardSel ) ) {
			togglePanel( target, prefix, true );
			target.scrollIntoView( { behavior: 'smooth', block: 'start' } );
		}
	}

	function bindMediaPicker() {
		on( 'media-picker', 'click', ( event ) => {
			const btn = event.target.closest(
				'.pwseo-media-picker__select, .pwseo-media-picker__remove'
			);
			const picker = btn?.closest( '.pwseo-media-picker' );
			if ( ! picker ) {
				return;
			}
			const input =
				picker.querySelector( 'input[type="hidden"]' ) ||
				document.getElementById( picker.dataset.target || '' );
			const preview = picker.querySelector(
				'.pwseo-media-picker__preview'
			);
			const selectBtn = picker.querySelector(
				'.pwseo-media-picker__select'
			);

			if ( btn.matches( '.pwseo-media-picker__remove' ) ) {
				if ( input ) {
					input.value = '0';
				}
				show( preview, false );
				show( selectBtn, true );
				return;
			}
			if ( ! input || ! window.wp?.media ) {
				return;
			}
			const frame = window.wp.media( {
				title: selectBtn?.textContent.trim() || 'Select Image',
				multiple: false,
				library: { type: 'image' },
			} );
			frame.on( 'select', () => {
				const att = frame.state().get( 'selection' ).first().toJSON();
				const img = picker.querySelector(
					'.pwseo-media-picker__image'
				);
				input.value = att.id;
				if ( img ) {
					img.src = att.url;
				}
				show( preview, true );
				show( selectBtn, false );
			} );
			frame.open();
		} );
	}

	function syncOverride( toggle ) {
		const parent = toggle.closest( '.pwseo-field' );
		const field = parent?.querySelector( '.pwseo-override-field' );
		if ( ! field ) {
			return;
		}
		show( field, toggle.checked );
		parent.querySelectorAll( '.pwseo-wp-default' ).forEach( ( node ) => {
			show( node, ! toggle.checked );
			if ( node.nextElementSibling?.tagName === 'IMG' ) {
				show( node.nextElementSibling, ! toggle.checked );
			}
		} );
	}

	function bindOverrideToggle() {
		document
			.querySelectorAll( '.pwseo-override-toggle:checked' )
			.forEach( syncOverride );
		on( 'override-toggle', 'change', ( event ) => {
			if ( event.target.classList?.contains( 'pwseo-override-toggle' ) ) {
				syncOverride( event.target );
			}
		} );
	}

	function bindDeleteConfirm( selector ) {
		on( `delete:${ selector }`, 'click', ( event ) => {
			const msg = event.target.closest( selector )?.dataset.confirm;
			// eslint-disable-next-line no-alert -- Intentional destructive-action confirmation.
			if ( msg && ! window.confirm( msg ) ) {
				event.preventDefault();
			}
		} );
	}

	function bindTemplateAdd( trigger, templateId, slug, onClone ) {
		on( `tpl:${ trigger }`, 'click', ( event ) => {
			if ( ! event.target.closest( trigger ) ) {
				return;
			}
			event.preventDefault();
			const template = document.getElementById( templateId );
			const clone = template?.content.cloneNode( true );
			const card = clone?.querySelector( `.pwseo-${ slug }` );
			if ( ! card ) {
				return;
			}
			onClone?.( card );

			const listClass = `pwseo-${ slug }s-list`;
			const empty = document.querySelector( `.pwseo-${ slug }s-empty` );
			let list = document.querySelector( `.${ listClass }` );
			if ( ! list ) {
				list = el( 'div', { className: listClass } );
				if ( empty ) {
					empty.replaceWith( list );
				} else {
					template.parentNode.insertBefore( list, template );
				}
			} else {
				empty?.remove();
			}
			list.appendChild( clone );
			card.scrollIntoView( { behavior: 'smooth', block: 'start' } );
		} );
	}

	const api = {
		onReady,
		on,
		show,
		el,
		togglePanel,
		bindAccordion,
		bindMediaPicker,
		bindOverrideToggle,
		bindDeleteConfirm,
		bindTemplateAdd,
	};
	if ( typeof window !== 'undefined' ) {
		window.pwseoAdminUi = api;
	}
	if ( typeof module !== 'undefined' && module.exports ) {
		module.exports = api;
	}
} )();
