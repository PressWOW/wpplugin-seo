/**
 * Settings page browser behavior tests.
 *
 * @package
 */

const loadSettingsScript = () => {
	Object.defineProperty( document, 'readyState', {
		configurable: true,
		value: 'complete',
	} );

	jest.resetModules();
	require( '../../assets/js/settings-page.js' );
};

describe( 'PressWOW SEO settings page script', () => {
	beforeEach( () => {
		document.body.innerHTML = '';
		window.localStorage.clear();
		window.history.pushState( {}, '', '/' );
	} );

	it( 'adds and removes social profile fields safely via textContent', () => {
		const unsafeLabel = 'LinkedIn <img src=x onerror=1>';
		document.body.innerHTML = `
			<div class="pwseo-social-profiles" data-platforms='${ JSON.stringify( {
				linkedin: unsafeLabel,
				x: 'X',
			} ) }'>
				<div class="pwseo-social-profiles__list"></div>
				<div class="pwseo-social-profiles__add">
					<select class="pwseo-social-profiles__select">
						<option value="">Select</option>
						<option value="linkedin">LinkedIn</option>
						<option value="x">X</option>
					</select>
					<button type="button" class="pwseo-social-profiles__add-btn">Add Profile</button>
				</div>
			</div>
		`;

		loadSettingsScript();

		const container = document.querySelector( '.pwseo-social-profiles' );
		const select = container.querySelector(
			'.pwseo-social-profiles__select'
		);
		const addButton = container.querySelector(
			'.pwseo-social-profiles__add-btn'
		);

		select.value = 'linkedin';
		addButton.click();

		const item = container.querySelector( '[data-platform="linkedin"]' );
		expect( item ).not.toBeNull();
		expect(
			item.querySelector( '.pwseo-social-profiles__label' ).textContent
		).toBe( unsafeLabel );
		expect( item.querySelector( 'img' ) ).toBeNull();
		expect( item.querySelector( 'input' ).name ).toBe(
			'pwseo_social[linkedin]'
		);
		expect( select.querySelector( 'option[value="linkedin"]' ) ).toBeNull();

		item.querySelector( '.pwseo-social-profiles__remove span' ).click();

		expect(
			container.querySelector( '[data-platform="linkedin"]' )
		).toBeNull();
		expect(
			select.querySelector( 'option[value="linkedin"]' ).textContent
		).toBe( unsafeLabel );
		expect( select.querySelector( 'img' ) ).toBeNull();
		expect(
			container.querySelector( '.pwseo-social-profiles__add' ).style
				.display
		).toBe( '' );
	} );

	it( 'restores the option and shows the add controls when removing a profile after all platforms are saved', () => {
		const platforms = {
			facebook: 'Facebook',
			instagram: 'Instagram',
			x: 'X (Twitter)',
			linkedin: 'LinkedIn',
			youtube: 'YouTube',
			tiktok: 'TikTok',
			pinterest: 'Pinterest',
			github: 'GitHub',
			mastodon: 'Mastodon',
			substack: 'Substack',
		};
		const savedRows = Object.entries( platforms )
			.map(
				( [ key, label ] ) => `
					<div class="pwseo-social-profiles__item" data-platform="${ key }">
						<span class="pwseo-social-profiles__label">${ label }</span>
						<input type="url" name="pwseo_social[${ key }]" value="https://example.org/${ key }" class="regular-text pwseo-social-profiles__url" placeholder="https://" />
						<button type="button" class="button pwseo-social-profiles__remove" aria-label="Remove">
							<span aria-hidden="true">&times;</span>
						</button>
					</div>
				`
			)
			.join( '' );

		document.body.innerHTML = `
			<div class="pwseo-social-profiles" data-platforms='${ JSON.stringify(
				platforms
			) }'>
				<div class="pwseo-social-profiles__list">${ savedRows }</div>
				<div class="pwseo-social-profiles__add" style="display: none">
					<select class="pwseo-social-profiles__select">
						<option value="">Select platform...</option>
					</select>
					<button type="button" class="button pwseo-social-profiles__add-btn">Add Profile</button>
				</div>
			</div>
		`;

		loadSettingsScript();

		const container = document.querySelector( '.pwseo-social-profiles' );
		const addWrap = container.querySelector(
			'.pwseo-social-profiles__add'
		);
		const select = container.querySelector(
			'.pwseo-social-profiles__select'
		);

		expect( addWrap.style.display ).toBe( 'none' );
		expect( select.options ).toHaveLength( 1 );

		container
			.querySelector(
				'[data-platform="github"] .pwseo-social-profiles__remove'
			)
			.click();

		expect(
			container.querySelector( '[data-platform="github"]' )
		).toBeNull();
		expect(
			container.querySelectorAll( '.pwseo-social-profiles__item' )
		).toHaveLength( 9 );
		const restoredOption = select.querySelector( 'option[value="github"]' );
		expect( restoredOption ).not.toBeNull();
		expect( restoredOption.textContent ).toBe( 'GitHub' );
		expect( addWrap.style.display ).toBe( '' );
	} );

	it( 'keeps schema default selects in sync with available schema type checkboxes', () => {
		document.body.innerHTML = `
			<label>
				<input type="checkbox" class="pwseo-schema-type-toggle" data-type="Product" checked />
				Product
			</label>
			<select class="pwseo-schema-default-select">
				<option value="">None</option>
				<option value="Product" data-type="Product" selected>Product</option>
				<option value="Article" data-type="Article">Article</option>
			</select>
			<label>
				<input type="radio" class="pwseo-author-source-radio" name="author" value="wp" checked />
				WordPress user
			</label>
			<label>
				<input type="radio" class="pwseo-author-source-radio" name="author" value="custom" />
				Custom author
			</label>
			<div class="pwseo-schema-author-custom" style="display:none"></div>
		`;

		loadSettingsScript();

		const checkbox = document.querySelector( '.pwseo-schema-type-toggle' );
		const select = document.querySelector( '.pwseo-schema-default-select' );
		const productOption = select.querySelector( 'option[value="Product"]' );
		const customAuthorFields = document.querySelector(
			'.pwseo-schema-author-custom'
		);

		checkbox.checked = false;
		checkbox.dispatchEvent( new Event( 'change', { bubbles: true } ) );

		expect( productOption.disabled ).toBe( true );
		expect( productOption.hidden ).toBe( true );
		expect( select.value ).toBe( '' );

		document.querySelector(
			'.pwseo-author-source-radio[value="custom"]'
		).checked = true;
		document
			.querySelector( '.pwseo-author-source-radio[value="custom"]' )
			.dispatchEvent( new Event( 'change', { bubbles: true } ) );

		expect( customAuthorFields.style.display ).toBe( '' );
	} );
} );
