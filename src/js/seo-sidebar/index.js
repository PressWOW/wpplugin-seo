/**
 * SEO Sidebar plugin for the Gutenberg editor.
 *
 * @package
 */

import { registerPlugin } from '@wordpress/plugins';
import { PluginSidebar } from '@wordpress/editor';
import { useEntityProp } from '@wordpress/core-data';
import { select as dataSelect, useSelect } from '@wordpress/data';
import {
	PanelBody,
	TextControl,
	TextareaControl,
	CheckboxControl,
	SelectControl,
	Button,
} from '@wordpress/components';
import { __ } from '@wordpress/i18n';

/**
 * Render vertically spaced controls without relying on experimental components.
 *
 * @param {Object}          props          Component props.
 * @param {number}          props.spacing  Gap in WordPress spacing units.
 * @param {React.ReactNode} props.children Child controls.
 * @return {Object} Vertically spaced controls.
 */
const VStack = ( { spacing, children } ) => (
	<div style={ { display: 'grid', gap: spacing * 4 } }>{ children }</div>
);

/**
 * Custom SEO icon (magnifying glass).
 */
const SeoIcon = () => (
	<svg
		xmlns="http://www.w3.org/2000/svg"
		viewBox="0 0 24 24"
		width="24"
		height="24"
	>
		<path
			fill="currentColor"
			d="M12 2a7 7 0 0 1 5.6 11.2l3.1 3.1-1.4 1.4-3.1-3.1A7 7 0 1 1 12 2zm0 2a5 5 0 1 0 0 10 5 5 0 0 0 0-10z"
		/>
	</svg>
);

/**
 * Render a single schema field based on its type config.
 *
 * @param {Object}                          props            Component props.
 * @param {Object}                          props.fieldDef   Field definition from config.
 * @param {unknown}                         props.value      Current value.
 * @param {(...args: unknown[]) => unknown} props.onChange   Change handler.
 * @param {Object}                          props.wpDefaults WordPress-derived default values.
 */
const SchemaField = ( { fieldDef, value, onChange, wpDefaults } ) => {
	const { label, type, options, required, help, wpDefault } = fieldDef;
	const fieldLabel = required ? label + ' *' : label;

	// Resolve placeholder from wpDefault key (e.g. 'siteName' → window.pwseoSchema.wpDefaults.siteName).
	const defaults = wpDefaults || window.pwseoSchema?.wpDefaults || {};
	const placeholder = wpDefault ? defaults[ wpDefault ] || '' : '';
	let helpText;
	if ( help && placeholder ) {
		helpText =
			help +
			' — ' +
			__( 'defaults to', 'presswow-seo' ) +
			' ' +
			placeholder;
	} else if ( help ) {
		helpText = help;
	} else if ( placeholder ) {
		helpText = __( 'Defaults to', 'presswow-seo' ) + ' ' + placeholder;
	}

	switch ( type ) {
		case 'select':
			return (
				<SelectControl
					label={ fieldLabel }
					value={ value || '' }
					options={ Object.entries( options ).map(
						( [ val, lbl ] ) => ( {
							label: lbl,
							value: val,
						} )
					) }
					onChange={ onChange }
					help={ help || undefined }
				/>
			);

		case 'textarea':
			return (
				<TextareaControl
					label={ fieldLabel }
					value={ value || '' }
					onChange={ onChange }
					help={ helpText }
					placeholder={ placeholder }
					rows={ 4 }
				/>
			);

		case 'checkbox':
			return (
				<CheckboxControl
					label={ label }
					checked={ !! value }
					onChange={ onChange }
					help={ help || undefined }
				/>
			);

		default:
			// text, url, number, date, datetime-local
			return (
				<TextControl
					label={ fieldLabel }
					value={ value || '' }
					onChange={ onChange }
					help={ helpText }
					placeholder={ placeholder }
					type={
						[ 'datetime-local', 'date', 'number', 'url' ].includes(
							type
						)
							? type
							: 'text'
					}
				/>
			);
	}
};

/**
 * FAQ Repeater component for the sidebar.
 *
 * @param {Object}                          props          Component props.
 * @param {Array}                           props.items    Current FAQ items.
 * @param {(...args: unknown[]) => unknown} props.onChange Change handler receiving new items array.
 */
const FaqRepeater = ( { items, onChange } ) => {
	const safeItems = Array.isArray( items ) ? items : [];

	const addItem = () => {
		onChange( [ ...safeItems, { question: '', answer: '' } ] );
	};

	const removeItem = ( index ) => {
		const updated = safeItems.filter( ( _, i ) => i !== index );
		onChange( updated );
	};

	const updateItem = ( index, key, value ) => {
		const updated = safeItems.map( ( item, i ) =>
			i === index ? { ...item, [ key ]: value } : item
		);
		onChange( updated );
	};

	return (
		<div>
			<p style={ { fontWeight: 600, marginBottom: 8 } }>
				{ __( 'Questions & Answers', 'presswow-seo' ) }
			</p>
			<VStack spacing={ 3 }>
				{ safeItems.map( ( item, index ) => (
					<div
						key={ index }
						style={ {
							padding: 12,
							background:
								'var(--wpds-color-background-surface-neutral-weak)',
							border: '1px solid var(--wpds-color-stroke-surface-neutral)',
							borderRadius: 'var(--wpds-border-radius-md)',
						} }
					>
						<VStack spacing={ 3 }>
							<TextControl
								label={ __( 'Question', 'presswow-seo' ) }
								value={ item.question || '' }
								onChange={ ( val ) =>
									updateItem( index, 'question', val )
								}
							/>
							<TextareaControl
								label={ __( 'Answer', 'presswow-seo' ) }
								value={ item.answer || '' }
								onChange={ ( val ) =>
									updateItem( index, 'answer', val )
								}
								rows={ 2 }
							/>
							<Button
								isDestructive
								size="small"
								onClick={ () => removeItem( index ) }
							>
								{ __( 'Remove', 'presswow-seo' ) }
							</Button>
						</VStack>
					</div>
				) ) }
			</VStack>
			<Button
				variant="secondary"
				size="small"
				onClick={ addItem }
				style={ { marginTop: 8 } }
			>
				{ __( 'Add Question', 'presswow-seo' ) }
			</Button>
		</div>
	);
};

/**
 * Returns true when a field definition is sourced from a saved Location.
 *
 * @param {Object} fieldDef Field definition object.
 * @return {boolean} Whether the field comes from a saved location.
 */
const isLocationField = ( fieldDef ) => fieldDef?.source === 'location';

/**
 * Build SelectControl options for the Location picker.
 *
 * Prepends a blank "Select…" option then maps every entry from
 * `window.pwseoSchema.locations` (populated by PHP).
 *
 * @return {Array<{label: string, value: string}>} Location picker options.
 */
const getLocationOptions = () => {
	const locations = window.pwseoSchema?.locations || [];
	return [
		{ label: __( 'Select\u2026', 'presswow-seo' ), value: '' },
		...locations.map( ( loc ) => ( {
			label: loc.label,
			value: loc.value,
		} ) ),
	];
};

/**
 * Render fields for a single schema type.
 *
 * @param {Object}                          props               Component props.
 * @param {Object}                          props.typeConfig    Type configuration from pwseoSchema.types.
 * @param {Object}                          props.typeData      Stored field values for this type.
 * @param {(...args: unknown[]) => unknown} props.onFieldChange Callback: ( fieldKey, value ) => void.
 * @param {Object}                          props.wpDefaults    WordPress-derived default values.
 */
const SchemaTypeFields = ( {
	typeConfig,
	typeData,
	onFieldChange,
	wpDefaults,
} ) => {
	if ( ! typeConfig.fields ) {
		return null;
	}

	const allFields = Object.entries( typeConfig.fields || {} );
	const hasLocationFields = allFields.some( ( [ , fieldDef ] ) =>
		isLocationField( fieldDef )
	);
	const visibleFields = allFields.filter(
		( [ , fieldDef ] ) => ! isLocationField( fieldDef )
	);

	const locations = window.pwseoSchema?.locations || [];
	const locationSettingsUrl = window.pwseoSchema?.locationSettingsUrl || '';
	const hasStoredLocation = Object.prototype.hasOwnProperty.call(
		typeData,
		'_location_id'
	);
	const defaultLocationId =
		1 === locations.length ? locations[ 0 ].value : '';
	const selectedLocationId = hasStoredLocation
		? typeData._location_id || ''
		: defaultLocationId;

	// Warn when a previously saved location ID no longer exists in the list.
	const locationMissing =
		selectedLocationId &&
		! locations.some( ( loc ) => loc.value === selectedLocationId );

	return (
		<VStack spacing={ 4 }>
			{ hasLocationFields && (
				<>
					{ 0 === locations.length ? (
						<p style={ { margin: 0 } }>
							{ __( 'No locations saved yet.', 'presswow-seo' ) }
							{ locationSettingsUrl && (
								<>
									{ ' ' }
									<a href={ locationSettingsUrl }>
										{ __(
											'Add them in Settings > Locations.',
											'presswow-seo'
										) }
									</a>
								</>
							) }
						</p>
					) : (
						<>
							<SelectControl
								label={ __( 'Location', 'presswow-seo' ) }
								value={ selectedLocationId }
								options={ getLocationOptions() }
								onChange={ ( value ) =>
									onFieldChange( '_location_id', value )
								}
							/>
							{ locationMissing && (
								<p style={ { margin: 0, color: '#d63638' } }>
									{ __(
										'The previously selected location no longer exists. Please choose a new one.',
										'presswow-seo'
									) }
								</p>
							) }
						</>
					) }
				</>
			) }

			{ visibleFields.map( ( [ fieldKey, fieldDef ] ) => {
				if ( 'repeater' === fieldDef.type ) {
					return (
						<FaqRepeater
							key={ fieldKey }
							items={ typeData[ fieldKey ] }
							onChange={ ( val ) =>
								onFieldChange( fieldKey, val )
							}
						/>
					);
				}

				return (
					<SchemaField
						key={ fieldKey }
						fieldDef={ fieldDef }
						value={ typeData[ fieldKey ] }
						onChange={ ( val ) => onFieldChange( fieldKey, val ) }
						wpDefaults={ wpDefaults }
					/>
				);
			} ) }
		</VStack>
	);
};

/**
 * Schema panels — renders the "Schema" add-type panel plus one PanelBody per active type.
 *
 * @param {Object}                          props            Component props.
 * @param {Object}                          props.meta       Post meta object.
 * @param {(...args: unknown[]) => unknown} props.setMeta    Raw setMeta for atomic multi-key updates.
 * @param {(...args: unknown[]) => unknown} props.updateMeta Single-key meta updater.
 * @param {string}                          props.postTitle  Current post title.
 */
const SchemaPanels = ( { meta, setMeta, updateMeta, postTitle } ) => {
	const schemaConfig = window.pwseoSchema?.types || {};
	const typeKeys = Object.keys( schemaConfig );
	const wpDefaults = {
		...( window.pwseoSchema?.wpDefaults || {} ),
		postTitle: postTitle || '',
	};

	if ( ! typeKeys.length ) {
		return null;
	}

	const activeTypes = Array.isArray( meta?._pwseo_schema_types )
		? meta._pwseo_schema_types.filter( ( t ) => schemaConfig[ t ] )
		: [];
	const schemaData = meta?._pwseo_schema_data || {};

	const updateTypeFieldData = ( typeSlug, fieldKey, value ) => {
		const currentTypeData = schemaData[ typeSlug ] || {};
		updateMeta( '_pwseo_schema_data', {
			...schemaData,
			[ typeSlug ]: {
				...currentTypeData,
				[ fieldKey ]: value,
			},
		} );
	};

	const removeType = ( typeSlug ) => {
		const newTypes = activeTypes.filter( ( t ) => t !== typeSlug );
		const newData = { ...schemaData };
		delete newData[ typeSlug ];
		// Atomic update — both keys in one setMeta call to avoid stale closure.
		setMeta( {
			...meta,
			_pwseo_schema_types: newTypes,
			_pwseo_schema_data: newData,
		} );
	};

	const addType = ( typeSlug ) => {
		if ( typeSlug && ! activeTypes.includes( typeSlug ) ) {
			updateMeta( '_pwseo_schema_types', [ ...activeTypes, typeSlug ] );
		}
	};

	// Types available to add (enabled but not yet active).
	const availableTypes = typeKeys.filter(
		( t ) => ! activeTypes.includes( t )
	);

	// Author source (shared across all types).
	const authorSources = window.pwseoSchema?.authorSources || {};
	const authorSourceKeys = Object.keys( authorSources );
	const authorSource = meta?._pwseo_schema_author_source || '';
	const authorName = meta?._pwseo_schema_author_name || '';
	const authorUrl = meta?._pwseo_schema_author_url || '';
	const authorImage = meta?._pwseo_schema_author_image || '';

	const authorSourceOptions = [
		{ label: __( 'Default', 'presswow-seo' ), value: '' },
		...authorSourceKeys.map( ( key ) => ( {
			label: authorSources[ key ],
			value: key,
		} ) ),
	];

	return (
		<>
			<PanelBody
				title={ __( 'Schema', 'presswow-seo' ) }
				initialOpen={ true }
			>
				<VStack spacing={ 4 }>
					{ authorSourceKeys.length > 0 && (
						<VStack spacing={ 4 }>
							<SelectControl
								label={ __(
									'Who is the author?',
									'presswow-seo'
								) }
								value={ authorSource }
								options={ authorSourceOptions }
								onChange={ ( value ) =>
									updateMeta(
										'_pwseo_schema_author_source',
										value
									)
								}
							/>
							{ 'custom' === authorSource && (
								<>
									<TextControl
										label={ __(
											'Author Name',
											'presswow-seo'
										) }
										value={ authorName }
										onChange={ ( value ) =>
											updateMeta(
												'_pwseo_schema_author_name',
												value
											)
										}
									/>
									<TextControl
										label={ __(
											'Author URL',
											'presswow-seo'
										) }
										value={ authorUrl }
										onChange={ ( value ) =>
											updateMeta(
												'_pwseo_schema_author_url',
												value
											)
										}
										type="url"
									/>
									<TextControl
										label={ __(
											'Author Image URL',
											'presswow-seo'
										) }
										value={ authorImage }
										onChange={ ( value ) =>
											updateMeta(
												'_pwseo_schema_author_image',
												value
											)
										}
										type="url"
									/>
								</>
							) }
						</VStack>
					) }

					{ availableTypes.length > 0 && (
						<SelectControl
							label={
								activeTypes.length > 0
									? __(
											'Add another schema type',
											'presswow-seo'
										)
									: __( 'Add schema type', 'presswow-seo' )
							}
							value=""
							options={ [
								{
									label: __( 'Select\u2026', 'presswow-seo' ),
									value: '',
								},
								...availableTypes.map( ( key ) => ( {
									label: schemaConfig[ key ].label,
									value: key,
								} ) ),
							] }
							onChange={ ( value ) => {
								if ( value ) {
									addType( value );
								}
							} }
						/>
					) }
				</VStack>
			</PanelBody>

			{ activeTypes.map( ( typeSlug ) => (
				<PanelBody
					key={ typeSlug }
					title={ schemaConfig[ typeSlug ].label }
					initialOpen={ true }
				>
					<VStack spacing={ 4 }>
						<SchemaTypeFields
							typeConfig={ schemaConfig[ typeSlug ] }
							typeData={ schemaData[ typeSlug ] || {} }
							onFieldChange={ ( fieldKey, value ) =>
								updateTypeFieldData( typeSlug, fieldKey, value )
							}
							wpDefaults={ wpDefaults }
						/>
						<Button
							isDestructive
							size="small"
							onClick={ () => removeType( typeSlug ) }
						>
							{ __( 'Remove', 'presswow-seo' ) +
								' ' +
								schemaConfig[ typeSlug ].label }
						</Button>
					</VStack>
				</PanelBody>
			) ) }
		</>
	);
};

/**
 * Get the PressWOW AI field button component if available.
 *
 * Returns null when presswow-ai is not active or has no API key.
 */
const PwaiFieldButton = window.pwai?.FieldButton || null;

/**
 * AI template paths from PHP config (only present when presswow-ai is active).
 */
const aiTemplatePaths = window.pwseoSeoMeta?.aiTemplatePaths || null;

/**
 * Inline helper row for field counters and optional AI actions.
 *
 * @param {Object}  props          Component props.
 * @param {unknown} props.action   Optional leading action.
 * @param {unknown} props.children Counter or help text.
 * @return {unknown} Field help row.
 */
const FieldHelpRow = ( { action, children } ) => {
	if ( ! action && ! children ) {
		return undefined;
	}

	return (
		<div
			style={ {
				display: 'inline-flex',
				alignItems: 'center',
				gap: 8,
				flexWrap: 'wrap',
				marginTop: 4,
				fontSize: 12,
			} }
		>
			{ action }
			{ children }
		</div>
	);
};

/**
 * Fixed audience awareness options for editorial SEO metadata.
 */
const audienceAwarenessOptions = [
	{
		value: 'problem-unaware',
		label: __( 'Problem unaware', 'presswow-seo' ),
	},
	{
		value: 'problem-aware',
		label: __( 'Problem aware', 'presswow-seo' ),
	},
	{
		value: 'solution-aware',
		label: __( 'Solution aware', 'presswow-seo' ),
	},
	{
		value: 'product-aware',
		label: __( 'Product aware', 'presswow-seo' ),
	},
];

/**
 * Audience options and settings URL from PHP config.
 */
const audienceOptions = window.pwseoSeoMeta?.audiences || [];
const audiencesSettingsUrl = window.pwseoSeoMeta?.audiencesSettingsUrl || '';

/**
 * SEO Sidebar component.
 */
const SeoSidebar = () => {
	const postType = useSelect(
		( select ) => select( 'core/editor' ).getCurrentPostType(),
		[]
	);

	const postId = useSelect(
		( select ) => select( 'core/editor' ).getCurrentPostId(),
		[]
	);

	const postTitle = useSelect(
		( select ) => select( 'core/editor' ).getEditedPostAttribute( 'title' ),
		[]
	);

	const [ meta, setMeta ] = useEntityProp( 'postType', postType, 'meta' );

	const title = meta?._pwseo_title || '';
	const keywords = meta?._pwseo_keywords || '';
	const description = meta?._pwseo_description || '';
	const noindex = meta?._pwseo_noindex || false;
	const nofollow = meta?._pwseo_nofollow || false;
	const audienceAwareness = Array.isArray( meta?._pwseo_audience_awareness )
		? meta._pwseo_audience_awareness
		: [];
	const selectedAudiences = Array.isArray( meta?._pwseo_audiences )
		? meta._pwseo_audiences
		: [];

	const updateMeta = ( key, value ) => {
		const latestMeta =
			dataSelect( 'core/editor' )?.getEditedPostAttribute?.( 'meta' ) ||
			meta ||
			{};

		setMeta( { ...latestMeta, [ key ]: value } );
	};

	const toggleAudienceAwareness = ( value, checked ) => {
		let next = audienceAwareness.filter( ( item ) => item !== value );
		if ( checked ) {
			next = audienceAwareness.includes( value )
				? audienceAwareness
				: [ ...audienceAwareness, value ];
		}

		updateMeta( '_pwseo_audience_awareness', next );
	};

	const toggleAudience = ( audienceId, checked ) => {
		const next = checked
			? [ ...new Set( [ ...selectedAudiences, audienceId ] ) ]
			: [
					...new Set(
						selectedAudiences.filter( ( id ) => id !== audienceId )
					),
				];
		updateMeta( '_pwseo_audiences', next );
	};

	const renderAiButton = ( templatePath, metaKey ) => {
		if ( ! PwaiFieldButton || ! templatePath ) {
			return null;
		}

		return (
			<PwaiFieldButton
				postId={ postId }
				templatePath={ templatePath }
				onGenerated={ ( value ) => updateMeta( metaKey, value ) }
			/>
		);
	};

	// Title character counter (accounts for suffix like " | Site Name").
	const titleSuffixLen = window.pwseoSeoMeta?.titleSuffixLength || 0;
	const effectiveTitle = title || postTitle || '';
	const titleTotal = effectiveTitle.length + titleSuffixLen;
	let titleColor = '#d63638';
	if ( titleTotal < 50 && titleTotal !== titleSuffixLen ) {
		titleColor = '#dba617';
	} else if ( titleTotal >= 50 && titleTotal <= 60 ) {
		titleColor = '#00a32a';
	}

	// Keyword phrase counter.
	const keywordCount = keywords
		.split( ',' )
		.map( ( keyword ) => keyword.trim() )
		.filter( Boolean ).length;
	let keywordColor = '#d63638';
	if ( keywordCount > 0 && keywordCount < 5 ) {
		keywordColor = '#dba617';
	} else if ( keywordCount >= 5 && keywordCount <= 8 ) {
		keywordColor = '#00a32a';
	}

	// Description character counter.
	const descCount = description.length;
	let descColor = '#d63638';
	if ( descCount > 0 && descCount < 120 ) {
		descColor = '#dba617';
	} else if ( descCount >= 120 && descCount <= 160 ) {
		descColor = '#00a32a';
	}

	return (
		<PluginSidebar
			name="pwseo-sidebar"
			title={ __( 'SEO', 'presswow-seo' ) }
			icon={ <SeoIcon /> }
		>
			<PanelBody
				title={ __( 'Content', 'presswow-seo' ) }
				initialOpen={ true }
			>
				<VStack spacing={ 4 }>
					<div>
						<TextControl
							label={ __( 'Title', 'presswow-seo' ) }
							value={ title }
							onChange={ ( value ) =>
								updateMeta( '_pwseo_title', value )
							}
							placeholder={ postTitle || '' }
						/>
						<FieldHelpRow
							action={ renderAiButton(
								aiTemplatePaths?.title,
								'_pwseo_title'
							) }
						>
							<span style={ { color: titleColor } }>
								{ titleTotal + '/60' }
							</span>
						</FieldHelpRow>
					</div>
					<div>
						<TextareaControl
							label={ __( 'Keywords', 'presswow-seo' ) }
							value={ keywords }
							onChange={ ( value ) =>
								updateMeta( '_pwseo_keywords', value )
							}
							rows={ 2 }
						/>
						<FieldHelpRow
							action={ renderAiButton(
								aiTemplatePaths?.keywords,
								'_pwseo_keywords'
							) }
						>
							<span style={ { color: keywordColor } }>
								{ keywordCount +
									'/8 ' +
									__( 'phrases', 'presswow-seo' ) }
							</span>
						</FieldHelpRow>
					</div>
					<div>
						<TextareaControl
							label={ __( 'Description', 'presswow-seo' ) }
							value={ description }
							onChange={ ( value ) =>
								updateMeta( '_pwseo_description', value )
							}
							rows={ 4 }
						/>
						<FieldHelpRow
							action={ renderAiButton(
								aiTemplatePaths?.description,
								'_pwseo_description'
							) }
						>
							<span style={ { color: descColor } }>
								{ descCount + '/160' }
							</span>
						</FieldHelpRow>
					</div>
				</VStack>
			</PanelBody>
			<SchemaPanels
				meta={ meta }
				setMeta={ setMeta }
				updateMeta={ updateMeta }
				postTitle={ postTitle }
			/>
			<PanelBody
				title={ __( 'Audiences', 'presswow-seo' ) }
				initialOpen={ true }
			>
				<VStack spacing={ 4 }>
					{ audienceOptions.length > 0 ? (
						<VStack spacing={ 2 }>
							{ audienceOptions.map( ( audience ) => (
								<CheckboxControl
									key={ audience.id }
									label={ audience.name }
									checked={ selectedAudiences.includes(
										audience.id
									) }
									onChange={ ( checked ) =>
										toggleAudience( audience.id, checked )
									}
								/>
							) ) }
						</VStack>
					) : (
						<p>
							{ __( 'No audiences yet.', 'presswow-seo' ) }
							{ audiencesSettingsUrl && (
								<>
									{ ' ' }
									<a href={ audiencesSettingsUrl }>
										{ __(
											'Create them in Settings > Audiences.',
											'presswow-seo'
										) }
									</a>
								</>
							) }
						</p>
					) }
					<div>
						<p style={ { fontWeight: 600, marginBottom: 8 } }>
							{ __( 'Audience awareness', 'presswow-seo' ) }
						</p>
						<VStack spacing={ 2 }>
							{ audienceAwarenessOptions.map( ( option ) => (
								<CheckboxControl
									key={ option.value }
									label={ option.label }
									checked={ audienceAwareness.includes(
										option.value
									) }
									onChange={ ( checked ) =>
										toggleAudienceAwareness(
											option.value,
											checked
										)
									}
								/>
							) ) }
						</VStack>
					</div>
				</VStack>
			</PanelBody>
			<PanelBody
				title={ __( 'Visibility', 'presswow-seo' ) }
				initialOpen={ true }
			>
				<VStack spacing={ 4 }>
					<CheckboxControl
						label={ __(
							'Hide this content from search engines',
							'presswow-seo'
						) }
						checked={ noindex }
						onChange={ ( value ) =>
							updateMeta( '_pwseo_noindex', value )
						}
					/>
					<CheckboxControl
						label={ __(
							'Tell search engines not to follow links',
							'presswow-seo'
						) }
						checked={ nofollow }
						onChange={ ( value ) =>
							updateMeta( '_pwseo_nofollow', value )
						}
					/>
				</VStack>
			</PanelBody>
		</PluginSidebar>
	);
};

registerPlugin( 'pwseo-sidebar', {
	render: SeoSidebar,
	icon: SeoIcon,
} );
