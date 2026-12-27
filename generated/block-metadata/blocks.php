<?php
/**
 * GENERATED FILE - DO NOT EDIT.
 * Source: block.json manifests under blocks
 * Regenerate with: scripts/generate-metadata-registries
 */

declare( strict_types=1 );

return array(
	'breadcrumb' => array(
		'$schema'      => 'https://schemas.wp.org/trunk/block.json',
		'apiVersion'   => 3,
		'name'         => 'presswow-seo/breadcrumb',
		'title'        => 'Breadcrumb',
		'category'     => 'theme',
		'icon'         => 'editor-ol',
		'description'  => 'Display a breadcrumb trail for the current page.',
		'keywords'     => array(
			'breadcrumb',
			'navigation',
			'trail',
			'seo',
		),
		'textdomain'   => 'presswow-seo',
		'render'       => 'file:./render.php',
		'style'        => 'file:./style.css',
		'editorScript' => 'file:../../build/breadcrumb-block/index.js',
		'usesContext'  => array(
			'postId',
			'postType',
			'queryId',
		),
		'attributes'   => array(
			'separatorOverride' => array(
				'type'    => 'string',
				'default' => 'inherit',
			),
			'maxVisibleLevels'  => array(
				'type'    => 'integer',
				'default' => 0,
			),
			'includeCurrent'    => array(
				'type'    => 'string',
				'default' => 'inherit',
				'enum'    => array(
					'inherit',
					'show',
					'hide',
				),
			),
			'linkColor'         => array(
				'type'    => 'string',
				'default' => '',
			),
			'separatorColor'    => array(
				'type'    => 'string',
				'default' => '',
			),
			'currentColor'      => array(
				'type'    => 'string',
				'default' => '',
			),
		),
		'supports'     => array(
			'html'          => false,
			'interactivity' => array(
				'clientNavigation' => true,
			),
			'align'         => array(
				'wide',
				'full',
			),
			'spacing'       => array(
				'margin'  => true,
				'padding' => true,
			),
			'dimensions'    => array(
				'width'     => true,
				'minHeight' => true,
			),
			'typography'    => array(
				'fontSize'                     => true,
				'lineHeight'                   => true,
				'__experimentalFontFamily'     => true,
				'__experimentalFontStyle'      => true,
				'__experimentalFontWeight'     => true,
				'__experimentalLetterSpacing'  => true,
				'__experimentalTextDecoration' => true,
				'__experimentalTextTransform'  => true,
			),
		),
	),
);
