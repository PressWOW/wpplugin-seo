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
	let toggleProps;
	let menuProps;

	beforeEach( () => {
		jest.resetModules();
		filters = {};
		toggleProps = null;
		menuProps = null;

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
			() => ( { createHigherOrderComponent: ( fn ) => fn } ),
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
				PanelBody: ( { children } ) => (
					<section data-panel="faq">{ children }</section>
				),
				ToggleControl: ( props ) => {
					toggleProps = props;
					return (
						<input
							type="checkbox"
							data-control="faq-toggle"
							defaultChecked={ props.checked }
						/>
					);
				},
				ToolbarGroup: ( { children } ) => <div>{ children }</div>,
				ToolbarDropdownMenu: ( props ) => {
					menuProps = props;
					return (
						<button
							type="button"
							data-control="decorator-menu"
							data-options={ props.controls.length }
						>
							{ props.text }
						</button>
					);
				},
			} ),
			{ virtual: true }
		);

		jest.doMock( '@wordpress/i18n', () => ( { __: ( value ) => value } ), {
			virtual: true,
		} );

		require( '../../src/js/details-block/index.js' );
	} );

	it( 'registers FAQ attributes on core/details only without replacing edit or save', () => {
		const [ hook ] = filters[ 'blocks.registerBlockType' ] || [];
		const originalEdit = jest.fn();
		const originalSave = jest.fn();
		const paragraphSettings = {
			attributes: { content: { type: 'string' } },
		};

		expect( hook.callback( paragraphSettings, 'core/paragraph' ) ).toBe(
			paragraphSettings
		);

		const merged = hook.callback(
			{
				attributes: { summary: { type: 'string' } },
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

	it( 'wraps core/details BlockEdit with controls and passes through other blocks', () => {
		const [ hook ] = filters[ 'editor.BlockEdit' ] || [];
		const CoreEdit = ( { name } ) => <div data-core-edit={ name } />;
		const EnhancedEdit = hook.callback( CoreEdit );

		const setAttributes = jest.fn();
		const detailsHtml = renderToStaticMarkup(
			<EnhancedEdit
				name="core/details"
				attributes={ {
					pwseoIsFaqQuestion: false,
					pwseoSummaryDecorator: 'h2',
				} }
				setAttributes={ setAttributes }
			/>
		);
		expect( detailsHtml ).toContain( 'data-core-edit="core/details"' );
		expect( detailsHtml ).toContain( 'data-testid="inspector-controls"' );
		expect( detailsHtml ).toContain( 'data-control="faq-toggle"' );
		expect( detailsHtml ).toContain( 'data-control="decorator-menu"' );
		expect( detailsHtml ).toContain( 'data-options="4"' );
		expect( detailsHtml ).toContain( '>H2</button>' );

		toggleProps.onChange( true );
		menuProps.controls.find( ( c ) => c.title === 'H3' ).onClick();
		expect( setAttributes ).toHaveBeenCalledWith( {
			pwseoIsFaqQuestion: true,
		} );
		expect( setAttributes ).toHaveBeenCalledWith( {
			pwseoSummaryDecorator: 'h3',
		} );

		const paragraphHtml = renderToStaticMarkup(
			<EnhancedEdit
				name="core/paragraph"
				attributes={ {} }
				setAttributes={ jest.fn() }
			/>
		);
		expect( paragraphHtml ).toBe(
			'<div data-core-edit="core/paragraph"></div>'
		);
	} );

	it( 'adds decorator class on BlockListBlock only for active core/details decorators', () => {
		const [ hook ] = filters[ 'editor.BlockListBlock' ] || [];
		const CoreList = ( { className } ) => (
			<div data-wrapper-class={ className } />
		);
		const EnhancedList = hook.callback( CoreList );

		expect(
			renderToStaticMarkup(
				<EnhancedList
					name="core/details"
					className="wp-block"
					attributes={ { pwseoSummaryDecorator: 'h3' } }
				/>
			)
		).toContain(
			'data-wrapper-class="wp-block pwseo-summary-decorator--h3"'
		);

		expect(
			renderToStaticMarkup(
				<EnhancedList
					name="core/details"
					className="wp-block"
					attributes={ { pwseoSummaryDecorator: 'none' } }
				/>
			)
		).toContain( 'data-wrapper-class="wp-block"' );

		expect(
			renderToStaticMarkup(
				<EnhancedList
					name="core/paragraph"
					className="wp-block"
					attributes={ { pwseoSummaryDecorator: 'h3' } }
				/>
			)
		).toContain( 'data-wrapper-class="wp-block"' );
	} );
} );
