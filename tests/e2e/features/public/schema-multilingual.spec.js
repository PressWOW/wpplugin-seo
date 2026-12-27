/**
 * PressWOW SEO multilingual JSON-LD schema E2E tests.
 *
 * Exercises the Polylang-guarded translation links and `inLanguage` fields that
 * PHPUnit cannot cover, because they require a real Polylang install with
 * configured languages (provided by `.wp-env.test.json`).
 *
 * @package
 */

const { test, expect } = require( '@wordpress/e2e-test-utils-playwright' );
const { execFileSync } = require( 'node:child_process' );
const path = require( 'node:path' );

const pluginRoot = path.resolve( __dirname, '../../../..' );

/**
 * Run `wp eval` inside the wp-env CLI container and return trimmed stdout.
 *
 * @param {string} code PHP code to evaluate.
 * @return {string} Trimmed command output.
 */
function wpEval( code ) {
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

/**
 * Read, parse, and return the single JSON-LD `@graph` for a front-end URL.
 *
 * Asserts there is exactly one ld+json block on the page.
 *
 * @param {import('@playwright/test').Page} page Playwright page.
 * @param {string}                          url  Front-end URL (absolute or path).
 * @return {Promise<Array<object>>} The parsed `@graph` array.
 */
async function readGraph( page, url ) {
	await page.goto( url );

	const blocks = page.locator( 'script[type="application/ld+json"]' );
	await expect( blocks ).toHaveCount( 1 );

	const raw = await blocks.first().textContent();
	const parsed = JSON.parse( raw );

	expect( parsed[ '@context' ] ).toBe( 'https://schema.org' );
	expect( Array.isArray( parsed[ '@graph' ] ) ).toBe( true );

	return parsed[ '@graph' ];
}

/**
 * Collect every `@id` referenced under a translation key, accepting both the
 * single-object shape (`{ "@id": ... }`) and the array-of-refs shape.
 *
 * @param {Object} node Graph node.
 * @param {string} key  Translation key (`workTranslation` / `translationOfWork`).
 * @return {Array<string>} Referenced `@id` values.
 */
function refIds( node, key ) {
	const value = node && node[ key ];
	if ( ! value ) {
		return [];
	}
	const list = Array.isArray( value ) ? value : [ value ];
	return list.map( ( ref ) => ref && ref[ '@id' ] ).filter( Boolean );
}

const BCP47 = /^[a-z]{2}(-[A-Z]{2})?$/;

test.describe( 'PressWOW SEO multilingual schema', () => {
	let enPermalink = '';
	let dePermalink = '';

	test.beforeAll( async ( { requestUtils } ) => {
		await requestUtils.activatePlugin( 'presswow-seo' );

		// Activate Polylang (installed by .wp-env.test.json) directly so the
		// language model is available, then configure languages.
		wpEval(
			String.raw`
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
			$polylang_file = '';
			foreach ( get_plugins() as $plugin_file => $plugin_data ) {
				if ( 'Polylang' === ( $plugin_data['Name'] ?? '' ) ) {
					$polylang_file = $plugin_file;
					break;
				}
			}
			if ( '' === $polylang_file ) {
				WP_CLI::error( 'Polylang plugin file unavailable.' );
			}
			if ( ! is_plugin_active( $polylang_file ) ) {
				$result = activate_plugin( $polylang_file );
				if ( is_wp_error( $result ) ) {
					WP_CLI::error( $result->get_error_message() );
				}
			}
			`
		);

		// Create en (default) + de languages using the Polylang model.
		wpEval(
			String.raw`
			if ( ! function_exists( 'PLL' ) || ! isset( PLL()->model ) ) {
				WP_CLI::error( 'Polylang model unavailable.' );
			}
			$model = PLL()->model;
			if ( ! $model->get_language( 'en' ) ) {
				$model->add_language( array(
					'locale'         => 'en_US',
					'name'           => 'English',
					'slug'           => 'en',
					'flag_code'      => 'us',
					'no_default_cat' => true,
				) );
			}
			if ( ! $model->get_language( 'de' ) ) {
				$model->add_language( array(
					'locale'         => 'de_DE',
					'name'           => 'Deutsch',
					'slug'           => 'de',
					'flag_code'      => 'de',
					'no_default_cat' => true,
				) );
			}
			$model->update_default_lang( 'en' );
			`
		);

		// Make the BlogPosting/Article node appear for posts and flush rewrites
		// so Polylang's permalink prefixes are registered.
		wpEval(
			String.raw`
			update_option( 'pwseo_schema_article_post', 'BlogPosting' );
			update_option( 'blog_public', '1' );
			flush_rewrite_rules();
			`
		);

		// Create the two published posts, assign languages, and link them as
		// each other's translations. Echo a JSON map of permalinks back out.
		const map = JSON.parse(
			wpEval(
				String.raw`
				$en_id = wp_insert_post( array(
					'post_type'    => 'post',
					'post_status'  => 'publish',
					'post_title'   => 'Multilingual Schema EN',
					'post_content' => 'English body for the multilingual schema E2E test.',
				) );
				$de_id = wp_insert_post( array(
					'post_type'    => 'post',
					'post_status'  => 'publish',
					'post_title'   => 'Multilingual Schema DE',
					'post_content' => 'Deutscher Text fuer den mehrsprachigen Schema-E2E-Test.',
				) );

				pll_set_post_language( $en_id, 'en' );
				pll_set_post_language( $de_id, 'de' );
				pll_save_post_translations( array( 'en' => $en_id, 'de' => $de_id ) );

				echo wp_json_encode( array(
					'en' => get_permalink( $en_id ),
					'de' => get_permalink( $de_id ),
				) );
				`
			)
		);

		enPermalink = map.en;
		dePermalink = map.de;

		expect( enPermalink ).toBeTruthy();
		expect( dePermalink ).toBeTruthy();
		expect( enPermalink ).not.toBe( dePermalink );
	} );

	test( 'EN source exposes its DE translation and BCP-47 language', async ( {
		page,
	} ) => {
		const graph = await readGraph( page, enPermalink );

		const expectedDeWebpageId = `${ dePermalink }#webpage`;
		const expectedDeArticleId = `${ dePermalink }#article`;

		const webpage = graph.find( ( node ) =>
			/webpage$/.test( node[ '@id' ] || '' )
		);
		const article = graph.find( ( node ) => {
			const types = [].concat( node[ '@type' ] || [] );
			return (
				types.includes( 'BlogPosting' ) || types.includes( 'Article' )
			);
		} );

		expect( webpage, 'WebPage node must be present' ).toBeTruthy();
		expect(
			article,
			'BlogPosting/Article node must be present'
		).toBeTruthy();

		expect( refIds( webpage, 'workTranslation' ) ).toEqual( [
			expectedDeWebpageId,
		] );
		expect( refIds( webpage, 'translationOfWork' ) ).toEqual( [] );
		expect( refIds( article, 'workTranslation' ) ).toEqual( [
			expectedDeArticleId,
		] );
		expect( refIds( article, 'translationOfWork' ) ).toEqual( [] );

		// inLanguage on the WebPage node must be a BCP-47 locale.
		expect( webpage.inLanguage ).toMatch( BCP47 );
	} );

	test( 'EN and DE posts each carry their own language tag', async ( {
		page,
	} ) => {
		const enGraph = await readGraph( page, enPermalink );
		const enWebpage = enGraph.find( ( node ) =>
			/webpage$/.test( node[ '@id' ] || '' )
		);
		expect( enWebpage ).toBeTruthy();
		expect( enWebpage.inLanguage ).toMatch( BCP47 );
		expect( enWebpage.inLanguage.toLowerCase() ).toMatch( /^en/ );

		const deGraph = await readGraph( page, dePermalink );
		const deWebpage = deGraph.find( ( node ) =>
			/webpage$/.test( node[ '@id' ] || '' )
		);
		expect( deWebpage ).toBeTruthy();
		expect( deWebpage.inLanguage ).toMatch( BCP47 );
		expect( deWebpage.inLanguage.toLowerCase() ).toMatch( /^de/ );

		const expectedEnWebpageId = `${ enPermalink }#webpage`;
		const expectedEnArticleId = `${ enPermalink }#article`;
		const deArticle = deGraph.find( ( node ) => {
			const types = [].concat( node[ '@type' ] || [] );
			return (
				types.includes( 'BlogPosting' ) || types.includes( 'Article' )
			);
		} );
		expect( deArticle ).toBeTruthy();
		expect( refIds( deWebpage, 'translationOfWork' ) ).toEqual( [
			expectedEnWebpageId,
		] );
		expect( refIds( deWebpage, 'workTranslation' ) ).toEqual( [] );
		expect( refIds( deArticle, 'translationOfWork' ) ).toEqual( [
			expectedEnArticleId,
		] );
		expect( refIds( deArticle, 'workTranslation' ) ).toEqual( [] );
	} );
} );
