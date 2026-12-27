<?php
/**
 * Breadcrumbs feature.
 *
 * Registers the breadcrumb block, outputs BreadcrumbList schema,
 * and provides breadcrumb display settings.
 *
 * @package PressWOW\SEO\Features\Breadcrumbs
 */

declare( strict_types=1 );

namespace PressWOW\SEO\Features\Breadcrumbs;

use PressWOW\SEO\Contracts\Feature_Interface;
use PressWOW\SEO\Contracts\Graph_Node_Provider;
use PressWOW\SEO\Contracts\Language_Provider_Interface;
use PressWOW\SEO\Contracts\Settings_Feature_Interface;
use PressWOW\SEO\Schema\Graph_Collector;
use PressWOW\SEO\Schema\Schema_Context;
use PressWOW\SEO\Schema\Schema_Ids;
use PressWOW\SEO\Services\Breadcrumb_Service;
use PressWOW\SEO\Services\Title_Resolver;

/**
 * Breadcrumbs feature implementation.
 */
class Feature implements Feature_Interface, Settings_Feature_Interface, Graph_Node_Provider {

	/**
	 * Separator preset characters for the breadcrumb trail.
	 *
	 * @var array<string, string>
	 */
	public const SEPARATOR_PRESETS = array(
		'slash'   => '/',
		'chevron' => '›',
		'arrow'   => '→',
		'pipe'    => '|',
		'dot'     => '·',
	);

	/**
	 * Default option values.
	 *
	 * `pwseo_breadcrumb_min_visible_items` is intentionally absent: it is
	 * computed at runtime by get_min_visible_items() when no saved value exists.
	 *
	 * @var array<string, mixed>
	 */
	public const DEFAULTS = array(
		'pwseo_breadcrumb_separator'          => 'title',
		'pwseo_breadcrumb_separator_custom'   => '',
		'pwseo_breadcrumb_show_home'          => true,
		'pwseo_breadcrumb_include_current'    => true,
		'pwseo_breadcrumb_max_visible_levels' => 0,
	);

	/**
	 * Title resolver service.
	 *
	 * @var Title_Resolver|null
	 */
	private ?Title_Resolver $title_resolver = null;

	/**
	 * Breadcrumb business logic service.
	 *
	 * @var Breadcrumb_Service
	 */
	private Breadcrumb_Service $breadcrumb_service;

	/**
	 * Unified JSON-LD graph collector (injected by the feature loader).
	 *
	 * @var Graph_Collector|null
	 */
	private ?Graph_Collector $graph_collector = null;

	/**
	 * Constructor.
	 *
	 * @param Language_Provider_Interface $language_provider Language provider.
	 */
	public function __construct(
		private Language_Provider_Interface $language_provider,
	) {
		$this->breadcrumb_service = new Breadcrumb_Service( $language_provider );
	}

	/**
	 * Inject the unified graph collector (wired by Feature_Loader).
	 *
	 * @param Graph_Collector $c Graph collector.
	 * @return void
	 */
	public function set_graph_collector( Graph_Collector $c ): void {
		$this->graph_collector = $c;
	}

	/**
	 * Set the title resolver (wired by Feature_Loader).
	 *
	 * @param Title_Resolver $title_resolver Title resolver.
	 * @return void
	 */
	public function set_title_resolver( Title_Resolver $title_resolver ): void {
		$this->title_resolver = $title_resolver;
	}

	// -------------------------------------------------------------------------
	// Feature_Interface: identity.
	// -------------------------------------------------------------------------

	/**
	 * Get feature name.
	 *
	 * @return string
	 */
	public function get_name(): string {
		return __( 'Breadcrumbs', 'presswow-seo' );
	}

	/**
	 * Get a beginner-friendly description for the settings page.
	 *
	 * @return string
	 */
	public function get_description(): string {
		return __( 'Add a breadcrumb block to your pages and automatically output BreadcrumbList structured data so search engines understand your site hierarchy.', 'presswow-seo' );
	}

	// -------------------------------------------------------------------------
	// Public setting accessors (used by Breadcrumb_Service and block renderer).
	// -------------------------------------------------------------------------

	/**
	 * Get the stored separator key.
	 *
	 * @return string One of SEPARATOR_PRESETS keys, 'title', or 'custom'.
	 */
	public function get_separator(): string {
		$raw = \PressWOW\SEO\Options\Settings_Repository::shared()->get( 'pwseo_breadcrumb_separator' );

		if ( false === $raw ) {
			return (string) self::DEFAULTS['pwseo_breadcrumb_separator'];
		}

		$allowed   = array_keys( self::SEPARATOR_PRESETS );
		$allowed[] = 'title';
		$allowed[] = 'custom';

		return in_array( (string) $raw, $allowed, true )
		? (string) $raw
		: (string) self::DEFAULTS['pwseo_breadcrumb_separator'];
	}

	/**
	 * Get the resolved separator character for rendering.
	 *
	 * 'title'  → delegates to Title_Resolver to inherit the page title separator.
	 * 'custom' → returns the stored custom value.
	 * preset   → returns the matching SEPARATOR_PRESETS character.
	 *
	 * @return string
	 */
	public function get_separator_char(): string {
		$separator = $this->get_separator();

		if ( 'custom' === $separator ) {
			return \PressWOW\SEO\Options\Settings_Repository::shared()->string( 'pwseo_breadcrumb_separator_custom' );
		}

		if ( 'title' === $separator ) {
			if ( null !== $this->title_resolver ) {
				return $this->title_resolver->get_title_separator( 'title' );
			}

			// Fallback when Title_Resolver is not yet wired.
			return '›';
		}

		return self::SEPARATOR_PRESETS[ $separator ] ?? '/';
	}

	/**
	 * Whether to show the home link as the first breadcrumb item.
	 *
	 * @return bool
	 */
	public function get_show_home(): bool {
		$raw = \PressWOW\SEO\Options\Settings_Repository::shared()->get( 'pwseo_breadcrumb_show_home' );

		if ( null === $raw ) {
			return (bool) self::DEFAULTS['pwseo_breadcrumb_show_home'];
		}

		return (bool) $raw;
	}

	/**
	 * Whether to include the current page as the last breadcrumb item.
	 *
	 * @return bool
	 */
	public function get_include_current(): bool {
		$raw = \PressWOW\SEO\Options\Settings_Repository::shared()->get( 'pwseo_breadcrumb_include_current' );

		if ( null === $raw ) {
			return (bool) self::DEFAULTS['pwseo_breadcrumb_include_current'];
		}

		return (bool) $raw;
	}

	/**
	 * Maximum number of visible breadcrumb levels (0 = unlimited).
	 *
	 * @return int
	 */
	public function get_max_visible_levels(): int {
		$raw = \PressWOW\SEO\Options\Settings_Repository::shared()->get( 'pwseo_breadcrumb_max_visible_levels' );

		if ( null === $raw ) {
			return (int) self::DEFAULTS['pwseo_breadcrumb_max_visible_levels'];
		}

		return absint( $raw );
	}

	/**
	 * Minimum number of breadcrumb items needed to display the trail.
	 *
	 * Uses the user-saved value when present; otherwise returns 2 when the
	 * current page is included and 1 when it is not.
	 *
	 * @return int
	 */
	public function get_min_visible_items(): int {
		$raw = \PressWOW\SEO\Options\Settings_Repository::shared()->get( 'pwseo_breadcrumb_min_visible_items' );

		if ( null !== $raw ) {
			return absint( $raw );
		}

		return $this->get_include_current() ? 2 : 1;
	}

	/**
	 * Get a language-specific label option value.
	 *
	 * @param string $base Option name base (e.g. 'pwseo_breadcrumb_home_title').
	 * @param string $lang Language code.
	 * @return string
	 */
	public function get_label( string $base, string $lang ): string {
		return \PressWOW\SEO\Options\Settings_Repository::shared()->string( "{$base}_{$lang}" );
	}

	// -------------------------------------------------------------------------
	// Feature_Interface: hooks.
	// -------------------------------------------------------------------------

	/**
	 * Register WordPress hooks.
	 *
	 * @return void
	 */
	public function register_hooks(): void {
		add_action( 'init', array( $this, 'register_block' ) );

		if ( ! is_admin() && null !== $this->graph_collector ) {
			// Contribute the BreadcrumbList node to the unified JSON-LD graph.
			// This is decoupled from whether the visual breadcrumb block renders.
			$this->graph_collector->register_provider( $this, 40 );
		}
	}

	/**
	 * Register the breadcrumb block type.
	 *
	 * Rendering flows through blocks/breadcrumb/render.php as declared in
	 * block.json, which delegates to render_breadcrumb_block().
	 *
	 * @return void
	 */
	public function register_block(): void {
		$registry_file = PWSEO_PATH . 'generated/block-registry.php';
		if ( ! is_file( $registry_file ) ) {
			_doing_it_wrong( __METHOD__, 'The generated block registry is missing. Run scripts/generate-metadata-registries from the engineering workspace.', esc_html( PWSEO_VERSION ) );
			return;
		}

		$registry   = require $registry_file;
		$collection = is_array( $registry ) ? ( $registry['collections'][0] ?? null ) : null;
		$block      = is_array( $collection ) ? ( $collection['blocks'][0] ?? null ) : null;
		if (
			! is_array( $registry )
			|| 1 !== ( $registry['version'] ?? null )
			|| ! is_array( $collection )
			|| ! is_string( $collection['path'] ?? null )
			|| ! is_string( $collection['manifest'] ?? null )
			|| ! is_file( PWSEO_PATH . $collection['manifest'] )
			|| ! is_array( $block )
			|| 'presswow-seo/breadcrumb' !== ( $block['name'] ?? null )
			|| ! is_string( $block['directory'] ?? null )
		) {
			_doing_it_wrong( __METHOD__, 'The generated block registry is invalid. Run scripts/generate-metadata-registries from the engineering workspace.', esc_html( PWSEO_VERSION ) );
			return;
		}

		$collection_path = PWSEO_PATH . trailingslashit( $collection['path'] );
		wp_register_block_metadata_collection( $collection_path, PWSEO_PATH . $collection['manifest'] );
		$this->register_block_assets();

		register_block_type(
			$collection_path . $block['directory'],
			array(
				'editorScript' => 'pwseo-breadcrumb-block-editor',
				'style'        => 'pwseo-breadcrumb-block',
			)
		);
	}

	/**
	 * Register breadcrumb block assets using plugin URLs.
	 *
	 * WordPress resolves block.json file assets through get_block_asset_url().
	 * In wp-env test containers the default theme directory can be absent,
	 * which makes that resolver generate theme-relative URLs for plugin files.
	 *
	 * @return void
	 */
	private function register_block_assets(): void {
		$asset_file = PWSEO_PATH . 'build/breadcrumb-block/index.asset.php';
		$asset      = array(
			'dependencies' => array(),
			'version'      => PWSEO_VERSION,
		);

		if ( file_exists( $asset_file ) ) {
			$asset = require $asset_file;
			if ( ! is_array( $asset ) ) {
				$asset = array(
					'dependencies' => array(),
					'version'      => PWSEO_VERSION,
				);
			}
		}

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

		wp_register_style(
			'pwseo-breadcrumb-block',
			PWSEO_URL . 'blocks/breadcrumb/style.css',
			array(),
			PWSEO_VERSION
		);
	}

	// -------------------------------------------------------------------------
	// Graph_Node_Provider: BreadcrumbList node.
	// -------------------------------------------------------------------------

	/**
	 * Provide the BreadcrumbList node for the current request.
	 *
	 * Builds the canonical trail directly from the breadcrumb service so the
	 * structured data is always emitted, independent of whether the visual
	 * breadcrumb block is rendered or visible. Structure settings still shape
	 * the trail; display settings never affect this output.
	 *
	 * Returns an empty list on the front-page root (the trail is a single
	 * current item) or when no trail can be resolved.
	 *
	 * @param Schema_Context $context Current request context.
	 * @return array<int, array<string, mixed>>
	 */
	public function provide_nodes( Schema_Context $context ): array {
		if ( $context->is_front_page() ) {
			return array();
		}

		$trail = $this->breadcrumb_service->build_canonical_trail( array() );
		if ( null === $trail ) {
			return array();
		}

		$node = $this->build_breadcrumb_node( $trail['items'], $context );
		if ( null === $node ) {
			return array();
		}

		return array( $node );
	}

	/**
	 * Build a BreadcrumbList graph node from canonical trail items.
	 *
	 * Ellipsis items are filtered out; remaining items become ListItem entries
	 * with a 1-based position, name, and an optional item URL. The node carries
	 * a stable `@id` so the WebPage node can reference it.
	 *
	 * @param array<int, array<string, mixed>> $items   Canonical breadcrumb items.
	 * @param Schema_Context                   $context Current request context.
	 * @return array<string, mixed>|null Node array, or null when no schema items remain.
	 */
	private function build_breadcrumb_node( array $items, Schema_Context $context ): ?array {
		// Ellipsis items must never appear in schema data.
		$schema_items = array_values(
			array_filter( $items, static fn( array $item ) => empty( $item['is_ellipsis'] ) )
		);

		if ( array() === $schema_items ) {
			return null;
		}

		$list = array();
		foreach ( $schema_items as $position => $crumb ) {
			$name = (string) $crumb['label'];
			if ( '' === $name ) {
				// BreadcrumbList ListItem requires a non-empty name; fall back when
				// the source (e.g. an untitled post) has no label.
				$name = __( 'Untitled', 'presswow-seo' );
			}

			$list_item = array(
				'@type'    => 'ListItem',
				'position' => $position + 1,
				'name'     => $name,
			);

			if ( '' !== $crumb['url'] ) {
				$list_item['item'] = $crumb['url'];
			}

			$list[] = $list_item;
		}

		return array(
			'@type'           => 'BreadcrumbList',
			'@id'             => Schema_Ids::breadcrumb( $context->get_canonical_url() ),
			'itemListElement' => $list,
		);
	}

	/**
	 * Render callback for the breadcrumb block.
	 *
	 * Reads block attributes to apply per-block overrides for separator,
	 * max visible levels, and include-current. Builds the canonical trail,
	 * derives the visible trail, and returns the HTML.
	 *
	 * Schema output is no longer driven from here; the BreadcrumbList JSON-LD
	 * is always emitted through provide_nodes() into the unified graph.
	 *
	 * Returns an empty string when visibility rules suppress output.
	 *
	 * @param array<string, mixed> $attributes Block attributes.
	 * @param string               $content    Inner content (unused).
	 * @param \WP_Block            $block      Block instance (provides context).
	 * @return string Rendered HTML, or '' to suppress output.
	 */
	public function render_breadcrumb_block( array $attributes, string $content, \WP_Block $block ): string {
		$context = array();
		if ( isset( $block->context['postId'] ) ) {
			$context['postId'] = (int) $block->context['postId'];
		}

		// Resolve the include-current override directly; no global filters needed.
		$include_current_override  = (string) ( $attributes['includeCurrent'] ?? 'inherit' );
		$effective_include_current = $this->resolve_include_current( $include_current_override );

		// Use a service clone with the override pinned when not inheriting, so
		// build_canonical_trail() respects the per-block setting without touching
		// any global state.
		$service = 'inherit' !== $include_current_override
		? $this->breadcrumb_service->with_include_current( $effective_include_current )
		: $this->breadcrumb_service;

		$trail = $service->build_canonical_trail( $context );

		if ( null === $trail ) {
			return '';
		}

		// Resolve effective max visible levels.
		$max_levels_attr = (int) ( $attributes['maxVisibleLevels'] ?? 0 );
		$effective_max   = $max_levels_attr > 0 ? $max_levels_attr : $this->get_max_visible_levels();
		$min_items_raw   = \PressWOW\SEO\Options\Settings_Repository::shared()->get( 'pwseo_breadcrumb_min_visible_items' );
		$min_visible     = ( null !== $min_items_raw ) ? absint( $min_items_raw ) : ( $effective_include_current ? 2 : 1 );

		$visible_items = $this->breadcrumb_service->build_visible_trail(
			$trail['items'],
			$effective_max,
			$min_visible
		);

		if ( null === $visible_items ) {
			return '';
		}

		$separator_char = $this->resolve_separator_char( (string) ( $attributes['separatorOverride'] ?? 'inherit' ) );

		$style_attrs = array(
			'linkColor'      => (string) ( $attributes['linkColor'] ?? '' ),
			'separatorColor' => (string) ( $attributes['separatorColor'] ?? '' ),
			'currentColor'   => (string) ( $attributes['currentColor'] ?? '' ),
		);

		return $this->build_html( $visible_items, $separator_char, $style_attrs, ! $effective_include_current );
	}

	/**
	 * Resolve the effective include-current flag for a block render.
	 *
	 * @param string $override Attribute value: 'inherit', 'show', or 'hide'.
	 * @return bool
	 */
	private function resolve_include_current( string $override ): bool {
		return match ( $override ) {
			'show'  => true,
			'hide'  => false,
			default => $this->get_include_current(),
		};
	}

	/**
	 * Resolve the separator character for a block render.
	 *
	 * The separatorOverride attribute stores either a known token ('inherit',
	 * 'title', or a preset key) or a literal custom string. Any value that is
	 * not a recognised token is used verbatim as the separator character.
	 *
	 * @param string $override Attribute value.
	 * @return string
	 */
	private function resolve_separator_char( string $override ): string {
		if ( 'inherit' === $override ) {
			return $this->get_separator_char();
		}

		if ( 'title' === $override ) {
			return null !== $this->title_resolver
			? $this->title_resolver->get_title_separator( 'title' )
			: '›';
		}

		if ( isset( self::SEPARATOR_PRESETS[ $override ] ) ) {
			return self::SEPARATOR_PRESETS[ $override ];
		}

		// Any non-empty unrecognised value is a literal custom separator string.
		return '' !== $override ? $override : $this->get_separator_char();
	}

	/**
	 * Strip characters that are unsafe in a CSS custom property color value.
	 *
	 * Allows hex digits, parentheses, commas, dots, spaces, slashes, hyphens,
	 * and alphanumeric characters covering all valid CSS color functions.
	 *
	 * @param string $value Raw color value from block attributes.
	 * @return string Sanitized value.
	 */
	private function sanitize_color_value( string $value ): string {
		return preg_replace( '/[^a-zA-Z0-9#().,% \/\-]/', '', $value ) ?? '';
	}

	/**
	 * Build the breadcrumb HTML from a visible items list.
	 *
	 * Markup: <nav aria-label="Breadcrumb"><ol> … </ol></nav>.
	 * Items with is_link=true render as <a>; current item renders as plain text.
	 * Ellipsis items have aria-hidden="true" and the --ellipsis modifier.
	 * Separators are rendered after each item except the last.
	 *
	 * @param array<int, array<string, mixed>> $items                    Visible breadcrumb items.
	 * @param string                           $separator_char           Separator character.
	 * @param array<string, mixed>             $style_attrs              Optional block color overrides.
	 * @param bool                             $show_trailing_separator  Whether to render the final separator.
	 * @return string Escaped HTML.
	 */
	private function build_html( array $items, string $separator_char, array $style_attrs = array(), bool $show_trailing_separator = false ): string {
		$wrapper_classes = array( 'pwseo-breadcrumb' );
		$wrapper_extra   = array(
			'aria-label' => __( 'Breadcrumb', 'presswow-seo' ),
		);

		$style_parts     = array();
		$link_color      = $this->sanitize_color_value( (string) ( $style_attrs['linkColor'] ?? '' ) );
		$separator_color = $this->sanitize_color_value( (string) ( $style_attrs['separatorColor'] ?? '' ) );
		$current_color   = $this->sanitize_color_value( (string) ( $style_attrs['currentColor'] ?? '' ) );

		if ( '' !== $link_color ) {
			$this->append_css_variable( $style_parts, 'link-color', $link_color );
		}
		if ( '' !== $separator_color ) {
			$this->append_css_variable( $style_parts, 'separator-color', $separator_color );
		}
		if ( '' !== $current_color ) {
			$this->append_css_variable( $style_parts, 'current-color', $current_color );
		}

		$wrapper_extra['class'] = implode( ' ', $wrapper_classes );
		if ( ! empty( $style_parts ) ) {
			$wrapper_extra['style'] = implode( ';', $style_parts ) . ';';
		}

		$block_attrs = get_block_wrapper_attributes( $wrapper_extra );
		$last_index  = count( $items ) - 1;
		$list_items  = '';

		foreach ( $items as $index => $item ) {
			$label       = (string) ( $item['label'] ?? '' );
			$url         = (string) ( $item['url'] ?? '' );
			$is_current  = (bool) ( $item['is_current'] ?? false );
			$is_link     = (bool) ( $item['is_link'] ?? false );
			$is_ellipsis = (bool) ( $item['is_ellipsis'] ?? false );
			$is_last     = $index === $last_index;

			$item_class = 'pwseo-breadcrumb__item';
			if ( $is_ellipsis ) {
				$item_class .= ' pwseo-breadcrumb__item--ellipsis';
			} elseif ( $is_current ) {
				$item_class .= ' pwseo-breadcrumb__item--current';
			}

			$aria_attrs = '';
			if ( $is_ellipsis ) {
				$aria_attrs = ' aria-hidden="true"';
			} elseif ( $is_current ) {
				$aria_attrs = ' aria-current="page"';
			}

			if ( $is_link ) {
				$label_html = sprintf(
					'<a href="%s" class="pwseo-breadcrumb__link">%s</a>',
					esc_url( $url ),
					esc_html( $label )
				);
			} else {
				$label_html = sprintf(
					'<span class="pwseo-breadcrumb__label">%s</span>',
					esc_html( $label )
				);
			}

			$separator_html = ( $is_last && ! $show_trailing_separator )
			? ''
			: sprintf(
				'<span class="pwseo-breadcrumb__separator" aria-hidden="true">%s</span>',
				esc_html( $separator_char )
			);

			$list_items .= sprintf(
				'<li class="%s"%s>%s%s</li>',
				esc_attr( $item_class ),
				$aria_attrs,
				$label_html,
				$separator_html
			);
		}

		return sprintf(
			'<nav %s><ol class="pwseo-breadcrumb__list">%s</ol></nav>',
			$block_attrs,
			$list_items
		);
	}

	/**
	 * Append a CSS custom property declaration to the wrapper style list.
	 *
	 * @param array<int, string> $style_parts Existing style declarations.
	 * @param string             $name        CSS custom property suffix.
	 * @param string             $value       Sanitized CSS value.
	 * @return void
	 */
	private function append_css_variable( array &$style_parts, string $name, string $value ): void {
		if ( '' === $value ) {
			return;
		}

		$style_parts[] = sprintf( '--pwseo-breadcrumb-%s:%s', $name, $value );
	}

	// -------------------------------------------------------------------------
	// Feature_Interface: settings.
	// -------------------------------------------------------------------------

	/**
	 * Render the settings form content.
	 *
	 * @return void
	 */
	public function render_settings(): void {
		$separator        = $this->get_separator();
		$separator_custom = \PressWOW\SEO\Options\Settings_Repository::shared()->string( 'pwseo_breadcrumb_separator_custom' );
		$show_home        = $this->get_show_home();
		$include_current  = $this->get_include_current();
		$max_levels       = $this->get_max_visible_levels();
		$min_items_raw    = \PressWOW\SEO\Options\Settings_Repository::shared()->get( 'pwseo_breadcrumb_min_visible_items' );
		$min_items_val    = null !== $min_items_raw ? (string) absint( $min_items_raw ) : '';
		$min_items_ph     = $include_current ? '2' : '1';
		$languages        = $this->language_provider->get_active_languages();
		$is_multilingual  = $this->language_provider->is_multilingual();
		?>

		<!-- ---- General --------------------------------------------------------- -->
		<div class="pwseo-section-heading">
		<?php esc_html_e( 'General', 'presswow-seo' ); ?>
		</div>

		<!-- Separator picker -->
		<div class="pwseo-field">
			<span class="pwseo-field__label"><?php esc_html_e( 'Separator', 'presswow-seo' ); ?></span>
			<div class="pwseo-separator-options">
		<?php foreach ( self::SEPARATOR_PRESETS as $key => $char ) : ?>
					<span class="pwseo-separator-option">
						<input
							type="radio"
							name="pwseo_breadcrumb_separator"
							id="pwseo-bc-sep-<?php echo esc_attr( $key ); ?>"
							value="<?php echo esc_attr( $key ); ?>"
			<?php checked( $separator, $key ); ?>
						>
						<label for="pwseo-bc-sep-<?php echo esc_attr( $key ); ?>"><?php echo esc_html( $char ); ?></label>
					</span>
				<?php endforeach; ?>
				<span class="pwseo-separator-option">
					<input
						type="radio"
						name="pwseo_breadcrumb_separator"
						id="pwseo-bc-sep-title"
						value="title"
		<?php checked( $separator, 'title' ); ?>
					>
					<label for="pwseo-bc-sep-title"><?php esc_html_e( 'Same as title', 'presswow-seo' ); ?></label>
				</span>
				<span class="pwseo-separator-custom">
					<input
						type="radio"
						name="pwseo_breadcrumb_separator"
						id="pwseo-bc-sep-custom"
						value="custom"
		<?php checked( $separator, 'custom' ); ?>
					>
					<label for="pwseo-bc-sep-custom"><?php esc_html_e( 'Custom:', 'presswow-seo' ); ?></label>
					<input
						type="text"
						name="pwseo_breadcrumb_separator_custom"
						value="<?php echo esc_attr( $separator_custom ); ?>"
						maxlength="10"
					>
				</span>
			</div>
		</div>

		<!-- Show home -->
		<div class="pwseo-field">
			<label class="pwseo-field__label">
				<input
					type="checkbox"
					name="pwseo_breadcrumb_show_home"
					value="1"
		<?php checked( $show_home ); ?>
				>
		<?php esc_html_e( 'Show home link', 'presswow-seo' ); ?>
			</label>
		</div>

		<!-- Include current -->
		<div class="pwseo-field">
			<label class="pwseo-field__label">
				<input
					type="checkbox"
					name="pwseo_breadcrumb_include_current"
					value="1"
		<?php checked( $include_current ); ?>
				>
		<?php esc_html_e( 'Include current page as last item', 'presswow-seo' ); ?>
			</label>
		</div>

		<!-- Max visible levels -->
		<div class="pwseo-field">
			<label class="pwseo-field__label" for="pwseo-bc-max-levels">
		<?php esc_html_e( 'Maximum visible levels', 'presswow-seo' ); ?>
			</label>
			<input
				type="number"
				id="pwseo-bc-max-levels"
				name="pwseo_breadcrumb_max_visible_levels"
				class="pwseo-field__input small-text"
				value="<?php echo esc_attr( (string) $max_levels ); ?>"
				min="0"
				step="1"
			>
			<p class="pwseo-field__description">
		<?php esc_html_e( 'Collapse the trail with an ellipsis when it exceeds this many levels. Set to 0 for no limit.', 'presswow-seo' ); ?>
			</p>
		</div>

		<!-- Min visible items -->
		<div class="pwseo-field">
			<label class="pwseo-field__label" for="pwseo-bc-min-items">
		<?php esc_html_e( 'Minimum items to display', 'presswow-seo' ); ?>
			</label>
			<input
				type="number"
				id="pwseo-bc-min-items"
				name="pwseo_breadcrumb_min_visible_items"
				class="pwseo-field__input small-text"
				value="<?php echo esc_attr( $min_items_val ); ?>"
				min="1"
				step="1"
				placeholder="<?php echo esc_attr( $min_items_ph ); ?>"
			>
			<p class="pwseo-field__description">
		<?php esc_html_e( 'Hide the trail when it contains fewer items than this. Leave empty to use the automatic default.', 'presswow-seo' ); ?>
			</p>
		</div>

		<hr class="pwseo-divider">

		<!-- ---- Labels (per language) ------------------------------------------ -->
		<div class="pwseo-section-heading">
		<?php esc_html_e( 'Labels', 'presswow-seo' ); ?>
		</div>

		<?php $this->render_label_fields( $languages, $is_multilingual ); ?>

		<hr class="pwseo-divider">

		<!-- ---- Post Types ------------------------------------------------------ -->
		<div class="pwseo-section-heading">
		<?php esc_html_e( 'Post Types', 'presswow-seo' ); ?>
		</div>

		<p class="pwseo-field__description">
		<?php esc_html_e( 'Configure how each public post type appears in the breadcrumb trail.', 'presswow-seo' ); ?>
		</p>

		<?php $this->render_post_type_fields(); ?>
		<?php
	}

	/**
	 * Save settings from POST data.
	 *
	 * @param array<string, mixed> $post_data POST data.
	 * @return void
	 */
	public function save_settings( array $post_data ): void {

		// Separator — allow-listed.
		$sep_keys   = array_keys( self::SEPARATOR_PRESETS );
		$sep_keys[] = 'title';
		$sep_keys[] = 'custom';
		$separator  = is_string( $post_data['pwseo_breadcrumb_separator'] ?? null ) ? sanitize_text_field( $post_data['pwseo_breadcrumb_separator'] ) : '';
		if ( in_array( $separator, $sep_keys, true ) ) {
			\PressWOW\SEO\Options\Settings_Repository::shared()->update( 'pwseo_breadcrumb_separator', $separator );
		}

		$separator_custom = is_string( $post_data['pwseo_breadcrumb_separator_custom'] ?? null ) ? sanitize_text_field( $post_data['pwseo_breadcrumb_separator_custom'] ) : '';
		\PressWOW\SEO\Options\Settings_Repository::shared()->update(
			'pwseo_breadcrumb_separator_custom',
			$separator_custom
		);

		// Boolean flags — unchecked checkboxes are absent from POST, so use isset().
		\PressWOW\SEO\Options\Settings_Repository::shared()->update( 'pwseo_breadcrumb_show_home', isset( $post_data['pwseo_breadcrumb_show_home'] ) ? '1' : '0' );
		\PressWOW\SEO\Options\Settings_Repository::shared()->update( 'pwseo_breadcrumb_include_current', isset( $post_data['pwseo_breadcrumb_include_current'] ) ? '1' : '0' );

		// Numeric settings.
		$max_levels = is_scalar( $post_data['pwseo_breadcrumb_max_visible_levels'] ?? null ) ? absint( (string) $post_data['pwseo_breadcrumb_max_visible_levels'] ) : 0;
		\PressWOW\SEO\Options\Settings_Repository::shared()->update(
			'pwseo_breadcrumb_max_visible_levels',
			$max_levels
		);

		// Min visible items — delete the option to restore automatic default when left empty.
		$min_raw = is_scalar( $post_data['pwseo_breadcrumb_min_visible_items'] ?? null ) ? trim( (string) $post_data['pwseo_breadcrumb_min_visible_items'] ) : '';
		if ( '' !== $min_raw ) {
			\PressWOW\SEO\Options\Settings_Repository::shared()->update( 'pwseo_breadcrumb_min_visible_items', absint( $min_raw ) );
		} else {
			\PressWOW\SEO\Options\Settings_Repository::shared()->delete( 'pwseo_breadcrumb_min_visible_items' );
		}

		// Language labels.
		$languages   = $this->language_provider->get_active_languages();
		$label_bases = array(
			'pwseo_breadcrumb_home_title',
			'pwseo_breadcrumb_search_label',
			'pwseo_breadcrumb_404_label',
			'pwseo_breadcrumb_author_label',
		);
		foreach ( $label_bases as $base ) {
			foreach ( $languages as $lang ) {
				$key = "{$base}_{$lang}";
				$val = is_string( $post_data[ $key ] ?? null ) ? sanitize_text_field( $post_data[ $key ] ) : '';
				\PressWOW\SEO\Options\Settings_Repository::shared()->update( $key, $val );
			}
		}

		// Per-post-type settings.
		$post_types = get_post_types( array( 'public' => true ), 'names' );
		foreach ( $post_types as $pt ) {
			if ( 'attachment' === $pt ) {
				continue;
			}

			// Root page (not applicable to the built-in 'post' type).
			if ( 'post' !== $pt ) {
				$root_page = is_scalar( $post_data[ "pwseo_breadcrumb_root_page_{$pt}" ] ?? null ) ? absint( (string) $post_data[ "pwseo_breadcrumb_root_page_{$pt}" ] ) : 0;
				\PressWOW\SEO\Options\Settings_Repository::shared()->update(
					"pwseo_breadcrumb_root_page_{$pt}",
					$root_page
				);
			}

			// Date levels — intersect against allow-list after sanitizing keys.
			$raw_dates   = is_array( $post_data[ "pwseo_breadcrumb_date_levels_{$pt}" ] ?? null ) ? array_filter( $post_data[ "pwseo_breadcrumb_date_levels_{$pt}" ], 'is_string' ) : array();
			$clean_dates = array_values(
				array_intersect(
					array_map( 'sanitize_key', $raw_dates ),
					array( 'year', 'month', 'day' )
				)
			);
			\PressWOW\SEO\Options\Settings_Repository::shared()->update( "pwseo_breadcrumb_date_levels_{$pt}", $clean_dates );

			// Taxonomies — intersect against the public, assigned, archive-capable list.
			$allowed_taxes = array();
			foreach ( $this->get_post_type_taxonomies( $pt ) as $tax ) {
				$allowed_taxes[] = $tax->name;
			}
			$raw_taxes   = is_array( $post_data[ "pwseo_breadcrumb_taxonomies_{$pt}" ] ?? null ) ? array_filter( $post_data[ "pwseo_breadcrumb_taxonomies_{$pt}" ], 'is_string' ) : array();
			$clean_taxes = array_values(
				array_intersect(
					array_map( 'sanitize_key', $raw_taxes ),
					$allowed_taxes
				)
			);
			\PressWOW\SEO\Options\Settings_Repository::shared()->update( "pwseo_breadcrumb_taxonomies_{$pt}", $clean_taxes );
		}
	}

	// -------------------------------------------------------------------------
	// Private rendering helpers.
	// -------------------------------------------------------------------------

	/**
	 * Render the per-language label fields (homepage title, search, 404, author).
	 *
	 * @param array<string> $languages   Active language codes.
	 * @param bool          $is_multilingual Whether Polylang/WPML is active.
	 * @return void
	 */
	private function render_label_fields( array $languages, bool $is_multilingual ): void {
		$label_fields = array(
			'pwseo_breadcrumb_home_title'   => __( 'Homepage title', 'presswow-seo' ),
			'pwseo_breadcrumb_search_label' => __( 'Search results label', 'presswow-seo' ),
			'pwseo_breadcrumb_404_label'    => __( '404 page label', 'presswow-seo' ),
			'pwseo_breadcrumb_author_label' => __( 'Author archive label prefix', 'presswow-seo' ),
		);

		$label_descriptions = array(
			'pwseo_breadcrumb_home_title'   => __( 'Overrides the link text for the home breadcrumb.', 'presswow-seo' ),
			'pwseo_breadcrumb_search_label' => __( 'Used as the breadcrumb label on search results pages.', 'presswow-seo' ),
			'pwseo_breadcrumb_404_label'    => __( 'Used as the breadcrumb label on 404 pages.', 'presswow-seo' ),
			'pwseo_breadcrumb_author_label' => __( 'Prepended to the author name on author archive pages (e.g. "Posts by").', 'presswow-seo' ),
		);

		if ( $is_multilingual ) {
			foreach ( $label_fields as $option_base => $label ) :
				?>
				<div class="pwseo-field">
					<span class="pwseo-field__label"><?php echo esc_html( $label ); ?></span>
					<p class="pwseo-field__description"><?php echo esc_html( $label_descriptions[ $option_base ] ); ?></p>
					<div class="pwseo-lang-tabs">
				<?php foreach ( $languages as $index => $lang ) : ?>
							<button
								type="button"
								class="pwseo-lang-tab <?php echo 0 === $index ? 'pwseo-lang-tab--active' : ''; ?>"
								data-lang="<?php echo esc_attr( $lang ); ?>"
							>
					<?php
					$flag = $this->language_provider->get_language_flag( $lang );
					if ( $flag ) :
						?>
									<img
										src="<?php echo esc_url( $flag ); ?>"
										alt=""
										class="pwseo-lang-tab__flag"
										width="16"
										height="11"
									>
								<?php endif; ?>
					<?php echo esc_html( strtoupper( $lang ) ); ?>
							</button>
						<?php endforeach; ?>
					</div>
					<div class="pwseo-lang-panels">
				<?php foreach ( $languages as $index => $lang ) : ?>
							<div
								class="pwseo-lang-panel <?php echo 0 === $index ? 'pwseo-lang-panel--active' : ''; ?>"
								data-lang="<?php echo esc_attr( $lang ); ?>"
							>
								<input
									type="text"
									name="<?php echo esc_attr( "{$option_base}_{$lang}" ); ?>"
									class="pwseo-field__input regular-text"
									value="<?php echo esc_attr( $this->get_label( $option_base, $lang ) ); ?>"
								>
							</div>
						<?php endforeach; ?>
					</div>
				</div>
				<?php
			endforeach;
		} else {
			$lang = $languages[0] ?? 'en';
			foreach ( $label_fields as $option_base => $label ) :
				$field_id = 'pwseo-bc-label-' . esc_attr( $option_base );
				?>
				<div class="pwseo-field">
					<label class="pwseo-field__label" for="<?php echo esc_attr( $field_id ); ?>">
				<?php echo esc_html( $label ); ?>
					</label>
					<input
						type="text"
						id="<?php echo esc_attr( $field_id ); ?>"
						name="<?php echo esc_attr( "{$option_base}_{$lang}" ); ?>"
						class="pwseo-field__input regular-text"
						value="<?php echo esc_attr( $this->get_label( $option_base, $lang ) ); ?>"
					>
					<p class="pwseo-field__description"><?php echo esc_html( $label_descriptions[ $option_base ] ); ?></p>
				</div>
				<?php
			endforeach;
		}
	}

	/**
	 * Render per-post-type configuration cards.
	 *
	 * @return void
	 */
	private function render_post_type_fields(): void {
		$post_types = get_post_types( array( 'public' => true ), 'objects' );

		foreach ( $post_types as $post_type ) {
			if ( 'attachment' === $post_type->name ) {
				continue;
			}

			$root_page_id    = \PressWOW\SEO\Options\Settings_Repository::shared()->int( "pwseo_breadcrumb_root_page_{$post_type->name}" );
			$date_levels     = $this->get_saved_array( "pwseo_breadcrumb_date_levels_{$post_type->name}" );
			$tax_slugs       = $this->get_saved_array( "pwseo_breadcrumb_taxonomies_{$post_type->name}" );
			$post_type_taxes = $this->get_post_type_taxonomies( $post_type->name );
			?>
			<div class="pwseo-pt-card">
				<div class="pwseo-pt-card__header">
			<?php echo esc_html( $post_type->labels->singular_name ); ?>
					<code class="pwseo-pt-card__slug"><?php echo esc_html( $post_type->name ); ?></code>
				</div>
				<div class="pwseo-pt-card__body">

			<?php if ( 'post' === $post_type->name ) : ?>
						<p class="pwseo-help-note">
				<?php
				esc_html_e(
					'The WordPress Posts Page is used automatically as the root breadcrumb when it is set and is not the front page.',
					'presswow-seo'
				);
				?>
						</p>
					<?php else : ?>
						<div class="pwseo-field">
							<label
								class="pwseo-field__label"
								for="pwseo-bc-root-<?php echo esc_attr( $post_type->name ); ?>"
							>
						<?php esc_html_e( 'Root page', 'presswow-seo' ); ?>
							</label>
						<?php
						wp_dropdown_pages(
							array(
								'name'              => esc_attr( "pwseo_breadcrumb_root_page_{$post_type->name}" ),
								'id'                => esc_attr( "pwseo-bc-root-{$post_type->name}" ),
								'show_option_none'  => esc_html__( '— None —', 'presswow-seo' ),
								'option_none_value' => '0',
								'selected'          => absint( $root_page_id ),
							)
						);
						?>
							<p class="pwseo-help-note">
						<?php esc_html_e( 'Page to use as the parent breadcrumb for this post type.', 'presswow-seo' ); ?>
							</p>
						</div>
					<?php endif; ?>

					<!-- Date breadcrumb parts -->
					<div class="pwseo-field">
						<span class="pwseo-field__label"><?php esc_html_e( 'Date breadcrumb parts', 'presswow-seo' ); ?></span>
						<ul class="pwseo-checklist">
			<?php foreach ( array( 'year', 'month', 'day' ) as $part ) : ?>
								<li class="pwseo-checklist__item">
									<label>
										<input
											type="checkbox"
											name="pwseo_breadcrumb_date_levels_<?php echo esc_attr( $post_type->name ); ?>[]"
											value="<?php echo esc_attr( $part ); ?>"
				<?php checked( in_array( $part, $date_levels, true ) ); ?>
										>
				<?php echo esc_html( ucfirst( $part ) ); ?>
									</label>
								</li>
							<?php endforeach; ?>
						</ul>
						<p class="pwseo-help-note">
			<?php esc_html_e( 'Add date segments to the breadcrumb trail before the post title.', 'presswow-seo' ); ?>
						</p>
					</div>

			<?php if ( ! empty( $post_type_taxes ) ) : ?>
					<!-- Taxonomy trail options -->
					<div class="pwseo-field">
						<span class="pwseo-field__label"><?php esc_html_e( 'Include taxonomy in trail', 'presswow-seo' ); ?></span>
						<ul class="pwseo-checklist">
				<?php foreach ( $post_type_taxes as $tax ) : ?>
								<li class="pwseo-checklist__item">
									<label>
										<input
											type="checkbox"
											name="pwseo_breadcrumb_taxonomies_<?php echo esc_attr( $post_type->name ); ?>[]"
											value="<?php echo esc_attr( $tax->name ); ?>"
					<?php checked( in_array( $tax->name, $tax_slugs, true ) ); ?>
										>
					<?php echo esc_html( $tax->labels->singular_name ); ?>
										<code class="pwseo-pt-card__slug"><?php echo esc_html( $tax->name ); ?></code>
									</label>
								</li>
							<?php endforeach; ?>
						</ul>
						<p class="pwseo-help-note">
				<?php esc_html_e( 'Taxonomy term will appear in the trail before the post title.', 'presswow-seo' ); ?>
						</p>
					</div>
					<?php endif; ?>

				</div>
			</div>
			<?php
		}
	}

	// -------------------------------------------------------------------------
	// Private helpers.
	// -------------------------------------------------------------------------

	/**
	 * Get a saved array option, returning an empty array when missing or invalid.
	 *
	 * @param string $option_key Option name.
	 * @return array<string>
	 */
	private function get_saved_array( string $option_key ): array {
		$value = \PressWOW\SEO\Options\Settings_Repository::shared()->array( $option_key );

		return array_values( array_filter( $value, 'is_string' ) );
	}

	/**
	 * Get public, archive-capable taxonomies assigned to a post type.
	 *
	 * Only includes taxonomies that are public, publicly queryable, have rewrite
	 * rules (i.e. expose archive-style URLs), and are not post_format.
	 *
	 * @param string $post_type Post type name.
	 * @return array<\WP_Taxonomy>
	 */
	private function get_post_type_taxonomies( string $post_type ): array {
		$taxonomies = get_object_taxonomies( $post_type, 'objects' );
		$result     = array();

		foreach ( $taxonomies as $tax ) {
			if ( ! $tax->public || ! $tax->publicly_queryable ) {
				continue;
			}
			if ( 'post_format' === $tax->name ) {
				continue;
			}
			if ( empty( $tax->rewrite ) ) {
				continue;
			}
			$result[] = $tax;
		}

		return $result;
	}
}
