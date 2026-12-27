/**
 * Locations management page interactions.
 *
 * Handles location card accordion, sub-section toggles,
 * opening hours, service areas, override fields, media picker,
 * and add/delete location actions.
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
	 * Toggle a location card open or closed.
	 *
	 * @param {HTMLElement} location The location card element.
	 * @param {boolean}     open     Whether to open or close.
	 */
	function toggleLocation( location, open ) {
		const header = location.querySelector( '.pwseo-location__header' );
		const panel = location.querySelector( '.pwseo-location__panel' );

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
	 * Toggle a sub-section within a location.
	 *
	 * @param {HTMLElement} section The sub-section element.
	 * @param {boolean}     open    Whether to open or close.
	 */
	function toggleSubSection( section, open ) {
		const header = section.querySelector( '.pwseo-loc-section__header' );
		const panel = section.querySelector( '.pwseo-loc-section__panel' );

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
	 * Initialize location card accordion behavior.
	 */
	function initLocationAccordion() {
		document.addEventListener( 'click', function ( e ) {
			const header = e.target.closest( '.pwseo-location__header' );
			if ( ! header ) {
				return;
			}

			const location = header.closest( '.pwseo-location' );
			if ( ! location ) {
				return;
			}

			const isExpanded =
				header.getAttribute( 'aria-expanded' ) === 'true';
			toggleLocation( location, ! isExpanded );
		} );

		// Scroll to hash on load.
		const hash = window.location.hash.replace( '#', '' );
		if ( hash ) {
			const target = document.getElementById( hash );
			if ( target && target.classList.contains( 'pwseo-location' ) ) {
				toggleLocation( target, true );
				target.scrollIntoView( { behavior: 'smooth', block: 'start' } );
			}
		}
	}

	/**
	 * Initialize sub-section accordion behavior.
	 */
	function initSubSectionAccordion() {
		document.addEventListener( 'click', function ( e ) {
			const header = e.target.closest( '.pwseo-loc-section__header' );
			if ( ! header ) {
				return;
			}

			const section = header.closest( '.pwseo-loc-section' );
			if ( ! section ) {
				return;
			}

			const isExpanded =
				header.getAttribute( 'aria-expanded' ) === 'true';
			toggleSubSection( section, ! isExpanded );
		} );
	}

	/**
	 * Initialize override toggle checkboxes.
	 */
	function initOverrideToggles() {
		document.addEventListener( 'change', function ( e ) {
			if ( ! e.target.classList.contains( 'pwseo-override-toggle' ) ) {
				return;
			}

			const parent = e.target.closest( '.pwseo-field' );
			if ( ! parent ) {
				return;
			}

			const field = parent.querySelector( '.pwseo-override-field' );
			if ( ! field ) {
				return;
			}

			const wpDefaults = parent.querySelectorAll( '.pwseo-wp-default' );
			const wpDefaultImgs = [];
			wpDefaults.forEach( function ( el ) {
				const next = el.nextElementSibling;
				if ( next && 'IMG' === next.tagName ) {
					wpDefaultImgs.push( next );
				}
			} );

			field.style.display = e.target.checked ? '' : 'none';
			const hideDefault = e.target.checked ? 'none' : '';
			wpDefaults.forEach( function ( el ) {
				el.style.display = hideDefault;
			} );
			wpDefaultImgs.forEach( function ( el ) {
				el.style.display = hideDefault;
			} );
		} );
	}

	/**
	 * Initialize local business toggle.
	 */
	function initLocalBusinessToggle() {
		document.addEventListener( 'change', function ( e ) {
			if ( ! e.target.classList.contains( 'pwseo-local-toggle' ) ) {
				return;
			}

			const panel = e.target.closest( '.pwseo-loc-section__panel' );
			if ( ! panel ) {
				return;
			}

			const localFields = panel.querySelector( '.pwseo-local-fields' );
			if ( ! localFields ) {
				return;
			}

			localFields.style.display = e.target.checked ? '' : 'none';
		} );
	}

	/**
	 * Reindex time slot input names after removal.
	 *
	 * @param {HTMLElement} row The hours table row element.
	 */
	function reindexTimeSlots( row ) {
		const dayIndex = row.getAttribute( 'data-day' );
		const slots = row.querySelectorAll( '.pwseo-hours-slot' );

		slots.forEach( function ( slot, i ) {
			const inputs = slot.querySelectorAll( 'input' );
			inputs.forEach( function ( input ) {
				const field = input.name.match( /\[(?:open|close)\]$/ );
				if ( field ) {
					input.name =
						'pwseo_loc[hours][' +
						dayIndex +
						'][slots][' +
						i +
						']' +
						field[ 0 ];
				}
			} );
		} );
	}

	/**
	 * Reindex service area input names after removal.
	 *
	 * @param {HTMLElement} container The service areas container element.
	 */
	function reindexServiceAreas( container ) {
		const items = container.querySelectorAll(
			'.pwseo-service-areas__item'
		);

		items.forEach( function ( item, i ) {
			const typeSelect = item.querySelector(
				'.pwseo-service-areas__type'
			);
			const nameInput = item.querySelector(
				'.pwseo-service-areas__name'
			);

			if ( typeSelect ) {
				typeSelect.name = 'pwseo_loc[service_areas][' + i + '][type]';
			}
			if ( nameInput ) {
				nameInput.name = 'pwseo_loc[service_areas][' + i + '][name]';
			}
		} );
	}

	/**
	 * Initialize opening hours interactions.
	 */
	function initOpeningHours() {
		// Closed toggle — hide/show time slots.
		document.addEventListener( 'change', function ( e ) {
			if (
				! e.target.classList.contains( 'pwseo-hours-closed-toggle' )
			) {
				return;
			}

			const row = e.target.closest( '.pwseo-hours-table__row' );
			if ( ! row ) {
				return;
			}

			const slots = row.querySelector( '.pwseo-hours-slots' );
			if ( slots ) {
				slots.style.display = e.target.checked ? 'none' : '';
			}
		} );

		// Add time slot.
		document.addEventListener( 'click', function ( e ) {
			if ( ! e.target.closest( '.pwseo-hours-slot__add' ) ) {
				return;
			}

			const row = e.target.closest( '.pwseo-hours-table__row' );
			if ( ! row ) {
				return;
			}

			const dayIndex = row.getAttribute( 'data-day' );
			const slotsContainer = row.querySelector( '.pwseo-hours-slots' );
			const existingSlots =
				slotsContainer.querySelectorAll( '.pwseo-hours-slot' );
			const newIndex = existingSlots.length;

			const slot = document.createElement( 'div' );
			slot.className = 'pwseo-hours-slot';

			const openInput = document.createElement( 'input' );
			openInput.type = 'time';
			openInput.name =
				'pwseo_loc[hours][' +
				dayIndex +
				'][slots][' +
				newIndex +
				'][open]';
			openInput.value = '12:00';
			openInput.className = 'pwseo-hours-slot__time';
			slot.appendChild( openInput );

			const sep = document.createElement( 'span' );
			sep.className = 'pwseo-hours-slot__sep';
			sep.textContent = '\u2013';
			slot.appendChild( sep );

			const closeInput = document.createElement( 'input' );
			closeInput.type = 'time';
			closeInput.name =
				'pwseo_loc[hours][' +
				dayIndex +
				'][slots][' +
				newIndex +
				'][close]';
			closeInput.value = '17:00';
			closeInput.className = 'pwseo-hours-slot__time';
			slot.appendChild( closeInput );

			const removeBtn = document.createElement( 'button' );
			removeBtn.type = 'button';
			removeBtn.className = 'button-link pwseo-hours-slot__remove';
			removeBtn.setAttribute( 'aria-label', 'Remove time slot' );
			const icon = document.createElement( 'span' );
			icon.className = 'dashicons dashicons-no-alt';
			removeBtn.appendChild( icon );
			slot.appendChild( removeBtn );

			// Insert before the "Add" button.
			const addBtn = slotsContainer.querySelector(
				'.pwseo-hours-slot__add'
			);
			slotsContainer.insertBefore( slot, addBtn );
		} );

		// Remove time slot.
		document.addEventListener( 'click', function ( e ) {
			const btn = e.target.closest( '.pwseo-hours-slot__remove' );
			if ( ! btn ) {
				return;
			}

			const slot = btn.closest( '.pwseo-hours-slot' );
			if ( ! slot ) {
				return;
			}

			const row = slot.closest( '.pwseo-hours-table__row' );
			slot.remove();

			// Reindex remaining slots so form submission has sequential indexes.
			if ( row ) {
				reindexTimeSlots( row );
			}
		} );
	}

	/**
	 * Initialize service area repeater.
	 */
	function initServiceAreas() {
		// Add service area.
		document.addEventListener( 'click', function ( e ) {
			if ( ! e.target.closest( '.pwseo-service-areas__add' ) ) {
				return;
			}

			const container = e.target.closest( '.pwseo-service-areas' );
			if ( ! container ) {
				return;
			}

			const list = container.querySelector(
				'.pwseo-service-areas__list'
			);
			const existingItems = list.querySelectorAll(
				'.pwseo-service-areas__item'
			);
			const newIndex = existingItems.length;

			const item = document.createElement( 'div' );
			item.className = 'pwseo-service-areas__item';

			const select = document.createElement( 'select' );
			select.name = 'pwseo_loc[service_areas][' + newIndex + '][type]';
			select.className = 'pwseo-service-areas__type';

			const types = [
				{ value: 'City', label: 'City' },
				{ value: 'State', label: 'State' },
				{ value: 'Country', label: 'Country' },
			];
			types.forEach( function ( t ) {
				const option = document.createElement( 'option' );
				option.value = t.value;
				option.textContent = t.label;
				select.appendChild( option );
			} );
			item.appendChild( select );

			const input = document.createElement( 'input' );
			input.type = 'text';
			input.name = 'pwseo_loc[service_areas][' + newIndex + '][name]';
			input.className = 'regular-text pwseo-service-areas__name';
			input.placeholder = 'Area name';
			item.appendChild( input );

			const removeBtn = document.createElement( 'button' );
			removeBtn.type = 'button';
			removeBtn.className = 'button-link pwseo-service-areas__remove';
			removeBtn.setAttribute( 'aria-label', 'Remove area' );
			const icon = document.createElement( 'span' );
			icon.className = 'dashicons dashicons-no-alt';
			removeBtn.appendChild( icon );
			item.appendChild( removeBtn );

			list.appendChild( item );
		} );

		// Remove service area.
		document.addEventListener( 'click', function ( e ) {
			const btn = e.target.closest( '.pwseo-service-areas__remove' );
			if ( ! btn ) {
				return;
			}

			const item = btn.closest( '.pwseo-service-areas__item' );
			if ( ! item ) {
				return;
			}

			const container = item.closest( '.pwseo-service-areas' );
			item.remove();

			// Reindex remaining items so form submission has sequential indexes.
			if ( container ) {
				reindexServiceAreas( container );
			}
		} );
	}

	/**
	 * Initialize media picker for logo fields.
	 */
	function initMediaPicker() {
		document.addEventListener( 'click', function ( e ) {
			// Select button.
			if ( e.target.closest( '.pwseo-media-picker__select' ) ) {
				const picker = e.target.closest( '.pwseo-media-picker' );
				if ( ! picker ) {
					return;
				}

				const targetId = picker.getAttribute( 'data-target' );
				const input = document.getElementById( targetId );
				const selectBtn = picker.querySelector(
					'.pwseo-media-picker__select'
				);
				const preview = picker.querySelector(
					'.pwseo-media-picker__preview'
				);
				const image = picker.querySelector(
					'.pwseo-media-picker__image'
				);

				if ( ! input || ! wp || ! wp.media ) {
					return;
				}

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
					if ( selectBtn ) {
						selectBtn.style.display = 'none';
					}
				} );

				frame.open();
				return;
			}

			// Remove button.
			if ( e.target.closest( '.pwseo-media-picker__remove' ) ) {
				const removePicker = e.target.closest( '.pwseo-media-picker' );
				if ( ! removePicker ) {
					return;
				}

				const removeTargetId =
					removePicker.getAttribute( 'data-target' );
				const removeInput = document.getElementById( removeTargetId );
				const removeSelectBtn = removePicker.querySelector(
					'.pwseo-media-picker__select'
				);
				const removePreview = removePicker.querySelector(
					'.pwseo-media-picker__preview'
				);

				if ( removeInput ) {
					removeInput.value = '0';
				}
				if ( removePreview ) {
					removePreview.style.display = 'none';
				}
				if ( removeSelectBtn ) {
					removeSelectBtn.style.display = '';
				}
			}
		} );
	}

	/**
	 * Initialize delete confirmation.
	 */
	function initDeleteConfirm() {
		document.addEventListener( 'click', function ( e ) {
			const link = e.target.closest( '.pwseo-location__delete' );
			if ( ! link ) {
				return;
			}

			const message = link.getAttribute( 'data-confirm' );
			if ( message && ! requestConfirmation( message ) ) {
				e.preventDefault();
			}
		} );
	}

	/**
	 * Initialize "Add Location" button.
	 */
	function initAddLocation() {
		const addBtn = document.getElementById( 'pwseo-add-location' );
		if ( ! addBtn ) {
			return;
		}

		addBtn.addEventListener( 'click', function ( e ) {
			e.preventDefault();

			const template = document.getElementById(
				'pwseo-location-template'
			);
			if ( ! template ) {
				return;
			}

			// Clone from template.
			const clone = template.content.cloneNode( true );
			const locationCard = clone.querySelector( '.pwseo-location' );

			if ( ! locationCard ) {
				return;
			}

			// Generate a unique temporary ID.
			const tempId = 'new_' + Date.now();
			locationCard.id = 'loc-' + tempId;
			locationCard.setAttribute( 'data-pwseo-location', '' );

			// Ensure the location ID input is empty (new location).
			const idInput = locationCard.querySelector(
				'input[name="pwseo_location_id"]'
			);
			if ( idInput ) {
				idInput.value = '';
			}

			// Insert into list or create list.
			let list = document.querySelector( '.pwseo-locations-list' );
			if ( ! list ) {
				const empty = document.querySelector(
					'.pwseo-locations-empty'
				);
				list = document.createElement( 'div' );
				list.className = 'pwseo-locations-list';

				if ( empty ) {
					empty.parentNode.insertBefore( list, empty );
					empty.remove();
				} else {
					const wrap = document.querySelector( '.wrap' );
					const tmpl = document.getElementById(
						'pwseo-location-template'
					);
					wrap.insertBefore( list, tmpl );
				}
			}

			list.appendChild( locationCard );

			// Scroll to the new card.
			locationCard.scrollIntoView( {
				behavior: 'smooth',
				block: 'start',
			} );
		} );
	}

	// Initialize when DOM is ready.
	function init() {
		initLocationAccordion();
		initSubSectionAccordion();
		initOverrideToggles();
		initLocalBusinessToggle();
		initOpeningHours();
		initServiceAreas();
		initMediaPicker();
		initDeleteConfirm();
		initAddLocation();
	}

	if ( document.readyState === 'loading' ) {
		document.addEventListener( 'DOMContentLoaded', init );
	} else {
		init();
	}
} )();
