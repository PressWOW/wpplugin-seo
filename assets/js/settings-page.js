/**
 * SEO settings page accordion and language tabs.
 *
 * @package
 */

( function () {
	'use strict';

	const STORAGE_KEY = 'pwseo_open_sections';

	/**
	 * Get open sections from localStorage.
	 *
	 * @return {Array} Array of open section slugs.
	 */
	function getOpenSections() {
		try {
			const stored = localStorage.getItem( STORAGE_KEY );
			return stored ? JSON.parse( stored ) : [];
		} catch {
			return [];
		}
	}

	/**
	 * Save open sections to localStorage.
	 *
	 * @param {Array} sections Array of open section slugs.
	 */
	function saveOpenSections( sections ) {
		try {
			localStorage.setItem( STORAGE_KEY, JSON.stringify( sections ) );
		} catch {
			// Silent fail if localStorage unavailable.
		}
	}

	/**
	 * Toggle a section open or closed.
	 *
	 * @param {HTMLElement} section The accordion section element.
	 * @param {boolean}     open    Whether to open or close.
	 */
	function toggleSection( section, open ) {
		const header = section.querySelector( '.pwseo-accordion__header' );
		const panel = section.querySelector( '.pwseo-accordion__panel' );

		if ( ! header || ! panel ) {
			return;
		}

		header.setAttribute( 'aria-expanded', open ? 'true' : 'false' );

		if ( open ) {
			panel.removeAttribute( 'hidden' );
		} else {
			panel.setAttribute( 'hidden', '' );
		}

		// Update localStorage.
		const slug = section.getAttribute( 'data-pwseo-section' );
		const openSections = getOpenSections();
		const index = openSections.indexOf( slug );

		if ( open && index === -1 ) {
			openSections.push( slug );
		} else if ( ! open && index > -1 ) {
			openSections.splice( index, 1 );
		}

		saveOpenSections( openSections );
	}

	/**
	 * Initialize accordion behavior.
	 */
	function initAccordion() {
		const sections = document.querySelectorAll(
			'.pwseo-accordion__section'
		);
		const hash = window.location.hash.replace( '#', '' );
		const openSections = getOpenSections();

		sections.forEach( function ( section ) {
			const slug = section.getAttribute( 'data-pwseo-section' );
			const header = section.querySelector( '.pwseo-accordion__header' );

			// Determine initial state: URL hash takes priority, then localStorage.
			let shouldOpen = false;
			if ( hash && hash === slug ) {
				shouldOpen = true;
			} else if ( ! hash && openSections.indexOf( slug ) > -1 ) {
				shouldOpen = true;
			}

			if ( shouldOpen ) {
				toggleSection( section, true );
			}

			// Click handler.
			if ( header ) {
				header.addEventListener( 'click', function () {
					const isExpanded =
						header.getAttribute( 'aria-expanded' ) === 'true';
					toggleSection( section, ! isExpanded );
				} );
			}
		} );

		// Scroll to hash section if present.
		if ( hash ) {
			const target = document.getElementById( hash );
			if ( target ) {
				target.scrollIntoView( { behavior: 'smooth', block: 'start' } );
			}
		}
	}

	/**
	 * Initialize language tab switching.
	 */
	function initLanguageTabs() {
		const tabContainers = document.querySelectorAll( '.pwseo-lang-tabs' );

		tabContainers.forEach( function ( container ) {
			const panelContainer = container.nextElementSibling;

			if ( ! panelContainer ) {
				return;
			}

			const tabs = container.querySelectorAll( '.pwseo-lang-tab' );

			tabs.forEach( function ( tab ) {
				tab.addEventListener( 'click', function () {
					const lang = tab.getAttribute( 'data-lang' );

					// Update active tab.
					tabs.forEach( function ( t ) {
						t.classList.remove( 'pwseo-lang-tab--active' );
					} );
					tab.classList.add( 'pwseo-lang-tab--active' );

					// Update active panel.
					const panels =
						panelContainer.querySelectorAll( '.pwseo-lang-panel' );
					panels.forEach( function ( panel ) {
						if ( panel.getAttribute( 'data-lang' ) === lang ) {
							panel.classList.add( 'pwseo-lang-panel--active' );
						} else {
							panel.classList.remove(
								'pwseo-lang-panel--active'
							);
						}
					} );
				} );
			} );
		} );
	}

	/**
	 * Initialize social profiles add/remove behavior.
	 */
	function initSocialProfiles() {
		const containers = document.querySelectorAll(
			'.pwseo-social-profiles'
		);

		containers.forEach( function ( container ) {
			const list = container.querySelector(
				'.pwseo-social-profiles__list'
			);
			const select = container.querySelector(
				'.pwseo-social-profiles__select'
			);
			const addBtn = container.querySelector(
				'.pwseo-social-profiles__add-btn'
			);

			if ( ! list || ! addBtn || ! select ) {
				return;
			}

			const addSection = container.querySelector(
				'.pwseo-social-profiles__add'
			);
			const platforms = JSON.parse(
				container.getAttribute( 'data-platforms' ) || '{}'
			);

			// Add profile.
			addBtn.addEventListener( 'click', function () {
				const key = select.value;
				if ( ! key || ! platforms[ key ] ) {
					return;
				}

				// Build DOM elements safely.
				const item = document.createElement( 'div' );
				item.className = 'pwseo-social-profiles__item';
				item.setAttribute( 'data-platform', key );

				const label = document.createElement( 'span' );
				label.className = 'pwseo-social-profiles__label';
				label.textContent = platforms[ key ];
				item.appendChild( label );

				const input = document.createElement( 'input' );
				input.type = 'url';
				input.name = 'pwseo_social[' + key + ']';
				input.value = '';
				input.className = 'regular-text pwseo-social-profiles__url';
				input.placeholder = 'https://';
				item.appendChild( input );

				const removeBtn = document.createElement( 'button' );
				removeBtn.type = 'button';
				removeBtn.className = 'button pwseo-social-profiles__remove';
				removeBtn.setAttribute( 'aria-label', 'Remove' );
				const icon = document.createElement( 'span' );
				icon.className = 'dashicons dashicons-no-alt';
				removeBtn.appendChild( icon );
				item.appendChild( removeBtn );

				list.appendChild( item );

				// Remove from dropdown.
				const option = select.querySelector(
					'option[value="' + key + '"]'
				);
				if ( option ) {
					option.remove();
				}

				select.value = '';

				// Hide add section if no more platforms.
				if ( select.options.length <= 1 ) {
					addSection.style.display = 'none';
				}
			} );

			// Remove profile (delegated).
			list.addEventListener( 'click', function ( e ) {
				const btn = e.target.closest(
					'.pwseo-social-profiles__remove'
				);
				if ( ! btn ) {
					return;
				}

				const item = btn.closest( '.pwseo-social-profiles__item' );
				if ( ! item ) {
					return;
				}

				const key = item.getAttribute( 'data-platform' );

				// Re-add to dropdown.
				if ( key && platforms[ key ] && select ) {
					const option = document.createElement( 'option' );
					option.value = key;
					option.textContent = platforms[ key ];
					select.appendChild( option );

					if ( addSection ) {
						addSection.style.display = '';
					}
				}

				item.remove();
			} );
		} );
	}

	/**
	 * Initialize WP media picker for logo fields.
	 */
	function initMediaPicker() {
		const pickers = document.querySelectorAll( '.pwseo-media-picker' );

		pickers.forEach( function ( picker ) {
			const selectBtn = picker.querySelector(
				'.pwseo-media-picker__select'
			);
			const targetId = picker.getAttribute( 'data-target' );
			const input = document.getElementById( targetId );

			if ( ! selectBtn || ! input ) {
				return;
			}

			const removeBtn = picker.querySelector(
				'.pwseo-media-picker__remove'
			);
			const preview = picker.querySelector(
				'.pwseo-media-picker__preview'
			);
			const image = picker.querySelector( '.pwseo-media-picker__image' );

			selectBtn.addEventListener( 'click', function () {
				const frame = wp.media( {
					title: 'Select Logo',
					multiple: false,
					library: { type: 'image' },
				} );

				frame.on( 'select', function () {
					const attachment = frame
						.state()
						.get( 'selection' )
						.first()
						.toJSON();
					input.value = attachment.id;

					if ( image ) {
						image.src = attachment.url;
					}
					if ( preview ) {
						preview.style.display = '';
					}
					selectBtn.style.display = 'none';
				} );

				frame.open();
			} );

			if ( removeBtn ) {
				removeBtn.addEventListener( 'click', function () {
					input.value = '0';
					if ( preview ) {
						preview.style.display = 'none';
					}
					selectBtn.style.display = '';
				} );
			}
		} );
	}

	/**
	 * Initialize author source radio toggle.
	 *
	 * Shows/hides the custom author fields in the settings page
	 * when the default author source radio changes.
	 */
	function initAuthorSourceRadio() {
		const radios = document.querySelectorAll(
			'.pwseo-author-source-radio'
		);
		const customFields = document.querySelector(
			'.pwseo-schema-author-custom'
		);

		if ( ! radios.length || ! customFields ) {
			return;
		}

		radios.forEach( function ( radio ) {
			radio.addEventListener( 'change', function () {
				customFields.style.display =
					radio.value === 'custom' ? '' : 'none';
			} );
		} );
	}

	/**
	 * Initialize schema type checkbox toggles.
	 *
	 * When a schema type checkbox is toggled, update all post-type-default
	 * <select> elements to show/hide the matching <option>.
	 */
	function initSchemaTypeToggles() {
		const checkboxes = document.querySelectorAll(
			'.pwseo-schema-type-toggle'
		);
		const selects = document.querySelectorAll(
			'.pwseo-schema-default-select'
		);

		if ( ! checkboxes.length || ! selects.length ) {
			return;
		}

		checkboxes.forEach( function ( checkbox ) {
			checkbox.addEventListener( 'change', function () {
				const type = checkbox.getAttribute( 'data-type' );
				const checked = checkbox.checked;

				selects.forEach( function ( select ) {
					const options = select.querySelectorAll(
						'option[data-type="' + type + '"]'
					);
					options.forEach( function ( option ) {
						if ( checked ) {
							option.removeAttribute( 'disabled' );
							option.removeAttribute( 'hidden' );
						} else {
							option.setAttribute( 'disabled', '' );
							option.setAttribute( 'hidden', '' );
							// Reset to "None" if this was selected.
							if ( select.value === type ) {
								select.value = '';
							}
						}
					} );
				} );
			} );
		} );
	}

	/**
	 * Initialize override toggle checkboxes.
	 *
	 * When an override checkbox is checked, shows the adjacent field.
	 */
	function initOverrideToggles() {
		const toggles = document.querySelectorAll( '.pwseo-override-toggle' );

		toggles.forEach( function ( toggle ) {
			const parent = toggle.closest( '.pwseo-field' );
			if ( ! parent ) {
				return;
			}
			const field = parent.querySelector( '.pwseo-override-field' );
			if ( ! field ) {
				return;
			}

			// Collect WP default info boxes and any adjacent preview images.
			const wpDefaults = parent.querySelectorAll( '.pwseo-wp-default' );
			const wpDefaultImgs = [];
			wpDefaults.forEach( function ( el ) {
				const next = el.nextElementSibling;
				if ( next && 'IMG' === next.tagName ) {
					wpDefaultImgs.push( next );
				}
			} );

			// Hide WP defaults on page load if override is already active.
			if ( toggle.checked && wpDefaults.length ) {
				wpDefaults.forEach( function ( el ) {
					el.style.display = 'none';
				} );
				wpDefaultImgs.forEach( function ( el ) {
					el.style.display = 'none';
				} );
			}

			toggle.addEventListener( 'change', function () {
				field.style.display = toggle.checked ? '' : 'none';
				const hideDefault = toggle.checked ? 'none' : '';
				wpDefaults.forEach( function ( el ) {
					el.style.display = hideDefault;
				} );
				wpDefaultImgs.forEach( function ( el ) {
					el.style.display = hideDefault;
				} );
			} );
		} );
	}

	function init() {
		initAccordion();
		initLanguageTabs();
		initSocialProfiles();
		initMediaPicker();
		initSchemaTypeToggles();
		initAuthorSourceRadio();
		initOverrideToggles();
	}

	// Initialize when DOM is ready.
	if ( document.readyState === 'loading' ) {
		document.addEventListener( 'DOMContentLoaded', init );
	} else {
		init();
	}
} )();
