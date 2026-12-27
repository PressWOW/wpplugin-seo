/**
 * Details FAQ block — editor extension.
 *
 * Extends core/details with two attributes:
 *  - pwseoIsFaqQuestion: marks the block as a FAQ schema item.
 *  - pwseoSummaryDecorator: wraps the summary visually as h2/h3/h4 in the editor.
 *
 * Strategy: keep WordPress core's native core/details edit implementation intact
 * via an editor.BlockEdit higher-order component so core's ToolsPanel settings,
 * Name attribute, and summary editing continue working seamlessly.
 */

import { addFilter } from '@wordpress/hooks';
import { InspectorControls, BlockControls } from '@wordpress/block-editor';
import {
	ToggleControl,
	PanelBody,
	ToolbarGroup,
	ToolbarDropdownMenu,
} from '@wordpress/components';
import { createHigherOrderComponent } from '@wordpress/compose';
import { __ } from '@wordpress/i18n';

const BLOCK_NAME = 'core/details';

const DECORATOR_OPTIONS = [
	{ label: __( 'None', 'presswow-seo' ), value: 'none', icon: 'minus' },
	{ label: __( 'H2', 'presswow-seo' ), value: 'h2', icon: 'heading' },
	{ label: __( 'H3', 'presswow-seo' ), value: 'h3', icon: 'heading' },
	{ label: __( 'H4', 'presswow-seo' ), value: 'h4', icon: 'heading' },
];

// Map decorator value -> CSS class applied to the block wrapper in the editor.
const DECORATOR_CLASS_MAP = {
	h2: 'pwseo-summary-decorator--h2',
	h3: 'pwseo-summary-decorator--h3',
	h4: 'pwseo-summary-decorator--h4',
};

/**
 * Step 1 — Register custom FAQ attributes on core/details without overriding
 * WordPress core's edit or save implementations.
 */
addFilter(
	'blocks.registerBlockType',
	'presswow-seo/details-faq-attributes',
	( settings, name ) => {
		if ( name !== BLOCK_NAME ) {
			return settings;
		}

		return {
			...settings,
			attributes: {
				...settings.attributes,
				pwseoIsFaqQuestion: {
					type: 'boolean',
					default: false,
				},
				pwseoSummaryDecorator: {
					type: 'string',
					default: 'none',
				},
			},
		};
	}
);

/**
 * Step 2 — Augment core/details via editor.BlockEdit HOC while preserving
 * core's native DetailsEdit component and inspector controls.
 */
const withDetailsFaqControls = createHigherOrderComponent( ( BlockEdit ) => {
	return ( props ) => {
		if ( props.name !== BLOCK_NAME ) {
			return <BlockEdit { ...props } />;
		}

		const { attributes, setAttributes } = props;
		const { pwseoIsFaqQuestion, pwseoSummaryDecorator } = attributes;
		const activeDecorator = pwseoSummaryDecorator || 'none';

		return (
			<>
				<BlockEdit { ...props } />

				<InspectorControls>
					<PanelBody
						title={ __( 'FAQ Schema', 'presswow-seo' ) }
						initialOpen={ true }
					>
						<ToggleControl
							label={ __(
								'Use as FAQ question',
								'presswow-seo'
							) }
							help={ __(
								'Adds this Details block to the page FAQ schema.',
								'presswow-seo'
							) }
							checked={ !! pwseoIsFaqQuestion }
							onChange={ ( value ) =>
								setAttributes( { pwseoIsFaqQuestion: value } )
							}
						/>
					</PanelBody>
				</InspectorControls>

				<BlockControls>
					<ToolbarGroup>
						<ToolbarDropdownMenu
							icon="heading"
							label={ __(
								'Summary heading level',
								'presswow-seo'
							) }
							text={
								activeDecorator === 'none'
									? ''
									: activeDecorator.toUpperCase()
							}
							controls={ DECORATOR_OPTIONS.map( ( option ) => ( {
								title: option.label,
								isActive: activeDecorator === option.value,
								onClick: () =>
									setAttributes( {
										pwseoSummaryDecorator: option.value,
									} ),
							} ) ) }
						/>
					</ToolbarGroup>
				</BlockControls>
			</>
		);
	};
}, 'withDetailsFaqControls' );

addFilter(
	'editor.BlockEdit',
	'presswow-seo/details-faq-controls',
	withDetailsFaqControls
);

/**
 * Step 3 — Apply the decorator class to the editor wrapper element only.
 *
 * Using editor.BlockListBlock keeps the class out of `attributes.className`
 * so legacy saved blocks and clean core/details markup remain unaffected.
 */
const withDecoratorClass = createHigherOrderComponent( ( BlockListBlock ) => {
	return ( props ) => {
		if ( props.name !== BLOCK_NAME ) {
			return <BlockListBlock { ...props } />;
		}

		const decoratorClass =
			DECORATOR_CLASS_MAP[ props.attributes?.pwseoSummaryDecorator ] ??
			'';

		if ( ! decoratorClass ) {
			return <BlockListBlock { ...props } />;
		}

		return (
			<BlockListBlock
				{ ...props }
				className={ [ props.className, decoratorClass ]
					.filter( Boolean )
					.join( ' ' ) }
			/>
		);
	};
}, 'withDecoratorClass' );

addFilter(
	'editor.BlockListBlock',
	'presswow-seo/details-faq-decorator-class',
	withDecoratorClass
);
