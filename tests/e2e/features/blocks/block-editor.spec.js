/**
 * PressWOW SEO block editor E2E tests.
 *
 * @package
 */

const { test, expect } = require( '@wordpress/e2e-test-utils-playwright' );

async function saveDraftAndPublish( page, requestUtils, postId ) {
	await page.getByRole( 'button', { name: 'Save draft' } ).click();
	await expect( page.locator( '.components-snackbar' ) ).toContainText(
		/saved|updated|published/i
	);

	return requestUtils.rest( {
		method: 'POST',
		path: `/wp/v2/posts/${ postId }`,
		data: { status: 'publish' },
	} );
}

async function selectBlockByName( page, blockName ) {
	await page.waitForFunction(
		( name ) =>
			window?.wp?.data
				?.select( 'core/block-editor' )
				?.getBlocks()
				?.some( ( block ) => block.name === name ),
		blockName
	);
	await page.evaluate( ( name ) => {
		const blocks = window.wp.data.select( 'core/block-editor' ).getBlocks();
		const block = [ ...blocks ]
			.reverse()
			.find( ( item ) => item.name === name );
		window.wp.data
			.dispatch( 'core/block-editor' )
			.selectBlock( block.clientId );
	}, blockName );
}

async function getJsonLdItems( page ) {
	const blocks = page.locator( 'script[type="application/ld+json"]' );
	await expect( blocks ).toHaveCount( 1 );

	const parsed = JSON.parse( await blocks.first().textContent() );
	expect( parsed[ '@context' ] ).toBe( 'https://schema.org' );
	expect( Array.isArray( parsed[ '@graph' ] ) ).toBe( true );

	return parsed[ '@graph' ];
}

test.describe( 'PressWOW SEO block editor integrations', () => {
	test.beforeEach( async ( { requestUtils } ) => {
		await requestUtils.activatePlugin( 'presswow-seo' );
		await requestUtils.activateTheme( 'twentytwentyfive' );
		await requestUtils.deleteAllPosts();
	} );

	test( 'inserts a breadcrumb block and emits frontend breadcrumb markup and schema', async ( {
		page,
		admin,
		editor,
		requestUtils,
	} ) => {
		const post = await requestUtils.createPost( {
			status: 'draft',
			title: 'Breadcrumb Block E2E Post',
			content: 'Breadcrumb block body.',
		} );

		await admin.editPost( post.id );
		await page.waitForFunction( () =>
			window?.wp?.blocks?.getBlockType( 'presswow-seo/breadcrumb' )
		);

		await editor.insertBlock( {
			name: 'presswow-seo/breadcrumb',
			attributes: {
				separatorOverride: 'pipe',
				includeCurrent: 'show',
				maxVisibleLevels: 0,
			},
		} );
		await selectBlockByName( page, 'presswow-seo/breadcrumb' );

		await expect( page.getByText( 'Breadcrumb overrides' ) ).toBeVisible();
		await expect(
			editor.canvas.locator( 'nav[aria-label="Breadcrumb"]' ).first()
		).toBeVisible();

		const content = await editor.getEditedPostContent();
		expect( content ).toContain( 'presswow-seo/breadcrumb' );
		expect( content ).toContain( '"separatorOverride":"pipe"' );

		const published = await saveDraftAndPublish(
			page,
			requestUtils,
			post.id
		);
		await page.goto( published.link );

		await expect(
			page.locator( 'nav[aria-label="Breadcrumb"]' ).first()
		).toBeVisible();
		await expect(
			page.locator( '.pwseo-breadcrumb__item--current' ).first()
		).toContainText( 'Breadcrumb Block E2E Post' );

		const jsonLd = await getJsonLdItems( page );
		const breadcrumbSchema = jsonLd.find(
			( item ) => item[ '@type' ] === 'BreadcrumbList'
		);

		expect( breadcrumbSchema ).toBeTruthy();
		expect(
			breadcrumbSchema.itemListElement.map( ( item ) => item.name )
		).toContain( 'Breadcrumb Block E2E Post' );
	} );

	test( 'marks a Details block as FAQ and emits decorated FAQPage output', async ( {
		page,
		admin,
		editor,
		requestUtils,
	} ) => {
		const post = await requestUtils.createPost( {
			status: 'draft',
			title: 'Details FAQ E2E Post',
			content: 'Details FAQ body.',
		} );

		await admin.editPost( post.id );
		await page.waitForFunction( () =>
			window?.wp?.blocks?.getBlockType( 'core/details' )
		);

		await editor.setContent(
			'<!-- wp:details {"summary":"What does the E2E FAQ prove?","pwseoIsFaqQuestion":true,"pwseoSummaryDecorator":"h3"} -->' +
				'<details class="wp-block-details"><summary>What does the E2E FAQ prove?</summary>' +
				'<!-- wp:paragraph --><p>It proves the editor extension saves and frontend schema renders.</p><!-- /wp:paragraph -->' +
				'</details>' +
				'<!-- /wp:details -->'
		);
		await selectBlockByName( page, 'core/details' );

		await expect( page.getByLabel( 'Use as FAQ question' ) ).toBeVisible();
		await expect(
			page.getByRole( 'button', { name: /Summary heading level/ } )
		).toBeVisible();

		const content = await editor.getEditedPostContent();
		expect( content ).toContain( '"pwseoIsFaqQuestion":true' );
		expect( content ).toContain( '"pwseoSummaryDecorator":"h3"' );

		const published = await saveDraftAndPublish(
			page,
			requestUtils,
			post.id
		);
		await page.goto( published.link );

		await expect( page.locator( 'summary h3' ) ).toHaveText(
			'What does the E2E FAQ prove?'
		);

		const jsonLd = await getJsonLdItems( page );
		const faqSchema = jsonLd.find(
			( item ) => item[ '@type' ] === 'FAQPage'
		);

		expect( faqSchema ).toBeTruthy();
		expect( faqSchema.mainEntity[ 0 ].name ).toBe(
			'What does the E2E FAQ prove?'
		);
		expect( faqSchema.mainEntity[ 0 ].acceptedAnswer.text ).toContain(
			'frontend schema renders'
		);
	} );

	test( 'loads legacy saved core/details FAQ markup without block recovery', async ( {
		page,
		admin,
		requestUtils,
	} ) => {
		const legacyContent = [
			'<!-- wp:details {"pwseoIsFaqQuestion":true,"pwseoSummaryDecorator":"h2"} -->',
			'<details class="wp-block-details"><summary>Legacy FAQ question</summary>',
			'<!-- wp:paragraph --><p>Legacy answer paragraph.</p><!-- /wp:paragraph -->',
			'</details>',
			'<!-- /wp:details -->',
			'<!-- wp:details {"className":"pwseo-summary-decorator--h3","pwseoIsFaqQuestion":true,"pwseoSummaryDecorator":"h3"} -->',
			'<details class="wp-block-details pwseo-summary-decorator--h3"><summary>Early decorator FAQ</summary>',
			'<!-- wp:paragraph --><p>Early className format.</p><!-- /wp:paragraph -->',
			'</details>',
			'<!-- /wp:details -->',
		].join( '\n' );

		const post = await requestUtils.createPost( {
			status: 'draft',
			title: 'Legacy Details Migration Test',
			content: legacyContent,
		} );

		await admin.editPost( post.id );
		await page.waitForFunction( () =>
			window?.wp?.blocks?.getBlockType( 'core/details' )
		);
		await expect(
			page.getByRole( 'button', { name: 'Attempt Block Recovery' } )
		).toHaveCount( 0 );

		await selectBlockByName( page, 'core/details' );
		await expect( page.getByLabel( 'Use as FAQ question' ) ).toBeVisible();
		await expect(
			page.getByRole( 'button', { name: /Summary heading level/ } )
		).toBeVisible();
	} );
} );
