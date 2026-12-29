/**
 * Details FAQ block — non-destructive core/details editor extension.
 *
 * @package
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
const LEVELS = [ 'h2', 'h3', 'h4' ];
const DECORATOR_OPTIONS = [
	{ label: __( 'None', 'presswow-seo' ), value: 'none' },
	...LEVELS.map( ( level ) => ( {
		label: level.toUpperCase(),
		value: level,
	} ) ),
];

const HeadingIcon = (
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
		<path d="M6 12h12M6 20V4m12 16V4" />
	</svg>
);

const registerFaqAttributes = ( settings, name ) =>
	name !== BLOCK_NAME
		? settings
		: {
				...settings,
				attributes: {
					...settings.attributes,
					pwseoIsFaqQuestion: { type: 'boolean', default: false },
					pwseoSummaryDecorator: { type: 'string', default: 'none' },
				},
			};

const withDetailsFaqControls = createHigherOrderComponent(
	( BlockEdit ) => ( props ) => {
		if ( props.name !== BLOCK_NAME ) {
			return <BlockEdit { ...props } />;
		}
		const { attributes, setAttributes } = props;
		const active = attributes.pwseoSummaryDecorator || 'none';
		const controls = DECORATOR_OPTIONS.map( ( { label, value } ) => ( {
			title: label,
			isActive: active === value,
			onClick: () => setAttributes( { pwseoSummaryDecorator: value } ),
		} ) );

		return (
			<>
				<BlockEdit { ...props } />
				<InspectorControls>
					<PanelBody
						title={ __( 'FAQ Schema', 'presswow-seo' ) }
						initialOpen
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
							checked={ Boolean( attributes.pwseoIsFaqQuestion ) }
							onChange={ ( val ) =>
								setAttributes( { pwseoIsFaqQuestion: val } )
							}
						/>
					</PanelBody>
				</InspectorControls>
				<BlockControls>
					<ToolbarGroup>
						<ToolbarDropdownMenu
							icon={ HeadingIcon }
							label={ __(
								'Summary heading level',
								'presswow-seo'
							) }
							text={
								active === 'none' ? '' : active.toUpperCase()
							}
							controls={ controls }
						/>
					</ToolbarGroup>
				</BlockControls>
			</>
		);
	},
	'withDetailsFaqControls'
);

const withDecoratorClass = createHigherOrderComponent(
	( BlockListBlock ) => ( props ) => {
		const dec = props.attributes?.pwseoSummaryDecorator;
		if ( props.name !== BLOCK_NAME || ! LEVELS.includes( dec ) ) {
			return <BlockListBlock { ...props } />;
		}
		const cls = `pwseo-summary-decorator--${ dec }`;
		return (
			<BlockListBlock
				{ ...props }
				className={
					props.className ? `${ props.className } ${ cls }` : cls
				}
			/>
		);
	},
	'withDecoratorClass'
);

addFilter(
	'blocks.registerBlockType',
	'presswow-seo/details-faq-attributes',
	registerFaqAttributes
);
addFilter(
	'editor.BlockEdit',
	'presswow-seo/details-faq-controls',
	withDetailsFaqControls
);
addFilter(
	'editor.BlockListBlock',
	'presswow-seo/details-faq-decorator-class',
	withDecoratorClass
);
