/**
 * PressWOW SEO audit workflow E2E tests.
 *
 * @package
 */

const { test, expect } = require( '@wordpress/e2e-test-utils-playwright' );

async function mockAdminAjax( page ) {
	await page.route( '**/wp-admin/admin-ajax.php', async ( route ) => {
		const body = route.request().postData() || '';
		const params = new URLSearchParams( body );
		const action = params.get( 'action' );

		if ( 'pwseo_audit_init' === action ) {
			await route.fulfill( {
				contentType: 'application/json',
				body: JSON.stringify( {
					success: true,
					data: {
						session_id: 'seo-e2e-session',
						edit_url: '',
						checks: [
							{
								id: 'meta-title',
								name: 'Meta title',
								description: 'Checks the browser title.',
								category: 'content-seo',
							},
							{
								id: 'json-ld',
								name: 'JSON-LD',
								description: 'Checks structured data output.',
								category: 'structured-data',
							},
						],
					},
				} ),
			} );
			return;
		}

		if ( 'pwseo_audit_run' === action ) {
			const checkId = params.get( 'check_id' );
			await route.fulfill( {
				contentType: 'application/json',
				body: JSON.stringify( {
					success: true,
					data: {
						result: {
							status: 'json-ld' === checkId ? 'yellow' : 'green',
							html: `<p>E2E result for ${ checkId }</p>`,
							score: 'json-ld' === checkId ? 75 : 100,
						},
					},
				} ),
			} );
			return;
		}

		if ( 'pwseo_feed_audit_init' === action ) {
			await route.fulfill( {
				contentType: 'application/json',
				body: JSON.stringify( {
					success: true,
					data: {
						session_id: 'feed-e2e-session',
						checks: [
							{
								id: 'feed-status',
								name: 'HTTP status',
								description: 'Checks feed delivery.',
								category: 'delivery',
							},
							{
								id: 'feed-title',
								name: 'Feed title',
								description: 'Checks feed metadata.',
								category: 'feed-details',
							},
						],
					},
				} ),
			} );
			return;
		}

		if ( 'pwseo_feed_audit_run' === action ) {
			const checkId = params.get( 'check_id' );
			await route.fulfill( {
				contentType: 'application/json',
				body: JSON.stringify( {
					success: true,
					data: {
						result: {
							status:
								'feed-title' === checkId ? 'yellow' : 'green',
							html: `<p>E2E feed result for ${ checkId }</p>`,
							score: 'feed-title' === checkId ? 70 : 100,
						},
					},
				} ),
			} );
			return;
		}

		await route.continue();
	} );
}

test.describe( 'PressWOW SEO audit admin workflows', () => {
	test.beforeEach( async ( { requestUtils } ) => {
		await requestUtils.activatePlugin( 'presswow-seo' );
	} );

	test( 'runs the SEO audit UI through init and individual check rendering', async ( {
		page,
		admin,
	} ) => {
		await mockAdminAjax( page );
		await admin.visitAdminPage( 'tools.php?page=pwseo-audit' );

		await page
			.locator( '#pwseo-audit-url' )
			.fill( 'https://example.test/e2e-page/' );
		await page.locator( '#pwseo-audit-start' ).click();

		await expect( page.locator( '#pwseo-audit-results' ) ).toBeVisible();
		await expect( page.locator( '#pwseo-audit-status-text' ) ).toHaveText(
			'Audit complete'
		);
		await expect(
			page.locator( '[data-category="content-seo"]' )
		).toContainText( 'Meta title' );
		await expect(
			page.locator( '[data-category="structured-data"]' )
		).toContainText( 'JSON-LD' );
		await expect( page.locator( '#pwseo-count-all' ) ).toHaveText( '2' );

		await page.getByRole( 'button', { name: /Warnings/ } ).click();
		await expect(
			page.locator( '[data-check-id="meta-title"]' )
		).toHaveClass( /pwseo-audit__hidden/ );
		await expect(
			page.locator( '[data-check-id="json-ld"]' )
		).not.toHaveClass( /pwseo-audit__hidden/ );
	} );

	test( 'rejects invalid SEO audit URLs before the AJAX flow starts', async ( {
		page,
		admin,
	} ) => {
		await admin.visitAdminPage( 'tools.php?page=pwseo-audit' );

		page.once( 'dialog', async ( dialog ) => {
			expect( dialog.message() ).toContain( 'Please enter a valid URL' );
			await dialog.accept();
		} );

		await page.locator( '#pwseo-audit-url' ).fill( 'not-a-url' );
		await page.locator( '#pwseo-audit-start' ).click();
		await expect( page.locator( '#pwseo-audit-results' ) ).toBeHidden();
	} );

	test( 'runs the feed audit UI through init and individual check rendering', async ( {
		page,
		admin,
	} ) => {
		await mockAdminAjax( page );
		await admin.visitAdminPage( 'tools.php?page=pwseo-feed-audit' );

		await page
			.locator( '#pwseo-feed-audit-url' )
			.fill( 'https://example.test/feed/' );
		await page.locator( '#pwseo-feed-audit-start' ).click();

		await expect(
			page.locator( '#pwseo-feed-audit-results' )
		).toBeVisible();
		await expect(
			page.locator( '#pwseo-feed-audit-status-text' )
		).toHaveText( 'Feed audit complete' );
		await expect(
			page.locator( '[data-category="delivery"]' )
		).toContainText( 'HTTP status' );
		await expect(
			page.locator( '[data-category="feed-details"]' )
		).toContainText( 'Feed title' );
		await expect( page.locator( '#pwseo-feed-count-all' ) ).toHaveText(
			'2'
		);

		await page.getByRole( 'button', { name: /Warnings/ } ).click();
		await expect(
			page.locator( '[data-check-id="feed-status"]' )
		).toHaveClass( /pwseo-audit__hidden/ );
		await expect(
			page.locator( '[data-check-id="feed-title"]' )
		).not.toHaveClass( /pwseo-audit__hidden/ );
	} );
} );
