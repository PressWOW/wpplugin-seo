/**
 * PressWOW SEO public route E2E tests.
 *
 * @package
 */

const { request: apiRequest } = require( '@playwright/test' );
const {
	test,
	expect,
	resetState,
	seedState,
	openIfCollapsed,
} = require( '../../helpers/e2e-fixture' );

const baseURL = process.env.WP_BASE_URL || 'http://localhost:8899';

async function expectDirectResponse(
	visitor,
	route,
	contentType,
	bodyMarker,
	robotsTag
) {
	const response = await visitor.get( route, { maxRedirects: 0 } );
	expect( response.status() ).toBe( 200 );
	expect( response.headers()[ 'content-type' ] ).toContain( contentType );
	expect( response.headers().location ).toBeUndefined();
	if ( robotsTag ) {
		expect( response.headers()[ 'x-robots-tag' ] ).toBe( robotsTag );
	}
	const body = await response.text();
	expect( body ).toContain( bodyMarker );
	return body;
}

test.describe( 'PressWOW SEO public routes', () => {
	test.beforeEach( async ( { requestUtils } ) => {
		await requestUtils.activatePlugin( 'presswow-seo' );
		await resetState( requestUtils );
	} );

	test( 'uploads, serves, validates, and clears provider verification files', async ( {
		page,
		admin,
	} ) => {
		const googleFilename = 'google-public-e2e.html';
		const googleBody = 'google-site-verification: ' + googleFilename + '\n';
		const bingBody =
			'<?xml version="1.0" encoding="UTF-8"?><users><user>BING_Public_E2E</user></users>';

		await admin.visitAdminPage( 'options-general.php?page=pwseo-settings' );
		await openIfCollapsed(
			page.getByRole( 'button', {
				name: /Indexing & Site Verification/,
			} )
		);
		const panel = page.locator( '#pwseo-panel-index-now' );
		await panel.locator( '#pwseo-file-verification-files' ).setInputFiles( [
			{
				name: googleFilename,
				mimeType: 'text/html',
				buffer: Buffer.from( googleBody ),
			},
			{
				name: 'BingSiteAuth.xml',
				mimeType: 'application/xml',
				buffer: Buffer.from( bingBody ),
			},
		] );
		await panel.getByRole( 'button', { name: 'Save Settings' } ).click();
		await expect( page ).toHaveURL( /pwseo_saved=index-now/ );

		const visitor = await apiRequest.newContext( { baseURL } );
		try {
			const googleResponse = await visitor.get( '/' + googleFilename, {
				maxRedirects: 0,
			} );
			expect( googleResponse.status() ).toBe( 200 );
			expect( googleResponse.headers().location ).toBeUndefined();
			expect( googleResponse.headers()[ 'content-type' ] ).toBe(
				'text/html; charset=UTF-8'
			);
			expect( googleResponse.headers()[ 'x-robots-tag' ] ).toBe(
				'noindex, nofollow'
			);
			expect( googleResponse.headers()[ 'x-content-type-options' ] ).toBe(
				'nosniff'
			);
			expect( await googleResponse.text() ).toBe( googleBody );

			const bingResponse = await visitor.get( '/BingSiteAuth.xml', {
				maxRedirects: 0,
			} );
			expect( bingResponse.status() ).toBe( 200 );
			expect( bingResponse.headers().location ).toBeUndefined();
			expect( bingResponse.headers()[ 'content-type' ] ).toBe(
				'application/xml; charset=UTF-8'
			);
			expect( bingResponse.headers()[ 'x-robots-tag' ] ).toBe(
				'noindex, nofollow'
			);
			expect( bingResponse.headers()[ 'x-content-type-options' ] ).toBe(
				'nosniff'
			);
			expect( await bingResponse.text() ).toBe( bingBody );

			await openIfCollapsed(
				page.getByRole( 'button', {
					name: /Indexing & Site Verification/,
				} )
			);
			await panel
				.locator( '#pwseo-google-verification-content' )
				.fill( 'not valid' );
			await panel
				.getByRole( 'button', { name: 'Save Settings' } )
				.click();
			await expect( page ).toHaveURL( /pwseo_error=index-now/ );
			await expect(
				page.locator( '.notice-error' ).first()
			).toBeVisible();
			await expect(
				page.locator( '#pwseo-google-verification-content' )
			).toHaveValue( googleBody );
			expect(
				(
					await visitor.get( '/' + googleFilename, {
						maxRedirects: 0,
					} )
				).status()
			).toBe( 200 );

			await page
				.locator( '#pwseo-google-verification-filename' )
				.fill( '' );
			await page
				.locator( '#pwseo-google-verification-content' )
				.fill( '' );
			await panel
				.getByRole( 'button', { name: 'Save Settings' } )
				.click();
			await expect( page ).toHaveURL( /pwseo_saved=index-now/ );
			expect(
				(
					await visitor.get( '/' + googleFilename, {
						maxRedirects: 0,
					} )
				).status()
			).toBe( 404 );
			expect(
				(
					await visitor.get( '/BingSiteAuth.xml', {
						maxRedirects: 0,
					} )
				).status()
			).toBe( 200 );
		} finally {
			await visitor.dispose();
		}
	} );

	test( 'serves llms.txt, robots.txt, sitemaps, and IndexNow key without redirects', async ( {
		requestUtils,
	} ) => {
		const indexNowKey = 'abcdef1234567890abcdef1234567890';
		const visitor = await apiRequest.newContext( { baseURL } );

		try {
			for ( const route of [
				'/news-sitemap.xml',
				'/video-sitemap.xml',
			] ) {
				const emptyRes = await visitor.get( route, {
					maxRedirects: 0,
				} );
				expect( emptyRes.status(), route ).toBe( 404 );
				expect( emptyRes.headers().location, route ).toBeUndefined();
			}

			await seedState( requestUtils, {
				options: {
					pwseo_llms_txt_enabled: '1',
					pwseo_llms_txt_content:
						'# E2E LLMs\n> Browser route contract.',
					pwseo_schema_article_post: 'NewsArticle',
					pwseo_indexnow_api_key: indexNowKey,
					pwseo_indexnow_enabled: true,
				},
				posts: [
					{
						post_title: 'Public Route News',
						post_content: 'Current news.',
						post_status: 'publish',
					},
					{
						post_title: 'Public Route Video',
						post_content: 'Video page.',
						post_status: 'publish',
						meta: {
							_pwseo_schema_data: {
								VideoObject: {
									videoUrl: 'https://example.org/video.mp4',
									thumbnailUrl:
										'https://example.org/thumbnail.jpg',
								},
							},
						},
					},
				],
				flush_rewrites: true,
			} );

			const llmsRes = await visitor.get( '/llms.txt', {
				maxRedirects: 0,
			} );
			expect( llmsRes.status() ).toBe( 200 );
			expect( llmsRes.headers()[ 'content-type' ] ).toBe(
				'text/plain; charset=UTF-8'
			);
			expect( llmsRes.headers()[ 'x-robots-tag' ] ).toBe( 'noindex' );
			expect( llmsRes.headers().location ).toBeUndefined();
			expect( await llmsRes.text() ).toContain( '# E2E LLMs' );

			const robotsBody = await (
				await visitor.get( '/robots.txt', { maxRedirects: 0 } )
			).text();
			expect( robotsBody ).toContain( 'Llms-txt:' );
			expect( robotsBody ).toContain( '/llms.txt' );
			expect( robotsBody ).toContain( '/news-sitemap.xml' );
			expect( robotsBody ).toContain( '/video-sitemap.xml' );

			const wpSitemapRes = await visitor.get( '/wp-sitemap.xml', {
				maxRedirects: 0,
			} );
			expect( wpSitemapRes.status() ).toBe( 200 );
			expect( await wpSitemapRes.text() ).toContain( '<sitemapindex' );

			const newsBody = await expectDirectResponse(
				visitor,
				'/news-sitemap.xml',
				'application/xml; charset=UTF-8',
				'<news:title>Public Route News</news:title>',
				'noindex, follow'
			);
			expect( newsBody ).not.toContain( '<?xml-stylesheet' );

			const videoBody = await expectDirectResponse(
				visitor,
				'/video-sitemap.xml',
				'application/xml; charset=UTF-8',
				'<video:title>Public Route Video</video:title>',
				'noindex, follow'
			);
			expect( videoBody ).not.toContain( '<?xml-stylesheet' );

			const keyRes = await visitor.get( '/' + indexNowKey + '.txt', {
				maxRedirects: 0,
			} );
			expect( keyRes.status() ).toBe( 200 );
			expect( keyRes.headers()[ 'content-type' ] ).toBe(
				'text/plain; charset=UTF-8'
			);
			expect( keyRes.headers().location ).toBeUndefined();
			expect( await keyRes.text() ).toBe( indexNowKey );
		} finally {
			await visitor.dispose();
		}
	} );
} );
