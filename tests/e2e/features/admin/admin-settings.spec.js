/**
 * PressWOW SEO admin settings and profile persistence E2E tests.
 *
 * @package
 */

const {
	test,
	expect,
	resetState,
	seedState,
	openIfCollapsed,
} = require( '../../helpers/e2e-fixture' );

const SETTINGS_URL = 'options-general.php?page=pwseo-settings';

async function openPanel( page, panelId ) {
	await openIfCollapsed(
		page.locator(
			`[data-pwseo-section="${ panelId }"] > .pwseo-accordion__header`
		)
	);
	return page.locator( `#pwseo-panel-${ panelId }` );
}

async function saveAndReopen( page, panelId, checkNotice = false ) {
	const panel = page.locator( `#pwseo-panel-${ panelId }` );
	await panel
		.locator( '.pwseo-accordion__footer input[type="submit"]' )
		.click();
	await expect( page ).toHaveURL( new RegExp( `pwseo_saved=${ panelId }` ) );
	if ( checkNotice ) {
		await expect( page.locator( '.notice-success' ).first() ).toBeVisible();
	}
	return openPanel( page, panelId );
}

test.describe( 'PressWOW SEO admin settings', () => {
	test.beforeEach( async ( { requestUtils } ) => {
		await requestUtils.activatePlugin( 'presswow-seo' );
		await resetState( requestUtils );
	} );

	test( 'persists indexing, file verification, breadcrumb, and sitemap settings', async ( {
		page,
		admin,
	} ) => {
		await admin.visitAdminPage( SETTINGS_URL );
		await expect( page.locator( '.pwseo-accordion' ) ).toBeVisible();

		let p = await openPanel( page, 'index-now' );
		await p.locator( 'input[name="pwseo_indexnow_enabled"]' ).check();
		await p.locator( 'input[name="pwseo_ping_services_enabled"]' ).check();

		const googleBody = 'google-site-verification: google-admin-e2e.html\n';
		const bingBody = '<users><user>BING_Admin_E2E</user></users>';
		await p.locator( '#pwseo-file-verification-files' ).setInputFiles( [
			{
				name: 'google-admin-e2e.html',
				mimeType: 'text/html',
				buffer: Buffer.from( googleBody ),
			},
			{
				name: 'BingSiteAuth.xml',
				mimeType: 'application/xml',
				buffer: Buffer.from( bingBody ),
			},
		] );
		await expect(
			p.locator( '#pwseo-google-verification-filename' )
		).toHaveValue( 'google-admin-e2e.html' );
		await expect(
			p.locator( '#pwseo-google-verification-content' )
		).toHaveValue( googleBody );
		await expect(
			p.locator( '#pwseo-bing-verification-content' )
		).toHaveValue( bingBody );

		p = await saveAndReopen( page, 'index-now', true );
		await expect(
			p.locator( 'input[name="pwseo_indexnow_enabled"]' )
		).toBeChecked();
		await expect(
			p.locator( 'input[name="pwseo_ping_services_enabled"]' )
		).toBeChecked();
		await expect(
			p.locator( '#pwseo-google-verification-filename' )
		).toHaveValue( 'google-admin-e2e.html' );
		await expect(
			p.locator( '#pwseo-bing-verification-content' )
		).toHaveValue( bingBody );

		p = await openPanel( page, 'breadcrumbs' );
		const minVis = p.locator(
			'input[name="pwseo_breadcrumb_min_visible_items"]'
		);
		const customSep = 'input[name="pwseo_breadcrumb_separator_custom"]';
		await expect( minVis ).toHaveValue( '' );
		await expect( minVis ).toHaveJSProperty( 'validationMessage', '' );
		await p.locator( '#pwseo-bc-sep-custom' ).check();
		await p.locator( customSep ).fill( '::' );
		await p.locator( '#pwseo-bc-max-levels' ).fill( '4' );

		p = await saveAndReopen( page, 'breadcrumbs' );
		await expect( p.locator( '#pwseo-bc-sep-custom' ) ).toBeChecked();
		await expect( p.locator( customSep ) ).toHaveValue( '::' );
		await expect( p.locator( '#pwseo-bc-max-levels' ) ).toHaveValue( '4' );

		p = await openPanel( page, 'sitemap' );
		await p.locator( 'input[name="pwseo_sitemap_images"]' ).uncheck();
		await p
			.locator( 'input[name="pwseo_sitemap_news_name_custom"]' )
			.check();
		await p.locator( '#pwseo-sitemap-news-name' ).fill( 'E2E News Desk' );

		p = await saveAndReopen( page, 'sitemap' );
		await expect(
			p.locator( 'input[name="pwseo_sitemap_images"]' )
		).not.toBeChecked();
		await expect(
			p.locator( 'input[name="pwseo_sitemap_news_name_custom"]' )
		).toBeChecked();
		await expect( p.locator( '#pwseo-sitemap-news-name' ) ).toHaveValue(
			'E2E News Desk'
		);
	} );

	test( 'generates and persists llms.txt content using the AI button', async ( {
		page,
		admin,
		requestUtils,
	} ) => {
		const aiMarkdown = '# E2E AI LLMs\n> Generated via AI button.';
		await seedState( requestUtils, {
			enable_ai_stub: true,
			llms_response: aiMarkdown,
		} );

		await admin.visitAdminPage( SETTINGS_URL );
		let p = await openPanel( page, 'llms-txt' );
		await p.locator( 'input[name="pwseo_llms_txt_enabled"]' ).check();
		await p.locator( '#pwseo-llms-txt-generate' ).click();
		await expect( p.locator( '#pwseo-llms-txt-content' ) ).toHaveValue(
			aiMarkdown
		);

		p = await saveAndReopen( page, 'llms-txt' );
		await expect(
			p.locator( 'input[name="pwseo_llms_txt_enabled"]' )
		).toBeChecked();
		await expect( p.locator( '#pwseo-llms-txt-content' ) ).toHaveValue(
			aiMarkdown
		);
	} );

	test( 'adds, persists, and removes social profile rows', async ( {
		page,
		admin,
	} ) => {
		const liInput = 'input[name="pwseo_social[linkedin]"]';
		const liRow = '[data-platform="linkedin"]';
		const liUrl = 'https://www.linkedin.com/company/presswow/';

		await admin.visitAdminPage( SETTINGS_URL );
		let p = await openPanel( page, 'social-profiles' );
		await p
			.locator( '.pwseo-social-profiles__select' )
			.selectOption( 'linkedin' );
		await p.locator( '.pwseo-social-profiles__add-btn' ).click();
		await p.locator( liInput ).fill( liUrl );

		p = await saveAndReopen( page, 'social-profiles' );
		await expect( p.locator( liInput ) ).toHaveValue( liUrl );

		await p.locator( `${ liRow } .pwseo-social-profiles__remove` ).click();
		await expect( p.locator( liRow ) ).toHaveCount( 0 );

		p = await saveAndReopen( page, 'social-profiles' );
		await expect( p.locator( liRow ) ).toHaveCount( 0 );
	} );

	test( 'toggles schema site representation and persists profile Person fields', async ( {
		page,
		admin,
	} ) => {
		const repSel = 'select[name="pwseo_schema_site_represents"]';

		await admin.visitAdminPage( SETTINGS_URL );
		let p = await openPanel( page, 'schema' );
		await expect( p.locator( repSel ) ).toBeVisible();
		await expect(
			p.locator( 'select[name="pwseo_schema_site_person_user"]' )
		).toHaveCount( 1 );
		await expect(
			p.locator( '[name="pwseo_schema_org_legal_name"]' )
		).toBeVisible();

		await p.locator( repSel ).selectOption( 'person' );
		p = await saveAndReopen( page, 'schema' );
		await expect( p.locator( repSel ) ).toHaveValue( 'person' );
		await expect( p.locator( '.pwseo-site-person-field' ) ).toBeVisible();

		const personFields = [
			[ 'given_name', 'Ada', 'Ada' ],
			[ 'job_title', 'Principal Engineer', 'Principal Engineer' ],
			[
				'same_as',
				'https://example.com/ada\nhttps://example.org/ada',
				/example\.com\/ada/,
			],
		];
		await admin.visitAdminPage( 'profile.php' );
		for ( const [ k, val ] of personFields ) {
			await page.locator( `[name="pwseo_person_${ k }"]` ).fill( val );
		}
		await page.locator( '#your-profile #submit' ).click();
		await expect(
			page.locator( '#message, .notice-success' ).first()
		).toBeVisible();
		await page.waitForLoadState( 'load' );

		await admin.visitAdminPage( 'profile.php' );
		for ( const [ k, , expected ] of personFields ) {
			const el = page.locator( `[name="pwseo_person_${ k }"]` );
			await expect( el ).toHaveValue( expected );
		}
	} );
} );
