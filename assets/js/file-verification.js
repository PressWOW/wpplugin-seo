/**
 * Browser-only verification file selection and byte-preserving submit transport.
 *
 * @package
 */

( function () {
	'use strict';

	const MAX_FILE_BYTES = 65536;
	const GOOGLE_RE = /^[A-Za-z0-9][A-Za-z0-9._-]*\.html$/;
	const PROVIDERS = {
		google: {
			label: 'Google Search Console',
			contentSel: '#pwseo-google-verification-content',
			filenameSel: '#pwseo-google-verification-filename',
			base64Name: 'pwseo_google_verification_content_base64',
		},
		bing: {
			label: 'Bing Webmaster Tools',
			contentSel: '#pwseo-bing-verification-content',
			base64Name: 'pwseo_bing_verification_content_base64',
		},
	};

	function encodeUtf8Base64( value ) {
		const bytes = new TextEncoder().encode( value );
		let binary = '';
		for ( let offset = 0; offset < bytes.length; offset += 32768 ) {
			binary += String.fromCharCode(
				...bytes.subarray( offset, offset + 32768 )
			);
		}
		return window.btoa( binary );
	}

	function syncEncodedContent( form ) {
		for ( const { contentSel, base64Name } of Object.values( PROVIDERS ) ) {
			const textarea = form.querySelector( contentSel );
			if ( ! textarea ) {
				continue;
			}
			let input = form.querySelector( `input[name="${ base64Name }"]` );
			if ( ! input ) {
				input = document.createElement( 'input' );
				input.type = 'hidden';
				input.name = base64Name;
				form.appendChild( input );
			}
			input.value = encodeUtf8Base64( textarea.value );
		}
	}

	const identifyProvider = ( filename ) => {
		if ( filename === 'BingSiteAuth.xml' ) {
			return 'bing';
		}
		return GOOGLE_RE.test( filename ) ? 'google' : '';
	};

	const readFile = ( file ) =>
		typeof file.text === 'function'
			? file.text()
			: new Promise( ( resolve, reject ) => {
					const reader = new window.FileReader();
					reader.addEventListener( 'load', () =>
						resolve( String( reader.result || '' ) )
					);
					reader.addEventListener( 'error', () =>
						reject( new Error( `Could not read ${ file.name }.` ) )
					);
					reader.readAsText( file, 'UTF-8' );
				} );

	async function processFiles( files, container ) {
		const status = container.querySelector(
			'#pwseo-file-verification-status'
		);
		const errors = [];
		const loaded = [];
		const candidates = { google: [], bing: [] };

		for ( const file of Array.from( files ) ) {
			if ( file.size > MAX_FILE_BYTES ) {
				errors.push( `${ file.name } is larger than 65,536 bytes.` );
				continue;
			}
			const provider = identifyProvider( file.name );
			if ( ! provider ) {
				errors.push(
					`Could not identify ${ file.name } as a Google Search Console or Bing Webmaster Tools verification file.`
				);
			} else {
				candidates[ provider ].push( file );
			}
		}

		await Promise.all(
			Object.entries( PROVIDERS ).map( async ( [ key, cfg ] ) => {
				const list = candidates[ key ];
				if ( list.length > 1 ) {
					errors.push(
						`You selected more than one ${ cfg.label } verification file.`
					);
					return;
				}
				if ( ! list.length ) {
					return;
				}
				try {
					const content = await readFile( list[ 0 ] );
					if ( cfg.filenameSel ) {
						container.querySelector( cfg.filenameSel ).value =
							list[ 0 ].name;
					}
					container.querySelector( cfg.contentSel ).value = content;
					loaded.push( cfg.label );
				} catch ( error ) {
					errors.push( error.message );
				}
			} )
		);

		const messages = [
			...( loaded.length
				? [
						`Loaded ${ loaded.join( ' and ' ) } verification ${
							loaded.length === 1 ? 'file.' : 'files.'
						}`,
					]
				: [] ),
			...( errors.length ? [ errors.join( ' ' ) ] : [] ),
		];
		status.textContent = messages.join( ' ' );
		status.classList.toggle(
			'pwseo-file-verification__status--error',
			errors.length > 0
		);
	}

	function initContainer( container ) {
		const dropzone = container.querySelector(
			'[data-pwseo-file-dropzone]'
		);
		const choose = container.querySelector(
			'.pwseo-file-verification__choose'
		);
		const input = container.querySelector(
			'#pwseo-file-verification-files'
		);
		if ( ! dropzone || ! choose || ! input ) {
			return;
		}
		choose.addEventListener( 'click', () => input.click() );
		container
			.closest( 'form' )
			?.addEventListener( 'submit', ( e ) =>
				syncEncodedContent( e.currentTarget )
			);
		input.addEventListener( 'change', () =>
			processFiles( input.files, container )
		);

		const setDrag = ( active ) => ( event ) => {
			event.preventDefault();
			dropzone.classList.toggle(
				'pwseo-file-verification__dropzone--dragging',
				active
			);
		};
		for ( const [ evt, on ] of [
			[ 'dragenter', true ],
			[ 'dragover', true ],
			[ 'dragleave', false ],
		] ) {
			dropzone.addEventListener( evt, setDrag( on ) );
		}
		dropzone.addEventListener( 'drop', ( event ) => {
			setDrag( false )( event );
			if ( event.dataTransfer?.files ) {
				processFiles( event.dataTransfer.files, container );
			}
		} );
	}

	const api = {
		MAX_FILE_BYTES,
		encodeUtf8Base64,
		syncEncodedContent,
		identifyProvider,
		processFiles,
		initContainer,
	};
	if ( typeof module !== 'undefined' && module.exports ) {
		module.exports = api;
	}

	const init = () =>
		document
			.querySelectorAll( '.pwseo-file-verification' )
			.forEach( initContainer );
	if ( document.readyState === 'loading' ) {
		document.addEventListener( 'DOMContentLoaded', init );
	} else {
		init();
	}
} )();
