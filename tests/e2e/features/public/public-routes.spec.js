/**
 * PressWOW SEO public route E2E tests.
 *
 * @package
 */

const { test, expect } = require( '@wordpress/e2e-test-utils-playwright' );
const { request: apiRequest } = require( '@playwright/test' );
const { execFileSync } = require( 'node:child_process' );
const path = require( 'node:path' );

const pluginRoot = path.resolve( __dirname, '../../../..' );

function wpEval( code ) {
	execFileSync(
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
			stdio: 'pipe',
		}
	);
}

async function expectDirectResponse( visitor, route, contentType, bodyMarker ) {
	const response = await visitor.get( route, { maxRedirects: 0 } );

	expect( response.status() ).toBe( 200 );
	expect( response.headers()[ 'content-type' ] ).toBe( contentType );
	expect( response.headers().location ).toBeUndefined();
	expect( await response.text() ).toContain( bodyMarker );
}

test.describe( 'PressWOW SEO public routes', () => {
	test.beforeEach( async ( { requestUtils } ) => {
		await requestUtils.activatePlugin( 'presswow-seo' );
		wpEval(
			[
				"foreach ( get_posts( array( 'post_type' => 'any', 'post_status' => 'any', 'numberposts' => -1, 'meta_key' => '_pwseo_public_route_e2e' ) ) as $post ) { wp_delete_post( $post->ID, true ); }",
				"update_option( 'pwseo_llms_txt_enabled', '' );",
				"update_option( 'pwseo_llms_txt_content', '' );",
				"update_option( 'pwseo_schema_article_post', 'BlogPosting' );",
				"update_option( 'pwseo_indexnow_enabled', false );",
				"update_option( 'blog_public', '1' );",
				"delete_option( 'pwseo_google_verification_filename' );",
				"delete_option( 'pwseo_google_verification_content' );",
				"delete_option( 'pwseo_bing_verification_content' );",
				"delete_option( 'pwseo_schema_article_post' );",
				"delete_option( 'pwseo_schema_article_pwseo_news_e2e' );",
				"delete_option( 'pwseo_sitemap_e2e_post_type_enabled' );",
				"$ids = get_posts( array( 'post_type' => 'any', 'post_status' => 'any', 'numberposts' => -1, 'fields' => 'ids', 'meta_key' => '_pwseo_sitemap_e2e' ) );",
				'foreach ( $ids as $id ) { wp_delete_post( $id, true ); }',
				'flush_rewrite_rules();',
			].join( ' ' )
		);
	} );

	test.afterEach( () => {
		wpEval(
			[
				"$ids = get_posts( array( 'post_type' => 'any', 'post_status' => 'any', 'numberposts' => -1, 'fields' => 'ids', 'meta_key' => '_pwseo_sitemap_e2e' ) );",
				'foreach ( $ids as $id ) { wp_delete_post( $id, true ); }',
				"delete_option( 'pwseo_schema_article_pwseo_news_e2e' );",
				"delete_option( 'pwseo_sitemap_e2e_post_type_enabled' );",
			].join( ' ' )
		);
	} );

	test( 'serves validates and deactivates provider verification files', async ( {
		page,
		admin,
	} ) => {
		const googleFilename = 'google-public-e2e.html';
		const googleBody = 'google-site-verification: ' + googleFilename + '\n';
		const bingBody =
			'<?xml version="1.0" encoding="UTF-8"?><users><user>BING_Public_E2E</user></users>';

		await admin.visitAdminPage( 'options-general.php?page=pwseo-settings' );
		await page
			.getByRole( 'button', { name: /Indexing & Site Verification/ } )
			.click();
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

		const visitor = await apiRequest.newContext( {
			baseURL: process.env.WP_BASE_URL || 'http://localhost:8899',
		} );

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

			await panel
				.locator( '#pwseo-google-verification-content' )
				.fill( 'not valid' );
			await panel
				.getByRole( 'button', { name: 'Save Settings' } )
				.click();
			await expect( page ).toHaveURL( /pwseo_error=index-now/ );
			await expect(
				page.getByText(
					'The Google verification contents do not match the filename.'
				)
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
			await page
				.locator( '#pwseo-panel-index-now' )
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

	test( 'serves llms.txt content and advertises it from robots.txt', async ( {
		page,
	} ) => {
		wpEval(
			[
				"update_option( 'pwseo_llms_txt_enabled', '1' );",
				'update_option( \'pwseo_llms_txt_content\', "# E2E LLMs\\n> Browser route contract." );',
			].join( ' ' )
		);
		wpEval( 'flush_rewrite_rules();' );

		const visitor = await apiRequest.newContext( {
			baseURL: process.env.WP_BASE_URL || 'http://localhost:8899',
		} );
		const response = await visitor.get( '/llms.txt', { maxRedirects: 0 } );
		expect( response.status() ).toBe( 200 );
		expect( response.headers()[ 'content-type' ] ).toBe(
			'text/plain; charset=UTF-8'
		);
		expect( response.headers()[ 'x-robots-tag' ] ).toBe( 'noindex' );
		expect( response.headers().location ).toBeUndefined();
		expect( await response.text() ).toContain( '# E2E LLMs' );
		await visitor.dispose();

		await page.goto( '/robots.txt' );
		await expect( page.locator( 'body' ) ).toContainText( 'Llms-txt:' );
		await expect( page.locator( 'body' ) ).toContainText( '/llms.txt' );
	} );

	test( 'serves sitemap routes without redirects', async () => {
		const indexNowKey = 'abcdef1234567890abcdef1234567890';
		wpEval(
			[
				"update_option( 'pwseo_schema_article_post', 'NewsArticle' );",
				"$news_id = wp_insert_post( array( 'post_status' => 'publish', 'post_title' => 'Public Route News', 'post_content' => 'Current news.' ) );",
				"update_post_meta( $news_id, '_pwseo_public_route_e2e', '1' );",
				"$video_id = wp_insert_post( array( 'post_status' => 'publish', 'post_title' => 'Public Route Video', 'post_content' => 'Video page.' ) );",
				"update_post_meta( $video_id, '_pwseo_public_route_e2e', '1' );",
				"update_post_meta( $video_id, '_pwseo_schema_data', array( 'VideoObject' => array( 'videoUrl' => 'https://example.org/video.mp4', 'thumbnailUrl' => 'https://example.org/thumbnail.jpg' ) ) );",
				"update_option( 'pwseo_indexnow_api_key', '" +
					indexNowKey +
					"' );",
				"update_option( 'pwseo_indexnow_enabled', true );",
				"delete_transient( 'pwseo_has_video_posts' );",
			].join( ' ' )
		);
		wpEval( 'flush_rewrite_rules();' );

		const visitor = await apiRequest.newContext( {
			baseURL: process.env.WP_BASE_URL || 'http://localhost:8899',
		} );

		try {
			await expectDirectResponse(
				visitor,
				'/news-sitemap.xml',
				'application/xml; charset=UTF-8',
				'<news:title>Public Route News</news:title>'
			);
			await expectDirectResponse(
				visitor,
				'/video-sitemap.xml',
				'application/xml; charset=UTF-8',
				'<video:title>Public Route Video</video:title>'
			);
			const newsBody = await (
				await visitor.get( '/news-sitemap.xml', { maxRedirects: 0 } )
			).text();
			expect( newsBody ).not.toContain( '<?xml-stylesheet' );
			const videoBody = await (
				await visitor.get( '/video-sitemap.xml', { maxRedirects: 0 } )
			).text();
			expect( videoBody ).not.toContain( '<?xml-stylesheet' );

			const keyResponse = await visitor.get( '/' + indexNowKey + '.txt', {
				maxRedirects: 0,
			} );
			expect( keyResponse.status() ).toBe( 200 );
			expect( keyResponse.headers()[ 'content-type' ] ).toBe(
				'text/plain; charset=UTF-8'
			);
			expect( keyResponse.headers().location ).toBeUndefined();
			expect( await keyResponse.text() ).toBe( indexNowKey );
		} finally {
			await visitor.dispose();
		}
	} );

	test( 'returns direct 404 responses for empty custom sitemaps', async () => {
		wpEval( 'flush_rewrite_rules();' );
		const visitor = await apiRequest.newContext( {
			baseURL: process.env.WP_BASE_URL || 'http://localhost:8899',
		} );

		try {
			const newsSitemap = await visitor.get( '/news-sitemap.xml', {
				maxRedirects: 0,
			} );
			expect( newsSitemap.status() ).toBe( 404 );
			expect( newsSitemap.headers().location ).toBeUndefined();

			const videoSitemap = await visitor.get( '/video-sitemap.xml', {
				maxRedirects: 0,
			} );
			expect( videoSitemap.status() ).toBe( 404 );
			expect( videoSitemap.headers().location ).toBeUndefined();
		} finally {
			await visitor.dispose();
		}
	} );

	test( 'advertises news and video sitemaps exactly when their endpoints render', async ( {
		page,
	} ) => {
		wpEval(
			[
				"update_option( 'pwseo_sitemap_e2e_post_type_enabled', '1' );",
				"update_option( 'pwseo_schema_article_pwseo_news_e2e', 'NewsArticle' );",
				"$invalid = wp_insert_post( array( 'post_status' => 'publish', 'post_title' => 'Invalid Video Data', 'post_type' => 'post' ) );",
				"update_post_meta( $invalid, '_pwseo_sitemap_e2e', '1' );",
				"update_post_meta( $invalid, '_pwseo_schema_data', array( 'Product' => array( 'name' => 'Not VideoObject' ) ) );",
				"$draft = wp_insert_post( array( 'post_status' => 'draft', 'post_title' => 'Draft Video', 'post_type' => 'post' ) );",
				"update_post_meta( $draft, '_pwseo_sitemap_e2e', '1' );",
				"update_post_meta( $draft, '_pwseo_schema_data', array( 'VideoObject' => array( 'videoUrl' => 'https://example.org/draft.mp4', 'thumbnailUrl' => 'https://example.org/draft.jpg' ) ) );",
			].join( ' ' )
		);

		await page.goto( '/robots.txt' );
		await expect( page.locator( 'body' ) ).not.toContainText(
			'/news-sitemap.xml'
		);
		await expect( page.locator( 'body' ) ).not.toContainText(
			'/video-sitemap.xml'
		);
		expect( ( await page.goto( '/news-sitemap.xml' ) ).status() ).toBe(
			404
		);
		expect( ( await page.goto( '/video-sitemap.xml' ) ).status() ).toBe(
			404
		);

		wpEval(
			[
				"$news = wp_insert_post( array( 'post_status' => 'publish', 'post_title' => 'Renderable E2E News', 'post_type' => 'pwseo_news_e2e', 'post_date_gmt' => gmdate( 'Y-m-d H:i:s', time() - HOUR_IN_SECONDS ) ) );",
				"update_post_meta( $news, '_pwseo_sitemap_e2e', 'news' );",
				"$video = wp_insert_post( array( 'post_status' => 'publish', 'post_title' => 'Renderable E2E Video', 'post_type' => 'post' ) );",
				"update_post_meta( $video, '_pwseo_sitemap_e2e', 'video' );",
				"update_post_meta( $video, '_pwseo_schema_data', array( 'VideoObject' => array( 'videoUrl' => 'https://example.org/renderable.mp4', 'thumbnailUrl' => 'https://example.org/renderable.jpg' ) ) );",
			].join( ' ' )
		);

		await page.goto( '/robots.txt' );
		await expect( page.locator( 'body' ) ).toContainText(
			'/news-sitemap.xml'
		);
		await expect( page.locator( 'body' ) ).toContainText(
			'/video-sitemap.xml'
		);

		const newsResponse = await page.goto( '/news-sitemap.xml' );
		expect( newsResponse.status() ).toBe( 200 );
		await expect( page.locator( 'body' ) ).toContainText(
			'Renderable E2E News'
		);
		const videoResponse = await page.goto( '/video-sitemap.xml' );
		expect( videoResponse.status() ).toBe( 200 );
		await expect( page.locator( 'body' ) ).toContainText(
			'Renderable E2E Video'
		);

		wpEval(
			[
				"$news_ids = get_posts( array( 'post_type' => 'pwseo_news_e2e', 'post_status' => 'any', 'numberposts' => 1, 'fields' => 'ids', 'meta_key' => '_pwseo_sitemap_e2e', 'meta_value' => 'news' ) );",
				"$video_ids = get_posts( array( 'post_type' => 'post', 'post_status' => 'any', 'numberposts' => 1, 'fields' => 'ids', 'meta_key' => '_pwseo_sitemap_e2e', 'meta_value' => 'video' ) );",
				'$news = reset( $news_ids );',
				'$video = reset( $video_ids );',
				"wp_update_post( array( 'ID' => $news, 'post_status' => 'draft' ) );",
				"delete_post_meta( $video, '_pwseo_schema_data' );",
			].join( ' ' )
		);

		await page.goto( '/robots.txt' );
		await expect( page.locator( 'body' ) ).not.toContainText(
			'/news-sitemap.xml'
		);
		await expect( page.locator( 'body' ) ).not.toContainText(
			'/video-sitemap.xml'
		);
		expect( ( await page.goto( '/news-sitemap.xml' ) ).status() ).toBe(
			404
		);
		expect( ( await page.goto( '/video-sitemap.xml' ) ).status() ).toBe(
			404
		);
	} );
} );
