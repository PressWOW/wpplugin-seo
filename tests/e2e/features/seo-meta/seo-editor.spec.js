/**
 * PressWOW SEO editor sidebar and frontend contract E2E tests.
 *
 * @package
 */

const {
	attachBrowserGuards,
	test,
	expect,
	resetState,
	seedState,
	readJsonLdGraph,
	saveDraftAndPublish,
} = require( '../../helpers/e2e-fixture' );

async function openPostEditor( req, admin, page, title ) {
	const post = await req.createPost( {
		status: 'draft',
		title,
		content: `${ title } body.`,
	} );
	await admin.visitAdminPage( `post.php?post=${ post.id }&action=edit` );
	const welcome = page.locator( '.components-modal__screen-overlay' );
	if ( await welcome.isVisible().catch( () => false ) ) {
		await welcome.getByRole( 'button', { name: 'Close' } ).click();
	}
	await page.getByRole( 'button', { name: 'SEO', exact: true } ).click();
	return { post, sidebar: page.locator( '.interface-complementary-area' ) };
}

const getEditPost = ( req, id ) =>
	req.rest( { path: `/wp/v2/posts/${ id }`, params: { context: 'edit' } } );

test.describe( 'PressWOW SEO editor sidebar', () => {
	test.beforeEach( async ( { requestUtils } ) => {
		await requestUtils.activatePlugin( 'presswow-seo' );
		await resetState( requestUtils );
	} );

	test( 'emits frontend meta tags and admin-bar SEO dashboard for logged-in editors only', async ( {
		page,
		admin,
		browser,
		requestUtils: req,
	} ) => {
		const { post, sidebar } = await openPostEditor(
			req,
			admin,
			page,
			'SEO Frontend Contract Post'
		);
		for ( const [ label, val ] of [
			[ 'Title', 'Sidebar Frontend Title' ],
			[ 'Keywords', 'private, editorial, tags' ],
			[ 'Description', 'Sidebar frontend description.' ],
		] ) {
			await sidebar.getByLabel( label, { exact: true } ).fill( val );
		}
		for ( const label of [
			'Hide this content from search engines',
			'Tell search engines not to follow links',
		] ) {
			await sidebar.getByLabel( label ).check();
		}

		const pub = await saveDraftAndPublish( page, req, post.id );
		await page.goto( pub.link );

		await expect( page ).toHaveTitle( /Sidebar Frontend Title/ );
		for ( const [ sel, expected ] of [
			[ 'name="description"', 'Sidebar frontend description.' ],
			[ 'property="og:title"', 'Sidebar Frontend Title' ],
			[ 'name="twitter:title"', 'Sidebar Frontend Title' ],
		] ) {
			const tag = page.locator( `meta[${ sel }]` );
			await expect( tag ).toHaveAttribute( 'content', expected );
		}
		const robots = page.locator( 'meta[name="robots"]' );
		await expect( robots ).toHaveCount( 1 );
		const dirs = [ 'max-image-preview:large', 'noindex', 'nofollow' ];
		for ( const dir of dirs ) {
			const re = new RegExp( `(?:^|, )${ dir }(?:, |$)` );
			await expect( robots ).toHaveAttribute( 'content', re );
		}
		await expect( page.locator( 'meta[name="keywords"]' ) ).toHaveCount(
			0
		);
		await expect( page.locator( 'body' ) ).not.toContainText(
			'private, editorial, tags'
		);

		const bar = page.locator( '#wp-admin-bar-pwseo' );
		await expect( bar ).toBeVisible();
		await expect( bar.locator( '.pwseo-dot--warn' ) ).toBeVisible();
		await bar.hover();
		await expect( bar.locator( '.pwseo-d__score-value' ) ).toHaveText(
			/^\d+%$/
		);
		await expect(
			bar.locator( '.pwseo-d__badge--warning' ).first()
		).toBeVisible();

		const visitorCtx = await browser.newContext( {
			storageState: { cookies: [], origins: [] },
		} );
		try {
			const vPage = await visitorCtx.newPage();
			const visitorErrors = attachBrowserGuards( vPage );
			await vPage.goto( pub.link );
			await expect( vPage.locator( '#wp-admin-bar-pwseo' ) ).toHaveCount(
				0
			);
			expect( visitorErrors ).toEqual( [] );
		} finally {
			await visitorCtx.close();
		}
	} );

	test( 'saves Product schema and custom author from the sidebar and emits author tags', async ( {
		page,
		admin,
		requestUtils: req,
	} ) => {
		const { post, sidebar } = await openPostEditor(
			req,
			admin,
			page,
			'Schema Product Author Post'
		);
		for ( const [ label, val ] of [
			[ 'Add schema type', 'Product' ],
			[ 'Currency *', 'CHF' ],
			[ 'Availability', 'InStock' ],
			[ 'Who is the author?', 'custom' ],
		] ) {
			await sidebar.getByLabel( label ).selectOption( val );
		}
		for ( const [ label, val ] of [
			[ 'Price *', '99.00' ],
			[ 'Author Name', 'E2E Custom Author' ],
			[ 'Author URL', 'https://example.org/e2e-author/' ],
			[ 'Author Image URL', 'https://example.org/e2e-author.jpg' ],
		] ) {
			await sidebar.getByLabel( label ).fill( val );
		}

		const pub = await saveDraftAndPublish( page, req, post.id );
		const saved = await getEditPost( req, post.id );
		expect( saved.meta ).toMatchObject( {
			_pwseo_schema_types: [ 'Product' ],
			_pwseo_schema_author_source: 'custom',
			_pwseo_schema_author_name: 'E2E Custom Author',
			_pwseo_schema_author_url: 'https://example.org/e2e-author/',
			_pwseo_schema_author_image: 'https://example.org/e2e-author.jpg',
		} );
		expect( saved.meta._pwseo_schema_data.Product ).toMatchObject( {
			price: '99.00',
			currency: 'CHF',
			availability: 'InStock',
		} );

		await page.goto( pub.link );
		await expect( page.locator( 'meta[name="author"]' ) ).toHaveAttribute(
			'content',
			'E2E Custom Author'
		);
		await expect(
			page.locator( 'meta[property="article:author"]' )
		).toHaveAttribute( 'content', 'https://example.org/e2e-author/' );

		const product = ( await readJsonLdGraph( page ) ).find(
			( item ) => item[ '@type' ] === 'Product'
		);
		expect( product ).toBeTruthy();
		expect( product.offers ).toMatchObject( {
			'@type': 'Offer',
			price: '99.00',
			priceCurrency: 'CHF',
			availability: 'https://schema.org/InStock',
		} );
	} );

	test( 'saves configured audiences and awareness without leaking to the frontend', async ( {
		page,
		admin,
		requestUtils: req,
	} ) => {
		await seedState( req, {
			audiences: {
				aud_editors: { name: 'Editors' },
				aud_buyers: { name: 'Buyers' },
			},
		} );
		const { post, sidebar } = await openPostEditor(
			req,
			admin,
			page,
			'Audience Sidebar E2E Post'
		);
		const boxes = [ 'Editors', 'Buyers', 'Problem aware', 'Product aware' ];
		for ( const label of boxes ) {
			await sidebar.getByLabel( label ).check();
		}

		const pub = await saveDraftAndPublish( page, req, post.id );
		const saved = await getEditPost( req, post.id );
		expect( saved.meta._pwseo_audiences ).toEqual( [
			'aud_editors',
			'aud_buyers',
		] );
		expect( saved.meta._pwseo_audience_awareness ).toEqual( [
			'problem-aware',
			'product-aware',
		] );

		await page.goto( pub.link );
		const body = page.locator( 'body' );
		await expect( body ).not.toContainText( 'Editors' );
		await expect( body ).not.toContainText( 'Product aware' );
	} );

	test( 'defaults a single saved location on Service schema and allows clearing it', async ( {
		page,
		admin,
		requestUtils: req,
	} ) => {
		const types = [ 'Product', 'Event', 'Service', 'LocalBusiness' ];
		await seedState( req, {
			options: { pwseo_schema_post_enabled: types },
			locations: {
				loc_only: {
					internal_name: 'Only E2E Location',
					name_custom: true,
					name: 'Only E2E Business',
					business_type: 'ProfessionalService',
					street: 'E2E Street 1',
					city: 'Zurich',
					postal: '8000',
					country: 'CH',
					price_range: '$$',
					service_areas: [ { name: 'Switzerland' } ],
				},
			},
		} );

		const scenarios = [
			[ 'Default Location Service', false, 'Switzerland', '$$' ],
			[ 'Cleared Location Service', true, undefined, undefined ],
		];
		for ( const [ title, clear, areaServed, priceRange ] of scenarios ) {
			const { post, sidebar } = await openPostEditor(
				req,
				admin,
				page,
				title
			);
			await sidebar
				.getByLabel( 'Add schema type' )
				.selectOption( 'Service' );
			const loc = sidebar.getByLabel( 'Location' );
			await expect( loc ).toHaveValue( 'loc_only' );
			if ( clear ) {
				await loc.selectOption( '' );
			}

			const pub = await saveDraftAndPublish( page, req, post.id );
			await page.goto( pub.link );
			const svc = ( await readJsonLdGraph( page ) ).find(
				( item ) => item[ '@type' ] === 'Service'
			);
			expect( svc ).toBeTruthy();
			expect( svc.serviceType ).toBe( title );
			expect( svc.areaServed ).toBe( areaServed );
			expect( svc.priceRange ).toBe( priceRange );
		}
	} );
} );
