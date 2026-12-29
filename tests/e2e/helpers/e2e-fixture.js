/**
 * Shared helpers and error-guarded Playwright test fixture for PressWOW SEO E2E tests.
 *
 * @package
 */

const {
	test: baseTest,
	expect,
} = require( '@wordpress/e2e-test-utils-playwright' );

const GUARDED_URL_PATTERNS = [
	'/plugins/presswow-seo/',
	'/wp-json/pwseo/',
	'/wp-admin/admin-ajax.php',
	'/wp-admin/options-general.php?page=pwseo-',
	'/wp-admin/tools.php?page=pwseo-',
];

function attachBrowserGuards( page, { allowConsoleErrors = false } = {} ) {
	const browserErrors = [];

	page.on( 'pageerror', ( error ) => {
		browserErrors.push( `pageerror: ${ error.message }` );
	} );
	page.on( 'console', ( message ) => {
		if ( ! allowConsoleErrors && 'error' === message.type() ) {
			browserErrors.push( `console.error: ${ message.text() }` );
		}
	} );
	page.on( 'requestfailed', ( request ) => {
		const errorText = request.failure()?.errorText || '';
		if ( errorText.includes( 'ERR_ABORTED' ) ) {
			return;
		}
		if ( request.url().includes( '/presswow-' ) ) {
			browserErrors.push(
				`requestfailed: ${ request.url() } (${ errorText })`
			);
		}
	} );
	page.on( 'response', ( response ) => {
		const url = response.url();
		if (
			response.status() >= 400 &&
			GUARDED_URL_PATTERNS.some( ( pattern ) => url.includes( pattern ) )
		) {
			browserErrors.push( `http ${ response.status() }: ${ url }` );
		}
	} );

	return browserErrors;
}

const test = baseTest.extend( {
	allowConsoleErrors: [ false, { option: true } ],
	page: async ( { page, allowConsoleErrors }, provide ) => {
		const browserErrors = attachBrowserGuards( page, {
			allowConsoleErrors,
		} );

		await provide( page );

		expect( browserErrors ).toEqual( [] );
	},
} );

async function resetState( requestUtils, data = {} ) {
	const result = await requestUtils.rest( {
		method: 'POST',
		path: '/pwseo-test/v1/reset',
		data,
	} );
	if ( data.permalink_structure !== undefined ) {
		await requestUtils.setupRest();
	}
	return result;
}

function seedState( requestUtils, data = {} ) {
	return requestUtils.rest( {
		method: 'POST',
		path: '/pwseo-test/v1/seed',
		data,
	} );
}

async function openIfCollapsed( toggleLocator ) {
	await toggleLocator.page().waitForLoadState( 'load' );
	if ( ( await toggleLocator.getAttribute( 'aria-expanded' ) ) !== 'true' ) {
		await toggleLocator.click();
	}
	await expect( toggleLocator ).toHaveAttribute( 'aria-expanded', 'true' );
}

async function readJsonLdGraph( page ) {
	const blocks = page.locator( 'script[type="application/ld+json"]' );
	await expect( blocks ).toHaveCount( 1 );

	const parsed = JSON.parse( await blocks.first().textContent() );
	expect( parsed[ '@context' ] ).toBe( 'https://schema.org' );
	expect( Array.isArray( parsed[ '@graph' ] ) ).toBe( true );

	return parsed[ '@graph' ];
}

async function saveDraftAndPublish( page, requestUtils, postId ) {
	await page.getByRole( 'button', { name: 'Save draft' } ).click();
	await page.waitForFunction(
		() =>
			! window.wp.data.select( 'core/editor' ).isSavingPost() &&
			! window.wp.data.select( 'core/editor' ).isEditedPostDirty()
	);

	if ( requestUtils && postId ) {
		return requestUtils.rest( {
			method: 'POST',
			path: `/wp/v2/posts/${ postId }`,
			data: { status: 'publish' },
		} );
	}

	await page.evaluate( async () => {
		window.wp.data
			.dispatch( 'core/editor' )
			.editPost( { status: 'publish' } );
		await window.wp.data.dispatch( 'core/editor' ).savePost();
	} );
	await page.waitForFunction(
		() =>
			! window.wp.data.select( 'core/editor' ).isSavingPost() &&
			! window.wp.data.select( 'core/editor' ).isEditedPostDirty()
	);

	return page.evaluate( () =>
		window.wp.data.select( 'core/editor' ).getCurrentPost()
	);
}

module.exports = {
	attachBrowserGuards,
	expect,
	openIfCollapsed,
	readJsonLdGraph,
	resetState,
	saveDraftAndPublish,
	seedState,
	test,
};
