/**
 * PressWOW SEO feed-control E2E tests.
 *
 * @package
 */

const { request: apiRequest } = require( '@playwright/test' );
const {
	test,
	expect,
	resetState,
	openIfCollapsed,
} = require( '../../helpers/e2e-fixture' );

const baseURL = process.env.WP_BASE_URL || 'http://localhost:8899';
const FORMATS = {
	rss: [ /^application\/rss\+xml/i, /<rss(?:\s|>)/i ],
	rss2: [ /^application\/rss\+xml/i, /<rss(?:\s|>)/i ],
	rdf: [ /^application\/rdf\+xml/i, /<rdf:RDF(?:\s|>)/i ],
	atom: [ /^application\/atom\+xml/i, /<feed(?:\s|>)/i ],
};
const TOPIC_ID = 'taxonomy__pwseo_feed_e2e_topic';
const EVENT_ID = 'post_type__pwseo_feed_e2e_event';
const NO_REDIR = { maxRedirects: 0 };

async function setupFixtures( req, mode = 'pretty' ) {
	const res = await req.rest( {
		path: '/pwseo-test/v1/feeds/setup',
		method: 'POST',
		data: { mode },
	} );
	await req.setupRest();
	return res;
}

const setDisabled = ( req, families ) =>
	req.rest( {
		path: '/pwseo-test/v1/feeds/disabled',
		method: 'POST',
		data: { families },
	} );

async function expectEnabledFeed( visitor, route, fmt, marker, label ) {
	const [ ct, root ] = FORMATS[ fmt ];
	const res = await visitor.get( route, NO_REDIR );
	const h = res.headers();
	const body = await res.text();
	expect( res.status(), `${ label } status` ).toBe( 200 );
	expect( h.location, `${ label } redirect` ).toBeUndefined();
	expect( h[ 'content-type' ], `${ label } ct` ).toMatch( ct );
	expect( body, `${ label } XML root` ).toMatch( root );
	expect( body, `${ label } marker` ).toContain( marker );
}

async function expectTheme404( res, label ) {
	const h = res.headers();
	const body = await res.text();
	expect( res.status(), `${ label } status` ).toBe( 404 );
	expect( h.location, `${ label } redirect` ).toBeUndefined();
	expect( h[ 'content-type' ], `${ label } ct` ).toMatch( /^text\/html/i );
	expect( h[ 'cache-control' ], `${ label } cache` ).toContain( 'no-cache' );
	expect( body, `${ label } 404` ).toContain(
		'data-pwseo-e2e-template="404"'
	);
	expect( body, `${ label } no XML` ).not.toMatch(
		/<(?:rss|feed|rdf:RDF)(?:\s|>)/i
	);
}

async function checkPolicies( visitor, req, families, ids, fmt, prefix ) {
	for ( const id of ids ) {
		const { [ fmt ]: url, marker } = families[ id ];
		await expectEnabledFeed(
			visitor,
			url,
			fmt,
			marker,
			`${ prefix }:${ id }`
		);
		await setDisabled( req, [ id ] );
		await expectTheme404(
			await visitor.get( url, NO_REDIR ),
			`${ prefix }:${ id }:off`
		);
		await setDisabled( req, [] );
	}
}

async function openFeedsPanel( page, admin ) {
	await admin.visitAdminPage( 'options-general.php?page=pwseo-settings' );
	await openIfCollapsed( page.getByRole( 'button', { name: /^Feeds/ } ) );
	return page.locator( '#pwseo-panel-feeds' );
}

test.describe( 'PressWOW SEO feed controls', () => {
	test.describe.configure( { mode: 'serial' } );

	let visitor;
	let fixtures;

	test.beforeEach( async ( { requestUtils: req } ) => {
		await req.activatePlugin( 'presswow-seo' );
		await req.activateTheme( 'presswow-seo-feed-test' );
		await resetState( req );
		fixtures = await setupFixtures( req, 'pretty' );
		visitor = await apiRequest.newContext( { baseURL } );
	} );

	test.afterEach( async ( { requestUtils: req } ) => {
		try {
			await visitor?.dispose();
			await resetState( req, { permalink_structure: '/%postname%/' } );
			await req.activateTheme( 'twentytwentyfive' );
		} finally {
			visitor = undefined;
			fixtures = undefined;
		}
	} );

	test( 'persists built-in and dynamic feed controls independently', async ( {
		page,
		admin,
	} ) => {
		let panel = await openFeedsPanel( page, admin );
		const box = ( id ) => panel.locator( `input[value="${ id }"]` );
		const save = async () => {
			await panel
				.getByRole( 'button', { name: 'Save Settings' } )
				.click();
			await expect( page ).toHaveURL( /pwseo_saved=feeds/ );
			panel = await openFeedsPanel( page, admin );
		};

		await expect( panel.getByLabel( 'E2E Topic Feeds' ) ).toBeVisible();
		await expect( panel.getByLabel( 'E2E Events Feeds' ) ).toBeVisible();

		const off = [ 'general', 'taxonomy__category', EVENT_ID ];
		for ( const id of off ) {
			await box( id ).uncheck();
		}
		await save();
		for ( const id of off ) {
			await expect( box( id ) ).not.toBeChecked();
		}
		await expect( box( TOPIC_ID ) ).toBeChecked();

		await box( 'general' ).check();
		await save();
		await expect( box( 'general' ) ).toBeChecked();
		await expect( box( EVENT_ID ) ).not.toBeChecked();
	} );

	test( 'enforces pretty, alias, Atom, and plain permalink feed policies', async ( {
		requestUtils: req,
	} ) => {
		const fam = fixtures.families;
		const pretty = [
			'general',
			'global_comments',
			'post_comments',
			TOPIC_ID,
			EVENT_ID,
		];
		await checkPolicies( visitor, req, fam, pretty, 'rss2', 'pretty' );

		await setDisabled( req, [ 'general' ] );
		const aliasKeys = [ 'rss', 'rdf', 'atom', 'direct_atom', 'query_atom' ];
		for ( const k of aliasKeys ) {
			const r = fixtures.aliases[ k ];
			await expectTheme404(
				await visitor.get( r, NO_REDIR ),
				`alias:${ r }`
			);
		}
		await setDisabled( req, [] );

		const atomIds = [ 'post_comments', TOPIC_ID ];
		await checkPolicies( visitor, req, fam, atomIds, 'atom', 'atom' );

		await resetState( req );
		const plain = await setupFixtures( req, 'plain' );
		const plainIds = [ 'general', TOPIC_ID, EVENT_ID ];
		await checkPolicies(
			visitor,
			req,
			plain.families,
			plainIds,
			'rss2',
			'plain'
		);
	} );

	test( 'handles legacy comments redirect, HEAD 404, and search-comment policy', async ( {
		requestUtils: req,
	} ) => {
		const { aliases: a, families: f } = fixtures;
		const get = ( r ) => visitor.get( r, NO_REDIR );
		const legacy = await get( a.legacy_comments );
		expect( legacy.status() ).toBe( 301 );
		expect( legacy.headers().location ).toBe(
			new URL( f.global_comments.rss2, baseURL ).href
		);

		await setDisabled( req, [ 'global_comments' ] );
		await expectTheme404(
			await get( a.legacy_comments ),
			'legacy-comments:off'
		);

		await setDisabled( req, [ 'general' ] );
		const headRes = await visitor.head( f.general.rss2, NO_REDIR );
		expect( headRes.status() ).toBe( 404 );
		expect( headRes.headers().location ).toBeUndefined();
		expect( await headRes.text() ).toBe( '' );

		await setDisabled( req, [] );
		await expectEnabledFeed(
			visitor,
			a.search_comments,
			'rss2',
			f.global_comments.marker,
			'search-comments:on'
		);
		await setDisabled( req, [ 'search' ] );
		await expectTheme404(
			await get( a.search_comments ),
			'search-comments:off'
		);
	} );

	test( 'toggles frontend discovery links per feed family', async ( {
		page,
		requestUtils: req,
	} ) => {
		const { families: f, contexts: c } = fixtures;
		const check = async ( disabled, ctx, items ) => {
			if ( disabled ) {
				await setDisabled( req, disabled );
			}
			await page.goto( ctx );
			const hrefs = await page
				.locator( 'head link[rel="alternate"]' )
				.evaluateAll( ( ls ) => ls.map( ( l ) => l.href ) );
			for ( const [ key, on, lbl ] of items ) {
				const target = new URL( f[ key ].rss2, baseURL ).href;
				const exp = expect( hrefs, `${ lbl } discovery link` );
				if ( on ) {
					exp.toContain( target );
				} else {
					exp.not.toContain( target );
				}
			}
		};

		await check( null, c.home, [
			[ 'general', true, 'home:general:on' ],
			[ 'global_comments', true, 'home:comments:on' ],
		] );
		await check( [ 'general' ], c.home, [
			[ 'general', false, 'home:general:off' ],
			[ 'global_comments', true, 'home:comments:still-on' ],
		] );
		await check( [ 'global_comments' ], c.topic, [
			[ TOPIC_ID, true, 'topic:still-on' ],
		] );
		await check( [ TOPIC_ID ], c.topic, [
			[ TOPIC_ID, false, 'topic:off' ],
		] );
		await check( [ 'global_comments' ], c.post, [
			[ 'post_comments', true, 'post:still-on' ],
		] );
		await check( [ 'post_comments' ], c.post, [
			[ 'post_comments', false, 'post:off' ],
		] );
	} );
} );
