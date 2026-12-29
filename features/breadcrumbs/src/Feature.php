<?php
/**
 * Breadcrumbs feature.
 *
 * @package PressWOW\SEO\Features\Breadcrumbs
 */

declare( strict_types=1 );

namespace PressWOW\SEO\Features\Breadcrumbs;

use PressWOW\SEO\Contracts\Feature_Interface;
use PressWOW\SEO\Contracts\Graph_Node_Provider;
use PressWOW\SEO\Contracts\Language_Provider_Interface;
use PressWOW\SEO\Contracts\Settings_Feature_Interface;
use PressWOW\SEO\Features\Settings_UI;
use PressWOW\SEO\Options\Settings_Repository;
use PressWOW\SEO\Schema\Graph_Collector;
use PressWOW\SEO\Schema\Schema_Context;
use PressWOW\SEO\Schema\Schema_Ids;
use PressWOW\SEO\Services\Breadcrumb_Service;
use PressWOW\SEO\Services\Title_Resolver;

/**
 * Registers the breadcrumb block, BreadcrumbList JSON-LD node, and display settings.
 */
class Feature implements Feature_Interface, Settings_Feature_Interface, Graph_Node_Provider {

	/** @var array<string, string> */
	public const SEPARATOR_PRESETS = array(
		'slash'   => '/',
		'chevron' => '›',
		'arrow'   => '→',
		'pipe'    => '|',
		'dot'     => '·',
	);

	/** @var array<string, mixed> */
	public const DEFAULTS = array(
		'pwseo_breadcrumb_separator'          => 'title',
		'pwseo_breadcrumb_separator_custom'   => '',
		'pwseo_breadcrumb_show_home'          => true,
		'pwseo_breadcrumb_include_current'    => true,
		'pwseo_breadcrumb_max_visible_levels' => 0,
	);

	/** @var array<string, string> */
	private const COLOR_CSS_VARS = array(
		'linkColor'      => 'link-color',
		'separatorColor' => 'separator-color',
		'currentColor'   => 'current-color',
	);

	private ?Title_Resolver $title_resolver = null;
	private Breadcrumb_Service $breadcrumb_service;
	private ?Graph_Collector $graph_collector = null;

	public function __construct( private Language_Provider_Interface $language_provider ) {
		$this->breadcrumb_service = new Breadcrumb_Service( $language_provider );
	}

	public function set_graph_collector( Graph_Collector $c ): void {
		$this->graph_collector = $c;
	}

	public function set_title_resolver( Title_Resolver $title_resolver ): void {
		$this->title_resolver = $title_resolver;
	}

	public function get_name(): string {
		return __( 'Breadcrumbs', 'presswow-seo' );
	}

	public function get_description(): string {
		return __( 'Add a breadcrumb block to your pages and automatically output BreadcrumbList structured data so search engines understand your site hierarchy.', 'presswow-seo' );
	}

	public function get_separator(): string {
		$raw = Settings_Repository::shared()->string( 'pwseo_breadcrumb_separator' );

		return in_array( $raw, array_merge( array_keys( self::SEPARATOR_PRESETS ), array( 'title', 'custom' ) ), true )
		? $raw
		: (string) self::DEFAULTS['pwseo_breadcrumb_separator'];
	}

	public function get_separator_char( string $override = 'inherit' ): string {
		$use_setting = 'inherit' === $override || '' === $override;
		$key         = $use_setting ? $this->get_separator() : $override;

		if ( $use_setting && 'custom' === $key ) {
			return Settings_Repository::shared()->string( 'pwseo_breadcrumb_separator_custom' );
		}
		if ( 'title' === $key ) {
			return null !== $this->title_resolver ? $this->title_resolver->get_title_separator( 'title' ) : '›';
		}

		return self::SEPARATOR_PRESETS[ $key ] ?? ( $use_setting ? '/' : $key );
	}

	public function get_show_home(): bool {
		return Settings_Repository::shared()->bool( 'pwseo_breadcrumb_show_home', (bool) self::DEFAULTS['pwseo_breadcrumb_show_home'] );
	}

	public function get_include_current(): bool {
		return Settings_Repository::shared()->bool( 'pwseo_breadcrumb_include_current', (bool) self::DEFAULTS['pwseo_breadcrumb_include_current'] );
	}

	public function get_max_visible_levels(): int {
		return absint( Settings_Repository::shared()->int( 'pwseo_breadcrumb_max_visible_levels', (int) self::DEFAULTS['pwseo_breadcrumb_max_visible_levels'] ) );
	}

	public function get_min_visible_items(): int {
		$raw = Settings_Repository::shared()->get( 'pwseo_breadcrumb_min_visible_items' );

		return null !== $raw ? absint( $raw ) : ( $this->get_include_current() ? 2 : 1 );
	}

	public function get_label( string $base, string $lang ): string {
		return Settings_Repository::shared()->string( "{$base}_{$lang}" );
	}

	public function register_hooks(): void {
		add_action( 'init', array( $this, 'register_block' ) );
		if ( ! is_admin() && null !== $this->graph_collector ) {
			$this->graph_collector->register_provider( $this, 40 );
		}
	}

	public function register_block(): void {
		$registry_file = PWSEO_PATH . 'generated/block-registry.php';
		if ( ! is_file( $registry_file ) ) {
			_doing_it_wrong( __METHOD__, 'The generated block registry is missing. Run scripts/generate-metadata-registries from the engineering workspace.', esc_html( PWSEO_VERSION ) );
			return;
		}

		$registry   = require $registry_file;
		$collection = is_array( $registry ) ? ( $registry['collections'][0] ?? null ) : null;
		$block      = is_array( $collection ) ? ( $collection['blocks'][0] ?? null ) : null;
		if ( ! is_array( $registry ) || 1 !== ( $registry['version'] ?? null ) || ! is_array( $collection )
			|| ! is_string( $collection['path'] ?? null ) || ! is_string( $collection['manifest'] ?? null )
			|| ! is_file( PWSEO_PATH . $collection['manifest'] ) || ! is_array( $block )
			|| 'presswow-seo/breadcrumb' !== ( $block['name'] ?? null ) || ! is_string( $block['directory'] ?? null )
		) {
			_doing_it_wrong( __METHOD__, 'The generated block registry is invalid. Run scripts/generate-metadata-registries from the engineering workspace.', esc_html( PWSEO_VERSION ) );
			return;
		}

		$collection_path = PWSEO_PATH . trailingslashit( $collection['path'] );
		wp_register_block_metadata_collection( $collection_path, PWSEO_PATH . $collection['manifest'] );

		$asset_file = PWSEO_PATH . 'build/breadcrumb-block/index.asset.php';
		$asset      = file_exists( $asset_file ) ? require $asset_file : array();
		$asset      = is_array( $asset ) ? $asset : array();

		wp_register_script(
			'pwseo-breadcrumb-block-editor',
			PWSEO_URL . 'build/breadcrumb-block/index.js',
			$asset['dependencies'] ?? array(),
			$asset['version'] ?? PWSEO_VERSION,
			array(
				'in_footer' => true,
				'strategy'  => 'defer',
			)
		);
		wp_register_style( 'pwseo-breadcrumb-block', PWSEO_URL . 'blocks/breadcrumb/style.css', array(), PWSEO_VERSION );

		register_block_type(
			$collection_path . $block['directory'],
			array(
				'editor_script_handles' => array( 'pwseo-breadcrumb-block-editor' ),
				'style_handles'         => array( 'pwseo-breadcrumb-block' ),
			)
		);
	}

	/** @return array<int, array<string, mixed>> */
	public function provide_nodes( Schema_Context $context ): array {
		$trail        = $context->is_front_page() ? null : $this->breadcrumb_service->build_canonical_trail( array() );
		$schema_items = null !== $trail ? array_values( array_filter( $trail['items'], static fn( array $item ): bool => empty( $item['is_ellipsis'] ) ) ) : array();
		if ( array() === $schema_items ) {
			return array();
		}

		$list = array();
		foreach ( $schema_items as $position => $crumb ) {
			$name      = (string) $crumb['label'];
			$list_item = array(
				'@type'    => 'ListItem',
				'position' => $position + 1,
				'name'     => '' !== $name ? $name : __( 'Untitled', 'presswow-seo' ),
			);
			if ( '' !== $crumb['url'] ) {
				$list_item['item'] = $crumb['url'];
			}
			$list[] = $list_item;
		}

		return array(
			array(
				'@type'           => 'BreadcrumbList',
				'@id'             => Schema_Ids::breadcrumb( $context->get_canonical_url() ),
				'itemListElement' => $list,
			),
		);
	}

	/**
	 * @param array<string, mixed> $attributes Block attributes.
	 */
	public function render_breadcrumb_block( array $attributes, string $content, \WP_Block $block ): string {
		unset( $content );

		$context          = isset( $block->context['postId'] ) ? array( 'postId' => (int) $block->context['postId'] ) : array();
		$include_override = (string) ( $attributes['includeCurrent'] ?? 'inherit' );
		$include_current  = match ( $include_override ) {
			'show'  => true,
			'hide'  => false,
			default => $this->get_include_current(),
		};

		$service = 'inherit' !== $include_override ? $this->breadcrumb_service->with_include_current( $include_current ) : $this->breadcrumb_service;
		$trail   = $service->build_canonical_trail( $context );
		if ( null === $trail ) {
			return '';
		}

		$max_attr    = (int) ( $attributes['maxVisibleLevels'] ?? 0 );
		$min_raw     = Settings_Repository::shared()->get( 'pwseo_breadcrumb_min_visible_items' );
		$min_visible = null !== $min_raw ? absint( $min_raw ) : ( $include_current ? 2 : 1 );
		$visible     = $this->breadcrumb_service->build_visible_trail( $trail['items'], $max_attr > 0 ? $max_attr : $this->get_max_visible_levels(), $min_visible );
		if ( null === $visible ) {
			return '';
		}

		return $this->build_html( $visible, $this->get_separator_char( (string) ( $attributes['separatorOverride'] ?? 'inherit' ) ), $attributes, ! $include_current );
	}

	/**
	 * @param array<int, array<string, mixed>> $items       Visible breadcrumb items.
	 * @param array<string, mixed>             $style_attrs Optional block color overrides.
	 */
	private function build_html( array $items, string $separator_char, array $style_attrs = array(), bool $show_trailing_separator = false ): string {
		$wrapper_extra = array(
			'aria-label' => __( 'Breadcrumb', 'presswow-seo' ),
			'class'      => 'pwseo-breadcrumb',
		);
		$style_parts   = array();
		foreach ( self::COLOR_CSS_VARS as $attr_key => $var_name ) {
			$color = preg_replace( '/[^a-zA-Z0-9#().,% \/\-]/', '', (string) ( $style_attrs[ $attr_key ] ?? '' ) ) ?? '';
			if ( '' !== $color ) {
				$style_parts[] = sprintf( '--pwseo-breadcrumb-%s:%s', $var_name, $color );
			}
		}
		if ( array() !== $style_parts ) {
			$wrapper_extra['style'] = implode( ';', $style_parts ) . ';';
		}

		$last_index = count( $items ) - 1;
		$list_items = '';
		foreach ( $items as $index => $item ) {
			$label      = (string) ( $item['label'] ?? '' );
			$url        = (string) ( $item['url'] ?? '' );
			$item_class = 'pwseo-breadcrumb__item';
			$aria_attrs = '';

			if ( ! empty( $item['is_ellipsis'] ) ) {
				$item_class .= ' pwseo-breadcrumb__item--ellipsis';
				$aria_attrs  = ' aria-hidden="true"';
			} elseif ( ! empty( $item['is_current'] ) ) {
				$item_class .= ' pwseo-breadcrumb__item--current';
				$aria_attrs  = ' aria-current="page"';
			}

			$label_html     = ! empty( $item['is_link'] )
			? sprintf( '<a href="%s" class="pwseo-breadcrumb__link">%s</a>', esc_url( $url ), esc_html( $label ) )
			: sprintf( '<span class="pwseo-breadcrumb__label">%s</span>', esc_html( $label ) );
			$separator_html = ( $index === $last_index && ! $show_trailing_separator )
			? ''
			: sprintf( '<span class="pwseo-breadcrumb__separator" aria-hidden="true">%s</span>', esc_html( $separator_char ) );

			$list_items .= sprintf( '<li class="%s"%s>%s%s</li>', esc_attr( $item_class ), $aria_attrs, $label_html, $separator_html );
		}

		return sprintf( '<nav %s><ol class="pwseo-breadcrumb__list">%s</ol></nav>', get_block_wrapper_attributes( $wrapper_extra ), $list_items );
	}

	public function render_settings(): void {
		$settings        = Settings_Repository::shared();
		$include_current = $this->get_include_current();
		$min_items_raw   = $settings->get( 'pwseo_breadcrumb_min_visible_items' );

		Settings_UI::section( __( 'General', 'presswow-seo' ), false );
		echo '<div class="pwseo-field"><span class="pwseo-field__label">' . esc_html__( 'Separator', 'presswow-seo' ) . '</span>';
		Settings_UI::render_separator_picker(
			'pwseo_breadcrumb_separator',
			'pwseo_breadcrumb_separator_custom',
			'pwseo-bc-sep',
			$this->get_separator(),
			$settings->string( 'pwseo_breadcrumb_separator_custom' ),
			self::SEPARATOR_PRESETS,
			array( 'title' => __( 'Same as title', 'presswow-seo' ) )
		);
		echo '</div>';

		Settings_UI::checkbox( 'pwseo_breadcrumb_show_home', __( 'Show home link', 'presswow-seo' ), $this->get_show_home() );
		Settings_UI::checkbox( 'pwseo_breadcrumb_include_current', __( 'Include current page as last item', 'presswow-seo' ), $include_current );
		Settings_UI::input(
			'pwseo_breadcrumb_max_visible_levels',
			__( 'Maximum visible levels', 'presswow-seo' ),
			(string) $this->get_max_visible_levels(),
			array(
				'id'    => 'pwseo-bc-max-levels',
				'type'  => 'number',
				'class' => 'pwseo-field__input small-text',
				'desc'  => __( 'Collapse the trail with an ellipsis when it exceeds this many levels. Set to 0 for no limit.', 'presswow-seo' ),
				'attrs' => array(
					'min'  => 0,
					'step' => 1,
				),
			)
		);
		Settings_UI::input(
			'pwseo_breadcrumb_min_visible_items',
			__( 'Minimum items to display', 'presswow-seo' ),
			null !== $min_items_raw ? (string) absint( $min_items_raw ) : '',
			array(
				'id'          => 'pwseo-bc-min-items',
				'type'        => 'number',
				'class'       => 'pwseo-field__input small-text',
				'placeholder' => $include_current ? '2' : '1',
				'desc'        => __( 'Hide the trail when it contains fewer items than this. Leave empty to use the automatic default.', 'presswow-seo' ),
				'attrs'       => array(
					'min'  => 1,
					'step' => 1,
				),
			)
		);

		Settings_UI::section( __( 'Labels', 'presswow-seo' ) );
		$this->render_label_fields();

		Settings_UI::section( __( 'Post Types', 'presswow-seo' ) );
		echo '<p class="pwseo-field__description">' . esc_html__( 'Configure how each public post type appears in the breadcrumb trail.', 'presswow-seo' ) . '</p>';
		$this->render_post_type_fields();
	}

	/** @param array<string, mixed> $post_data POST data. */
	public function save_settings( array $post_data ): void {
		$settings  = Settings_Repository::shared();
		$separator = is_string( $post_data['pwseo_breadcrumb_separator'] ?? null ) ? sanitize_text_field( $post_data['pwseo_breadcrumb_separator'] ) : '';
		if ( in_array( $separator, array_merge( array_keys( self::SEPARATOR_PRESETS ), array( 'title', 'custom' ) ), true ) ) {
			$settings->update( 'pwseo_breadcrumb_separator', $separator );
		}

		$settings->update( 'pwseo_breadcrumb_separator_custom', is_string( $post_data['pwseo_breadcrumb_separator_custom'] ?? null ) ? sanitize_text_field( $post_data['pwseo_breadcrumb_separator_custom'] ) : '' );
		$settings->update( 'pwseo_breadcrumb_show_home', isset( $post_data['pwseo_breadcrumb_show_home'] ) ? '1' : '0' );
		$settings->update( 'pwseo_breadcrumb_include_current', isset( $post_data['pwseo_breadcrumb_include_current'] ) ? '1' : '0' );
		$settings->update( 'pwseo_breadcrumb_max_visible_levels', is_scalar( $post_data['pwseo_breadcrumb_max_visible_levels'] ?? null ) ? absint( (string) $post_data['pwseo_breadcrumb_max_visible_levels'] ) : 0 );

		$min_raw = is_scalar( $post_data['pwseo_breadcrumb_min_visible_items'] ?? null ) ? trim( (string) $post_data['pwseo_breadcrumb_min_visible_items'] ) : '';
		if ( '' !== $min_raw ) {
			$settings->update( 'pwseo_breadcrumb_min_visible_items', absint( $min_raw ) );
		} else {
			$settings->delete( 'pwseo_breadcrumb_min_visible_items' );
		}

		$languages = $this->language_provider->get_active_languages();
		foreach ( array( 'pwseo_breadcrumb_home_title', 'pwseo_breadcrumb_search_label', 'pwseo_breadcrumb_404_label', 'pwseo_breadcrumb_author_label' ) as $base ) {
			foreach ( $languages as $lang ) {
				$key = "{$base}_{$lang}";
				$settings->update( $key, is_string( $post_data[ $key ] ?? null ) ? sanitize_text_field( $post_data[ $key ] ) : '' );
			}
		}

		foreach ( array_keys( Settings_UI::public_content_post_types( 'names' ) ) as $pt ) {
			if ( 'post' !== $pt ) {
				$settings->update( "pwseo_breadcrumb_root_page_{$pt}", is_scalar( $post_data[ "pwseo_breadcrumb_root_page_{$pt}" ] ?? null ) ? absint( (string) $post_data[ "pwseo_breadcrumb_root_page_{$pt}" ] ) : 0 );
			}
			$raw_dates = is_array( $post_data[ "pwseo_breadcrumb_date_levels_{$pt}" ] ?? null ) ? array_filter( $post_data[ "pwseo_breadcrumb_date_levels_{$pt}" ], 'is_string' ) : array();
			$settings->update( "pwseo_breadcrumb_date_levels_{$pt}", array_values( array_intersect( array_map( 'sanitize_key', $raw_dates ), array( 'year', 'month', 'day' ) ) ) );

			$allowed_taxes = array_map( static fn( \WP_Taxonomy $tax ): string => $tax->name, $this->get_post_type_taxonomies( $pt ) );
			$raw_taxes     = is_array( $post_data[ "pwseo_breadcrumb_taxonomies_{$pt}" ] ?? null ) ? array_filter( $post_data[ "pwseo_breadcrumb_taxonomies_{$pt}" ], 'is_string' ) : array();
			$settings->update( "pwseo_breadcrumb_taxonomies_{$pt}", array_values( array_intersect( array_map( 'sanitize_key', $raw_taxes ), $allowed_taxes ) ) );
		}
	}

	private function render_label_fields(): void {
		$fields          = array(
			'pwseo_breadcrumb_home_title'   => array( __( 'Homepage title', 'presswow-seo' ), __( 'Overrides the link text for the home breadcrumb.', 'presswow-seo' ) ),
			'pwseo_breadcrumb_search_label' => array( __( 'Search results label', 'presswow-seo' ), __( 'Used as the breadcrumb label on search results pages.', 'presswow-seo' ) ),
			'pwseo_breadcrumb_404_label'    => array( __( '404 page label', 'presswow-seo' ), __( 'Used as the breadcrumb label on 404 pages.', 'presswow-seo' ) ),
			'pwseo_breadcrumb_author_label' => array( __( 'Author archive label prefix', 'presswow-seo' ), __( 'Prepended to the author name on author archive pages (e.g. "Posts by").', 'presswow-seo' ) ),
		);
		$is_multilingual = $this->language_provider->is_multilingual();
		$default_lang    = $this->language_provider->get_active_languages()[0] ?? 'en';

		foreach ( $fields as $base => list( $label, $description ) ) {
			if ( $is_multilingual ) {
				echo '<div class="pwseo-field"><span class="pwseo-field__label">' . esc_html( $label ) . '</span><p class="pwseo-field__description">' . esc_html( $description ) . '</p>';
				Settings_UI::render_lang_tabs(
					$this->language_provider,
					function ( string $lang ) use ( $base ): void {
						echo '<input type="text" name="' . esc_attr( "{$base}_{$lang}" ) . '" class="pwseo-field__input regular-text" value="' . esc_attr( $this->get_label( $base, $lang ) ) . '">';
					}
				);
				echo '</div>';
			} else {
				Settings_UI::input(
					"{$base}_{$default_lang}",
					$label,
					$this->get_label( $base, $default_lang ),
					array(
						'id'   => 'pwseo-bc-label-' . $base,
						'desc' => $description,
					)
				);
			}
		}
	}

	private function render_post_type_fields(): void {
		$settings   = Settings_Repository::shared();
		$pages      = get_pages( array( 'sort_column' => 'menu_order, post_title' ) );
		$pages      = is_array( $pages ) ? $pages : array();
		$date_items = array(
			'year'  => array( 'Year', '' ),
			'month' => array( 'Month', '' ),
			'day'   => array( 'Day', '' ),
		);

		foreach ( Settings_UI::public_content_post_types( 'objects' ) as $pt ) {
			if ( ! $pt instanceof \WP_Post_Type ) {
				continue;
			}
			$date_levels     = array_values( array_filter( $settings->array( "pwseo_breadcrumb_date_levels_{$pt->name}" ), 'is_string' ) );
			$tax_slugs       = array_values( array_filter( $settings->array( "pwseo_breadcrumb_taxonomies_{$pt->name}" ), 'is_string' ) );
			$post_type_taxes = $this->get_post_type_taxonomies( $pt->name );

			echo '<div class="pwseo-pt-card"><div class="pwseo-pt-card__header">' . esc_html( (string) $pt->labels->singular_name ) . ' <code class="pwseo-pt-card__slug">' . esc_html( $pt->name ) . '</code></div><div class="pwseo-pt-card__body">';

			if ( 'post' === $pt->name ) {
				echo '<p class="pwseo-help-note">' . esc_html__( 'The WordPress Posts Page is used automatically as the root breadcrumb when it is set and is not the front page.', 'presswow-seo' ) . '</p>';
			} else {
				$select_id = "pwseo-bc-root-{$pt->name}";
				echo '<div class="pwseo-field"><label class="pwseo-field__label" for="' . esc_attr( $select_id ) . '">' . esc_html__( 'Root page', 'presswow-seo' ) . '</label>';
				echo '<select name="' . esc_attr( "pwseo_breadcrumb_root_page_{$pt->name}" ) . '" id="' . esc_attr( $select_id ) . '"><option value="0">' . esc_html__( '— None —', 'presswow-seo' ) . '</option>';
				if ( array() !== $pages ) {
					// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- walk_page_dropdown_tree() escapes option values and titles.
					echo walk_page_dropdown_tree( $pages, 0, array( 'selected' => absint( $settings->int( "pwseo_breadcrumb_root_page_{$pt->name}" ) ) ) );
				}
				echo '</select><p class="pwseo-help-note">' . esc_html__( 'Page to use as the parent breadcrumb for this post type.', 'presswow-seo' ) . '</p></div>';
			}

			$this->render_checklist( __( 'Date breadcrumb parts', 'presswow-seo' ), "pwseo_breadcrumb_date_levels_{$pt->name}[]", $date_items, $date_levels, __( 'Add date segments to the breadcrumb trail before the post title.', 'presswow-seo' ) );

			if ( array() !== $post_type_taxes ) {
				$tax_items = array();
				foreach ( $post_type_taxes as $tax ) {
					$tax_items[ $tax->name ] = array( (string) $tax->labels->singular_name, $tax->name );
				}
				$this->render_checklist( __( 'Include taxonomy in trail', 'presswow-seo' ), "pwseo_breadcrumb_taxonomies_{$pt->name}[]", $tax_items, $tax_slugs, __( 'Taxonomy term will appear in the trail before the post title.', 'presswow-seo' ) );
			}

			echo '</div></div>';
		}
	}

	/**
	 * @param array<string, array{0: string, 1: string}> $items    Value => [label, optional code slug].
	 * @param array<int, string>                         $selected Currently checked values.
	 */
	private function render_checklist( string $heading, string $input_name, array $items, array $selected, string $note ): void {
		echo '<div class="pwseo-field"><span class="pwseo-field__label">' . esc_html( $heading ) . '</span><ul class="pwseo-checklist">';
		foreach ( $items as $value => list( $label, $code ) ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- checked() outputs safe attribute.
			echo '<li class="pwseo-checklist__item"><label><input type="checkbox" name="' . esc_attr( $input_name ) . '" value="' . esc_attr( $value ) . '" ' . checked( in_array( $value, $selected, true ), true, false ) . '> ' . esc_html( $label );
			if ( '' !== $code ) {
				echo ' <code class="pwseo-pt-card__slug">' . esc_html( $code ) . '</code>';
			}
			echo '</label></li>';
		}
		echo '</ul><p class="pwseo-help-note">' . esc_html( $note ) . '</p></div>';
	}

	/** @return array<int, \WP_Taxonomy> */
	private function get_post_type_taxonomies( string $post_type ): array {
		return array_values(
			array_filter(
				get_object_taxonomies( $post_type, 'objects' ),
				static fn( \WP_Taxonomy $tax ): bool => $tax->public && $tax->publicly_queryable && 'post_format' !== $tax->name && ! empty( $tax->rewrite )
			)
		);
	}
}
