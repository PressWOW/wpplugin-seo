/**
 * PressWOW SEO feed-control E2E tests.
 *
 * @package
 */

const { test, expect } = require( '@wordpress/e2e-test-utils-playwright' );
const { request: apiRequest } = require( '@playwright/test' );

const baseURL = process.env.WP_BASE_URL || 'http://localhost:8899';
const polylangPluginFile = 'polylang/polylang.php';
const familyIdentifiers = [
	'general',
	'global_comments',
	'post_comments',
	'author',
	'search',
	'date',
	'taxonomy__category',
	'taxonomy__post_tag',
	'taxonomy__pwseo_feed_e2e_topic',
	'post_type__pwseo_feed_e2e_event',
];

function setPlugin( requestUtils, action, plugin ) {
	return requestUtils.rest( {
		path: `/pwseo-test/v1/plugins/${ action }`,
		method: 'POST',
		data: { plugin },
	} );
}

function normalizePluginFile( plugin ) {
	return plugin.endsWith( '.php' ) ? plugin : `${ plugin }.php`;
}

async function setupFixtures( requestUtils, mode = 'pretty' ) {
	const fixtures = await requestUtils.rest( {
		path: '/pwseo-feed-e2e/v1/setup',
		method: 'POST',
		data: { mode },
	} );
	await requestUtils.setupRest();

	return fixtures;
}

function setDisabled( requestUtils, families ) {
	return requestUtils.rest( {
		path: '/pwseo-feed-e2e/v1/disabled',
		method: 'POST',
		data: { families },
	} );
}

async function resetFixtures( requestUtils ) {
	const result = await requestUtils.rest( {
		path: '/pwseo-feed-e2e/v1/reset',
		method: 'POST',
		data: {},
	} );
	await requestUtils.setupRest();

	return result;
}

async function expectEnabledFeed( visitor, route, format, marker, identifier ) {
	const response = await visitor.get( route, { maxRedirects: 0 } );
	const formatExpectations = {
		rss: {
			contentType: /^application\/rss\+xml/i,
			root: /<rss(?:\s|>)/i,
		},
		rss2: {
			contentType: /^application\/rss\+xml/i,
			root: /<rss(?:\s|>)/i,
		},
		rdf: {
			contentType: /^application\/rdf\+xml/i,
			root: /<rdf:RDF(?:\s|>)/i,
		},
		atom: {
			contentType: /^application\/atom\+xml/i,
			root: /<feed(?:\s|>)/i,
		},
	};
	const expected = formatExpectations[ format ];
	expect( expected, `${ identifier } known format` ).toBeDefined();

	expect( response.status(), `${ identifier } status` ).toBe( 200 );
	expect(
		response.headers().location,
		`${ identifier } redirect`
	).toBeUndefined();
	expect(
		response.headers()[ 'content-type' ],
		`${ identifier } content type`
	).toMatch( expected.contentType );
	const body = await response.text();
	expect( body, `${ identifier } XML root` ).toMatch( expected.root );
	expect( body, `${ identifier } fixture content` ).toContain( marker );
}

async function expectTheme404( response, identifier ) {
	expect( response.status(), `${ identifier } status` ).toBe( 404 );
	expect(
		response.headers().location,
		`${ identifier } redirect`
	).toBeUndefined();
	expect(
		response.headers()[ 'content-type' ],
		`${ identifier } content type`
	).toMatch( /^text\/html/i );
	expect(
		response.headers()[ 'cache-control' ],
		`${ identifier } cache policy`
	).toContain( 'no-cache' );
	const body = await response.text();
	expect( body, `${ identifier } 404 template` ).toContain(
		'data-pwseo-e2e-template="404"'
	);
	expect( body, `${ identifier } 404 marker` ).toContain(
		'PressWOW SEO feed test 404'
	);
	expect( body, `${ identifier } feed body` ).not.toMatch(
		/<(?:rss|feed|rdf:RDF)(?:\s|>)/i
	);
}

async function expectHead404( response, identifier ) {
	expect( response.status(), `${ identifier } status` ).toBe( 404 );
	expect(
		response.headers().location,
		`${ identifier } redirect`
	).toBeUndefined();
	expect(
		response.headers()[ 'content-type' ],
		`${ identifier } content type`
	).toMatch( /^text\/html/i );
	expect(
		response.headers()[ 'cache-control' ],
		`${ identifier } cache policy`
	).toContain( 'no-cache' );
	expect( await response.text(), `${ identifier } body` ).toBe( '' );
}

async function alternateHrefs( page ) {
	return page
		.locator( 'head link[rel="alternate"]' )
		.evaluateAll( ( links ) => links.map( ( link ) => link.href ) );
}

async function expectDiscoveryLink( page, route, present, identifier ) {
	const target = new URL( route, baseURL ).href;
	const hrefs = await alternateHrefs( page );

	if ( present ) {
		expect( hrefs, `${ identifier } discovery link` ).toContain( target );
	} else {
		expect( hrefs, `${ identifier } discovery link` ).not.toContain(
			target
		);
	}
}

async function openContext( page, route ) {
	const response = await page.goto( route, { waitUntil: 'load' } );

	expect( response?.status() ).toBe( 200 );
	await expect( page.locator( 'body' ) ).toHaveAttribute(
		'data-pwseo-e2e-template',
		'index'
	);
}

async function openFeedsPanel( page, admin ) {
	await admin.visitAdminPage( 'options-general.php?page=pwseo-settings' );
	const header = page.getByRole( 'button', { name: /^Feeds/ } );
	if ( ( await header.getAttribute( 'aria-expanded' ) ) !== 'true' ) {
		await header.click();
	}
	await expect( header ).toHaveAttribute( 'aria-expanded', 'true' );

	return page.locator( '#pwseo-panel-feeds' );
}

test.describe( 'PressWOW SEO feed controls', () => {
	test.describe.configure( { mode: 'serial' } );

	let visitor;
	let fixtures;
	let polylangFile = '';
	let restorePolylang = false;

	test.beforeEach( async ( { requestUtils } ) => {
		await requestUtils.activatePlugin( 'presswow-seo' );
		const plugins = await requestUtils.rest( {
			path: '/wp/v2/plugins',
			method: 'GET',
		} );
		const polylang = plugins.find(
			( plugin ) =>
				polylangPluginFile === normalizePluginFile( plugin.plugin )
		);
		polylangFile = polylang ? polylangPluginFile : '';
		restorePolylang = 'active' === polylang?.status;
		if ( restorePolylang ) {
			await setPlugin( requestUtils, 'deactivate', polylangFile );
		}

		await requestUtils.activateTheme( 'presswow-seo-feed-test' );
		fixtures = await setupFixtures( requestUtils );
		visitor = await apiRequest.newContext( { baseURL } );
	} );

	test.afterEach( async ( { requestUtils } ) => {
		const cleanupErrors = [];
		for ( const cleanup of [
			async () => visitor?.dispose(),
			async () => resetFixtures( requestUtils ),
			async () => requestUtils.activateTheme( 'twentytwentyfive' ),
			async () => {
				if ( restorePolylang && polylangFile ) {
					await setPlugin( requestUtils, 'activate', polylangFile );
				}
			},
		] ) {
			try {
				await cleanup();
			} catch ( error ) {
				cleanupErrors.push( error );
			}
		}

		visitor = undefined;
		fixtures = undefined;
		if ( cleanupErrors.length > 0 ) {
			throw cleanupErrors[ 0 ];
		}
	} );

	test( 'administrator persists built-in and dynamic feed controls independently', async ( {
		page,
		admin,
	} ) => {
		const browserErrors = [];
		page.on( 'pageerror', ( error ) =>
			browserErrors.push( error.message )
		);
		page.on( 'console', ( message ) => {
			if ( 'error' === message.type() ) {
				browserErrors.push( message.text() );
			}
		} );
		page.on( 'requestfailed', ( request ) => {
			if ( request.url().includes( '/plugins/presswow-seo/' ) ) {
				browserErrors.push( `Failed asset: ${ request.url() }` );
			}
		} );
		page.on( 'response', ( response ) => {
			if (
				response.status() >= 400 &&
				response.url().includes( '/plugins/presswow-seo/' )
			) {
				browserErrors.push(
					`Asset ${ response.status() }: ${ response.url() }`
				);
			}
		} );

		let panel = await openFeedsPanel( page, admin );
		await expect( panel.locator( '.pwseo-section-heading' ) ).toHaveText( [
			'General',
			'Taxonomy Feeds',
			'Post Type Feeds',
		] );
		await expect( panel.getByLabel( 'E2E Topic Feeds' ) ).toBeVisible();
		await expect( panel.getByLabel( 'E2E Events Feeds' ) ).toBeVisible();
		expect(
			await panel
				.locator( 'input[name="pwseo_enabled_feed_families[]"]' )
				.count()
		).toBeGreaterThanOrEqual( familyIdentifiers.length );

		for ( const identifier of familyIdentifiers ) {
			const control = panel.locator( `input[value="${ identifier }"]` );
			const group = control.locator( 'xpath=..' );
			const label = panel.locator(
				`label[for="pwseo-enabled-feed-family-${ identifier }"]`
			);
			await expect(
				control,
				`${ identifier } visible by default`
			).toBeVisible();
			await expect( control, `${ identifier } default` ).toBeChecked();
			await expect( group, `${ identifier } group class` ).toHaveClass(
				/\bpwseo-field__checkbox-group\b/
			);
			await expect(
				group,
				`${ identifier } group uses flex layout`
			).toHaveCSS( 'display', 'flex' );
			await expect(
				control,
				`${ identifier } checkbox resets top margin`
			).toHaveCSS( 'margin-top', '0px' );

			const inputBox = await control.boundingBox();
			const labelBox = await label.boundingBox();
			expect( inputBox, `${ identifier } checkbox box` ).not.toBeNull();
			expect( labelBox, `${ identifier } label box` ).not.toBeNull();
			expect(
				labelBox.x,
				`${ identifier } label inline after checkbox`
			).toBeGreaterThanOrEqual( inputBox.x + inputBox.width );
			expect(
				labelBox.y,
				`${ identifier } label not below checkbox`
			).toBeLessThan( inputBox.y + inputBox.height );
			expect(
				Math.abs(
					labelBox.y +
						labelBox.height / 2 -
						( inputBox.y + inputBox.height / 2 )
				),
				`${ identifier } label vertically aligned`
			).toBeLessThanOrEqual( 4 );
		}

		const initiallyDisabled = [
			'general',
			'taxonomy__category',
			'post_type__pwseo_feed_e2e_event',
		];
		for ( const identifier of initiallyDisabled ) {
			await panel.locator( `input[value="${ identifier }"]` ).uncheck();
		}
		await panel.getByRole( 'button', { name: 'Save Settings' } ).click();
		await expect( page ).toHaveURL( /pwseo_saved=feeds/ );

		panel = await openFeedsPanel( page, admin );
		for ( const identifier of familyIdentifiers ) {
			const control = panel.locator( `input[value="${ identifier }"]` );
			await expect(
				control,
				`${ identifier } visible after save`
			).toBeVisible();
			if ( initiallyDisabled.includes( identifier ) ) {
				await expect(
					control,
					`${ identifier } persisted`
				).not.toBeChecked();
			} else {
				await expect(
					control,
					`${ identifier } persisted`
				).toBeChecked();
			}
		}

		await panel.locator( 'input[value="general"]' ).check();
		await panel.getByRole( 'button', { name: 'Save Settings' } ).click();
		await expect( page ).toHaveURL( /pwseo_saved=feeds/ );
		panel = await openFeedsPanel( page, admin );
		await expect( panel.locator( 'input[value="general"]' ) ).toBeChecked();
		await expect(
			panel.locator( 'input[value="taxonomy__category"]' )
		).not.toBeChecked();
		await expect(
			panel.locator( 'input[value="post_type__pwseo_feed_e2e_event"]' )
		).not.toBeChecked();
		expect( browserErrors ).toEqual( [] );
	} );

	for ( const mode of [ 'pretty', 'plain' ] ) {
		test( `${ mode } URLs enforce all ten feed families`, async ( {
			requestUtils,
		} ) => {
			fixtures = await setupFixtures( requestUtils, mode );

			for ( const identifier of familyIdentifiers ) {
				const family = fixtures.families[ identifier ];
				await expectEnabledFeed(
					visitor,
					family.rss2,
					'rss2',
					family.marker,
					`${ mode }:${ identifier }:enabled`
				);
				await setDisabled( requestUtils, [ identifier ] );
				await expectTheme404(
					await visitor.get( family.rss2, { maxRedirects: 0 } ),
					`${ mode }:${ identifier }:disabled`
				);
				await setDisabled( requestUtils, [] );
			}

			if ( 'plain' === mode ) {
				await resetFixtures( requestUtils );
				const prettyFeed = await visitor.get( '/feed/', {
					maxRedirects: 0,
				} );
				expect( prettyFeed.status(), 'plain reset:pretty status' ).toBe(
					200
				);
				expect(
					prettyFeed.headers().location,
					'plain reset:pretty redirect'
				).toBeUndefined();
				expect(
					prettyFeed.headers()[ 'content-type' ],
					'plain reset:pretty content type'
				).toMatch( /^application\/rss\+xml/i );
				expect(
					await prettyFeed.text(),
					'plain reset:pretty XML root'
				).toMatch( /<rss(?:\s|>)/i );
			}
		} );
	}

	test( 'General Feed controls RSS, RSS2, RDF, Atom, direct, and query aliases', async ( {
		requestUtils,
	} ) => {
		const aliases = [
			[ 'feed', fixtures.aliases.feed, 'rss2' ],
			[ 'rss', fixtures.aliases.rss, 'rss' ],
			[ 'rss2', fixtures.aliases.rss2, 'rss2' ],
			[ 'rdf', fixtures.aliases.rdf, 'rdf' ],
			[ 'atom', fixtures.aliases.atom, 'atom' ],
			[ 'direct Atom', fixtures.aliases.direct_atom, 'atom' ],
			[ 'query Atom', fixtures.aliases.query_atom, 'atom' ],
		];

		for ( const [ name, route, format ] of aliases ) {
			await expectEnabledFeed(
				visitor,
				route,
				format,
				fixtures.families.general.marker,
				`${ name }:enabled`
			);
		}

		await setDisabled( requestUtils, [ 'general' ] );
		for ( const [ name, route ] of aliases ) {
			await expectTheme404(
				await visitor.get( route, { maxRedirects: 0 } ),
				`${ name }:disabled`
			);
		}
	} );

	test( 'Atom post comments and custom taxonomy feeds keep separate policies', async ( {
		requestUtils,
	} ) => {
		for ( const identifier of [
			'post_comments',
			'taxonomy__pwseo_feed_e2e_topic',
		] ) {
			const family = fixtures.families[ identifier ];
			await expectEnabledFeed(
				visitor,
				family.atom,
				'atom',
				family.marker,
				`${ identifier }:Atom:enabled`
			);
			await setDisabled( requestUtils, [ identifier ] );
			await expectTheme404(
				await visitor.get( family.atom, { maxRedirects: 0 } ),
				`${ identifier }:Atom:disabled`
			);
			await setDisabled( requestUtils, [] );
		}
	} );

	test( 'legacy comments, HEAD, and combined search-comment policies return direct 404 responses', async ( {
		requestUtils,
	} ) => {
		const enabledLegacy = await visitor.get(
			fixtures.aliases.legacy_comments,
			{ maxRedirects: 0 }
		);
		expect( enabledLegacy.status(), 'legacy comments:enabled status' ).toBe(
			301
		);
		expect(
			enabledLegacy.headers().location,
			'legacy comments:enabled canonical target'
		).toBe(
			new URL( fixtures.families.global_comments.rss2, baseURL ).href
		);
		await setDisabled( requestUtils, [ 'global_comments' ] );
		await expectTheme404(
			await visitor.get( fixtures.aliases.legacy_comments, {
				maxRedirects: 0,
			} ),
			'legacy comments:disabled'
		);

		await setDisabled( requestUtils, [ 'general' ] );
		await expectHead404(
			await visitor.head( fixtures.families.general.rss2, {
				maxRedirects: 0,
			} ),
			'general:HEAD:disabled'
		);

		await setDisabled( requestUtils, [] );
		await expectEnabledFeed(
			visitor,
			fixtures.aliases.search_comments,
			'rss2',
			fixtures.families.global_comments.marker,
			'search-comments:enabled'
		);
		for ( const identifier of [ 'search', 'global_comments' ] ) {
			await setDisabled( requestUtils, [ identifier ] );
			await expectTheme404(
				await visitor.get( fixtures.aliases.search_comments, {
					maxRedirects: 0,
				} ),
				`search-comments:${ identifier }:disabled`
			);
		}
	} );

	test( 'home discovery links apply General and Global Comments independently', async ( {
		page,
		requestUtils,
	} ) => {
		await openContext( page, fixtures.contexts.home );
		await expectDiscoveryLink(
			page,
			fixtures.families.general.rss2,
			true,
			'general:enabled'
		);
		await expectDiscoveryLink(
			page,
			fixtures.families.global_comments.rss2,
			true,
			'global-comments:enabled'
		);

		await setDisabled( requestUtils, [ 'general' ] );
		await openContext( page, fixtures.contexts.home );
		await expectDiscoveryLink(
			page,
			fixtures.families.general.rss2,
			false,
			'general:disabled'
		);
		await expectDiscoveryLink(
			page,
			fixtures.families.global_comments.rss2,
			true,
			'global-comments:still-enabled'
		);

		await setDisabled( requestUtils, [ 'global_comments' ] );
		await openContext( page, fixtures.contexts.home );
		await expectDiscoveryLink(
			page,
			fixtures.families.general.rss2,
			true,
			'general:still-enabled'
		);
		await expectDiscoveryLink(
			page,
			fixtures.families.global_comments.rss2,
			false,
			'global-comments:disabled'
		);
	} );

	test( 'custom taxonomy discovery follows only its taxonomy family', async ( {
		page,
		requestUtils,
	} ) => {
		await openContext( page, fixtures.contexts.topic );
		await expectDiscoveryLink(
			page,
			fixtures.families.taxonomy__pwseo_feed_e2e_topic.rss2,
			true,
			'custom-taxonomy:enabled'
		);

		await setDisabled( requestUtils, [ 'global_comments' ] );
		await openContext( page, fixtures.contexts.topic );
		await expectDiscoveryLink(
			page,
			fixtures.families.taxonomy__pwseo_feed_e2e_topic.rss2,
			true,
			'custom-taxonomy:unrelated-disabled'
		);

		await setDisabled( requestUtils, [ 'taxonomy__pwseo_feed_e2e_topic' ] );
		await openContext( page, fixtures.contexts.topic );
		await expectDiscoveryLink(
			page,
			fixtures.families.taxonomy__pwseo_feed_e2e_topic.rss2,
			false,
			'custom-taxonomy:disabled'
		);
	} );

	test( 'singular post comments discovery follows only Individual Post Comment Feeds', async ( {
		page,
		requestUtils,
	} ) => {
		await openContext( page, fixtures.contexts.post );
		await expectDiscoveryLink(
			page,
			fixtures.families.post_comments.rss2,
			true,
			'post-comments:enabled'
		);

		await setDisabled( requestUtils, [ 'global_comments' ] );
		await openContext( page, fixtures.contexts.post );
		await expectDiscoveryLink(
			page,
			fixtures.families.post_comments.rss2,
			true,
			'post-comments:global-disabled'
		);

		await setDisabled( requestUtils, [ 'post_comments' ] );
		await openContext( page, fixtures.contexts.post );
		await expectDiscoveryLink(
			page,
			fixtures.families.post_comments.rss2,
			false,
			'post-comments:disabled'
		);
	} );
} );
