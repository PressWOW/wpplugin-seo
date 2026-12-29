/**
 * SEO Sidebar plugin for the Gutenberg editor.
 *
 * @package
 */

import { registerPlugin } from '@wordpress/plugins';
import { PluginSidebar } from '@wordpress/editor';
import { useEntityProp } from '@wordpress/core-data';
import { select as dataSelect, useSelect } from '@wordpress/data';
import { useMemo } from '@wordpress/element';
import {
	PanelBody,
	TextControl,
	TextareaControl,
	CheckboxControl,
	SelectControl,
	Button,
} from '@wordpress/components';
import { __ } from '@wordpress/i18n';

const VStack = ( { spacing, children } ) => (
	<div style={ { display: 'grid', gap: spacing * 4 } }>{ children }</div>
);

const SeoIcon = () => (
	<svg
		xmlns="http://www.w3.org/2000/svg"
		viewBox="0 0 24 24"
		width="24"
		height="24"
		aria-hidden="true"
		focusable="false"
	>
		<path
			fill="currentColor"
			d="M12 2a7 7 0 0 1 5.6 11.2l3.1 3.1-1.4 1.4-3.1-3.1A7 7 0 1 1 12 2zm0 2a5 5 0 1 0 0 10 5 5 0 0 0 0-10z"
		/>
	</svg>
);

const COUNTER_COLORS = {
	good: 'var(--wpds-color-foreground-content-success, #007017)',
	warn: 'var(--wpds-color-foreground-content-caution, #996800)',
	bad: 'var(--wpds-color-foreground-content-error, #d63638)',
};

const getCounterColor = ( count, min, max, isEmpty = count === 0 ) => {
	if ( ! isEmpty && count >= min && count <= max ) {
		return COUNTER_COLORS.good;
	}
	return ! isEmpty && count < min ? COUNTER_COLORS.warn : COUNTER_COLORS.bad;
};

const toSelectOptions = ( entries, placeholder ) => [
	...( placeholder ? [ { label: placeholder, value: '' } ] : [] ),
	...entries.map( ( [ value, label ] ) => ( { label, value } ) ),
];

const EmptyLinkNotice = ( { text, url, linkText, style } ) => (
	<p style={ style }>
		{ text }
		{ url && (
			<>
				{ ' ' }
				<a href={ url }>{ linkText }</a>
			</>
		) }
	</p>
);

const CheckboxGroup = ( { options, selected, onToggle } ) => (
	<VStack spacing={ 2 }>
		{ options.map( ( { value, label } ) => (
			<CheckboxControl
				key={ value }
				label={ label }
				checked={ selected.includes( value ) }
				onChange={ ( checked ) => onToggle( value, checked ) }
			/>
		) ) }
	</VStack>
);

const PwaiFieldButton = window.pwai?.FieldButton || null;
const aiTemplatePaths = window.pwseoSeoMeta?.aiTemplatePaths || null;
const audienceOptions = ( window.pwseoSeoMeta?.audiences || [] ).map(
	( { id, name } ) => ( { value: id, label: name } )
);
const audiencesSettingsUrl = window.pwseoSeoMeta?.audiencesSettingsUrl || '';
const HELP_ROW_STYLE = {
	display: 'inline-flex',
	alignItems: 'center',
	gap: 8,
	flexWrap: 'wrap',
	marginTop: 4,
	fontSize: 12,
};

const CounterField = ( {
	Control = TextareaControl,
	label,
	value,
	onChange,
	placeholder,
	rows,
	postId,
	templatePath,
	count,
	min,
	max,
	isEmpty,
	counterLabel,
} ) => (
	<div>
		<Control
			label={ label }
			value={ value }
			onChange={ onChange }
			placeholder={ placeholder }
			rows={ rows }
		/>
		<div style={ HELP_ROW_STYLE }>
			{ PwaiFieldButton && templatePath && (
				<PwaiFieldButton
					postId={ postId }
					templatePath={ templatePath }
					onGenerated={ onChange }
				/>
			) }
			<span
				style={ { color: getCounterColor( count, min, max, isEmpty ) } }
			>
				{ counterLabel }
			</span>
		</div>
	</div>
);

const INPUT_TYPES = [ 'datetime-local', 'date', 'number', 'url' ];

const SchemaField = ( { fieldDef, value, onChange, wpDefaults } ) => {
	const { label, type, options, required, help, wpDefault } = fieldDef;
	const fieldLabel = required ? `${ label } *` : label;
	const defaults = wpDefaults || window.pwseoSchema?.wpDefaults || {};
	const placeholder = wpDefault ? defaults[ wpDefault ] || '' : '';
	const defPrefix = help
		? `${ help } — ${ __( 'defaults to', 'presswow-seo' ) }`
		: __( 'Defaults to', 'presswow-seo' );
	const helpText = placeholder ? `${ defPrefix } ${ placeholder }` : help;

	if ( 'select' === type ) {
		return (
			<SelectControl
				label={ fieldLabel }
				value={ value || '' }
				options={ toSelectOptions( Object.entries( options ) ) }
				onChange={ onChange }
				help={ help || undefined }
			/>
		);
	}
	if ( 'checkbox' === type ) {
		return (
			<CheckboxControl
				label={ label }
				checked={ Boolean( value ) }
				onChange={ onChange }
				help={ help || undefined }
			/>
		);
	}
	const Control = 'textarea' === type ? TextareaControl : TextControl;
	const extra =
		'textarea' === type
			? { rows: 4 }
			: { type: INPUT_TYPES.includes( type ) ? type : 'text' };
	return (
		<Control
			label={ fieldLabel }
			value={ value || '' }
			onChange={ onChange }
			help={ helpText }
			placeholder={ placeholder }
			{ ...extra }
		/>
	);
};

const SchemaTypeFields = ( {
	typeConfig,
	typeData,
	onFieldChange,
	wpDefaults,
} ) => {
	if ( ! typeConfig.fields ) {
		return null;
	}
	const allFields = Object.entries( typeConfig.fields );
	const hasLocation = allFields.some(
		( [ , d ] ) => d?.source === 'location'
	);
	const visible = allFields.filter( ( [ , d ] ) => d?.source !== 'location' );
	const locations = window.pwseoSchema?.locations || [];
	const selectedLoc = Object.prototype.hasOwnProperty.call(
		typeData,
		'_location_id'
	)
		? typeData._location_id || ''
		: ( 1 === locations.length && locations[ 0 ].value ) || '';
	const locMissing =
		selectedLoc && ! locations.some( ( l ) => l.value === selectedLoc );

	return (
		<VStack spacing={ 4 }>
			{ hasLocation &&
				( 0 === locations.length ? (
					<EmptyLinkNotice
						style={ { margin: 0 } }
						text={ __( 'No locations saved yet.', 'presswow-seo' ) }
						url={ window.pwseoSchema?.locationSettingsUrl || '' }
						linkText={ __(
							'Add them in Settings > Locations.',
							'presswow-seo'
						) }
					/>
				) : (
					<>
						<SelectControl
							label={ __( 'Location', 'presswow-seo' ) }
							value={ selectedLoc }
							options={ toSelectOptions(
								locations.map( ( l ) => [ l.value, l.label ] ),
								__( 'Select\u2026', 'presswow-seo' )
							) }
							onChange={ ( v ) =>
								onFieldChange( '_location_id', v )
							}
						/>
						{ locMissing && (
							<p
								style={ {
									margin: 0,
									color: COUNTER_COLORS.bad,
								} }
							>
								{ __(
									'The previously selected location no longer exists. Please choose a new one.',
									'presswow-seo'
								) }
							</p>
						) }
					</>
				) ) }
			{ visible.map( ( [ key, def ] ) => (
				<SchemaField
					key={ key }
					fieldDef={ def }
					value={ typeData[ key ] }
					onChange={ ( val ) => onFieldChange( key, val ) }
					wpDefaults={ wpDefaults }
				/>
			) ) }
		</VStack>
	);
};

const AUTHOR_FIELDS = [
	[ '_pwseo_schema_author_name', 'Author Name', 'text' ],
	[ '_pwseo_schema_author_url', 'Author URL', 'url' ],
	[ '_pwseo_schema_author_image', 'Author Image URL', 'url' ],
];

const SchemaPanels = ( { meta, setMeta, updateMeta, postTitle } ) => {
	const wpDefaults = useMemo(
		() => ( {
			...( window.pwseoSchema?.wpDefaults || {} ),
			postTitle: postTitle || '',
		} ),
		[ postTitle ]
	);

	const schemaConfig = window.pwseoSchema?.types || {};
	const typeKeys = Object.keys( schemaConfig );
	if ( ! typeKeys.length ) {
		return null;
	}

	const activeTypes = Array.isArray( meta?._pwseo_schema_types )
		? meta._pwseo_schema_types.filter( ( t ) => schemaConfig[ t ] )
		: [];
	const schemaData = meta?._pwseo_schema_data || {};
	const available = typeKeys.filter( ( t ) => ! activeTypes.includes( t ) );
	const authorSources = window.pwseoSchema?.authorSources || {};
	const authorSource = meta?._pwseo_schema_author_source || '';

	const updateField = ( slug, key, val ) =>
		updateMeta( '_pwseo_schema_data', {
			...schemaData,
			[ slug ]: { ...( schemaData[ slug ] || {} ), [ key ]: val },
		} );

	const removeType = ( slug ) => {
		const latestMeta =
			dataSelect( 'core/editor' )?.getEditedPostAttribute?.( 'meta' ) ||
			meta ||
			{};
		const latestTypes = Array.isArray( latestMeta._pwseo_schema_types )
			? latestMeta._pwseo_schema_types
			: activeTypes;
		const nextData = { ...( latestMeta._pwseo_schema_data || schemaData ) };
		delete nextData[ slug ];
		setMeta( {
			...latestMeta,
			_pwseo_schema_types: latestTypes.filter( ( t ) => t !== slug ),
			_pwseo_schema_data: nextData,
		} );
	};

	const authorLabels = {
		'Author Name': __( 'Author Name', 'presswow-seo' ),
		'Author URL': __( 'Author URL', 'presswow-seo' ),
		'Author Image URL': __( 'Author Image URL', 'presswow-seo' ),
	};

	return (
		<>
			<PanelBody title={ __( 'Schema', 'presswow-seo' ) } initialOpen>
				<VStack spacing={ 4 }>
					{ Object.keys( authorSources ).length > 0 && (
						<VStack spacing={ 4 }>
							<SelectControl
								label={ __(
									'Who is the author?',
									'presswow-seo'
								) }
								value={ authorSource }
								options={ toSelectOptions(
									Object.entries( authorSources ),
									__( 'Default', 'presswow-seo' )
								) }
								onChange={ ( v ) =>
									updateMeta(
										'_pwseo_schema_author_source',
										v
									)
								}
							/>
							{ 'custom' === authorSource &&
								AUTHOR_FIELDS.map( ( [ key, lbl, type ] ) => (
									<TextControl
										key={ key }
										label={ authorLabels[ lbl ] }
										value={ meta?.[ key ] || '' }
										onChange={ ( v ) =>
											updateMeta( key, v )
										}
										type={ type }
									/>
								) ) }
						</VStack>
					) }
					{ available.length > 0 && (
						<SelectControl
							label={
								activeTypes.length
									? __(
											'Add another schema type',
											'presswow-seo'
										)
									: __( 'Add schema type', 'presswow-seo' )
							}
							value=""
							options={ toSelectOptions(
								available.map( ( k ) => [
									k,
									schemaConfig[ k ].label,
								] ),
								__( 'Select\u2026', 'presswow-seo' )
							) }
							onChange={ ( val ) => {
								if ( val && ! activeTypes.includes( val ) ) {
									updateMeta( '_pwseo_schema_types', [
										...activeTypes,
										val,
									] );
								}
							} }
						/>
					) }
				</VStack>
			</PanelBody>

			{ activeTypes.map( ( slug ) => (
				<PanelBody
					key={ slug }
					title={ schemaConfig[ slug ].label }
					initialOpen
				>
					<VStack spacing={ 4 }>
						<SchemaTypeFields
							typeConfig={ schemaConfig[ slug ] }
							typeData={ schemaData[ slug ] || {} }
							onFieldChange={ ( k, v ) =>
								updateField( slug, k, v )
							}
							wpDefaults={ wpDefaults }
						/>
						<Button
							isDestructive
							size="small"
							onClick={ () => removeType( slug ) }
						>
							{ `${ __( 'Remove', 'presswow-seo' ) } ${
								schemaConfig[ slug ].label
							}` }
						</Button>
					</VStack>
				</PanelBody>
			) ) }
		</>
	);
};

const AWARENESS_OPTIONS = [
	{
		value: 'problem-unaware',
		label: __( 'Problem unaware', 'presswow-seo' ),
	},
	{ value: 'problem-aware', label: __( 'Problem aware', 'presswow-seo' ) },
	{ value: 'solution-aware', label: __( 'Solution aware', 'presswow-seo' ) },
	{ value: 'product-aware', label: __( 'Product aware', 'presswow-seo' ) },
];

const VISIBILITY_FIELDS = [
	[
		'_pwseo_noindex',
		__( 'Hide this content from search engines', 'presswow-seo' ),
	],
	[
		'_pwseo_nofollow',
		__( 'Tell search engines not to follow links', 'presswow-seo' ),
	],
];

const SeoSidebar = () => {
	const { postType, postId, postTitle } = useSelect(
		( select ) => ( {
			postType: select( 'core/editor' ).getCurrentPostType(),
			postId: select( 'core/editor' ).getCurrentPostId(),
			postTitle:
				select( 'core/editor' ).getEditedPostAttribute( 'title' ),
		} ),
		[]
	);
	const [ meta, setMeta ] = useEntityProp( 'postType', postType, 'meta' );

	const title = meta?._pwseo_title || '';
	const keywords = meta?._pwseo_keywords || '';
	const description = meta?._pwseo_description || '';
	const awareness = Array.isArray( meta?._pwseo_audience_awareness )
		? meta._pwseo_audience_awareness
		: [];
	const selectedAudiences = Array.isArray( meta?._pwseo_audiences )
		? meta._pwseo_audiences
		: [];

	const updateMeta = ( key, value ) => {
		const latest =
			dataSelect( 'core/editor' )?.getEditedPostAttribute?.( 'meta' ) ||
			meta ||
			{};
		setMeta( { ...latest, [ key ]: value } );
	};

	const toggleArrayMeta = ( key, list ) => ( item, checked ) =>
		updateMeta(
			key,
			checked
				? [ ...new Set( [ ...list, item ] ) ]
				: list.filter( ( x ) => x !== item )
		);

	const suffixLen = window.pwseoSeoMeta?.titleSuffixLength || 0;
	const titleLen = ( title || postTitle || '' ).length + suffixLen;
	const kwCount = keywords.split( ',' ).filter( ( k ) => k.trim() ).length;

	const contentFields = [
		{
			key: '_pwseo_title',
			Control: TextControl,
			label: __( 'Title', 'presswow-seo' ),
			value: title,
			placeholder: postTitle || '',
			templatePath: aiTemplatePaths?.title,
			count: titleLen,
			min: 50,
			max: 60,
			isEmpty: titleLen === suffixLen,
			counterLabel: `${ titleLen }/60`,
		},
		{
			key: '_pwseo_keywords',
			label: __( 'Keywords', 'presswow-seo' ),
			value: keywords,
			rows: 2,
			templatePath: aiTemplatePaths?.keywords,
			count: kwCount,
			min: 5,
			max: 8,
			counterLabel: `${ kwCount }/8 ${ __( 'phrases', 'presswow-seo' ) }`,
		},
		{
			key: '_pwseo_description',
			label: __( 'Description', 'presswow-seo' ),
			value: description,
			rows: 4,
			templatePath: aiTemplatePaths?.description,
			count: description.length,
			min: 120,
			max: 160,
			counterLabel: `${ description.length }/160`,
		},
	];

	return (
		<PluginSidebar
			name="pwseo-sidebar"
			title={ __( 'SEO', 'presswow-seo' ) }
			icon={ <SeoIcon /> }
		>
			<PanelBody title={ __( 'Content', 'presswow-seo' ) } initialOpen>
				<VStack spacing={ 4 }>
					{ contentFields.map( ( { key, ...props } ) => (
						<CounterField
							key={ key }
							postId={ postId }
							onChange={ ( val ) => updateMeta( key, val ) }
							{ ...props }
						/>
					) ) }
				</VStack>
			</PanelBody>

			<SchemaPanels
				meta={ meta }
				setMeta={ setMeta }
				updateMeta={ updateMeta }
				postTitle={ postTitle }
			/>

			<PanelBody title={ __( 'Audiences', 'presswow-seo' ) } initialOpen>
				<VStack spacing={ 4 }>
					{ audienceOptions.length > 0 ? (
						<CheckboxGroup
							options={ audienceOptions }
							selected={ selectedAudiences }
							onToggle={ toggleArrayMeta(
								'_pwseo_audiences',
								selectedAudiences
							) }
						/>
					) : (
						<EmptyLinkNotice
							text={ __( 'No audiences yet.', 'presswow-seo' ) }
							url={ audiencesSettingsUrl }
							linkText={ __(
								'Create them in Settings > Audiences.',
								'presswow-seo'
							) }
						/>
					) }
					<div>
						<p style={ { fontWeight: 600, marginBottom: 8 } }>
							{ __( 'Audience awareness', 'presswow-seo' ) }
						</p>
						<CheckboxGroup
							options={ AWARENESS_OPTIONS }
							selected={ awareness }
							onToggle={ toggleArrayMeta(
								'_pwseo_audience_awareness',
								awareness
							) }
						/>
					</div>
				</VStack>
			</PanelBody>

			<PanelBody title={ __( 'Visibility', 'presswow-seo' ) } initialOpen>
				<VStack spacing={ 4 }>
					{ VISIBILITY_FIELDS.map( ( [ key, label ] ) => (
						<CheckboxControl
							key={ key }
							label={ label }
							checked={ Boolean( meta?.[ key ] ) }
							onChange={ ( val ) => updateMeta( key, val ) }
						/>
					) ) }
				</VStack>
			</PanelBody>
		</PluginSidebar>
	);
};

registerPlugin( 'pwseo-sidebar', { render: SeoSidebar, icon: SeoIcon } );
