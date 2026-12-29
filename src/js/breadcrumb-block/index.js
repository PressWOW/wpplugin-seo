/**
 * Breadcrumb block — editor registration.
 *
 * @package
 */

import { registerBlockType } from '@wordpress/blocks';
import {
	useBlockProps,
	InspectorControls,
	PanelColorSettings,
} from '@wordpress/block-editor';
import ServerSideRender from '@wordpress/server-side-render';
import {
	Notice,
	PanelBody,
	RangeControl,
	SelectControl,
	Spinner,
	TextControl,
} from '@wordpress/components';
import { __ } from '@wordpress/i18n';
import { useSelect } from '@wordpress/data';
import { useCallback, useEffect, useState } from '@wordpress/element';

import metadata from '../../../blocks/breadcrumb/block.json';

const toOptions = ( list ) =>
	list.map( ( [ value, label ] ) => ( { value, label } ) );

const SEPARATOR_OPTIONS = toOptions( [
	[ 'inherit', __( 'Inherit from settings', 'presswow-seo' ) ],
	[ 'title', __( 'Title separator', 'presswow-seo' ) ],
	[ 'slash', __( '/ Slash', 'presswow-seo' ) ],
	[ 'chevron', __( '› Chevron', 'presswow-seo' ) ],
	[ 'arrow', __( '→ Arrow', 'presswow-seo' ) ],
	[ 'pipe', __( '| Pipe', 'presswow-seo' ) ],
	[ 'dot', __( '· Dot', 'presswow-seo' ) ],
	[ 'custom', __( 'Custom…', 'presswow-seo' ) ],
] );

const KNOWN_TOKENS = SEPARATOR_OPTIONS.filter(
	( o ) => o.value !== 'custom'
).map( ( o ) => o.value );

const INCLUDE_CURRENT_OPTIONS = toOptions( [
	[ 'inherit', __( 'Inherit from settings', 'presswow-seo' ) ],
	[ 'show', __( 'Show current page', 'presswow-seo' ) ],
	[ 'hide', __( 'Hide current page', 'presswow-seo' ) ],
] );

const TEMPLATE_ENTITIES = [
	'wp_template',
	'wp_template_part',
	'wp_navigation',
];

const COLOR_MAP = [
	[ 'linkColor', 'link-color', __( 'Link color', 'presswow-seo' ) ],
	[
		'separatorColor',
		'separator-color',
		__( 'Separator color', 'presswow-seo' ),
	],
	[
		'currentColor',
		'current-color',
		__( 'Current item color', 'presswow-seo' ),
	],
];

const BreadcrumbIcon = () => (
	<svg
		xmlns="http://www.w3.org/2000/svg"
		viewBox="0 0 24 24"
		width="24"
		height="24"
		style={ { fill: 'none', stroke: 'currentColor' } }
		strokeWidth="2"
		strokeLinecap="round"
		strokeLinejoin="round"
		aria-hidden="true"
		focusable="false"
	>
		<path d="M3 12h4m3-3 3 3-3 3m6-3h5" />
	</svg>
);

const LoadingPlaceholder = () => (
	<span style={ { opacity: 0.5 } }>
		<Spinner />
	</span>
);

function FallbackPreview() {
	const items = [
		__( 'Home', 'presswow-seo' ),
		__( 'Section', 'presswow-seo' ),
	];
	return (
		<nav
			className="pwseo-breadcrumb"
			aria-label={ __( 'Breadcrumb', 'presswow-seo' ) }
		>
			<ol className="pwseo-breadcrumb__list">
				{ items.map( ( label ) => (
					<li key={ label } className="pwseo-breadcrumb__item">
						<span className="pwseo-breadcrumb__link">
							{ label }
						</span>
						<span
							className="pwseo-breadcrumb__separator"
							aria-hidden="true"
						>
							›
						</span>
					</li>
				) ) }
				<li
					className="pwseo-breadcrumb__item pwseo-breadcrumb__item--current"
					aria-current="page"
				>
					<span className="pwseo-breadcrumb__label">
						{ __( 'Current Page', 'presswow-seo' ) }
					</span>
				</li>
			</ol>
		</nav>
	);
}

function EmptyFallbackPreview( { setActive } ) {
	useEffect( () => {
		setActive( true );
		return () => setActive( false );
	}, [ setActive ] );
	return <FallbackPreview />;
}

function Edit( { attributes, setAttributes, context } ) {
	const { separatorOverride, maxVisibleLevels, includeCurrent } = attributes;
	const [ isEmptyFallback, setEmptyFallback ] = useState( false );
	const isCustom = ! KNOWN_TOKENS.includes( separatorOverride );
	const setAttr = ( key ) => ( val ) => setAttributes( { [ key ]: val } );

	const editorState = useSelect(
		( select ) => ( {
			postId: select( 'core/editor' )?.getCurrentPostId(),
			postType: select( 'core/editor' )?.getCurrentPostType(),
		} ),
		[]
	);
	const resolvedPostId =
		context?.postId ??
		( ! TEMPLATE_ENTITIES.includes( editorState?.postType )
			? editorState?.postId
			: null );
	const hasContext = Boolean( resolvedPostId );

	const style = Object.fromEntries(
		COLOR_MAP.filter( ( [ attr ] ) => attributes?.[ attr ] ).map(
			( [ attr, cssVar ] ) => [
				`--pwseo-breadcrumb-${ cssVar }`,
				attributes[ attr ],
			]
		)
	);
	const blockProps = useBlockProps( { style } );
	const emptyPlaceholder = useCallback(
		() => <EmptyFallbackPreview setActive={ setEmptyFallback } />,
		[]
	);

	return (
		<>
			<InspectorControls>
				<PanelBody
					title={ __( 'Breadcrumb overrides', 'presswow-seo' ) }
					initialOpen
				>
					<div style={ { display: 'grid', gap: 16 } }>
						{ ( ! hasContext || isEmptyFallback ) && (
							<Notice status="info" isDismissible={ false }>
								{ __(
									'This editor currently shows a sample breadcrumb preview because no live breadcrumb can be resolved here.',
									'presswow-seo'
								) }
							</Notice>
						) }
						<SelectControl
							label={ __( 'Separator', 'presswow-seo' ) }
							value={ isCustom ? 'custom' : separatorOverride }
							options={ SEPARATOR_OPTIONS }
							onChange={ ( val ) =>
								setAttributes( {
									separatorOverride:
										'custom' === val ? '' : val,
								} )
							}
						/>
						{ isCustom && (
							<TextControl
								label={ __(
									'Custom separator character',
									'presswow-seo'
								) }
								value={ separatorOverride }
								onChange={ setAttr( 'separatorOverride' ) }
								maxLength={ 10 }
							/>
						) }
						<RangeControl
							label={ __( 'Max visible levels', 'presswow-seo' ) }
							help={ __(
								'0 inherits the global setting. Set a positive number to truncate with an ellipsis.',
								'presswow-seo'
							) }
							value={ maxVisibleLevels }
							onChange={ ( val ) =>
								setAttributes( { maxVisibleLevels: val ?? 0 } )
							}
							min={ 0 }
							max={ 10 }
							step={ 1 }
							allowReset
							resetFallbackValue={ 0 }
						/>
						<SelectControl
							label={ __( 'Current page item', 'presswow-seo' ) }
							value={ includeCurrent }
							options={ INCLUDE_CURRENT_OPTIONS }
							onChange={ setAttr( 'includeCurrent' ) }
						/>
					</div>
				</PanelBody>
			</InspectorControls>
			<InspectorControls group="styles">
				<PanelColorSettings
					title={ __( 'Colors', 'presswow-seo' ) }
					initialOpen={ false }
					colorSettings={ COLOR_MAP.map( ( [ attr, , label ] ) => ( {
						value: attributes[ attr ] || undefined,
						onChange: ( v ) =>
							setAttributes( { [ attr ]: v ?? '' } ),
						label,
					} ) ) }
				/>
			</InspectorControls>
			<div { ...blockProps }>
				{ hasContext ? (
					<ServerSideRender
						block={ metadata.name }
						attributes={ attributes }
						context={ {
							postId: resolvedPostId,
							postType: context?.postType,
						} }
						LoadingResponsePlaceholder={ LoadingPlaceholder }
						EmptyResponsePlaceholder={ emptyPlaceholder }
					/>
				) : (
					<FallbackPreview />
				) }
			</div>
		</>
	);
}

registerBlockType( metadata.name, {
	icon: BreadcrumbIcon,
	edit: Edit,
	save: () => null,
} );
