/**
 * PressWOW SEO schema admin-screen E2E tests.
 *
 * Covers admin UI that PHPUnit cannot fully exercise: the site-representation
 * settings controls on the SEO settings page and the Person schema fields on
 * the user profile screen.
 *
 * @package
 */

const { test, expect } = require( '@wordpress/e2e-test-utils-playwright' );
const { execFileSync } = require( 'node:child_process' );
const path = require( 'node:path' );

const pluginRoot = path.resolve( __dirname, '../../../..' );

/**
 * Run `wp eval` inside the wp-env CLI container and return trimmed stdout.
 *
 * @param {string} code PHP code to evaluate.
 * @return {string} Trimmed command output.
 */
function wpEval( code ) {
	return execFileSync(
		'npm',
		[
			'run',
			'--silent',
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
			encoding: 'utf8',
			stdio: 'pipe',
		}
	).trim();
}

/**
 * Expand a collapsed accordion header if it is not already open.
 *
 * @param {import('@playwright/test').Locator} locator Accordion header button.
 * @return {Promise<void>}
 */
async function openIfCollapsed( locator ) {
	if ( ( await locator.getAttribute( 'aria-expanded' ) ) !== 'true' ) {
		await locator.click();
	}
	await expect( locator ).toHaveAttribute( 'aria-expanded', 'true' );
}

test.describe( 'PressWOW SEO schema admin screens', () => {
	test.beforeEach( async ( { requestUtils } ) => {
		await requestUtils.activatePlugin( 'presswow-seo' );
		wpEval(
			"update_option( 'pwseo_schema_site_represents', 'organization' );"
		);
	} );

	test.afterEach( () => {
		wpEval(
			"update_option( 'pwseo_schema_site_represents', 'organization' );"
		);
	} );

	test( 'SEO settings page renders the site-representation and Organization controls', async ( {
		page,
		admin,
	} ) => {
		await admin.visitAdminPage( 'options-general.php?page=pwseo-settings' );

		await expect(
			page.getByRole( 'heading', { name: 'SEO Settings' } )
		).toBeVisible();

		// "Your Website & Business" is the schema (Site Entity) feature accordion;
		// its panel id is `#pwseo-panel-schema`.
		await openIfCollapsed(
			page.getByRole( 'button', { name: /Your Website & Business/ } )
		);
		const panel = page.locator( '#pwseo-panel-schema' );

		const represents = panel.locator(
			'select[name="pwseo_schema_site_represents"]'
		);
		await expect( represents ).toBeVisible();

		const personPicker = panel.locator(
			'select[name="pwseo_schema_site_person_user"]'
		);

		// The picker lives inside a wrapper toggled server-side from the saved
		// represents option. There is no client-side JS that shows/hides it on
		// change, so we assert both controls are present in the DOM. When (and
		// only when) "Person" is the saved value does the wrapper become visible;
		// for the default "Organization" it is rendered but hidden.
		await expect( personPicker ).toHaveCount( 1 );

		// Organization extension fields must all render.
		await expect(
			panel.locator( '[name="pwseo_schema_org_legal_name"]' )
		).toBeVisible();
		await expect(
			panel.locator( '[name="pwseo_schema_org_founding_date"]' )
		).toBeVisible();
		await expect(
			panel.locator( '[name="pwseo_schema_org_vat_id"]' )
		).toBeVisible();
		await expect(
			panel.locator( '[name="pwseo_schema_website_alternate_name"]' )
		).toBeVisible();

		// Page rendered without a fatal PHP error.
		await expect( page.locator( 'body' ) ).not.toContainText(
			'Fatal error'
		);
		await expect( page.locator( 'body' ) ).not.toContainText(
			'There has been a critical error'
		);

		// Selecting "Person" persists and makes the picker wrapper visible after
		// reload (the wrapper visibility is rendered server-side from the saved
		// represents state — there is no client-side toggle JS).
		await represents.selectOption( 'person' );
		await panel.getByRole( 'button', { name: 'Save Settings' } ).click();
		await expect( page ).toHaveURL( /pwseo_saved=schema/ );
		await page.waitForLoadState( 'load' );

		// Ensure the accordion is open before asserting visibility. The panel
		// remembers its open state in localStorage, so explicitly drive it open
		// and wait for the select to be visible (panel expanded) before checking
		// the picker wrapper.
		const savedHeader = page.getByRole( 'button', {
			name: /Your Website & Business/,
		} );
		const savedSelect = page.locator(
			'#pwseo-panel-schema select[name="pwseo_schema_site_represents"]'
		);
		await openIfCollapsed( savedHeader );
		await expect( savedSelect ).toBeVisible();
		await expect( savedSelect ).toHaveValue( 'person' );

		// Because represents=person, the person-picker wrapper is rendered
		// without the inline display:none and is therefore visible.
		await expect(
			page.locator( '#pwseo-panel-schema .pwseo-site-person-field' )
		).toBeVisible();

		// Reset to organization so other tests start from the default.
		await savedSelect.selectOption( 'organization' );
		await page
			.locator( '#pwseo-panel-schema' )
			.getByRole( 'button', { name: 'Save Settings' } )
			.click();
		await expect( page ).toHaveURL( /pwseo_saved=schema/ );
	} );

	test( 'user profile screen renders and persists the Person schema fields', async ( {
		page,
		admin,
	} ) => {
		await admin.visitAdminPage( 'profile.php' );

		const givenName = page.locator( '[name="pwseo_person_given_name"]' );
		const jobTitle = page.locator( '[name="pwseo_person_job_title"]' );
		const sameAs = page.locator( '[name="pwseo_person_same_as"]' );

		await expect( givenName ).toBeVisible();
		await expect( jobTitle ).toBeVisible();
		await expect( sameAs ).toBeVisible();

		await givenName.fill( 'Ada' );
		await jobTitle.fill( 'Principal Engineer' );
		await sameAs.fill( 'https://example.com/ada\nhttps://example.org/ada' );

		await page.getByRole( 'button', { name: 'Update Profile' } ).click();
		await expect(
			page.locator( '#message, .notice-success' ).first()
		).toBeVisible();

		// Reload and confirm persistence.
		await admin.visitAdminPage( 'profile.php' );
		await expect(
			page.locator( '[name="pwseo_person_given_name"]' )
		).toHaveValue( 'Ada' );
		await expect(
			page.locator( '[name="pwseo_person_job_title"]' )
		).toHaveValue( 'Principal Engineer' );
		await expect(
			page.locator( '[name="pwseo_person_same_as"]' )
		).toHaveValue( /example\.com\/ada/ );
	} );
} );
