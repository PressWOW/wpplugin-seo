/**
 * File verification browser behavior tests.
 *
 * @package
 */

const { TextEncoder } = require( 'util' );
global.TextEncoder = global.TextEncoder || TextEncoder;

function buildFixture() {
	document.body.innerHTML = `
		<div class="pwseo-file-verification">
			<div class="pwseo-file-verification__dropzone" data-pwseo-file-dropzone>
				<button type="button" class="pwseo-file-verification__choose">Choose</button>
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

	test.each( [
		[ 'google123.html', 'google' ],
		[ 'BingSiteAuth.xml', 'bing' ],
		[ 'unknown.xml', '' ],
		[ '../google123.html', '' ],
		[ 'notes.txt', '' ],
	] )( 'identifies provider for %s as %s', ( filename, expected ) => {
		expect( verification.identifyProvider( filename ) ).toBe( expected );
	} );

	it( 'mirrors exact UTF-8 multibyte textarea bytes as Base64 hidden inputs', () => {
		document.body.innerHTML = `
			<form>
				<textarea id="pwseo-google-verification-content"></textarea>
				<textarea id="pwseo-bing-verification-content"></textarea>
			</form>
		`;
		const form = document.querySelector( 'form' );
		const googleBody = 'google-site-verification: google-new.html\n';
		const bingBody = '<users><user>BING_Ünicode_日本語</user></users>';
		form.querySelector( '#pwseo-google-verification-content' ).value =
			googleBody;
		form.querySelector( '#pwseo-bing-verification-content' ).value =
			bingBody;

		verification.syncEncodedContent( form );

		const decode = ( name ) =>
			Buffer.from(
				form.querySelector( `input[name="${ name }"]` ).value,
				'base64'
			).toString( 'utf8' );

		expect( decode( 'pwseo_google_verification_content_base64' ) ).toBe(
			googleBody
		);
		expect( decode( 'pwseo_bing_verification_content_base64' ) ).toBe(
			bingBody
		);
	} );

	it( 'reads files via file.text() and populates both providers from one selection', async () => {
		const container = buildFixture();
		const googleBody = 'google-site-verification: google-new.html\n';
		const bingBody = '<users><user>BING_New-123</user></users>';
		const googleFile = {
			name: 'google-new.html',
			size: googleBody.length,
			text: jest.fn().mockResolvedValue( googleBody ),
		};
		const bingFile = {
			name: 'BingSiteAuth.xml',
			size: bingBody.length,
			text: jest.fn().mockResolvedValue( bingBody ),
		};

		await verification.processFiles( [ googleFile, bingFile ], container );

		expect( googleFile.text ).toHaveBeenCalledTimes( 1 );
		expect( bingFile.text ).toHaveBeenCalledTimes( 1 );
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
			container
				.querySelector( '#pwseo-file-verification-status' )
				.classList.contains( 'pwseo-file-verification__status--error' )
		).toBe( false );
	} );

	it( 'leaves provider fields untouched on duplicate candidates and flags error', async () => {
		const container = buildFixture();
		const files = [
			new File( [ 'one' ], 'google-one.html', { type: 'text/html' } ),
			new File( [ 'two' ], 'google-two.html', { type: 'text/html' } ),
		];

		await verification.processFiles( files, container );

		expect(
			container.querySelector( '#pwseo-google-verification-filename' )
				.value
		).toBe( 'old-google.html' );
		expect(
			container
				.querySelector( '#pwseo-file-verification-status' )
				.classList.contains( 'pwseo-file-verification__status--error' )
		).toBe( true );
	} );

	it( 'applies a valid provider while flagging an unknown sibling file', async () => {
		const container = buildFixture();
		const files = [
			new File(
				[ 'google-site-verification: google-valid.html' ],
				'google-valid.html',
				{
					type: 'text/html',
				}
			),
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
		const status = container.querySelector(
			'#pwseo-file-verification-status'
		);
		expect( status.textContent ).toContain( 'notes.txt' );
		expect(
			status.classList.contains(
				'pwseo-file-verification__status--error'
			)
		).toBe( true );
	} );

	it( 'rejects files exceeding 64KB without clobbering saved fields', async () => {
		const container = buildFixture();
		const oversized = new File(
			[ 'x'.repeat( verification.MAX_FILE_BYTES + 1 ) ],
			'google-large.html',
			{ type: 'text/html' }
		);

		await verification.processFiles( [ oversized ], container );

		expect(
			container.querySelector( '#pwseo-google-verification-filename' )
				.value
		).toBe( 'old-google.html' );
		expect(
			container
				.querySelector( '#pwseo-file-verification-status' )
				.classList.contains( 'pwseo-file-verification__status--error' )
		).toBe( true );
	} );
} );
