/**
 * Browser-only verification file selection.
 *
 * @package
 */

( function () {
	'use strict';

	const MAX_FILE_BYTES = 65536;

	/**
	 * Get the UTF-8 byte length of a string.
	 *
	 * @param {string} value String value.
	 * @return {number} Byte length.
	 */
	function byteLength( value ) {
		return new Blob( [ value ] ).size;
	}

	/**
	 * Encode a JavaScript string as Base64-encoded UTF-8 bytes.
	 *
	 * @param {string} value String value.
	 * @return {string} Base64 value.
	 */
	function encodeUtf8Base64( value ) {
		const Encoder =
			window.TextEncoder ||
			( typeof TextEncoder !== 'undefined' ? TextEncoder : null );
		if ( ! Encoder ) {
			return window.btoa(
				window.unescape( window.encodeURIComponent( value ) )
			);
		}

		const bytes = new Encoder().encode( value );
		let binary = '';
		const chunkSize = 32768;

		for ( let offset = 0; offset < bytes.length; offset += chunkSize ) {
			binary += String.fromCharCode.apply(
				null,
				bytes.subarray( offset, offset + chunkSize )
			);
		}

		return window.btoa( binary );
	}

	/**
	 * Mirror exact textarea bytes into browser-generated hidden inputs.
	 *
	 * Native form encoding normalizes textarea line endings to CRLF. Encoding
	 * the JavaScript values before submission preserves selected file bytes.
	 *
	 * @param {HTMLFormElement} form Settings form.
	 */
	function syncEncodedContent( form ) {
		[
			{
				field: '#pwseo-google-verification-content',
				name: 'pwseo_google_verification_content_base64',
			},
			{
				field: '#pwseo-bing-verification-content',
				name: 'pwseo_bing_verification_content_base64',
			},
		].forEach( function ( definition ) {
			const textarea = form.querySelector( definition.field );
			if ( ! textarea ) {
				return;
			}

			let encodedInput = form.querySelector(
				'input[name="' + definition.name + '"]'
			);
			if ( ! encodedInput ) {
				encodedInput = document.createElement( 'input' );
				encodedInput.type = 'hidden';
				encodedInput.name = definition.name;
				form.appendChild( encodedInput );
			}

			encodedInput.value = encodeUtf8Base64( textarea.value );
		} );
	}

	/**
	 * Identify a provider from its required filename.
	 *
	 * @param {string} filename Selected filename.
	 * @return {string} Provider identifier or an empty string.
	 */
	function identifyProvider( filename ) {
		if ( filename === 'BingSiteAuth.xml' ) {
			return 'bing';
		}

		if ( /^[A-Za-z0-9][A-Za-z0-9._-]*\.html$/.test( filename ) ) {
			return 'google';
		}

		return '';
	}

	/**
	 * Validate Google Search Console values.
	 *
	 * @param {string} filename Verification filename.
	 * @param {string} content  Verification body.
	 * @return {string} Empty when valid, otherwise an error.
	 */
	function validateGoogle( filename, content ) {
		if ( byteLength( content ) > MAX_FILE_BYTES ) {
			return 'The Google verification file is larger than 65,536 bytes.';
		}

		if (
			byteLength( filename ) > 200 ||
			! /^[A-Za-z0-9][A-Za-z0-9._-]*\.html$/.test( filename )
		) {
			return 'Enter the filename supplied by Google Search Console.';
		}

		const expected = 'google-site-verification: ' + filename;
		if ( content.slice( 0, expected.length ) !== expected ) {
			return 'The Google verification contents do not match the filename.';
		}

		const trailing = content.slice( expected.length );
		if ( trailing.replace( /[\r\n]/g, '' ) !== '' ) {
			return 'The Google verification contents do not match the filename.';
		}

		return '';
	}

	/**
	 * Check whether a node contains only whitespace.
	 *
	 * @param {Node} node Document node.
	 * @return {boolean} Whether the node is whitespace-only text.
	 */
	function isWhitespaceNode( node ) {
		return (
			node.nodeType === window.Node.TEXT_NODE &&
			node.nodeValue.trim() === ''
		);
	}

	/**
	 * Validate Bing Webmaster Tools XML.
	 *
	 * @param {string} content Verification body.
	 * @return {string} Empty when valid, otherwise an error.
	 */
	function validateBing( content ) {
		if ( byteLength( content ) > MAX_FILE_BYTES ) {
			return 'The Bing verification file is larger than 65,536 bytes.';
		}

		if ( content === '' || /<!DOCTYPE/i.test( content ) ) {
			return 'The Bing verification file is not valid.';
		}

		const declaration = content.match( /^<\?xml\s+([^?]+)\?>/i );
		if ( declaration ) {
			const version = declaration[ 1 ].match(
				/version\s*=\s*["']([^"']+)["']/i
			);
			const encoding = declaration[ 1 ].match(
				/encoding\s*=\s*["']([^"']+)["']/i
			);

			if (
				! version ||
				version[ 1 ] !== '1.0' ||
				( encoding && encoding[ 1 ].toUpperCase() !== 'UTF-8' )
			) {
				return 'The Bing verification file must use XML 1.0 and UTF-8.';
			}
		}

		const documentNode = new window.DOMParser().parseFromString(
			content,
			'application/xml'
		);
		if (
			documentNode.querySelector( 'parsererror' ) ||
			documentNode.doctype
		) {
			return 'The Bing verification file is not valid.';
		}

		const root = documentNode.documentElement;
		if (
			! root ||
			root.localName !== 'users' ||
			root.namespaceURI ||
			root.attributes.length
		) {
			return 'The Bing verification file has an unexpected structure.';
		}

		for (
			let documentIndex = 0;
			documentIndex < documentNode.childNodes.length;
			documentIndex++
		) {
			const documentChild = documentNode.childNodes[ documentIndex ];
			if (
				documentChild !== root &&
				! isWhitespaceNode( documentChild )
			) {
				return 'The Bing verification file has an unexpected structure.';
			}
		}

		let user = null;
		for (
			let rootIndex = 0;
			rootIndex < root.childNodes.length;
			rootIndex++
		) {
			const rootChild = root.childNodes[ rootIndex ];
			if ( isWhitespaceNode( rootChild ) ) {
				continue;
			}

			if ( rootChild.nodeType !== window.Node.ELEMENT_NODE || user ) {
				return 'The Bing verification file has an unexpected structure.';
			}

			user = rootChild;
		}

		if (
			! user ||
			user.localName !== 'user' ||
			user.namespaceURI ||
			user.attributes.length
		) {
			return 'The Bing verification file has an unexpected structure.';
		}

		for (
			let userIndex = 0;
			userIndex < user.childNodes.length;
			userIndex++
		) {
			if (
				user.childNodes[ userIndex ].nodeType !== window.Node.TEXT_NODE
			) {
				return 'The Bing verification file has an unexpected structure.';
			}
		}

		if ( ! /^[A-Za-z0-9_-]{1,256}$/.test( user.textContent ) ) {
			return 'The Bing verification token is invalid.';
		}

		return '';
	}

	/**
	 * Read a local file without uploading it.
	 *
	 * @param {File} file Browser file.
	 * @return {Promise<string>} File contents.
	 */
	function readFile( file ) {
		return new Promise( function ( resolve, reject ) {
			const reader = new window.FileReader();
			reader.addEventListener( 'load', function () {
				resolve( String( reader.result || '' ) );
			} );
			reader.addEventListener( 'error', function () {
				reject( new Error( 'Could not read ' + file.name + '.' ) );
			} );
			reader.readAsText( file, 'UTF-8' );
		} );
	}

	/**
	 * Apply a validated provider file to its fields.
	 *
	 * @param {string}      provider  Provider identifier.
	 * @param {Object}      candidate Validated file data.
	 * @param {HTMLElement} container Settings container.
	 */
	function applyCandidate( provider, candidate, container ) {
		if ( provider === 'google' ) {
			container.querySelector(
				'#pwseo-google-verification-filename'
			).value = candidate.file.name;
			container.querySelector(
				'#pwseo-google-verification-content'
			).value = candidate.content;
		} else {
			container.querySelector(
				'#pwseo-bing-verification-content'
			).value = candidate.content;
		}
	}

	/**
	 * Process one complete browser selection.
	 *
	 * @param {File[]|FileList} files     Selected files.
	 * @param {HTMLElement}     container Settings container.
	 * @return {Promise<void>} Processing promise.
	 */
	async function processFiles( files, container ) {
		const status = container.querySelector(
			'#pwseo-file-verification-status'
		);
		const errors = [];
		const loaded = [];
		const candidates = {
			google: [],
			bing: [],
		};

		const selected = Array.prototype.slice.call( files );
		const contents = await Promise.all(
			selected.map( async function ( file ) {
				if ( file.size > MAX_FILE_BYTES ) {
					return {
						file,
						error: file.name + ' is larger than 65,536 bytes.',
					};
				}

				try {
					return { file, content: await readFile( file ) };
				} catch ( error ) {
					return { file, error: error.message };
				}
			} )
		);

		contents.forEach( function ( item ) {
			if ( item.error ) {
				errors.push( item.error );
				return;
			}

			const provider = identifyProvider( item.file.name );
			if ( ! provider ) {
				errors.push(
					'Could not identify ' +
						item.file.name +
						' as a Google Search Console or Bing Webmaster Tools verification file.'
				);
				return;
			}

			item.content = String( item.content );
			candidates[ provider ].push( item );
		} );

		[ 'google', 'bing' ].forEach( function ( provider ) {
			const providerCandidates = candidates[ provider ];
			const providerName =
				provider === 'google'
					? 'Google Search Console'
					: 'Bing Webmaster Tools';

			if ( providerCandidates.length > 1 ) {
				errors.push(
					'You selected more than one ' +
						providerName +
						' verification file.'
				);
				return;
			}

			if ( providerCandidates.length === 0 ) {
				return;
			}

			const candidate = providerCandidates[ 0 ];
			const error =
				provider === 'google'
					? validateGoogle( candidate.file.name, candidate.content )
					: validateBing( candidate.content );

			if ( error ) {
				errors.push( error );
				return;
			}

			applyCandidate( provider, candidate, container );
			loaded.push( providerName );
		} );

		const messages = [];
		if ( loaded.length ) {
			messages.push(
				'Loaded ' +
					loaded.join( ' and ' ) +
					' verification ' +
					( loaded.length === 1 ? 'file.' : 'files.' )
			);
		}
		if ( errors.length ) {
			messages.push( errors.join( ' ' ) );
		}

		status.textContent = messages.join( ' ' );
		status.classList.toggle(
			'pwseo-file-verification__status--error',
			errors.length > 0
		);
	}

	/**
	 * Initialize one settings container.
	 *
	 * @param {HTMLElement} container Settings container.
	 */
	function initContainer( container ) {
		const dropzone = container.querySelector(
			'[data-pwseo-file-dropzone]'
		);
		const chooseButton = container.querySelector(
			'.pwseo-file-verification__choose'
		);
		const input = container.querySelector(
			'#pwseo-file-verification-files'
		);
		if ( ! dropzone || ! chooseButton || ! input ) {
			return;
		}

		const form = container.closest( 'form' );

		chooseButton.addEventListener( 'click', function () {
			input.click();
		} );

		if ( form ) {
			form.addEventListener( 'submit', function () {
				syncEncodedContent( form );
			} );
		}

		input.addEventListener( 'change', function () {
			processFiles( input.files, container );
		} );

		[ 'dragenter', 'dragover' ].forEach( function ( eventName ) {
			dropzone.addEventListener( eventName, function ( event ) {
				event.preventDefault();
				dropzone.classList.add(
					'pwseo-file-verification__dropzone--dragging'
				);
			} );
		} );

		[ 'dragleave', 'drop' ].forEach( function ( eventName ) {
			dropzone.addEventListener( eventName, function ( event ) {
				event.preventDefault();
				dropzone.classList.remove(
					'pwseo-file-verification__dropzone--dragging'
				);
			} );
		} );

		dropzone.addEventListener( 'drop', function ( event ) {
			if ( event.dataTransfer && event.dataTransfer.files ) {
				processFiles( event.dataTransfer.files, container );
			}
		} );
	}

	/**
	 * Initialize all verification selectors.
	 */
	function init() {
		document
			.querySelectorAll( '.pwseo-file-verification' )
			.forEach( initContainer );
	}

	const api = {
		MAX_FILE_BYTES,
		byteLength,
		encodeUtf8Base64,
		syncEncodedContent,
		identifyProvider,
		validateGoogle,
		validateBing,
		processFiles,
		initContainer,
	};

	if ( typeof module !== 'undefined' && module.exports ) {
		module.exports = api;
	}

	if ( document.readyState === 'loading' ) {
		document.addEventListener( 'DOMContentLoaded', init );
	} else {
		init();
	}
} )();
