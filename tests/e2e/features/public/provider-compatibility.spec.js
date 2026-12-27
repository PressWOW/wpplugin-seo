/**
 * Provider-neutral multilingual behavior matrix.
 *
 * Run this file once with Polylang only and once with PressWOW Multi-Language
 * only. The linked-mode scenarios are intentionally identical in both runs.
 *
 * @package
 */

const { test, expect } = require( '@wordpress/e2e-test-utils-playwright' );
const { execFileSync } = require( 'node:child_process' );
const path = require( 'node:path' );

const pluginRoot = path.resolve( __dirname, '../../../..' );
const provider = process.env.PRESSWOW_MULTILINGUAL_PROVIDER || '';
const supportedProvider = [ 'polylang', 'presswow-multilanguage' ].includes(
	provider
);
const runToken = `${ provider }-${ Date.now() }`;

const languages = [
	{
		code: 'en',
		locale: 'en_US',
		name: 'English',
		native_name: 'English',
		direction: 'ltr',
		position: 0,
		active: true,
		flag: 'en',
	},
	{
		code: 'de',
		locale: 'de_DE',
		name: 'German',
		native_name: 'Deutsch',
		direction: 'ltr',
		position: 1,
		active: true,
		flag: 'de',
	},
];

function wpEval( code ) {
	return execFileSync(
		'npm',
		[
			'run',
			'--silent',
			'wp-env',
			'--',
			`--config=${ process.env.WP_ENV_CONFIG || '.wp-env.test.json' }`,
			'run',
			'cli',
			'wp',
			'eval',
			code,
		],
		{ cwd: pluginRoot, encoding: 'utf8', stdio: 'pipe' }
	).trim();
}

function wpEvalJson( code ) {
	return JSON.parse( wpEval( code ) );
}

function setPlugin( requestUtils, action, plugin ) {
	return requestUtils.rest( {
		path: `/pwseo-test/v1/plugins/${ action }`,
		method: 'POST',
		data: { plugin },
	} );
}

function updateMultilanguageSettings( requestUtils, data ) {
	return requestUtils.rest( {
		path: '/pwmlang/v1/settings',
		method: 'POST',
		data,
	} );
}

async function configurePresswow( requestUtils ) {
	const settings = await requestUtils.rest( {
		path: '/pwmlang/v1/settings',
		method: 'GET',
	} );
	const existing = new Set(
		( settings.languages || [] ).map( ( language ) => language.code )
	);

	for ( const language of languages ) {
		if ( ! existing.has( language.code ) ) {
			await updateMultilanguageSettings( requestUtils, {
				action: 'add_language',
				language,
			} );
		}
	}

	await updateMultilanguageSettings( requestUtils, {
		action: 'set_default',
		code: 'en',
	} );
	for ( const [ objectType, mode ] of [
		[ 'post', 'linked' ],
		[ 'page', 'linked' ],
		[ 'pwseo_cornerstone', 'linked' ],
	] ) {
		const settingsResponse = await updateMultilanguageSettings(
			requestUtils,
			{
				action:
					objectType === 'post' || objectType === 'page'
						? 'set_post_type_mode'
						: 'set_taxonomy_mode',
				object_type: objectType,
				mode,
			}
		);
		const modeMap =
			'post' === objectType || 'page' === objectType
				? settingsResponse.post_type_modes
				: settingsResponse.taxonomy_modes;
		expect( modeMap?.[ objectType ] ).toBe( mode );
	}
}

function configurePolylang() {
	wpEval( String.raw`
		if ( ! function_exists( 'PLL' ) || ! isset( PLL()->model ) ) {
			WP_CLI::error( 'Polylang model unavailable.' );
		}
		$model = PLL()->model;
		foreach ( array(
			array( 'slug' => 'en', 'locale' => 'en_US', 'name' => 'English', 'flag_code' => 'us' ),
			array( 'slug' => 'de', 'locale' => 'de_DE', 'name' => 'Deutsch', 'flag_code' => 'de' )
		) as $language ) {
			if ( ! $model->get_language( $language['slug'] ) ) {
				$model->add_language( $language + array( 'no_default_cat' => true ) );
			}
		}
		$model->update_default_lang( 'en' );
	` );
}

async function readGraph( page, url ) {
	const response = await page.goto( url );
	expect( response.status() ).toBe( 200 );
	const block = page.locator( 'script[type="application/ld+json"]' );
	await expect( block ).toHaveCount( 1 );
	return JSON.parse( await block.textContent() )[ '@graph' ];
}

function relationshipIds( node, key ) {
	const value = node?.[ key ];
	let items = [];
	if ( Array.isArray( value ) ) {
		items = value;
	} else if ( value ) {
		items = [ value ];
	}
	return items.map( ( item ) => item?.[ '@id' ] ).filter( Boolean );
}

test.describe( `multilingual behavior matrix: ${
	provider || 'unconfigured'
}`, () => {
	test.skip(
		! supportedProvider,
		'Run through the Composer multilingual provider matrix commands.'
	);
	test.describe.configure( { mode: 'serial' } );

	let source;
	let target;
	let urls;
	let auditUrls;
	let homes;
	let terms;
	let auditSource;
	let auditTarget;
	let integratedPage;
	let integratedUrls;

	test.beforeAll( async ( { requestUtils } ) => {
		await requestUtils.activatePlugin( 'presswow-seo' );
		const plugins = await requestUtils.rest( {
			path: '/wp/v2/plugins',
			method: 'GET',
		} );
		const polylang = plugins.find(
			( plugin ) => 'Polylang' === plugin.name
		);
		const presswow = plugins.find(
			( plugin ) => 'PressWOW Multi-Language' === plugin.name
		);
		if ( polylang ) {
			await setPlugin(
				requestUtils,
				'deactivate',
				`${ polylang.plugin }.php`
			);
		}
		if ( presswow ) {
			await setPlugin(
				requestUtils,
				'deactivate',
				`${ presswow.plugin }.php`
			);
		}
		if ( 'polylang' === provider ) {
			expect( presswow ).toBeUndefined();
		} else {
			expect( polylang ).toBeUndefined();
		}
		const selected = 'polylang' === provider ? polylang : presswow;
		expect( selected ).toBeTruthy();
		await setPlugin( requestUtils, 'activate', `${ selected.plugin }.php` );

		wpEval( String.raw`
			update_option( 'pwseo_cornerstone_enabled', '1' );
			update_option( 'pwseo_llms_txt_enabled', '1' );
			update_option( 'pwseo_llms_txt_content', '# Provider matrix' );
			update_option( 'pwseo_schema_article_post', 'BlogPosting' );
			update_option( 'pwseo_breadcrumb_home_title_en', 'Home EN' );
			update_option( 'pwseo_breadcrumb_home_title_de', 'Startseite DE' );
			( new PressWOW\SEO\Features\Cornerstone\Taxonomies\Cornerstone_Taxonomy() )->register();
		` );

		if ( 'presswow-multilanguage' === provider ) {
			await configurePresswow( requestUtils );
		} else {
			configurePolylang();
		}

		source = await requestUtils.rest( {
			path: '/wp/v2/posts',
			method: 'POST',
			data: {
				title: `Matrix English ${ runToken }`,
				slug: `matrix-en-${ runToken }`,
				content:
					'<!-- wp:presswow-seo/breadcrumb /--><p>English body.</p>',
				status: 'publish',
			},
		} );

		if ( 'presswow-multilanguage' === provider ) {
			target = await requestUtils.rest( {
				path: `/pwmlang/v1/translations/posts/${ source.id }/create`,
				method: 'POST',
				data: { language: 'de' },
			} );
			await requestUtils.rest( {
				path: `/wp/v2/posts/${ target.id }`,
				method: 'POST',
				data: {
					title: `Matrix Deutsch ${ runToken }`,
					content:
						'<!-- wp:presswow-seo/breadcrumb /--><p>Deutscher Inhalt.</p>',
					status: 'publish',
				},
			} );
			const translations = await requestUtils.rest( {
				path: `/pwmlang/v1/translations/post/${ source.id }?context=edit`,
				method: 'GET',
			} );
			urls = Object.fromEntries(
				translations.translations.map( ( item ) => [
					item.language,
					item.url,
				] )
			);
			homes = wpEvalJson( String.raw`
				echo wp_json_encode( array(
					'en' => pwmlang_get_language_home_url( 'en' ),
					'de' => pwmlang_get_language_home_url( 'de' ),
				) );
			` );
		} else {
			target = await requestUtils.rest( {
				path: '/wp/v2/posts',
				method: 'POST',
				data: {
					title: `Matrix Deutsch ${ runToken }`,
					slug: `matrix-de-${ runToken }`,
					content:
						'<!-- wp:presswow-seo/breadcrumb /--><p>Deutscher Inhalt.</p>',
					status: 'publish',
				},
			} );
			( { urls, homes } = wpEvalJson( String.raw`
				pll_set_post_language( ${ source.id }, 'en' );
				pll_set_post_language( ${ target.id }, 'de' );
				pll_save_post_translations( array( 'en' => ${ source.id }, 'de' => ${ target.id } ) );
				flush_rewrite_rules();
				echo wp_json_encode( array(
					'urls' => array(
						'en' => get_permalink( ${ source.id } ),
						'de' => get_permalink( ${ target.id } ),
					),
					'homes' => array( 'en' => pll_home_url( 'en' ), 'de' => pll_home_url( 'de' ) ),
				) );
			` ) );
		}

		auditSource = await requestUtils.rest( {
			path: '/wp/v2/pages',
			method: 'POST',
			data: {
				title: `Audit English ${ runToken }`,
				slug: `audit-en-${ runToken }`,
				status: 'publish',
			},
		} );
		if ( 'presswow-multilanguage' === provider ) {
			auditTarget = await requestUtils.rest( {
				path: `/pwmlang/v1/translations/posts/${ auditSource.id }/create`,
				method: 'POST',
				data: { language: 'de' },
			} );
			await requestUtils.rest( {
				path: `/wp/v2/pages/${ auditTarget.id }`,
				method: 'POST',
				data: {
					title: `Audit Deutsch ${ runToken }`,
					status: 'publish',
				},
			} );
			const auditTranslations = await requestUtils.rest( {
				path: `/pwmlang/v1/translations/post/${ auditSource.id }?context=edit`,
				method: 'GET',
			} );
			auditUrls = Object.fromEntries(
				auditTranslations.translations.map( ( item ) => [
					item.language,
					item.url,
				] )
			);
		} else {
			auditTarget = await requestUtils.rest( {
				path: '/wp/v2/pages',
				method: 'POST',
				data: {
					title: `Audit Deutsch ${ runToken }`,
					slug: `audit-de-${ runToken }`,
					status: 'publish',
				},
			} );
			auditUrls = wpEvalJson( String.raw`
				pll_set_post_language( ${ auditSource.id }, 'en' );
				pll_set_post_language( ${ auditTarget.id }, 'de' );
				pll_save_post_translations( array( 'en' => ${ auditSource.id }, 'de' => ${ auditTarget.id } ) );
				echo wp_json_encode( array(
					'en' => get_permalink( ${ auditSource.id } ),
					'de' => get_permalink( ${ auditTarget.id } ),
				) );
			` );
		}

		terms = wpEvalJson( String.raw`
			$en = wp_insert_term( 'Matrix Articles EN ${ runToken }', 'pwseo_cornerstone' );
			$de = wp_insert_term( 'Matrix Artikel DE ${ runToken }', 'pwseo_cornerstone' );
			echo wp_json_encode( array( 'en' => (int) $en['term_id'], 'de' => (int) $de['term_id'] ) );
		` );
		if ( 'presswow-multilanguage' === provider ) {
			wpEval(
				`pwmlang_set_term_language( ${ terms.en }, 'pwseo_cornerstone', 'en' ); pwmlang_set_term_language( ${ terms.de }, 'pwseo_cornerstone', 'de' );`
			);
			await requestUtils.rest( {
				path: `/pwmlang/v1/translations/term/${ terms.en }/link?taxonomy=pwseo_cornerstone`,
				method: 'POST',
				data: { target_id: terms.de, language: 'de' },
			} );
		} else {
			wpEval(
				`pll_set_term_language( ${ terms.en }, 'en' ); pll_set_term_language( ${ terms.de }, 'de' ); pll_save_term_translations( array( 'en' => ${ terms.en }, 'de' => ${ terms.de } ) );`
			);
		}
		wpEval( 'flush_rewrite_rules();' );
	} );

	test( 'language-aware settings expose provider names and flags', async ( {
		page,
		admin,
	} ) => {
		await admin.visitAdminPage( 'options-general.php?page=pwseo-settings' );
		const englishLabel = page.locator(
			'label[for="pwseo-social-homepage-en"]'
		);
		const germanLabel = page.locator(
			'label[for="pwseo-social-homepage-de"]'
		);
		await expect( englishLabel ).toContainText( 'English' );
		await expect( germanLabel ).toContainText( /Deutsch|German/ );

		const breadcrumbPanel = page.locator( '#pwseo-panel-breadcrumbs' );
		for ( const language of [ 'en', 'de' ] ) {
			const tab = breadcrumbPanel
				.locator( `.pwseo-lang-tab[data-lang="${ language }"]` )
				.first();
			await expect( tab ).toHaveCount( 1 );
			await expect( tab.locator( 'img' ) ).toHaveAttribute(
				'src',
				/^https?:\/\//
			);
		}
	} );

	test( 'schema metadata and breadcrumbs use linked translations and exact URLs', async ( {
		page,
	} ) => {
		for ( const language of [ 'en', 'de' ] ) {
			const graph = await readGraph( page, urls[ language ] );
			const webpage = graph.find(
				( node ) => 'WebPage' === node[ '@type' ]
			);
			const article = graph.find( ( node ) =>
				[ 'Article', 'BlogPosting', 'NewsArticle' ].includes(
					node[ '@type' ]
				)
			);
			expect( webpage ).toBeTruthy();
			expect( article ).toBeTruthy();

			if ( 'en' === language ) {
				expect( relationshipIds( webpage, 'workTranslation' ) ).toEqual(
					[ `${ urls.de }#webpage` ]
				);
				expect(
					relationshipIds( webpage, 'translationOfWork' )
				).toEqual( [] );
				expect( relationshipIds( article, 'workTranslation' ) ).toEqual(
					[ `${ urls.de }#article` ]
				);
				expect(
					relationshipIds( article, 'translationOfWork' )
				).toEqual( [] );
			} else {
				expect(
					relationshipIds( webpage, 'translationOfWork' )
				).toEqual( [ `${ urls.en }#webpage` ] );
				expect( relationshipIds( webpage, 'workTranslation' ) ).toEqual(
					[]
				);
				expect(
					relationshipIds( article, 'translationOfWork' )
				).toEqual( [ `${ urls.en }#article` ] );
				expect( relationshipIds( article, 'workTranslation' ) ).toEqual(
					[]
				);
			}

			expect( webpage.inLanguage.toLowerCase() ).toMatch(
				new RegExp( `^${ language }` )
			);
			await expect(
				page.locator( 'meta[property="og:locale"]' )
			).toHaveAttribute(
				'content',
				new RegExp( `^${ language }_`, 'i' )
			);
			const home = page.locator( '.pwseo-breadcrumb a' ).first();
			await expect( home ).toHaveAttribute( 'href', homes[ language ] );
			await expect( home ).toContainText(
				'en' === language ? 'Home EN' : 'Startseite DE'
			);
		}
	} );

	test( 'cornerstone assignments synchronize and llms.txt lists real alternates', async ( {
		page,
		admin,
	} ) => {
		if ( 'presswow-multilanguage' === provider ) {
			const contract = wpEvalJson( String.raw`
				echo wp_json_encode( array(
					'post_mode' => pwmlang_get_post_type_mode( 'post' ),
					'taxonomy_mode' => pwmlang_get_taxonomy_mode( 'pwseo_cornerstone' ),
					'source_language' => pwmlang_get_post_language( ${ source.id } ),
					'target_language' => pwmlang_get_post_language( ${ target.id } ),
					'source_term_language' => pwmlang_get_term_language( ${ terms.en } ),
					'target_term_language' => pwmlang_get_term_language( ${ terms.de } ),
					'registration' => apply_filters( 'pwmlang_post_taxonomy_assignments', array(), 'post' ),
				) );
			` );
			expect( contract ).toMatchObject( {
				post_mode: 'linked',
				taxonomy_mode: 'linked',
				source_language: 'en',
				target_language: 'de',
				source_term_language: 'en',
				target_term_language: 'de',
				registration: {
					pwseo_cornerstone: { copy: true, link: true },
				},
			} );
		}
		await admin.visitAdminPage( 'edit.php' );
		const row = page.locator( `#post-${ source.id }` );
		const toggle = row.getByRole( 'link', {
			name: 'Cornerstone',
			exact: true,
		} );
		await toggle.evaluate( ( element ) => element.click() );
		const popup = page.locator( '.pwseo-cornerstone-popup' );
		await popup
			.locator( `input[value="${ terms.en }"]` )
			.evaluate( ( checkbox ) => {
				checkbox.checked = true;
				checkbox.dispatchEvent(
					new Event( 'change', { bubbles: true } )
				);
			} );
		await popup
			.locator( '.pwseo-cornerstone-popup__save' )
			.evaluate( ( button ) => button.click() );
		await expect( popup ).toHaveCount( 0 );

		const assignmentQuery =
			'presswow-multilanguage' === provider
				? `$assigned = pwmlang_with_language( 'de', static fn(): array => wp_get_object_terms( ${ target.id }, 'pwseo_cornerstone', array( 'fields' => 'ids' ) ) ); echo wp_json_encode( $assigned );`
				: `echo wp_json_encode( wp_get_object_terms( ${ target.id }, 'pwseo_cornerstone', array( 'fields' => 'ids' ) ) );`;
		const assigned = wpEvalJson( assignmentQuery );
		expect( assigned ).toContain( terms.de );

		const response = await page.goto( '/llms.txt' );
		expect( response.status() ).toBe( 200 );
		await expect( page.locator( 'body' ) ).toContainText( urls.en );
		await expect( page.locator( 'body' ) ).toContainText( urls.de );
	} );

	test( 'audit discovery lists both provider homes and translated pages', async ( {
		page,
		admin,
	} ) => {
		await admin.visitAdminPage( 'tools.php?page=pwseo-audit' );
		const list = page.locator( '#pwseo-audit-url-list' );
		await expect( list ).toContainText( homes.en );
		await expect( list ).toContainText( homes.de );
		await expect( list ).toContainText( auditUrls.en );
		await expect( list ).toContainText( auditUrls.de );
	} );

	test( 'integrated mode localizes metadata and breadcrumbs without fake schema siblings', async ( {
		page,
		requestUtils,
	} ) => {
		test.skip(
			'presswow-multilanguage' !== provider,
			'Integrated records are a PressWOW Multi-Language mode.'
		);
		await updateMultilanguageSettings( requestUtils, {
			action: 'set_post_type_mode',
			object_type: 'page',
			mode: 'integrated',
		} );
		integratedPage = await requestUtils.rest( {
			path: '/wp/v2/pages',
			method: 'POST',
			data: {
				title: '[de]Integriert Deutsch[/de][en]Integrated English[/en]',
				slug: `matrix-integrated-${ runToken }`,
				content:
					'<!-- wp:presswow-seo/breadcrumb /--><p>[de]Integrierter Inhalt[/de][en]Integrated body[/en]</p>',
				status: 'publish',
			},
		} );
		integratedUrls = wpEvalJson( String.raw`
			update_post_meta( ${ integratedPage.id }, '_pwseo_title', '[de]SEO Integriert DE[/de][en]Integrated SEO EN[/en]' );
			update_post_meta( ${ integratedPage.id }, '_pwseo_description', '[de]Integrierte Beschreibung DE[/de][en]Integrated description EN[/en]' );
			flush_rewrite_rules();
			$urls = array();
			foreach ( array( 'en', 'de' ) as $language ) {
				$urls[ $language ] = pwmlang_with_language(
					$language,
					static fn(): string => pwmlang_get_exact_post_url( ${ integratedPage.id } )
				);
			}
			echo wp_json_encode( $urls );
		` );

		for ( const [ language, title, seoTitle, description ] of [
			[
				'en',
				'Integrated English',
				'Integrated SEO EN',
				'Integrated description EN',
			],
			[
				'de',
				'Integriert Deutsch',
				'SEO Integriert DE',
				'Integrierte Beschreibung DE',
			],
		] ) {
			const graph = await readGraph( page, integratedUrls[ language ] );
			const webpage = graph.find(
				( node ) => 'WebPage' === node[ '@type' ]
			);
			expect( webpage.name ).toBe( title );
			expect( relationshipIds( webpage, 'translationOfWork' ) ).toEqual(
				[]
			);
			expect( relationshipIds( webpage, 'workTranslation' ) ).toEqual(
				[]
			);
			await expect( page ).toHaveTitle( new RegExp( seoTitle ) );
			await expect(
				page.locator( 'meta[name="description"]' )
			).toHaveAttribute( 'content', description );
			await expect(
				page.locator( 'meta[property="og:title"]' )
			).toHaveAttribute( 'content', new RegExp( seoTitle ) );
			await expect(
				page.locator( 'meta[property="og:description"]' )
			).toHaveAttribute( 'content', description );
			await expect(
				page.locator( 'meta[property="og:locale"]' )
			).toHaveAttribute(
				'content',
				new RegExp( `^${ language }_`, 'i' )
			);
			const home = page.locator( '.pwseo-breadcrumb a' ).first();
			await expect( home ).toHaveAttribute( 'href', homes[ language ] );
			await expect( home ).toContainText(
				'en' === language ? 'Home EN' : 'Startseite DE'
			);
			await expect( page.locator( '.pwseo-breadcrumb' ) ).toContainText(
				title
			);
		}
	} );

	test( 'integrated mode exposes both audit URLs and one default LLMs.txt projection', async ( {
		page,
		admin,
	} ) => {
		test.skip(
			'presswow-multilanguage' !== provider,
			'Integrated records are a PressWOW Multi-Language mode.'
		);

		wpEval(
			`wp_set_object_terms( ${ integratedPage.id }, array( ${ terms.en } ), 'pwseo_cornerstone' );`
		);

		await admin.visitAdminPage( 'tools.php?page=pwseo-audit' );
		const auditList = page.locator( '#pwseo-audit-url-list' );
		await expect( auditList ).toContainText( integratedUrls.en );
		await expect( auditList ).toContainText( integratedUrls.de );

		const response = await page.goto( '/llms.txt' );
		expect( response.status() ).toBe( 200 );
		const lines = ( await page.locator( 'body' ).innerText() ).split(
			'\n'
		);
		const integratedLine = lines.find( ( line ) =>
			line.includes( integratedUrls.en )
		);
		expect( integratedLine ).toContain( 'Integrated English' );
		expect( integratedLine ).not.toContain( integratedUrls.de );
		expect( integratedLine ).not.toMatch( /\| \[DE\]/ );
	} );

	test( 'off mode cornerstone writes do not mutate former linked siblings', async ( {
		requestUtils,
	} ) => {
		test.skip(
			'presswow-multilanguage' !== provider,
			'Off-mode assignment semantics belong to PressWOW Multi-Language.'
		);

		await updateMultilanguageSettings( requestUtils, {
			action: 'set_post_type_mode',
			object_type: 'page',
			mode: 'off',
		} );
		const contract = wpEvalJson( String.raw`
			wp_set_object_terms( ${ auditSource.id }, array( ${ terms.en } ), 'pwseo_cornerstone' );
			$target_terms = pwmlang_with_language(
				'de',
				static fn(): array => wp_get_object_terms( ${ auditTarget.id }, 'pwseo_cornerstone', array( 'fields' => 'ids' ) )
			);
			echo wp_json_encode( array(
				'mode' => pwmlang_get_post_type_mode( 'page' ),
				'source_translations' => pwmlang_get_post_translations( ${ auditSource.id } ),
				'target_translations' => pwmlang_get_post_translations( ${ auditTarget.id } ),
				'source_terms' => wp_get_object_terms( ${ auditSource.id }, 'pwseo_cornerstone', array( 'fields' => 'ids' ) ),
				'target_terms' => $target_terms,
			) );
		` );

		expect( contract.mode ).toBe( 'off' );
		expect( contract.source_translations ).toEqual( [] );
		expect( contract.target_translations ).toEqual( [] );
		expect( contract.source_terms ).toContain( terms.en );
		expect( contract.target_terms ).not.toContain( terms.de );
		expect( contract.target_terms ).not.toContain( terms.en );
	} );
} );
