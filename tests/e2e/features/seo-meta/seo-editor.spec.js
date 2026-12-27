/**
 * PressWOW SEO editor E2E tests.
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

async function openSeoSidebar( page ) {
	const welcomeGuide = page.locator( '.components-modal__screen-overlay' );
	if ( await welcomeGuide.isVisible().catch( () => false ) ) {
		await welcomeGuide.getByRole( 'button', { name: 'Close' } ).click();
	}

	await page.getByRole( 'button', { name: 'SEO', exact: true } ).click();

	return page.locator( '.interface-complementary-area' );
}

async function saveDraftAndPublish( page, requestUtils, postId ) {
	await page.getByRole( 'button', { name: 'Save draft' } ).click();
	await expect(
		page.getByRole( 'button', { name: 'Saved', exact: true } )
	).toBeVisible( {
		timeout: 15000,
	} );

	return requestUtils.rest( {
		method: 'POST',
		path: `/wp/v2/posts/${ postId }`,
		data: { status: 'publish' },
	} );
}

async function getJsonLdItems( page ) {
	const blocks = page.locator( 'script[type="application/ld+json"]' );
	await expect( blocks ).toHaveCount( 1 );

	const parsed = JSON.parse( await blocks.first().textContent() );
	expect( parsed[ '@context' ] ).toBe( 'https://schema.org' );
	expect( Array.isArray( parsed[ '@graph' ] ) ).toBe( true );

	return parsed[ '@graph' ];
}

test.describe( 'PressWOW SEO editor sidebar', () => {
	test.beforeEach( async ( { requestUtils } ) => {
		await requestUtils.activatePlugin( 'presswow-seo' );
		await requestUtils.activateTheme( 'twentytwentyfive' );
		await requestUtils.deleteAllPosts();
	} );

	test( 'saves SEO title and description from the editor sidebar', async ( {
		page,
		admin,
		requestUtils,
	} ) => {
		const post = await requestUtils.createPost( {
			status: 'draft',
			title: 'SEO E2E Post',
			content: 'SEO E2E body.',
		} );

		await admin.visitAdminPage( `post.php?post=${ post.id }&action=edit` );

		const sidebar = await openSeoSidebar( page );
		await sidebar
			.getByLabel( 'Title', { exact: true } )
			.fill( 'E2E SEO title' );
		await sidebar
			.getByLabel( 'Description', { exact: true } )
			.fill( 'E2E SEO description.' );

		await page.getByRole( 'button', { name: 'Save draft' } ).click();
		await expect( page.locator( '.components-snackbar' ) ).toContainText(
			/saved|updated|published/i
		);

		const saved = await requestUtils.rest( {
			path: `/wp/v2/posts/${ post.id }`,
			params: { context: 'edit' },
		} );

		expect( saved.meta._pwseo_title ).toBe( 'E2E SEO title' );
		expect( saved.meta._pwseo_description ).toBe( 'E2E SEO description.' );
	} );

	test( 'saves content and visibility settings in the editor and emits frontend meta tags', async ( {
		page,
		admin,
		requestUtils,
	} ) => {
		const post = await requestUtils.createPost( {
			status: 'draft',
			title: 'SEO Frontend Contract Post',
			content: 'SEO frontend contract body.',
		} );

		await admin.visitAdminPage( `post.php?post=${ post.id }&action=edit` );

		const sidebar = await openSeoSidebar( page );
		await sidebar
			.getByLabel( 'Title', { exact: true } )
			.fill( 'Sidebar Frontend Title' );
		await sidebar
			.getByLabel( 'Keywords', { exact: true } )
			.fill( 'private, editorial, tags' );
		await sidebar
			.getByLabel( 'Description', { exact: true } )
			.fill( 'Sidebar frontend description.' );
		await sidebar
			.getByLabel( 'Hide this content from search engines' )
			.check();
		await sidebar
			.getByLabel( 'Tell search engines not to follow links' )
			.check();

		const published = await saveDraftAndPublish(
			page,
			requestUtils,
			post.id
		);
		await page.goto( published.link );

		await expect( page ).toHaveTitle( /Sidebar Frontend Title/ );
		await expect(
			page.locator( 'meta[name="description"]' )
		).toHaveAttribute( 'content', 'Sidebar frontend description.' );
		const robots = page.locator( 'meta[name="robots"]' );
		await expect( robots ).toHaveCount( 1 );
		await expect( robots ).toHaveAttribute(
			'content',
			/(?:^|, )max-image-preview:large(?:, |$)/
		);
		await expect( robots ).toHaveAttribute(
			'content',
			/(?:^|, )noindex(?:, |$)/
		);
		await expect( robots ).toHaveAttribute(
			'content',
			/(?:^|, )nofollow(?:, |$)/
		);
		await expect(
			page.locator( 'meta[property="og:title"]' )
		).toHaveAttribute( 'content', 'Sidebar Frontend Title' );
		await expect(
			page.locator( 'meta[name="twitter:title"]' )
		).toHaveAttribute( 'content', 'Sidebar Frontend Title' );
		await expect( page.locator( 'meta[name="keywords"]' ) ).toHaveCount(
			0
		);
		await expect( page.locator( 'body' ) ).not.toContainText(
			'private, editorial, tags'
		);
	} );

	test( 'saves keywords and visibility controls from the editor sidebar', async ( {
		page,
		admin,
		requestUtils,
	} ) => {
		const post = await requestUtils.createPost( {
			status: 'draft',
			title: 'SEO Visibility E2E Post',
			content: 'SEO visibility body.',
		} );

		await admin.visitAdminPage( `post.php?post=${ post.id }&action=edit` );

		const sidebar = await openSeoSidebar( page );
		await sidebar
			.getByLabel( 'Keywords', { exact: true } )
			.fill( 'editor, visibility, seo' );
		await sidebar
			.getByLabel( 'Hide this content from search engines' )
			.check();
		await sidebar
			.getByLabel( 'Tell search engines not to follow links' )
			.check();

		await page.getByRole( 'button', { name: 'Save draft' } ).click();
		await expect( page.locator( '.components-snackbar' ) ).toContainText(
			/saved|updated|published/i
		);

		const saved = await requestUtils.rest( {
			path: `/wp/v2/posts/${ post.id }`,
			params: { context: 'edit' },
		} );

		expect( saved.meta._pwseo_keywords ).toBe( 'editor, visibility, seo' );
		expect( saved.meta._pwseo_noindex ).toBe( true );
		expect( saved.meta._pwseo_nofollow ).toBe( true );
	} );

	test( 'opens sidebar sections in requested order and saves audience and schema controls', async ( {
		page,
		admin,
		requestUtils,
	} ) => {
		const post = await requestUtils.createPost( {
			status: 'draft',
			title: 'SEO Sidebar Settings E2E Post',
			content: 'SEO sidebar settings body.',
		} );

		await admin.visitAdminPage( `post.php?post=${ post.id }&action=edit` );

		const sidebar = await openSeoSidebar( page );
		const panelNames = await sidebar
			.locator( '.components-panel__body-title button' )
			.evaluateAll( ( buttons ) =>
				buttons.map( ( button ) => button.textContent.trim() )
			);

		expect( panelNames.indexOf( 'Schema' ) ).toBeGreaterThan( -1 );
		expect( panelNames.indexOf( 'Audiences' ) ).toBeGreaterThan( -1 );
		expect( panelNames.indexOf( 'Visibility' ) ).toBeGreaterThan( -1 );
		expect( panelNames.indexOf( 'Schema' ) ).toBeLessThan(
			panelNames.indexOf( 'Audiences' )
		);
		expect( panelNames.indexOf( 'Audiences' ) ).toBeLessThan(
			panelNames.indexOf( 'Visibility' )
		);

		await expect(
			sidebar.getByRole( 'button', { name: 'Schema' } )
		).toHaveAttribute( 'aria-expanded', 'true' );
		await expect(
			sidebar.getByRole( 'button', { name: 'Audiences' } )
		).toHaveAttribute( 'aria-expanded', 'true' );
		await expect(
			sidebar.getByRole( 'button', { name: 'Visibility' } )
		).toHaveAttribute( 'aria-expanded', 'true' );

		await sidebar.getByLabel( 'Problem aware' ).check();
		await sidebar.getByLabel( 'Solution aware' ).check();
		await sidebar.getByLabel( 'Add schema type' ).selectOption( 'Product' );
		await sidebar.getByLabel( 'Price *' ).fill( '99.00' );
		await sidebar.getByLabel( 'Currency *' ).selectOption( 'CHF' );
		await sidebar.getByLabel( 'Availability' ).selectOption( 'InStock' );

		await page.getByRole( 'button', { name: 'Save draft' } ).click();
		await expect( page.locator( '.components-snackbar' ) ).toContainText(
			/saved|updated|published/i
		);

		const saved = await requestUtils.rest( {
			path: `/wp/v2/posts/${ post.id }`,
			params: { context: 'edit' },
		} );

		expect( saved.meta._pwseo_audience_awareness ).toEqual( [
			'problem-aware',
			'solution-aware',
		] );
		expect( saved.meta._pwseo_schema_types ).toEqual( [ 'Product' ] );
		expect( saved.meta._pwseo_schema_data.Product.price ).toBe( '99.00' );
		expect( saved.meta._pwseo_schema_data.Product.currency ).toBe( 'CHF' );
		expect( saved.meta._pwseo_schema_data.Product.availability ).toBe(
			'InStock'
		);
	} );

	test( 'saves configured audience assignments from the sidebar without frontend output', async ( {
		page,
		admin,
		requestUtils,
	} ) => {
		wpEval(
			`update_option( 'pwseo_audiences', array(
				'aud_editors' => array( 'name' => 'Editors' ),
				'aud_buyers'  => array( 'name' => 'Buyers' ),
			) );`
		);

		const post = await requestUtils.createPost( {
			status: 'draft',
			title: 'Audience Sidebar E2E Post',
			content: 'Audience sidebar e2e body.',
		} );

		await admin.visitAdminPage( `post.php?post=${ post.id }&action=edit` );

		const sidebar = await openSeoSidebar( page );
		await sidebar.getByLabel( 'Editors' ).check();
		await sidebar.getByLabel( 'Buyers' ).check();
		await sidebar.getByLabel( 'Problem aware' ).check();
		await sidebar.getByLabel( 'Product aware' ).check();

		const published = await saveDraftAndPublish(
			page,
			requestUtils,
			post.id
		);
		const saved = await requestUtils.rest( {
			path: `/wp/v2/posts/${ post.id }`,
			params: { context: 'edit' },
		} );

		expect( saved.meta._pwseo_audiences ).toEqual( [
			'aud_editors',
			'aud_buyers',
		] );
		expect( saved.meta._pwseo_audience_awareness ).toEqual( [
			'problem-aware',
			'product-aware',
		] );

		await page.goto( published.link );
		await expect( page.locator( 'body' ) ).not.toContainText( 'Editors' );
		await expect( page.locator( 'body' ) ).not.toContainText(
			'Product aware'
		);
	} );

	test( 'saves custom schema author settings and emits frontend author tags', async ( {
		page,
		admin,
		requestUtils,
	} ) => {
		const post = await requestUtils.createPost( {
			status: 'draft',
			title: 'Schema Author Sidebar E2E Post',
			content: 'Schema author sidebar e2e body.',
		} );

		await admin.visitAdminPage( `post.php?post=${ post.id }&action=edit` );

		const sidebar = await openSeoSidebar( page );
		await sidebar
			.getByLabel( 'Who is the author?' )
			.selectOption( 'custom' );
		await sidebar.getByLabel( 'Author Name' ).fill( 'E2E Custom Author' );
		await sidebar
			.getByLabel( 'Author URL' )
			.fill( 'https://example.org/e2e-author/' );
		await sidebar
			.getByLabel( 'Author Image URL' )
			.fill( 'https://example.org/e2e-author.jpg' );

		const published = await saveDraftAndPublish(
			page,
			requestUtils,
			post.id
		);
		const saved = await requestUtils.rest( {
			path: `/wp/v2/posts/${ post.id }`,
			params: { context: 'edit' },
		} );

		expect( saved.meta._pwseo_schema_author_source ).toBe( 'custom' );
		expect( saved.meta._pwseo_schema_author_name ).toBe(
			'E2E Custom Author'
		);
		expect( saved.meta._pwseo_schema_author_url ).toBe(
			'https://example.org/e2e-author/'
		);
		expect( saved.meta._pwseo_schema_author_image ).toBe(
			'https://example.org/e2e-author.jpg'
		);

		await page.goto( published.link );
		await expect( page.locator( 'meta[name="author"]' ) ).toHaveAttribute(
			'content',
			'E2E Custom Author'
		);
		await expect(
			page.locator( 'meta[property="article:author"]' )
		).toHaveAttribute( 'content', 'https://example.org/e2e-author/' );
	} );

	test( 'uses the single saved location default for location-backed schema and allows clearing it', async ( {
		page,
		admin,
		requestUtils,
	} ) => {
		wpEval(
			`update_option( 'pwseo_schema_post_enabled', array( 'Product', 'Event', 'Service', 'LocalBusiness' ) );
			update_option( 'pwseo_locations', array(
				'loc_only' => array(
					'internal_name' => 'Only E2E Location',
					'name_custom'   => true,
					'name'          => 'Only E2E Business',
					'business_type' => 'ProfessionalService',
					'street'        => 'E2E Street 1',
					'city'          => 'Zurich',
					'postal'        => '8000',
					'country'       => 'CH',
					'price_range'   => '$$',
					'service_areas' => array(
						array( 'name' => 'Switzerland' ),
					),
				),
			) );`
		);

		const defaultedPost = await requestUtils.createPost( {
			status: 'draft',
			title: 'Default Location Service',
			content: 'Default location service body.',
		} );

		await admin.visitAdminPage(
			`post.php?post=${ defaultedPost.id }&action=edit`
		);
		let sidebar = await openSeoSidebar( page );
		await sidebar.getByLabel( 'Add schema type' ).selectOption( 'Service' );
		await expect( sidebar.getByLabel( 'Location' ) ).toHaveValue(
			'loc_only'
		);

		let published = await saveDraftAndPublish(
			page,
			requestUtils,
			defaultedPost.id
		);
		await page.goto( published.link );

		let jsonLd = await getJsonLdItems( page );
		let serviceSchema = jsonLd.find(
			( item ) => item[ '@type' ] === 'Service'
		);
		expect( serviceSchema ).toBeTruthy();
		expect( serviceSchema.serviceType ).toBe( 'Default Location Service' );
		expect( serviceSchema.areaServed ).toBe( 'Switzerland' );
		expect( serviceSchema.priceRange ).toBe( '$$' );

		const clearedPost = await requestUtils.createPost( {
			status: 'draft',
			title: 'Cleared Location Service',
			content: 'Cleared location service body.',
		} );

		await admin.visitAdminPage(
			`post.php?post=${ clearedPost.id }&action=edit`
		);
		sidebar = await openSeoSidebar( page );
		await sidebar.getByLabel( 'Add schema type' ).selectOption( 'Service' );
		await expect( sidebar.getByLabel( 'Location' ) ).toHaveValue(
			'loc_only'
		);
		await sidebar.getByLabel( 'Location' ).selectOption( '' );

		published = await saveDraftAndPublish(
			page,
			requestUtils,
			clearedPost.id
		);
		await page.goto( published.link );

		jsonLd = await getJsonLdItems( page );
		serviceSchema = jsonLd.find(
			( item ) => item[ '@type' ] === 'Service'
		);
		expect( serviceSchema ).toBeTruthy();
		expect( serviceSchema.serviceType ).toBe( 'Cleared Location Service' );
		expect( serviceSchema.areaServed ).toBeUndefined();
		expect( serviceSchema.priceRange ).toBeUndefined();
	} );

	test( 'outputs Service schema defaults on the frontend when service fields are empty', async ( {
		page,
		requestUtils,
	} ) => {
		const settings = await requestUtils.getSiteSettings();

		const post = await requestUtils.createPost( {
			status: 'publish',
			title: 'E2E Service Page Title',
			content: 'E2E service schema body.',
			meta: {
				_pwseo_title: 'E2E SEO Title Should Not Be Service Type',
				_pwseo_schema_types: [ 'Service' ],
				_pwseo_schema_data: {
					Service: {},
				},
			},
		} );

		await page.goto( post.link );

		const jsonLd = await getJsonLdItems( page );
		const serviceSchema = jsonLd.find(
			( item ) => item[ '@type' ] === 'Service'
		);

		expect( serviceSchema ).toBeTruthy();
		expect( serviceSchema.serviceType ).toBe( 'E2E Service Page Title' );
		expect( serviceSchema.serviceType ).not.toBe(
			'E2E SEO Title Should Not Be Service Type'
		);

		const providerSchema = jsonLd.find(
			( item ) => item[ '@id' ] === serviceSchema.provider[ '@id' ]
		);
		expect( providerSchema ).toBeTruthy();
		expect( providerSchema.name ).toBe( settings.title );
	} );
} );
