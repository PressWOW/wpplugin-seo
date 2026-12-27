/**
 * Breadcrumb block — editor registration.
 *
 * Registers the presswow-seo/breadcrumb block for the block editor.
 * Preview is server-rendered via ServerSideRender.
 * Inspector controls expose the block-level overrides plus per-block color
 * controls. Typography, spacing, and dimensions use native Gutenberg supports
 * on the block wrapper.
 *
 * The separatorOverride attribute stores either a known token
 * ('inherit', 'title', 'slash', 'chevron', 'arrow', 'pipe', 'dot') or
 * a literal custom string when the user picks "Custom…" and types a value.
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

const KNOWN_TOKENS = [
	'inherit',
	'title',
	'slash',
	'chevron',
	'arrow',
	'pipe',
	'dot',
];

const SEPARATOR_OPTIONS = [
	{ label: __( 'Inherit from settings', 'presswow-seo' ), value: 'inherit' },
	{ label: __( 'Title separator', 'presswow-seo' ), value: 'title' },
	{ label: __( '/ Slash', 'presswow-seo' ), value: 'slash' },
	{ label: __( '› Chevron', 'presswow-seo' ), value: 'chevron' },
	{ label: __( '→ Arrow', 'presswow-seo' ), value: 'arrow' },
	{ label: __( '| Pipe', 'presswow-seo' ), value: 'pipe' },
	{ label: __( '· Dot', 'presswow-seo' ), value: 'dot' },
	{ label: __( 'Custom…', 'presswow-seo' ), value: 'custom' },
];

const INCLUDE_CURRENT_OPTIONS = [
	{ label: __( 'Inherit from settings', 'presswow-seo' ), value: 'inherit' },
	{ label: __( 'Show current page', 'presswow-seo' ), value: 'show' },
	{ label: __( 'Hide current page', 'presswow-seo' ), value: 'hide' },
];

function setPreviewStyleVariable( style, suffix, value ) {
	if ( value ) {
		style[ `--pwseo-breadcrumb-${ suffix }` ] = value;
	}
}

function getPreviewStyle( attributes ) {
	const style = {};

	setPreviewStyleVariable( style, 'link-color', attributes?.linkColor );
	setPreviewStyleVariable(
		style,
		'separator-color',
		attributes?.separatorColor
	);
	setPreviewStyleVariable( style, 'current-color', attributes?.currentColor );

	return style;
}

function FallbackPreview() {
	return (
		<nav
			className="pwseo-breadcrumb"
			aria-label={ __( 'Breadcrumb', 'presswow-seo' ) }
		>
			<ol className="pwseo-breadcrumb__list">
				<li className="pwseo-breadcrumb__item">
					<span className="pwseo-breadcrumb__link">
						{ __( 'Home', 'presswow-seo' ) }
					</span>
					<span
						className="pwseo-breadcrumb__separator"
						aria-hidden="true"
					>
						›
					</span>
				</li>
				<li className="pwseo-breadcrumb__item">
					<span className="pwseo-breadcrumb__link">
						{ __( 'Section', 'presswow-seo' ) }
					</span>
					<span
						className="pwseo-breadcrumb__separator"
						aria-hidden="true"
					>
						›
					</span>
				</li>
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

function EmptyFallbackPreview( { setFallbackPreviewActive } ) {
	useEffect( () => {
		setFallbackPreviewActive( true );

		return () => {
			setFallbackPreviewActive( false );
		};
	}, [ setFallbackPreviewActive ] );

	return <FallbackPreview />;
}

/**
 * Edit component — renders Inspector controls and an SSR preview.
 *
 * @param {Object}                          props
 * @param {Object}                          props.attributes    Block attributes.
 * @param {(...args: unknown[]) => unknown} props.setAttributes Attribute setter.
 * @param {Object}                          props.context       Block context (postId, postType, queryId).
 */
function Edit( { attributes, setAttributes, context } ) {
	const {
		separatorOverride,
		maxVisibleLevels,
		includeCurrent,
		linkColor,
		separatorColor,
		currentColor,
	} = attributes;
	const [ isEmptyFallbackPreviewActive, setEmptyFallbackPreviewActive ] =
		useState( false );

	const isCustomSeparator = ! KNOWN_TOKENS.includes( separatorOverride );
	const separatorSelectValue = isCustomSeparator
		? 'custom'
		: separatorOverride;

	const contextPostId = context?.postId;
	const editorState = useSelect(
		( select ) => ( {
			postId: select( 'core/editor' )?.getCurrentPostId(),
			postType: select( 'core/editor' )?.getCurrentPostType(),
		} ),
		[]
	);

	const isTemplateEditorEntity = [
		'wp_template',
		'wp_template_part',
		'wp_navigation',
	].includes( editorState?.postType );
	const resolvedPostId =
		contextPostId ??
		( ! isTemplateEditorEntity ? editorState?.postId : null );
	const hasContext = !! resolvedPostId;
	const isFallbackPreviewActive =
		! hasContext || isEmptyFallbackPreviewActive;
	const previewStyle = getPreviewStyle( attributes );
	const blockProps = useBlockProps( { style: previewStyle } );
	const emptyResponsePlaceholder = useCallback(
		() => (
			<EmptyFallbackPreview
				setFallbackPreviewActive={ setEmptyFallbackPreviewActive }
			/>
		),
		[]
	);

	return (
		<>
			<InspectorControls>
				<PanelBody
					title={ __( 'Breadcrumb overrides', 'presswow-seo' ) }
					initialOpen={ true }
				>
					<div style={ { display: 'grid', gap: 16 } }>
						{ isFallbackPreviewActive && (
							<Notice status="info" isDismissible={ false }>
								{ __(
									'This editor currently shows a sample breadcrumb preview because no live breadcrumb can be resolved here.',
									'presswow-seo'
								) }
							</Notice>
						) }
						<SelectControl
							label={ __( 'Separator', 'presswow-seo' ) }
							value={ separatorSelectValue }
							options={ SEPARATOR_OPTIONS }
							onChange={ ( val ) => {
								setAttributes( {
									separatorOverride:
										'custom' === val ? '' : val,
								} );
							} }
						/>
						{ isCustomSeparator && (
							<TextControl
								label={ __(
									'Custom separator character',
									'presswow-seo'
								) }
								value={ separatorOverride }
								onChange={ ( val ) =>
									setAttributes( { separatorOverride: val } )
								}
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
								setAttributes( {
									maxVisibleLevels: val ?? 0,
								} )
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
							onChange={ ( val ) =>
								setAttributes( { includeCurrent: val } )
							}
						/>
					</div>
				</PanelBody>
			</InspectorControls>
			<InspectorControls group="styles">
				<PanelColorSettings
					title={ __( 'Colors', 'presswow-seo' ) }
					initialOpen={ false }
					colorSettings={ [
						{
							value: linkColor || undefined,
							onChange: ( value ) =>
								setAttributes( { linkColor: value ?? '' } ),
							label: __( 'Link color', 'presswow-seo' ),
						},
						{
							value: separatorColor || undefined,
							onChange: ( value ) =>
								setAttributes( {
									separatorColor: value ?? '',
								} ),
							label: __( 'Separator color', 'presswow-seo' ),
						},
						{
							value: currentColor || undefined,
							onChange: ( value ) =>
								setAttributes( { currentColor: value ?? '' } ),
							label: __( 'Current item color', 'presswow-seo' ),
						},
					] }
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
						LoadingResponsePlaceholder={ () => (
							<span style={ { opacity: 0.5 } }>
								<Spinner />
							</span>
						) }
						EmptyResponsePlaceholder={ emptyResponsePlaceholder }
					/>
				) : (
					<FallbackPreview />
				) }
			</div>
		</>
	);
}

registerBlockType( metadata.name, {
	...metadata,
	edit: Edit,
	save: () => null,
} );
