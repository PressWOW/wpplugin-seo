/**
 * PressWOW SEO admin E2E tests.
 *
 * @package
 */

const { test, expect } = require( '@wordpress/e2e-test-utils-playwright' );
const { execFileSync } = require( 'node:child_process' );
const path = require( 'node:path' );

const pluginRoot = path.resolve( __dirname, '../../../..' );

function wpEval( code ) {
	execFileSync(
		'npm',
		[
			'run',
			'wp-env',
			'--',
			'--config=.wp-env.test.json',
			'run',
			'cli',
			'wp',
			'eval',
			code,
		],
		{
			cwd: pluginRoot,
			stdio: 'pipe',
		}
	);
}

async function openIfCollapsed( locator ) {
	// The accordion script initializes its open state on load; reading aria-expanded earlier races it.
	await locator.page().waitForLoadState( 'load' );
	if ( ( await locator.getAttribute( 'aria-expanded' ) ) !== 'true' ) {
		await locator.click();
	}
}

test.describe( 'PressWOW SEO admin pages', () => {
	test.beforeEach( async ( { requestUtils } ) => {
		await requestUtils.activatePlugin( 'presswow-seo' );
		wpEval(
			[
				"delete_option( 'pwseo_audiences' );",
				"delete_option( 'pwseo_locations' );",
				"delete_option( 'pwseo_social_profiles' );",
				"delete_option( 'pwseo_google_verification_filename' );",
				"delete_option( 'pwseo_google_verification_content' );",
				"delete_option( 'pwseo_bing_verification_content' );",
			].join( ' ' )
		);
	} );

	test( 'settings page imports provider files and persists indexing settings', async ( {
		page,
		admin,
	} ) => {
		await admin.visitAdminPage( 'options-general.php?page=pwseo-settings' );

		await expect(
			page.getByRole( 'heading', { name: 'SEO Settings' } )
		).toBeVisible();

		await page.getByRole( 'button', { name: /Schema Types/ } ).click();
		const schemaPanel = page.locator( '#pwseo-panel-schema-article' );
		await expect(
			schemaPanel.getByText( 'Available Schema Types' )
		).toBeVisible();

		const schemaHeadings = await schemaPanel
			.locator( '.pwseo-section-heading' )
			.allTextContents();
		expect( schemaHeadings ).toEqual(
			expect.arrayContaining( [
				'Available Schema Types',
				'Default Schema Types',
				'Article Types',
				'Author Information',
			] )
		);
		expect(
			[
				'Available Schema Types',
				'Default Schema Types',
				'Article Types',
				'Author Information',
			].map( ( heading ) => schemaHeadings.indexOf( heading ) )
		).toEqual( [ 0, 1, 2, 3 ] );

		await page
			.getByRole( 'button', { name: /Indexing & Site Verification/ } )
			.click();

		const panel = page.locator( '#pwseo-panel-index-now' );
		const indexNowCheckbox = panel.getByLabel( 'Enable IndexNow' );
		const indexNowGroup = indexNowCheckbox.locator(
			'xpath=ancestor::div[contains(@class, "pwseo-field__checkbox-group")][1]'
		);
		const indexNowLabel = indexNowGroup.locator( 'label' );
		await expect( indexNowCheckbox ).toBeVisible();
		await expect( indexNowGroup ).toHaveCSS( 'display', 'flex' );
		await expect( indexNowCheckbox ).toHaveCSS( 'margin-top', '0px' );
		const indexNowInputBox = await indexNowCheckbox.boundingBox();
		const indexNowLabelBox = await indexNowLabel.boundingBox();
		expect( indexNowInputBox ).not.toBeNull();
		expect( indexNowLabelBox ).not.toBeNull();
		expect(
			Math.abs(
				indexNowLabelBox.y +
					indexNowLabelBox.height / 2 -
					( indexNowInputBox.y + indexNowInputBox.height / 2 )
			)
		).toBeLessThanOrEqual( 4 );
		expect( indexNowLabelBox.height ).toBeLessThan(
			indexNowInputBox.height * 2
		);
		await indexNowCheckbox.check();
		await panel.getByLabel( 'Enable WordPress ping services' ).check();

		const googleBody = 'google-site-verification: google-admin-e2e.html\n';
		const bingBody = '<users><user>BING_Admin_E2E</user></users>';
		await panel.locator( '#pwseo-file-verification-files' ).setInputFiles( [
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

		await expect( panel.getByLabel( 'Verification filename' ) ).toHaveValue(
			'google-admin-e2e.html'
		);
		await expect(
			panel.locator( '#pwseo-google-verification-content' )
		).toHaveValue( googleBody );
		await expect(
			panel.locator( '#pwseo-bing-verification-content' )
		).toHaveValue( bingBody );
		await panel.getByRole( 'button', { name: 'Save Settings' } ).click();

		await expect( page ).toHaveURL( /pwseo_saved=index-now/ );
		await expect( page.getByText( 'Settings saved.' ) ).toBeVisible();

		await page
			.getByRole( 'button', { name: /Indexing & Site Verification/ } )
			.click();
		await expect(
			page
				.locator( '#pwseo-panel-index-now' )
				.getByLabel( 'Enable IndexNow' )
		).toBeChecked();
		await expect(
			page.locator( '#pwseo-google-verification-filename' )
		).toHaveValue( 'google-admin-e2e.html' );
		await expect(
			page.locator( '#pwseo-bing-verification-content' )
		).toHaveValue( bingBody );

		const sections = page.locator( '.pwseo-accordion__section' );
		const sectionCount = await sections.count();
		for ( let i = 0; i < sectionCount; i++ ) {
			const section = sections.nth( i );
			const header = section.locator( '.pwseo-accordion__header' );
			await openIfCollapsed( header );

			const groups = section.locator(
				'.pwseo-field__checkbox-group, .pwseo-checklist__item'
			);
			const groupCount = await groups.count();
			for ( let j = 0; j < groupCount; j++ ) {
				const group = groups.nth( j );
				if ( ! ( await group.isVisible() ) ) {
					continue;
				}
				const input = group.locator(
					'input[type="checkbox"], input[type="radio"]'
				);
				const label = group.locator( 'label' );
				await expect( input ).toHaveCSS( 'margin-top', '0px' );

				const inputBox = await input.boundingBox();
				const labelBox = await label.boundingBox();
				expect( inputBox ).not.toBeNull();
				expect( labelBox ).not.toBeNull();
				expect( labelBox.x + labelBox.width ).toBeGreaterThan(
					inputBox.x + inputBox.width
				);
				expect( labelBox.y ).toBeLessThan(
					inputBox.y + inputBox.height
				);
				expect(
					Math.abs(
						labelBox.y +
							labelBox.height / 2 -
							( inputBox.y + inputBox.height / 2 )
					)
				).toBeLessThanOrEqual( 4 );
				expect( labelBox.height ).toBeLessThan( inputBox.height * 2 );
			}
		}
	} );

	test( 'settings page adds persists and removes social profile rows', async ( {
		page,
		admin,
	} ) => {
		await admin.visitAdminPage( 'options-general.php?page=pwseo-settings' );

		await openIfCollapsed(
			page.getByRole( 'button', { name: /Social Profiles/ } )
		);
		const panel = page.locator( '#pwseo-panel-social-profiles' );
		await expect(
			panel.locator( '.pwseo-social-profiles__select' )
		).toBeVisible();

		await panel
			.locator( '.pwseo-social-profiles__select' )
			.selectOption( 'linkedin' );
		await panel.getByRole( 'button', { name: 'Add Profile' } ).click();
		await expect(
			panel.locator( '[data-platform="linkedin"]' )
		).toBeVisible();

		await panel
			.locator( 'input[name="pwseo_social[linkedin]"]' )
			.fill( 'https://www.linkedin.com/company/presswow/' );
		await panel.getByRole( 'button', { name: 'Save Settings' } ).click();

		await expect( page ).toHaveURL( /pwseo_saved=social-profiles/ );
		await expect( page.getByText( 'Settings saved.' ) ).toBeVisible();

		await openIfCollapsed(
			page.getByRole( 'button', { name: /Social Profiles/ } )
		);
		const savedPanel = page.locator( '#pwseo-panel-social-profiles' );
		await expect( savedPanel ).toBeVisible();
		await expect(
			savedPanel.locator( 'input[name="pwseo_social[linkedin]"]' )
		).toHaveValue( 'https://www.linkedin.com/company/presswow/' );

		await savedPanel
			.locator(
				'[data-platform="linkedin"] .pwseo-social-profiles__remove'
			)
			.click();
		await expect(
			savedPanel.locator( '[data-platform="linkedin"]' )
		).toHaveCount( 0 );
		await savedPanel
			.getByRole( 'button', { name: 'Save Settings' } )
			.click();

		await expect( page ).toHaveURL( /pwseo_saved=social-profiles/ );
		await openIfCollapsed(
			page.getByRole( 'button', { name: /Social Profiles/ } )
		);
		await expect(
			page.locator(
				'#pwseo-panel-social-profiles [data-platform="linkedin"]'
			)
		).toHaveCount( 0 );
	} );

	test( 'audiences and audit pages render their primary workflows', async ( {
		page,
		admin,
	} ) => {
		await admin.visitAdminPage(
			'options-general.php?page=pwseo-audiences'
		);
		await expect(
			page.getByRole( 'heading', { name: 'Audiences' } )
		).toBeVisible();
		await expect(
			page.getByRole( 'link', { name: 'Add Audience' } )
		).toBeVisible();

		await admin.visitAdminPage( 'tools.php?page=pwseo-audit' );
		await expect(
			page.getByRole( 'heading', { name: /SEO Audit/ } )
		).toBeVisible();
		await expect( page.locator( '#pwseo-audit-url' ) ).toBeVisible();

		await admin.visitAdminPage( 'tools.php?page=pwseo-feed-audit' );
		await expect(
			page.getByRole( 'heading', { name: /Feed Audit/ } )
		).toBeVisible();
		await expect( page.locator( '#pwseo-feed-audit-url' ) ).toBeVisible();
	} );

	test( 'audiences page adds saves and deletes an audience card', async ( {
		page,
		admin,
	} ) => {
		await admin.visitAdminPage(
			'options-general.php?page=pwseo-audiences'
		);

		await page.getByRole( 'link', { name: 'Add Audience' } ).click();
		const card = page.locator( '.pwseo-audience' ).last();
		await expect(
			card.getByRole( 'button', { name: /New Audience/ } )
		).toBeVisible();

		await card
			.locator( 'input[name="pwseo_aud[name]"]' )
			.fill( 'Founders' );
		await expect(
			card.getByRole( 'button', { name: /Founders/ } )
		).toBeVisible();
		await card
			.locator( 'textarea[name="pwseo_aud[problems]"]' )
			.fill( 'Too many tabs\nToo little time' );
		await card
			.locator( 'textarea[name="pwseo_aud[goals]"]' )
			.fill( 'Calm growth' );
		await card.getByRole( 'button', { name: 'Save Audience' } ).click();

		await expect( page ).toHaveURL( /pwseo_saved=1/ );
		await expect( page.getByText( 'Audience saved.' ) ).toBeVisible();
		const savedCard = page.locator( '.pwseo-audience', {
			hasText: 'Founders',
		} );
		await expect( savedCard ).toBeVisible();

		await openIfCollapsed(
			savedCard.getByRole( 'button', { name: /Founders/ } )
		);
		page.once( 'dialog', async ( dialog ) => {
			expect( dialog.message() ).toContain( 'delete this audience' );
			await dialog.accept();
		} );
		await savedCard.getByRole( 'link', { name: 'Delete' } ).click();

		await expect( page ).toHaveURL( /pwseo_deleted=1/ );
		await expect( page.getByText( 'Audience deleted.' ) ).toBeVisible();
		await expect(
			page.locator( '.pwseo-audience', { hasText: 'Founders' } )
		).toHaveCount( 0 );
	} );

	test( 'locations page adds and persists a default local-business location', async ( {
		page,
		admin,
	} ) => {
		await admin.visitAdminPage(
			'options-general.php?page=pwseo-locations'
		);

		await page.getByRole( 'link', { name: 'Add Location' } ).click();
		const card = page.locator( '.pwseo-location' ).last();
		const panel = card.locator( '.pwseo-location__panel' );
		await expect(
			card.getByRole( 'button', { name: /New Location/ } )
		).toBeVisible();

		await panel
			.locator( 'input[name="pwseo_loc[internal_name]"]' )
			.fill( 'Zurich Office' );
		await card.getByRole( 'button', { name: /Business Type/ } ).click();
		await panel
			.getByLabel( /physical location or serves a local area/ )
			.check();
		await panel
			.locator( 'select[name="pwseo_loc[business_type]"]' )
			.selectOption( 'ProfessionalService' );

		await card.getByRole( 'button', { name: /Address/ } ).click();
		await panel.locator( 'input[name="pwseo_loc[city]"]' ).fill( 'Zurich' );
		await panel
			.locator( 'select[name="pwseo_loc[country]"]' )
			.selectOption( 'CH' );
		await panel.getByRole( 'button', { name: 'Save Location' } ).click();

		await expect( page ).toHaveURL( /pwseo_saved=1/ );
		await expect( page.getByText( 'Location saved.' ) ).toBeVisible();

		const savedCard = page.locator( '.pwseo-location', {
			hasText: 'Zurich Office',
		} );
		await expect( savedCard ).toBeVisible();
		await expect(
			savedCard.locator( '.pwseo-location__badge--default' )
		).toHaveText( 'Default' );
		await expect(
			savedCard.locator( '.pwseo-location__badge', {
				hasText: 'ProfessionalService',
			} )
		).toBeVisible();
		await expect( savedCard.locator( '.pwseo-location__city' ) ).toHaveText(
			'Zurich'
		);
	} );
} );
