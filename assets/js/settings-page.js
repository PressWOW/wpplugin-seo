/**
 * SEO settings page interactions (accordion, language tabs, social profiles,
 * media picker, schema/override toggles, and LLMs.txt AI generation).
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

	const STORAGE_KEY = 'pwseo_open_sections';
	const getOpenSections = () => {
		try {
			return JSON.parse( localStorage.getItem( STORAGE_KEY ) || '[]' );
		} catch {
			return [];
		}
	};

	const persistSection = ( section, open ) => {
		const slug = section.dataset.pwseoSection;
		const next = getOpenSections().filter( ( item ) => item !== slug );
		if ( open && slug ) {
			next.push( slug );
		}
		try {
			localStorage.setItem( STORAGE_KEY, JSON.stringify( next ) );
		} catch {
			// Ignore storage errors in restricted contexts.
		}
	};

	function handleLangTab( tab ) {
		const tabs = tab.closest( '.pwseo-lang-tabs' );
		const panels = tabs?.nextElementSibling;
		if ( ! panels ) {
			return;
		}
		const lang = tab.dataset.lang;
		tabs.querySelectorAll( '.pwseo-lang-tab' ).forEach( ( item ) =>
			item.classList.toggle( 'pwseo-lang-tab--active', item === tab )
		);
		panels
			.querySelectorAll( '.pwseo-lang-panel' )
			.forEach( ( panel ) =>
				panel.classList.toggle(
					'pwseo-lang-panel--active',
					panel.dataset.lang === lang
				)
			);
	}

	function handleSocialClick( btn ) {
		const wrap = btn.closest( '.pwseo-social-profiles' );
		const list = wrap?.querySelector( '.pwseo-social-profiles__list' );
		if ( ! list ) {
			return;
		}
		const select = wrap.querySelector( '.pwseo-social-profiles__select' );

		if ( btn.matches( '.pwseo-social-profiles__add-btn' ) ) {
			if ( ! select ) {
				return;
			}
			const platforms = JSON.parse( wrap.dataset.platforms || '{}' );
			const key = select.value;
			if ( ! key || ! platforms[ key ] ) {
				return;
			}
			const addWrap = wrap.querySelector( '.pwseo-social-profiles__add' );
			const removeBtn = ui.el(
				'button',
				{
					type: 'button',
					className: 'button pwseo-social-profiles__remove',
					'aria-label': 'Remove',
				},
				ui.el( 'span', { className: 'dashicons dashicons-no-alt' } )
			);
			list.appendChild(
				ui.el(
					'div',
					{
						className: 'pwseo-social-profiles__item',
						dataset: { platform: key },
					},
					ui.el( 'span', {
						className: 'pwseo-social-profiles__label',
						textContent: platforms[ key ],
					} ),
					ui.el( 'input', {
						type: 'url',
						name: `pwseo_social[${ key }]`,
						className: 'regular-text pwseo-social-profiles__url',
						placeholder: 'https://',
					} ),
					removeBtn
				)
			);
			select.querySelector( `option[value="${ key }"]` )?.remove();
			select.value = '';
			if ( select.options.length <= 1 ) {
				ui.show( addWrap, false );
			}
			return;
		}

		const item = btn.closest( '.pwseo-social-profiles__item' );
		const key = item?.dataset.platform;
		const platforms = JSON.parse( wrap.dataset.platforms || '{}' );
		if ( key && platforms[ key ] && select ) {
			select.appendChild(
				ui.el( 'option', { value: key, textContent: platforms[ key ] } )
			);
			ui.show(
				wrap.querySelector( '.pwseo-social-profiles__add' ),
				true
			);
		}
		item?.remove();
	}

	async function generateLlmsTxt() {
		const button = document.getElementById( 'pwseo-llms-txt-generate' );
		const textarea = document.getElementById( 'pwseo-llms-txt-content' );
		const cfg = window.pwseoLlmsTxt;
		if ( ! button || ! textarea || ! cfg ) {
			return;
		}
		if (
			textarea.value.trim() &&
			// eslint-disable-next-line no-alert -- Intentional confirmation before overwriting user Markdown.
			! window.confirm( cfg.i18n.confirm )
		) {
			return;
		}

		const spinner = document.getElementById( 'pwseo-llms-txt-spinner' );
		textarea.setCustomValidity( '' );
		button.disabled = true;
		spinner?.classList.add( 'is-active' );

		try {
			const res = await fetch( cfg.ajaxUrl, {
				method: 'POST',
				credentials: 'same-origin',
				body: new URLSearchParams( {
					action: 'pwseo_generate_llms_txt',
					nonce: cfg.nonce,
				} ),
			} );
			const result = await res.json();
			if ( result.success && result.data?.content ) {
				textarea.value = result.data.content;
			} else {
				textarea.setCustomValidity(
					typeof result.data === 'string'
						? result.data
						: cfg.i18n.error
				);
				textarea.reportValidity();
			}
		} catch {
			textarea.setCustomValidity( cfg.i18n.error );
			textarea.reportValidity();
		} finally {
			button.disabled = false;
			spinner?.classList.remove( 'is-active' );
		}
	}

	function handleChange( { target } ) {
		if ( target.matches( '.pwseo-site-represents-toggle' ) ) {
			ui.show(
				document.querySelector( '.pwseo-site-person-field' ),
				target.value === 'person'
			);
		} else if ( target.matches( '.pwseo-author-source-radio' ) ) {
			ui.show(
				document.querySelector( '.pwseo-schema-author-custom' ),
				target.value === 'custom'
			);
		} else if ( target.matches( '.pwseo-schema-type-toggle' ) ) {
			const type = target.dataset.type;
			const sel = `.pwseo-schema-default-select option[data-type="${ type }"]`;
			document.querySelectorAll( sel ).forEach( ( opt ) => {
				opt.disabled = ! target.checked;
				opt.hidden = ! target.checked;
				if ( ! target.checked && opt.parentElement.value === type ) {
					opt.parentElement.value = '';
				}
			} );
		}
	}

	function init() {
		ui.bindAccordion( 'pwseo-accordion', {
			card: '.pwseo-accordion__section',
			onToggle: persistSection,
		} );
		ui.bindMediaPicker();
		ui.bindOverrideToggle();

		const hash = window.location.hash.slice( 1 );
		const openSections = getOpenSections();
		document
			.querySelectorAll( '.pwseo-accordion__section' )
			.forEach( ( section ) => {
				const slug = section.dataset.pwseoSection;
				if ( hash ? hash === slug : openSections.includes( slug ) ) {
					ui.togglePanel( section, 'pwseo-accordion', true );
					persistSection( section, true );
				}
			} );
		if ( hash ) {
			document
				.getElementById( hash )
				?.scrollIntoView( { behavior: 'smooth', block: 'start' } );
		}

		ui.on( 'settings-click', 'click', ( { target } ) => {
			const tab = target.closest( '.pwseo-lang-tab' );
			if ( tab ) {
				handleLangTab( tab );
				return;
			}
			const socialBtn = target.closest(
				'.pwseo-social-profiles__add-btn, .pwseo-social-profiles__remove'
			);
			if ( socialBtn ) {
				handleSocialClick( socialBtn );
			} else if ( target.closest( '#pwseo-llms-txt-generate' ) ) {
				generateLlmsTxt();
			}
		} );
		ui.on( 'settings-change', 'change', handleChange );
		ui.on( 'settings-input', 'input', ( { target } ) => {
			if ( target.id === 'pwseo-llms-txt-content' ) {
				target.setCustomValidity( '' );
			}
		} );
	}

	ui.onReady( init );
} )();
