/**
 * Locations management page interactions.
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

	const removeBtn = ( cls, label ) =>
		ui.el(
			'button',
			{
				type: 'button',
				className: `button-link ${ cls }`,
				'aria-label': label,
			},
			ui.el( 'span', { className: 'dashicons dashicons-no-alt' } )
		);

	const timeInput = ( day, idx, key, value ) =>
		ui.el( 'input', {
			type: 'time',
			name: `pwseo_loc[hours][${ day }][slots][${ idx }][${ key }]`,
			value,
			className: 'pwseo-hours-slot__time',
		} );

	function reindexSlots( row ) {
		const day = row.dataset.day;
		row.querySelectorAll( '.pwseo-hours-slot' ).forEach( ( slot, idx ) => {
			slot.querySelectorAll( 'input' ).forEach( ( input ) => {
				const field = input.name.match( /\[(?:open|close)\]$/ );
				if ( field ) {
					input.name = `pwseo_loc[hours][${ day }][slots][${ idx }]${ field[ 0 ] }`;
				}
			} );
		} );
	}

	function reindexAreas( container ) {
		container
			.querySelectorAll( '.pwseo-service-areas__item' )
			.forEach( ( item, idx ) => {
				const type = item.querySelector( '.pwseo-service-areas__type' );
				const name = item.querySelector( '.pwseo-service-areas__name' );
				if ( type ) {
					type.name = `pwseo_loc[service_areas][${ idx }][type]`;
				}
				if ( name ) {
					name.name = `pwseo_loc[service_areas][${ idx }][name]`;
				}
			} );
	}

	function handleClick( { target } ) {
		if ( target.closest( '.pwseo-hours-slot__add' ) ) {
			const row = target.closest( '.pwseo-hours-table__row' );
			const box = row?.querySelector( '.pwseo-hours-slots' );
			if ( ! box ) {
				return;
			}
			const day = row.dataset.day;
			const idx = box.querySelectorAll( '.pwseo-hours-slot' ).length;
			const slot = ui.el(
				'div',
				{ className: 'pwseo-hours-slot' },
				timeInput( day, idx, 'open', '12:00' ),
				ui.el( 'span', {
					className: 'pwseo-hours-slot__sep',
					textContent: '\u2013',
				} ),
				timeInput( day, idx, 'close', '17:00' ),
				removeBtn( 'pwseo-hours-slot__remove', 'Remove time slot' )
			);
			box.insertBefore(
				slot,
				box.querySelector( '.pwseo-hours-slot__add' )
			);
			return;
		}

		const rmSlot = target.closest( '.pwseo-hours-slot__remove' );
		if ( rmSlot ) {
			const slot = rmSlot.closest( '.pwseo-hours-slot' );
			const row = slot?.closest( '.pwseo-hours-table__row' );
			slot?.remove();
			if ( row ) {
				reindexSlots( row );
			}
			return;
		}

		if ( target.closest( '.pwseo-service-areas__add' ) ) {
			const list = target
				.closest( '.pwseo-service-areas' )
				?.querySelector( '.pwseo-service-areas__list' );
			if ( ! list ) {
				return;
			}
			const idx = list.querySelectorAll(
				'.pwseo-service-areas__item'
			).length;
			const opts = [ 'City', 'State', 'Country' ].map( ( label ) =>
				ui.el( 'option', { value: label, textContent: label } )
			);
			list.appendChild(
				ui.el(
					'div',
					{ className: 'pwseo-service-areas__item' },
					ui.el(
						'select',
						{
							name: `pwseo_loc[service_areas][${ idx }][type]`,
							className: 'pwseo-service-areas__type',
						},
						...opts
					),
					ui.el( 'input', {
						type: 'text',
						name: `pwseo_loc[service_areas][${ idx }][name]`,
						className: 'regular-text pwseo-service-areas__name',
						placeholder: 'Area name',
					} ),
					removeBtn( 'pwseo-service-areas__remove', 'Remove area' )
				)
			);
			return;
		}

		const rmArea = target.closest( '.pwseo-service-areas__remove' );
		if ( rmArea ) {
			const item = rmArea.closest( '.pwseo-service-areas__item' );
			const wrap = item?.closest( '.pwseo-service-areas' );
			item?.remove();
			if ( wrap ) {
				reindexAreas( wrap );
			}
		}
	}

	function handleChange( { target } ) {
		if ( target.classList.contains( 'pwseo-local-toggle' ) ) {
			ui.show(
				target
					.closest( '.pwseo-loc-section__panel' )
					?.querySelector( '.pwseo-local-fields' ),
				target.checked
			);
		} else if ( target.classList.contains( 'pwseo-hours-closed-toggle' ) ) {
			ui.show(
				target
					.closest( '.pwseo-hours-table__row' )
					?.querySelector( '.pwseo-hours-slots' ),
				! target.checked
			);
		}
	}

	let cloneSeq = 0;

	function initLocationCard( card ) {
		const tempId = `new_${ Date.now() }_${ ++cloneSeq }`;
		card.id = `loc-${ tempId }`;
		card.dataset.pwseoLocation = '';
		const sel = '[id*="-new-"], [for*="-new-"], [data-target*="-new-"]';
		card.querySelectorAll( sel ).forEach( ( node ) => {
			for ( const attr of [ 'id', 'for', 'data-target' ] ) {
				const val = node.getAttribute( attr );
				if ( val?.includes( '-new-' ) ) {
					node.setAttribute(
						attr,
						val.replace( '-new-', `-${ tempId }-` )
					);
				}
			}
		} );
		const idInput = card.querySelector( 'input[name="pwseo_location_id"]' );
		if ( idInput ) {
			idInput.value = '';
		}
	}

	function init() {
		ui.bindAccordion( 'pwseo-location', { hash: true } );
		ui.bindAccordion( 'pwseo-loc-section' );
		ui.bindMediaPicker();
		ui.bindOverrideToggle();
		ui.bindDeleteConfirm( '.pwseo-location__delete' );
		ui.bindTemplateAdd(
			'#pwseo-add-location',
			'pwseo-location-template',
			'location',
			initLocationCard
		);
		ui.on( 'locations-click', 'click', handleClick );
		ui.on( 'locations-change', 'change', handleChange );
	}

	ui.onReady( init );
} )();
