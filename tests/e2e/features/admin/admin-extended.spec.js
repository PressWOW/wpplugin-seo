/**
 * PressWOW SEO extended admin E2E tests.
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

function wpEvalOutput( code ) {
	return execFileSync(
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
			encoding: 'utf8',
			stdio: 'pipe',
		}
	).trim();
}

async function openIfCollapsed( locator ) {
	if ( ( await locator.getAttribute( 'aria-expanded' ) ) !== 'true' ) {
		await locator.click();
	}
}

function installAiMuPlugin() {
	wpEval(
		String.raw`
		$dir = WP_CONTENT_DIR . '/mu-plugins';
		if ( ! is_dir( $dir ) ) {
			mkdir( $dir, 0777, true );
		}
		file_put_contents(
			$dir . '/pwseo-e2e-ai.php',
			'<?php
			if ( ! defined( "PWAI_VERSION" ) ) {
				define( "PWAI_VERSION", "e2e" );
			}
			if ( ! function_exists( "pwai_generate" ) ) {
				function pwai_generate( $args ) {
					$index = $args["context"]["generation_index"] ?? "1";
					return wp_json_encode( array(
						"name" => "Generated E2E Audience " . $index,
						"problems" => "Needs proof",
						"goals" => "Trust the flow",
						"fears" => "Broken browser automation",
						"dreams" => "Useful coverage",
						"social_pressure" => "Ship with confidence",
						"demographics" => "Editors",
					) );
				}
			}
			'
		);
		`
	);
}

function removeAiMuPlugin() {
	wpEval( "@unlink( WP_CONTENT_DIR . '/mu-plugins/pwseo-e2e-ai.php' );" );
}

test.describe( 'PressWOW SEO extended admin workflows', () => {
	test.beforeEach( async ( { requestUtils } ) => {
		await requestUtils.activatePlugin( 'presswow-seo' );
		wpEval(
			[
				"delete_option( 'pwseo_audiences' );",
				"delete_option( 'pwseo_locations' );",
				"delete_option( 'pwseo_cornerstone_enabled' );",
				"delete_option( 'pwseo_llms_txt_enabled' );",
				"delete_option( 'pwseo_llms_txt_content' );",
				"delete_option( 'pwseo_breadcrumb_separator' );",
				"delete_option( 'pwseo_breadcrumb_separator_custom' );",
				"delete_option( 'pwseo_breadcrumb_show_home' );",
				"delete_option( 'pwseo_breadcrumb_include_current' );",
				"delete_option( 'pwseo_breadcrumb_max_visible_levels' );",
				"delete_option( 'pwseo_breadcrumb_min_visible_items' );",
				"delete_option( 'pwseo_sitemap_images' );",
				"delete_option( 'pwseo_sitemap_news_name_custom' );",
				"delete_option( 'pwseo_sitemap_news_name' );",
			].join( ' ' )
		);
		removeAiMuPlugin();
	} );

	test.afterEach( () => {
		removeAiMuPlugin();
	} );

	test( 'persists breadcrumb sitemap and llms.txt settings from their accordions', async ( {
		page,
		admin,
	} ) => {
		await admin.visitAdminPage( 'options-general.php?page=pwseo-settings' );

		await openIfCollapsed(
			page.getByRole( 'button', { name: /Breadcrumbs/ } )
		);
		let panel = page.locator( '#pwseo-panel-breadcrumbs' );
		const minimumVisibleItems = panel.locator(
			'input[name="pwseo_breadcrumb_min_visible_items"]'
		);
		await expect( minimumVisibleItems ).toHaveValue( '' );
		await expect( minimumVisibleItems ).toHaveJSProperty(
			'validationMessage',
			''
		);
		await panel.locator( '#pwseo-bc-sep-custom' ).check();
		await panel
			.locator( 'input[name="pwseo_breadcrumb_separator_custom"]' )
			.fill( '::' );
		await panel.locator( '#pwseo-bc-max-levels' ).fill( '4' );
		await panel.getByRole( 'button', { name: 'Save Settings' } ).click();

		await expect( page ).toHaveURL( /pwseo_saved=breadcrumbs/ );
		await expect( page.getByText( 'Settings saved.' ) ).toBeVisible();

		let saved = JSON.parse(
			wpEvalOutput(
				`echo wp_json_encode( array(
					'separator' => get_option( 'pwseo_breadcrumb_separator' ),
					'custom' => get_option( 'pwseo_breadcrumb_separator_custom' ),
					'max' => get_option( 'pwseo_breadcrumb_max_visible_levels' ),
				) );`
			)
		);
		expect( saved ).toEqual( {
			separator: 'custom',
			custom: '::',
			max: '4',
		} );

		await openIfCollapsed(
			page.getByRole( 'button', { name: /XML Sitemaps/ } )
		);
		panel = page.locator( '#pwseo-panel-sitemap' );
		await panel.getByLabel( 'Include images in sitemaps' ).uncheck();
		await panel.getByLabel( 'Use a custom value instead' ).check();
		await panel
			.locator( '#pwseo-sitemap-news-name' )
			.fill( 'E2E News Desk' );
		await panel.getByRole( 'button', { name: 'Save Settings' } ).click();

		await expect( page ).toHaveURL( /pwseo_saved=sitemap/ );
		saved = JSON.parse(
			wpEvalOutput(
				`echo wp_json_encode( array(
					'images' => get_option( 'pwseo_sitemap_images' ),
					'custom' => get_option( 'pwseo_sitemap_news_name_custom' ),
					'name' => get_option( 'pwseo_sitemap_news_name' ),
				) );`
			)
		);
		expect( saved ).toEqual( {
			images: false,
			custom: '1',
			name: 'E2E News Desk',
		} );

		await openIfCollapsed(
			page.getByRole( 'button', { name: /LLMs\.txt/ } )
		);
		panel = page.locator( '#pwseo-panel-llms-txt' );
		await panel.getByLabel( 'Enable llms.txt' ).check();
		await panel
			.locator( '#pwseo-llms-txt-content' )
			.fill( '# E2E Admin LLMs\n> Saved from settings.' );
		await panel.getByRole( 'button', { name: 'Save Settings' } ).click();

		await expect( page ).toHaveURL( /pwseo_saved=llms-txt/ );
		saved = JSON.parse(
			wpEvalOutput(
				`echo wp_json_encode( array(
					'enabled' => get_option( 'pwseo_llms_txt_enabled' ),
					'content' => get_option( 'pwseo_llms_txt_content' ),
				) );`
			)
		);
		expect( saved.enabled ).toBe( '1' );
		expect( saved.content ).toContain( 'E2E Admin LLMs' );
	} );

	test( 'runs audience generation through the browser result loop', async ( {
		page,
		admin,
	} ) => {
		installAiMuPlugin();

		await admin.visitAdminPage(
			'options-general.php?page=pwseo-audiences'
		);
		await page.getByRole( 'link', { name: 'Generate Audience' } ).click();

		await page.locator( '#pwseo-generate-count' ).fill( '2' );
		await page
			.locator( '#pwseo-additional-instructions' )
			.fill( 'Keep the E2E fixture deterministic.' );
		await page.getByRole( 'button', { name: 'Start Generation' } ).click();

		await expect( page ).toHaveURL( /pwseo_view=generate/ );
		await expect(
			page.getByRole( 'heading', { name: 'Generation progress' } )
		).toBeVisible();
		await expect(
			page.locator( '[data-pwseo-progress="completed"]' )
		).toHaveText( '2' );
		await expect(
			page.locator( '[data-pwseo-progress="created"]' )
		).toHaveText( '2' );
		await expect(
			page.locator( '[data-pwseo-generator-status]' )
		).toHaveText( 'Audience generation complete.' );
		await expect(
			page.locator( '[data-pwseo-result-row][data-index="1"]' )
		).toContainText( 'Generated E2E Audience 1' );
		await expect(
			page.locator( '[data-pwseo-result-row][data-index="2"]' )
		).toContainText( 'Generated E2E Audience 2' );
	} );

	test( 'assigns and removes cornerstone terms from the post list row action', async ( {
		page,
		admin,
		requestUtils,
	} ) => {
		wpEval(
			String.raw`
			update_option( 'pwseo_cornerstone_enabled', '1' );
			$taxonomy = new PressWOW\SEO\Features\Cornerstone\Taxonomies\Cornerstone_Taxonomy();
			$taxonomy->register();
			foreach ( array( 'Products', 'About Us', 'Articles' ) as $name ) {
				if ( ! term_exists( $name, 'pwseo_cornerstone' ) ) {
					wp_insert_term( $name, 'pwseo_cornerstone' );
				}
			}
			`
		);

		const post = await requestUtils.createPost( {
			status: 'publish',
			title: 'Cornerstone E2E Post',
			content: 'Cornerstone body.',
		} );

		await admin.visitAdminPage( 'edit.php' );
		const row = page.locator( `#post-${ post.id }` );
		const toggle = row.getByRole( 'link', {
			name: 'Cornerstone',
			exact: true,
		} );
		await expect( toggle ).toBeVisible();
		await toggle.evaluate( ( element ) => element.click() );

		const popup = page.locator( '.pwseo-cornerstone-popup' );
		await expect( popup ).toBeVisible();
		await popup
			.locator( 'input[type="checkbox"]' )
			.first()
			.evaluate( ( checkbox ) => {
				checkbox.checked = true;
				checkbox.dispatchEvent(
					new Event( 'change', { bubbles: true } )
				);
			} );
		await popup
			.locator( '.pwseo-cornerstone-popup__save' )
			.evaluate( ( button ) => button.click() );

		await expect( page.locator( '.pwseo-cornerstone-popup' ) ).toHaveCount(
			0
		);
		await expect(
			row.locator( '.pwseo-cornerstone-star' )
		).toHaveAttribute( 'title', /Products|About Us|Articles/ );
		await expect( toggle ).toHaveAttribute( 'data-terms', /\d+/ );

		await toggle.evaluate( ( element ) => element.click() );
		await page
			.locator( '.pwseo-cornerstone-popup__remove' )
			.evaluate( ( button ) => button.click() );
		await expect( row.locator( '.pwseo-cornerstone-star' ) ).toHaveCount(
			0
		);
	} );
} );
