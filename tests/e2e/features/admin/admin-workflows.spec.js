/**
 * PressWOW SEO admin workflow E2E tests (audits, audiences, locations, cornerstone, row actions).
 *
 * @package
 */

const {
	test,
	expect,
	resetState,
	seedState,
	openIfCollapsed,
} = require( '../../helpers/e2e-fixture' );

const mkChecks = ( rows ) =>
	rows.map( ( [ id, name, category ] ) => ( {
		id,
		name,
		description: `Checks ${ name }.`,
		category,
	} ) );

const AUDIT_MOCKS = {
	pwseo_audit: {
		init: {
			session_id: 'seo-e2e-session',
			edit_url: '',
			checks: mkChecks( [
				[ 'meta-title', 'Meta title', 'content-seo' ],
				[ 'json-ld', 'JSON-LD', 'structured-data' ],
			] ),
		},
		run: [ 'json-ld', 75, 'E2E' ],
	},
	pwseo_feed_audit: {
		init: {
			session_id: 'feed-e2e-session',
			checks: mkChecks( [
				[ 'feed-status', 'HTTP status', 'delivery' ],
				[ 'feed-title', 'Feed title', 'feed-details' ],
			] ),
		},
		run: [ 'feed-title', 70, 'E2E feed' ],
	},
};

function getAjaxParam( req, name ) {
	const body = req.postData() || '';
	const ct = req.headers()[ 'content-type' ] || '';
	if ( ct.includes( 'multipart/form-data' ) ) {
		const esc = name.replace( /[.*+?^${}()|[\]\\]/g, '\\$&' );
		const m = body.match(
			new RegExp( `name="${ esc }"\\r?\\n\\r?\\n([^\\r\\n]*)` )
		);
		return m ? m[ 1 ] : null;
	}
	return new URLSearchParams( body ).get( name );
}

async function mockAuditAjax( page ) {
	await page.route( '**/wp-admin/admin-ajax.php', async ( route ) => {
		const action = getAjaxParam( route.request(), 'action' ) || '';
		const m = action.match( /^(pwseo_(?:feed_)?audit)_(init|run)$/ );
		if ( ! m ) {
			return route.continue();
		}
		const cfg = AUDIT_MOCKS[ m[ 1 ] ];
		let data = cfg.init;
		if ( 'run' === m[ 2 ] ) {
			const [ warnId, warnScore, prefix ] = cfg.run;
			const id = getAjaxParam( route.request(), 'check_id' );
			const warn = warnId === id;
			data = {
				result: {
					status: warn ? 'yellow' : 'green',
					html: `<p>${ prefix } result for ${ id }</p>`,
					score: warn ? warnScore : 100,
				},
			};
		}
		return route.fulfill( {
			contentType: 'application/json',
			body: JSON.stringify( { success: true, data } ),
		} );
	} );
}

test.describe( 'PressWOW SEO admin workflows', () => {
	test.beforeEach( async ( { requestUtils } ) => {
		await requestUtils.activatePlugin( 'presswow-seo' );
		await resetState( requestUtils );
	} );

	test( 'runs SEO and feed audit UI, filters warnings, and rejects invalid URLs', async ( {
		page,
		admin,
	} ) => {
		const $ = ( s ) => page.locator( s );
		await mockAuditAjax( page );
		await admin.visitAdminPage( 'tools.php?page=pwseo-audit' );

		await $( '#pwseo-audit-url' ).fill( 'not-a-url' );
		await $( '#pwseo-audit-start' ).click();
		await expect( $( '#pwseo-audit-results' ) ).toBeHidden();
		const validationMessage = await $( '#pwseo-audit-url' ).evaluate(
			( el ) => el.validationMessage
		);
		expect( validationMessage.length ).toBeGreaterThan( 0 );

		const hidden = /pwseo-audit__hidden/;
		const runs = [
			[
				null,
				'pwseo-audit',
				'pwseo-count-all',
				'https://example.test/e2e-page/',
				[
					[ 'content-seo', 'Meta title' ],
					[ 'structured-data', 'JSON-LD' ],
				],
				[ 'meta-title', 'json-ld' ],
			],
			[
				'tools.php?page=pwseo-feed-audit',
				'pwseo-feed-audit',
				'pwseo-feed-count-all',
				'https://example.test/feed/',
				[
					[ 'delivery', 'HTTP status' ],
					[ 'feed-details', 'Feed title' ],
				],
				[ 'feed-status', 'feed-title' ],
			],
		];
		for ( const [ path, pfx, cnt, url, cats, [ p, w ] ] of runs ) {
			if ( path ) {
				await admin.visitAdminPage( path );
			}
			await $( `#${ pfx }-url` ).fill( url );
			await $( `#${ pfx }-start` ).click();
			await expect( $( `#${ pfx }-results` ) ).toBeVisible();
			await expect( $( `#${ cnt }` ) ).toHaveText( '2' );
			await expect(
				$( `#${ pfx }-categories [data-status="running"]` )
			).toHaveCount( 0 );
			await expect( $( `#${ pfx }-status-text` ) ).not.toBeEmpty();
			await expect( $( `#${ pfx }-gauge-score` ) ).toHaveText( /^\d+$/ );
			for ( const [ c, lbl ] of cats ) {
				await expect( $( `[data-category="${ c }"]` ) ).toContainText(
					lbl
				);
			}
			await $( '.pwseo-audit__filter-btn[data-filter="yellow"]' ).click();
			await expect( $( `[data-check-id="${ p }"]` ) ).toHaveClass(
				hidden
			);
			await expect( $( `[data-check-id="${ w }"]` ) ).not.toHaveClass(
				hidden
			);
		}
	} );

	test( 'manages audiences CRUD and runs AI audience generation loop', async ( {
		page,
		admin,
		requestUtils: req,
	} ) => {
		const $ = ( s ) => page.locator( s );
		const url = 'options-general.php?page=pwseo-audiences';
		await admin.visitAdminPage( url );
		await expect( $( '#pwseo-audiences-empty' ) ).toBeVisible();
		await $( '#pwseo-add-audience' ).click();
		await expect( $( '#pwseo-audiences-empty' ) ).toBeHidden();

		const card = $( '.pwseo-audience' ).last();
		const aud = ( k ) => card.locator( `[name="pwseo_aud[${ k }]"]` );
		const cardName = card.locator( '.pwseo-audience__name' );
		await expect( cardName ).toBeVisible();
		await aud( 'name' ).fill( 'Founders' );
		await expect( cardName ).toHaveText( 'Founders' );
		await aud( 'problems' ).fill( 'Too many tabs\nToo little time' );
		await aud( 'goals' ).fill( 'Calm growth' );
		await card
			.locator( '.pwseo-audience__footer input[type="submit"]' )
			.click();
		await expect( page ).toHaveURL( /pwseo_saved=1/ );

		const saved = page.locator( '.pwseo-audience', {
			hasText: 'Founders',
		} );
		await openIfCollapsed( saved.locator( '.pwseo-audience__header' ) );
		const [ dialog ] = await Promise.all( [
			page.waitForEvent( 'dialog' ).then( async ( d ) => {
				await d.accept();
				return d;
			} ),
			saved.locator( '.pwseo-audience__delete' ).click(),
		] );
		expect( dialog.type() ).toBe( 'confirm' );
		expect( dialog.message() ).toContain( 'delete this audience' );
		await expect( page ).toHaveURL( /pwseo_deleted=1/ );
		await expect( saved ).toHaveCount( 0 );

		await seedState( req, { enable_ai_stub: true } );
		await admin.visitAdminPage( url );
		await $(
			'.pwseo-audiences-header__actions a[href*="pwseo_view=generate"]'
		).click();
		await $( '#pwseo-generate-count' ).fill( '2' );
		await $( '#pwseo-additional-instructions' ).fill(
			'Keep the E2E fixture deterministic.'
		);
		await $(
			'.pwseo-audience-generator__actions input[type="submit"]'
		).click();

		await expect( page ).toHaveURL( /pwseo_view=generate/ );
		await expect( $( '[data-pwseo-audience-generator]' ) ).toHaveAttribute(
			'data-is-complete',
			'1'
		);
		for ( const k of [ 'completed', 'created' ] ) {
			await expect( $( `[data-pwseo-progress="${ k }"]` ) ).toHaveText(
				'2'
			);
		}
		for ( const i of [ 1, 2 ] ) {
			const row = $( `[data-pwseo-result-row][data-index="${ i }"]` );
			await expect( row ).toContainText(
				`Generated E2E Audience ${ i }`
			);
		}
	} );

	test( 'persists a default location without duplicate logo picker IDs', async ( {
		page,
		admin,
	} ) => {
		const $ = ( s ) => page.locator( s );
		await admin.visitAdminPage(
			'options-general.php?page=pwseo-locations'
		);
		await expect( $( '#pwseo-locations-empty' ) ).toBeVisible();
		const addLoc = $( '#pwseo-add-location' );
		await addLoc.click();
		await expect( $( '#pwseo-locations-empty' ) ).toBeHidden();

		const card = $( '.pwseo-location' ).last();
		const panel = card.locator( '.pwseo-location__panel' );
		const field = ( k ) => panel.locator( `[name="pwseo_loc[${ k }]"]` );
		await field( 'internal_name' ).fill( 'Zurich Office' );
		await card
			.locator(
				'[data-pwseo-loc-section="business-type"] .pwseo-loc-section__header'
			)
			.click();
		await field( 'is_local' ).check();
		await field( 'business_type' ).selectOption( 'ProfessionalService' );
		await card
			.locator(
				'[data-pwseo-loc-section="address"] .pwseo-loc-section__header'
			)
			.click();
		await field( 'city' ).fill( 'Zurich' );
		await field( 'country' ).selectOption( 'CH' );
		await panel
			.locator( '.pwseo-location__footer input[type="submit"]' )
			.click();
		await expect( page ).toHaveURL( /pwseo_saved=1/ );

		const saved = page.locator( '.pwseo-location', {
			hasText: 'Zurich Office',
		} );
		await expect(
			saved.locator( '.pwseo-location__badge--default' )
		).toBeVisible();
		await expect(
			saved.locator( '.pwseo-location__badge', {
				hasText: 'ProfessionalService',
			} )
		).toBeVisible();
		await expect( saved.locator( '.pwseo-location__city' ) ).toHaveText(
			'Zurich'
		);

		await addLoc.click();
		await expect( $( '.pwseo-location' ) ).toHaveCount( 2 );
		expect( await $( '#pwseo-loc-logo' ).count() ).toBeLessThan( 2 );
		const dupes = await page.evaluate( () => {
			const ids = [
				...document.querySelectorAll( '[id^="pwseo-loc-logo"]' ),
			].map( ( el ) => el.id );
			return ids.filter( ( id, i ) => ids.indexOf( id ) !== i );
		} );
		expect( dupes ).toEqual( [] );
	} );

	test( 'handles cornerstone popup, REST field, entity actions module, and SEO Audit row action', async ( {
		page,
		admin,
		requestUtils: req,
	} ) => {
		const {
			posts: [ post ],
		} = await seedState( req, {
			options: { pwseo_cornerstone_enabled: '1' },
			cornerstone_terms: [ 'Products', 'About Us', 'Articles' ],
			posts: [
				{
					post_title: 'Cornerstone E2E Post',
					post_content: 'Cornerstone body.',
					post_status: 'publish',
				},
			],
		} );
		const isCs = async () =>
			( await req.rest( { path: `/wp/v2/posts/${ post.id }` } ) )
				.pwseo_is_cornerstone;

		await admin.visitAdminPage( 'edit.php' );
		const row = page.locator( `#post-${ post.id }` );
		const star = row.locator( '.pwseo-cornerstone-star' );
		const csToggle = row.locator( '.pwseo-cornerstone-toggle' );
		const auditLink = row.locator( '.row-actions .pwseo_audit a' );
		const popup = page.locator( '.pwseo-cornerstone-popup' );

		await row.hover();
		await csToggle.click();
		await expect( popup ).toBeVisible();
		await row.hover();
		await csToggle.click();
		await expect( popup ).toBeHidden();
		await row.hover();
		await csToggle.click();
		await expect( popup ).toBeVisible();
		await popup.locator( 'input[type="checkbox"]' ).first().check();
		await popup.locator( '.pwseo-cornerstone-popup__save' ).click();
		await expect( popup ).toHaveCount( 0 );
		await expect( star ).toHaveAttribute(
			'title',
			/Products|About Us|Articles/
		);
		expect( await isCs() ).toBe( true );

		await row.hover();
		await csToggle.click();
		await expect( popup ).toBeVisible();
		await popup.locator( '.pwseo-cornerstone-popup__remove' ).click();
		await expect( star ).toHaveCount( 0 );
		expect( await isCs() ).toBe( false );

		const mod = await page.evaluate( async () => {
			const u =
				'/wp-content/plugins/presswow-seo/assets/js/entity-actions.js';
			const act = ( await import( u ) ).default?.[ 'pwseo-audit' ];
			const base = { link: 'https://example.test/post/' };
			return {
				hasCallback: typeof act?.callback === 'function',
				eligiblePublished: act?.isEligible( {
					...base,
					status: 'publish',
				} ),
				eligibleDraft: act?.isEligible( { ...base, status: 'draft' } ),
			};
		} );
		expect( mod ).toEqual( {
			hasCallback: true,
			eligiblePublished: true,
			eligibleDraft: false,
		} );

		await mockAuditAjax( page );
		await row.hover();
		await auditLink.click();
		await expect( page ).toHaveURL( /tools\.php\?page=pwseo-audit&url=/ );
		await expect( page.locator( '#pwseo-audit-url' ) ).toHaveValue(
			post.link
		);
	} );
} );
