/**
 * File verification browser behavior tests.
 *
 * @package
 */

function buildFixture() {
	document.body.innerHTML = `
		<div class="pwseo-file-verification">
			<div class="pwseo-file-verification__dropzone" data-pwseo-file-dropzone>
				<button type="button" class="pwseo-file-verification__choose">Choose Files</button>
				<input type="file" id="pwseo-file-verification-files" class="pwseo-file-verification__input" multiple>
				<p id="pwseo-file-verification-status" class="pwseo-file-verification__status"></p>
			</div>
			<input id="pwseo-google-verification-filename" value="old-google.html">
			<textarea id="pwseo-google-verification-content">google-site-verification: old-google.html</textarea>
			<textarea id="pwseo-bing-verification-content"><users><user>OLD_BING</user></users></textarea>
		</div>
	`;

	return document.querySelector( '.pwseo-file-verification' );
}

describe( 'PressWOW SEO file verification', () => {
	let verification;

	beforeEach( () => {
		document.body.innerHTML = '';
		jest.resetModules();
		verification = require( '../../assets/js/file-verification.js' );
	} );

	it( 'recognizes and validates provider-issued files', () => {
		const googleBody = 'google-site-verification: google123.html\n';
		const bingBody =
			'<?xml version="1.0" encoding="UTF-8"?><users><user>BING_123-def</user></users>';

		expect( verification.identifyProvider( 'google123.html' ) ).toBe(
			'google'
		);
		expect( verification.identifyProvider( 'BingSiteAuth.xml' ) ).toBe(
			'bing'
		);
		expect( verification.identifyProvider( 'unknown.xml' ) ).toBe( '' );
		expect(
			verification.validateGoogle( 'google123.html', googleBody )
		).toBe( '' );
		expect( verification.validateBing( bingBody ) ).toBe( '' );
	} );

	it( 'preserves exact UTF-8 textarea bytes before form submission', () => {
		document.body.innerHTML = `
			<form>
				<textarea id="pwseo-google-verification-content"></textarea>
				<textarea id="pwseo-bing-verification-content"></textarea>
			</form>
		`;
		const form = document.querySelector( 'form' );
		const googleBody = 'google-site-verification: google-new.html\n';
		const bingBody = '<users><user>BING_Ünicode</user></users>';
		form.querySelector( '#pwseo-google-verification-content' ).value =
			googleBody;
		form.querySelector( '#pwseo-bing-verification-content' ).value =
			bingBody;

		verification.syncEncodedContent( form );

		expect(
			Buffer.from(
				form.querySelector(
					'input[name="pwseo_google_verification_content_base64"]'
				).value,
				'base64'
			).toString( 'utf8' )
		).toBe( googleBody );
		expect(
			Buffer.from(
				form.querySelector(
					'input[name="pwseo_bing_verification_content_base64"]'
				).value,
				'base64'
			).toString( 'utf8' )
		).toBe( bingBody );
	} );

	it( 'rejects unsafe or mismatched browser values', () => {
		expect(
			verification.validateGoogle(
				'../google123.html',
				'google-site-verification: ../google123.html'
			)
		).not.toBe( '' );
		expect(
			verification.validateGoogle(
				'google123.html',
				'<script>alert(1)</script>'
			)
		).not.toBe( '' );
		expect(
			verification.validateBing(
				'<!DOCTYPE users><users><user>abc</user></users>'
			)
		).not.toBe( '' );
		expect(
			verification.validateBing(
				'<users><!-- no --><user>abc</user></users>'
			)
		).not.toBe( '' );
	} );

	it( 'fills both providers from one browser-only selection', async () => {
		const container = buildFixture();
		const googleBody = 'google-site-verification: google-new.html\n';
		const bingBody = '<users><user>BING_New-123</user></users>';
		const files = [
			new File( [ googleBody ], 'google-new.html', {
				type: 'text/html',
			} ),
			new File( [ bingBody ], 'BingSiteAuth.xml', {
				type: 'application/xml',
			} ),
		];

		await verification.processFiles( files, container );

		expect(
			container.querySelector( '#pwseo-google-verification-filename' )
				.value
		).toBe( 'google-new.html' );
		expect(
			container.querySelector( '#pwseo-google-verification-content' )
				.value
		).toBe( googleBody );
		expect(
			container.querySelector( '#pwseo-bing-verification-content' ).value
		).toBe( bingBody );
		expect(
			container.querySelector( '#pwseo-file-verification-status' )
				.textContent
		).toContain( 'Loaded' );
	} );

	it( 'keeps provider fields unchanged for duplicate candidates', async () => {
		const container = buildFixture();
		const files = [
			new File(
				[ 'google-site-verification: google-one.html' ],
				'google-one.html',
				{ type: 'text/html' }
			),
			new File(
				[ 'google-site-verification: google-two.html' ],
				'google-two.html',
				{ type: 'text/html' }
			),
		];

		await verification.processFiles( files, container );

		expect(
			container.querySelector( '#pwseo-google-verification-filename' )
				.value
		).toBe( 'old-google.html' );
		expect(
			container.querySelector( '#pwseo-file-verification-status' )
				.textContent
		).toContain( 'more than one Google' );
	} );

	it( 'applies a valid provider while reporting an unrelated unknown file', async () => {
		const container = buildFixture();
		const googleBody = 'google-site-verification: google-valid.html';
		const files = [
			new File( [ googleBody ], 'google-valid.html', {
				type: 'text/html',
			} ),
			new File( [ 'unknown' ], 'notes.txt', { type: 'text/plain' } ),
		];

		await verification.processFiles( files, container );

		expect(
			container.querySelector( '#pwseo-google-verification-filename' )
				.value
		).toBe( 'google-valid.html' );
		expect(
			container.querySelector( '#pwseo-bing-verification-content' ).value
		).toContain( 'OLD_BING' );
		expect(
			container.querySelector( '#pwseo-file-verification-status' )
				.textContent
		).toContain( 'Loaded Google Search Console verification file.' );
		expect(
			container.querySelector( '#pwseo-file-verification-status' )
				.textContent
		).toContain( 'notes.txt' );
	} );

	it( 'rejects an oversized replacement without changing saved fields', async () => {
		const container = buildFixture();
		const oversized = new File(
			[
				'google-site-verification: google-large.html' +
					'\n'.repeat( verification.MAX_FILE_BYTES ),
			],
			'google-large.html',
			{ type: 'text/html' }
		);

		await verification.processFiles( [ oversized ], container );

		expect(
			container.querySelector( '#pwseo-google-verification-filename' )
				.value
		).toBe( 'old-google.html' );
		expect(
			container.querySelector( '#pwseo-file-verification-status' )
				.textContent
		).toContain( '65,536 bytes' );
	} );
} );
