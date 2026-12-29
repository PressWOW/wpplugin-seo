/**
 * Locations page browser behavior tests.
 *
 * @package
 */

const loadLocationsScript = () => {
	Object.defineProperty( document, 'readyState', {
		configurable: true,
		value: 'complete',
	} );

	jest.resetModules();
	require( '../../assets/js/admin-ui.js' );
	require( '../../assets/js/locations-page.js' );
};

describe( 'PressWOW SEO locations page script', () => {
	beforeAll( () => {
		loadLocationsScript();
	} );

	beforeEach( () => {
		document.body.innerHTML = '';
	} );

	it( 'adds and removes opening-hour slots while preserving sequential field names', () => {
		document.body.innerHTML = `
			<div class="pwseo-hours-table__row" data-day="2">
				<div class="pwseo-hours-slots">
					<div class="pwseo-hours-slot">
						<input name="pwseo_loc[hours][2][slots][0][open]" />
						<input name="pwseo_loc[hours][2][slots][0][close]" />
					</div>
					<button type="button" class="button-link pwseo-hours-slot__add">Add time slot</button>
				</div>
			</div>
		`;

		document.querySelector( '.pwseo-hours-slot__add' ).click();

		let slots = document.querySelectorAll( '.pwseo-hours-slot' );
		expect( slots ).toHaveLength( 2 );
		expect( slots[ 1 ].querySelectorAll( 'input' )[ 0 ].name ).toBe(
			'pwseo_loc[hours][2][slots][1][open]'
		);
		expect( slots[ 1 ].querySelectorAll( 'input' )[ 0 ].value ).toBe(
			'12:00'
		);
		expect( slots[ 1 ].querySelectorAll( 'input' )[ 1 ].value ).toBe(
			'17:00'
		);

		slots[ 0 ].insertAdjacentHTML(
			'beforeend',
			'<button type="button" class="pwseo-hours-slot__remove">Remove</button>'
		);
		slots[ 0 ].querySelector( '.pwseo-hours-slot__remove' ).click();

		slots = document.querySelectorAll( '.pwseo-hours-slot' );
		expect( slots ).toHaveLength( 1 );
		expect( slots[ 0 ].querySelectorAll( 'input' )[ 0 ].name ).toBe(
			'pwseo_loc[hours][2][slots][0][open]'
		);
		expect( slots[ 0 ].querySelectorAll( 'input' )[ 1 ].name ).toBe(
			'pwseo_loc[hours][2][slots][0][close]'
		);
	} );

	it( 'adds service areas and reindexes remaining rows after removal', () => {
		document.body.innerHTML = `
			<div class="pwseo-service-areas">
				<div class="pwseo-service-areas__list"></div>
				<button type="button" class="pwseo-service-areas__add">Add Service Area</button>
			</div>
		`;

		const addButton = document.querySelector( '.pwseo-service-areas__add' );
		addButton.click();
		addButton.click();

		let items = document.querySelectorAll( '.pwseo-service-areas__item' );
		expect( items ).toHaveLength( 2 );
		expect( items[ 0 ].querySelector( 'select' ).name ).toBe(
			'pwseo_loc[service_areas][0][type]'
		);
		expect( items[ 1 ].querySelector( 'input' ).name ).toBe(
			'pwseo_loc[service_areas][1][name]'
		);

		items[ 0 ].querySelector( '.pwseo-service-areas__remove span' ).click();

		items = document.querySelectorAll( '.pwseo-service-areas__item' );
		expect( items ).toHaveLength( 1 );
		expect( items[ 0 ].querySelector( 'select' ).name ).toBe(
			'pwseo_loc[service_areas][0][type]'
		);
		expect( items[ 0 ].querySelector( 'input' ).name ).toBe(
			'pwseo_loc[service_areas][0][name]'
		);
	} );

	it( 'toggles local-business and override fields without affecting sibling fields', () => {
		document.body.innerHTML = `
			<div class="pwseo-loc-section__panel">
				<label>
					<input type="checkbox" class="pwseo-local-toggle" />
					Local business
				</label>
				<div class="pwseo-local-fields" style="display:none"></div>
			</div>
			<div class="pwseo-field">
				<label>
					<input type="checkbox" class="pwseo-override-toggle" />
					Use custom value
				</label>
				<p class="pwseo-wp-default">WordPress default</p>
				<img alt="" src="logo.png" />
				<div class="pwseo-override-field" style="display:none"></div>
			</div>
		`;

		const localToggle = document.querySelector( '.pwseo-local-toggle' );
		const localFields = document.querySelector( '.pwseo-local-fields' );
		const overrideToggle = document.querySelector(
			'.pwseo-override-toggle'
		);
		const overrideField = document.querySelector( '.pwseo-override-field' );
		const wpDefault = document.querySelector( '.pwseo-wp-default' );
		const defaultImage = document.querySelector( 'img' );

		localToggle.checked = true;
		localToggle.dispatchEvent( new Event( 'change', { bubbles: true } ) );
		expect( localFields.style.display ).toBe( '' );

		overrideToggle.checked = true;
		overrideToggle.dispatchEvent(
			new Event( 'change', { bubbles: true } )
		);
		expect( overrideField.style.display ).toBe( '' );
		expect( wpDefault.style.display ).toBe( 'none' );
		expect( defaultImage.style.display ).toBe( 'none' );
	} );

	it( 'removes the empty-state banner when adding the first location', () => {
		const originalScrollIntoView = window.Element.prototype.scrollIntoView;
		window.Element.prototype.scrollIntoView = jest.fn();

		try {
			document.body.innerHTML = `
				<div class="wrap">
					<button type="button" id="pwseo-add-location">Add Location</button>
					<div class="pwseo-locations-empty" id="pwseo-locations-empty">
						<p>No locations yet. Add your first business location to get started.</p>
					</div>
					<div class="pwseo-locations-list" id="pwseo-locations-list"></div>
					<template id="pwseo-location-template">
						<div class="pwseo-location" id="loc-" data-pwseo-location="">
							<input type="hidden" name="pwseo_location_id" value="stale" />
							<label for="pwseo-loc-new-internal-name">Internal name *</label>
							<input type="text" id="pwseo-loc-new-internal-name" name="pwseo_loc[internal_name]" value="" />
						</div>
					</template>
				</div>
			`;

			expect(
				document.getElementById( 'pwseo-locations-empty' )
			).not.toBeNull();

			document.getElementById( 'pwseo-add-location' ).click();

			expect(
				document.getElementById( 'pwseo-locations-empty' )
			).toBeNull();
			const addedCard = document.querySelector(
				'#pwseo-locations-list .pwseo-location'
			);
			expect( addedCard ).not.toBeNull();
			expect( addedCard.id ).toMatch( /^loc-new_/ );
			expect(
				addedCard.querySelector( 'input[name="pwseo_location_id"]' )
					.value
			).toBe( '' );
		} finally {
			window.Element.prototype.scrollIntoView = originalScrollIntoView;
		}
	} );
} );
