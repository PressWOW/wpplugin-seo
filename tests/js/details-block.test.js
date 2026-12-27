/**
 * Details FAQ block editor extension tests.
 *
 * @package
 */

const { TextEncoder, TextDecoder } = require( 'util' );
global.TextEncoder = global.TextEncoder || TextEncoder;
global.TextDecoder = global.TextDecoder || TextDecoder;

const { renderToStaticMarkup } = require( 'react-dom/server' );

describe( 'PressWOW SEO Details FAQ block extension', () => {
	let filters;

	beforeEach( () => {
		jest.resetModules();
		filters = {};

		jest.doMock(
			'@wordpress/hooks',
			() => ( {
				addFilter: jest.fn( ( hook, namespace, callback ) => {
					filters[ hook ] = filters[ hook ] || [];
					filters[ hook ].push( { namespace, callback } );
				} ),
			} ),
			{ virtual: true }
		);

		jest.doMock(
			'@wordpress/compose',
			() => ( {
				createHigherOrderComponent: ( fn ) => fn,
			} ),
			{ virtual: true }
		);

		jest.doMock(
			'@wordpress/block-editor',
			() => ( {
				InspectorControls: ( { children } ) => (
					<div data-testid="inspector-controls">{ children }</div>
				),
				BlockControls: ( { children } ) => (
					<div data-testid="block-controls">{ children }</div>
				),
			} ),
			{ virtual: true }
		);

		jest.doMock(
			'@wordpress/components',
			() => ( {
				PanelBody: ( { title, children } ) => (
					<section data-panel={ title }>{ children }</section>
				),
				ToggleControl: ( { label, checked } ) => (
					<div data-control="toggle">
						<input type="checkbox" defaultChecked={ checked } />
						<span>{ label }</span>
					</div>
				),
				ToolbarGroup: ( { children } ) => <div>{ children }</div>,
				ToolbarDropdownMenu: ( { label, text } ) => (
					<button type="button" aria-label={ label }>
						{ text }
					</button>
				),
			} ),
			{ virtual: true }
		);

		jest.doMock(
			'@wordpress/i18n',
			() => ( {
				__: ( value ) => value,
			} ),
			{ virtual: true }
		);

		require( '../../src/js/details-block/index.js' );
	} );

	it( 'registers FAQ attributes without replacing core/details edit or save', () => {
		const hookEntries = filters[ 'blocks.registerBlockType' ] || [];
		expect( hookEntries ).toHaveLength( 1 );

		const originalEdit = jest.fn();
		const originalSave = jest.fn();
		const merged = hookEntries[ 0 ].callback(
			{
				attributes: {
					showContent: { type: 'boolean', default: false },
					summary: { type: 'string' },
				},
				edit: originalEdit,
				save: originalSave,
			},
			'core/details'
		);

		expect( merged.edit ).toBe( originalEdit );
		expect( merged.save ).toBe( originalSave );
		expect( merged.attributes.pwseoIsFaqQuestion ).toEqual( {
			type: 'boolean',
			default: false,
		} );
		expect( merged.attributes.pwseoSummaryDecorator ).toEqual( {
			type: 'string',
			default: 'none',
		} );
	} );

	it( 'wraps core/details BlockEdit cleanly for legacy and modern attribute sets', () => {
		const blockEditFilters = filters[ 'editor.BlockEdit' ] || [];
		expect( blockEditFilters ).toHaveLength( 1 );

		const CoreDetailsEdit = ( { attributes } ) => (
			<details
				className={ attributes.className || 'wp-block-details' }
				data-core-edit="preserved"
			>
				<summary>{ attributes.summary || '' }</summary>
			</details>
		);

		const EnhancedEdit = blockEditFilters[ 0 ].callback( CoreDetailsEdit );

		const html = renderToStaticMarkup(
			<EnhancedEdit
				name="core/details"
				attributes={ {
					pwseoIsFaqQuestion: true,
					pwseoSummaryDecorator: 'h2',
					className: 'pwseo-summary-decorator--h2',
					summary: 'Legacy FAQ Question',
				} }
				setAttributes={ jest.fn() }
			/>
		);

		expect( html ).toContain( 'data-core-edit="preserved"' );
		expect( html ).toContain( 'pwseo-summary-decorator--h2' );
		expect( html ).toContain( 'Use as FAQ question' );
		expect( html ).toContain( 'Summary heading level' );
		expect( html ).toContain( 'H2' );
	} );

	it( 'adds summary decorator class only on editor wrapper via BlockListBlock', () => {
		const listFilters = filters[ 'editor.BlockListBlock' ] || [];
		expect( listFilters ).toHaveLength( 1 );

		const CoreBlockListBlock = ( { className } ) => (
			<div data-wrapper-class={ className } />
		);

		const EnhancedListBlock =
			listFilters[ 0 ].callback( CoreBlockListBlock );

		const html = renderToStaticMarkup(
			<EnhancedListBlock
				name="core/details"
				className="wp-block"
				attributes={ { pwseoSummaryDecorator: 'h3' } }
			/>
		);

		expect( html ).toContain(
			'data-wrapper-class="wp-block pwseo-summary-decorator--h3"'
		);
	} );
} );
