<?php
/**
 * Per-Post Schema feature.
 *
 * Allows editors to assign structured data types to individual posts
 * with type-specific fields and JSON-LD output.
 *
 * @package PressWOW\SEO\Features\SchemaPost
 */

declare( strict_types=1 );

namespace PressWOW\SEO\Features\SchemaPost;

use PressWOW\SEO\Contracts\Admin_Feature_Interface;
use PressWOW\SEO\Contracts\Feature_Interface;
use PressWOW\SEO\Contracts\Graph_Node_Provider;
use PressWOW\SEO\Contracts\Language_Provider_Interface;
use PressWOW\SEO\Schema\Graph_Collector;
use PressWOW\SEO\Schema\Schema_Context;

/**
 * Per-Post Schema feature implementation.
 */
class Feature implements Feature_Interface, Admin_Feature_Interface, Graph_Node_Provider {

	/**
	 * Details FAQ service, wired by Feature_Loader after construction.
	 *
	 * @var \PressWOW\SEO\Services\Details_FAQ_Service|null
	 */
	private ?\PressWOW\SEO\Services\Details_FAQ_Service $details_faq_service = null;

	/**
	 * Shared graph collector this feature registers itself with.
	 *
	 * @var Graph_Collector|null
	 */
	private ?Graph_Collector $graph_collector = null;

	/**
	 * Rich schema graph node builder.
	 *
	 * @var Rich_Schema_Builder
	 */
	private Rich_Schema_Builder $schema_builder;

	/**
	 * Constructor.
	 *
	 * @param Language_Provider_Interface $language_provider Language provider.
	 */
	public function __construct(
		private Language_Provider_Interface $language_provider,
	) {
		$this->schema_builder = new Rich_Schema_Builder();
	}

	/**
	 * Receive the Details FAQ service wired by Feature_Loader.
	 *
	 * @param \PressWOW\SEO\Services\Details_FAQ_Service $service Details FAQ service.
	 * @return void
	 */
	public function set_details_faq_service( \PressWOW\SEO\Services\Details_FAQ_Service $service ): void {
		$this->details_faq_service = $service;
	}

	/**
	 * Inject the shared graph collector.
	 *
	 * @param Graph_Collector $collector Shared request-scoped graph collector.
	 * @return void
	 */
	public function set_graph_collector( Graph_Collector $collector ): void {
		$this->graph_collector = $collector;
	}

	/**
	 * Get feature name.
	 *
	 * @return string
	 */
	public function get_name(): string {
		return __( 'Schema Types (Rich)', 'presswow-seo' );
	}

	/**
	 * Get a beginner-friendly description for the settings page.
	 *
	 * @return string
	 */
	public function get_description(): string {
		return '';
	}

	/**
	 * Register hooks (runs on all requests including REST).
	 *
	 * @return void
	 */
	public function register_hooks(): void {
		add_action( 'init', array( $this, 'register_meta' ) );
		add_action( 'save_post', array( $this, 'handle_save_post' ), 20, 2 );

		// Bulk editor integration.
		add_filter( 'pwbulk_register_fields', array( $this, 'register_bulk_fields' ), 10, 2 );

		// Frontend JSON-LD output: contribute rich-type + FAQ nodes to the unified graph.
		if ( is_admin() ) {
			return;
		}

		if ( null !== $this->graph_collector ) {
			$this->graph_collector->register_provider( $this, 60 );
		}
	}

	/**
	 * Register admin-only hooks (sidebar data).
	 *
	 * @return void
	 */
	public function register_admin_hooks(): void {
		add_action( 'enqueue_block_editor_assets', array( $this, 'localize_sidebar_data' ), 20 );
		add_action( 'load-post.php', array( $this, 'maybe_normalize_post_schema_data' ) );
	}

	// -------------------------------------------------------------------------
	// Post Meta Registration
	// -------------------------------------------------------------------------

	/**
	 * Register post meta fields for REST API / Gutenberg access.
	 *
	 * @return void
	 */
	public function register_meta(): void {
		$auth_callback = static function ( mixed $allowed, mixed $meta_key, mixed $object_id ): bool {
			unset( $allowed, $meta_key );

			if ( is_numeric( $object_id ) && (int) $object_id > 0 ) {
				return current_user_can( 'edit_post', (int) $object_id );
			}

			return current_user_can( 'edit_posts' );
		};

		register_post_meta(
			'',
			'_pwseo_schema_type',
			array(
				'type'              => 'string',
				'single'            => true,
				'show_in_rest'      => true,
				'sanitize_callback' => 'sanitize_text_field',
				'auth_callback'     => $auth_callback,
				'default'           => '',
			)
		);

		register_post_meta(
			'',
			'_pwseo_schema_types',
			array(
				'type'              => 'array',
				'single'            => true,
				'show_in_rest'      => array(
					'schema' => array(
						'type'  => 'array',
						'items' => array( 'type' => 'string' ),
					),
				),
				'sanitize_callback' => array( $this, 'sanitize_schema_types' ),
				'auth_callback'     => $auth_callback,
				'default'           => array(),
			)
		);

		register_post_meta(
			'',
			'_pwseo_schema_data',
			array(
				'type'              => 'object',
				'single'            => true,
				'show_in_rest'      => array(
					'schema' => array(
						'type'                 => 'object',
						'additionalProperties' => array(
							'type'                 => 'object',
							'additionalProperties' => array(
								'anyOf' => array(
									array( 'type' => 'string' ),
									array( 'type' => 'number' ),
									array( 'type' => 'boolean' ),
									array(
										'type'  => 'array',
										'items' => array(
											'type' => 'object',
											'additionalProperties' => array(
												'type' => 'string',
											),
										),
									),
								),
							),
						),
					),
				),
				'sanitize_callback' => array( $this, 'sanitize_schema_data' ),
				'auth_callback'     => $auth_callback,
				'default'           => array(),
			)
		);

		// Author source per-post override.
		register_post_meta(
			'',
			'_pwseo_schema_author_source',
			array(
				'type'              => 'string',
				'single'            => true,
				'show_in_rest'      => true,
				'sanitize_callback' => 'sanitize_text_field',
				'auth_callback'     => $auth_callback,
				'default'           => '',
			)
		);

		// Custom author fields (per-post, used when source = 'custom').
		$author_string_args = array(
			'type'              => 'string',
			'single'            => true,
			'show_in_rest'      => true,
			'sanitize_callback' => 'sanitize_text_field',
			'auth_callback'     => $auth_callback,
			'default'           => '',
		);

		register_post_meta( '', '_pwseo_schema_author_name', $author_string_args );

		register_post_meta(
			'',
			'_pwseo_schema_author_url',
			array_merge(
				$author_string_args,
				array(
					'sanitize_callback' => 'esc_url_raw',
				)
			)
		);

		register_post_meta(
			'',
			'_pwseo_schema_author_image',
			array_merge(
				$author_string_args,
				array(
					'sanitize_callback' => 'esc_url_raw',
				)
			)
		);
	}

	/**
	 * Sanitize schema data object.
	 *
	 * @param mixed $value Raw value.
	 * @return array<string, mixed> Sanitized data.
	 */
	public function sanitize_schema_data( mixed $value ): array {
		if ( ! is_array( $value ) ) {
			return array();
		}

		return Schema_Type_Catalog::normalize_schema_data( $value );
	}

	/**
	 * Normalize previously saved schema data when editing an existing post.
	 *
	 * This repairs values stored with lowercased type/field keys so Gutenberg
	 * can load them again after the save-path fix.
	 *
	 * @return void
	 */
	public function maybe_normalize_post_schema_data(): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$raw_post_id = $_GET['post'] ?? null;
		$post_id     = is_scalar( $raw_post_id ) ? absint( wp_unslash( (string) $raw_post_id ) ) : 0;

		if ( 0 === $post_id ) {
			return;
		}

		if ( ! current_user_can( 'edit_post', $post_id ) ) {
			return;
		}

		$stored_data = get_post_meta( $post_id, '_pwseo_schema_data', true );

		if ( ! is_array( $stored_data ) || empty( $stored_data ) ) {
			return;
		}

		$normalized_data = Schema_Type_Catalog::normalize_schema_data( $stored_data );

		if ( $normalized_data !== $stored_data ) {
			update_post_meta( $post_id, '_pwseo_schema_data', wp_slash( $normalized_data ) );
		}
	}

	/**
	 * Sanitize schema types array.
	 *
	 * @param mixed $value Raw value.
	 * @return array<int, string> Sanitized type slugs.
	 */
	public function sanitize_schema_types( mixed $value ): array {
		if ( ! is_array( $value ) ) {
			return array();
		}

		return array_values(
			array_filter(
				array_map( 'sanitize_text_field', $value ),
				static fn( string $t ): bool => Schema_Type_Catalog::has( $t )
			)
		);
	}

	// -------------------------------------------------------------------------
	// Type Resolution
	// -------------------------------------------------------------------------

	/**
	 * Get schema types that are enabled in settings.
	 *
	 * @return array<string, array<string, mixed>> Filtered Schema_Type_Catalog::TYPES.
	 */
	public function get_enabled_types(): array {
		$enabled = \PressWOW\SEO\Options\Settings_Repository::shared()->array( 'pwseo_schema_post_enabled', array( 'Product', 'Event' ) );

		if ( empty( $enabled ) ) {
			return array();
		}

		return array_intersect_key( Schema_Type_Catalog::TYPES, array_flip( $enabled ) );
	}

	/**
	 * Get the default schema type for a post type.
	 *
	 * @param string $post_type Post type name.
	 * @return string Schema type slug or '' for none.
	 */
	public function get_default_type( string $post_type ): string {
		$default = \PressWOW\SEO\Options\Settings_Repository::shared()->string( "pwseo_schema_post_default_{$post_type}" );
		$enabled = $this->get_enabled_types();

		if ( '' !== $default && isset( $enabled[ $default ] ) ) {
			return $default;
		}

		return '';
	}

	/**
	 * Resolve the effective schema type for a post.
	 *
	 * Priority: per-post override > post-type default > '' (none).
	 *
	 * @param int $post_id Post ID.
	 * @return string Schema type slug or ''.
	 */
	public function resolve_schema_type( int $post_id ): string {
		$per_post = (string) get_post_meta( $post_id, '_pwseo_schema_type', true );

		if ( '' !== $per_post ) {
			// Validate it exists in the full type list (graceful degradation).
			if ( Schema_Type_Catalog::has( $per_post ) ) {
				return $per_post;
			}
			return '';
		}

		$post_type = get_post_type( $post_id );
		if ( ! $post_type ) {
			return '';
		}

		return $this->get_default_type( $post_type );
	}

	/**
	 * Resolve the effective schema types for a post.
	 *
	 * Priority: per-post types array > post-type default > empty.
	 *
	 * @param int $post_id Post ID.
	 * @return array<int, string> Schema type slugs.
	 */
	private function resolve_schema_types( int $post_id ): array {
		$types = (array) get_post_meta( $post_id, '_pwseo_schema_types', true );
		$types = array_filter( $types );

		if ( ! empty( $types ) ) {
			return array_values(
				array_filter(
					$types,
					static fn( string $t ): bool => Schema_Type_Catalog::has( $t )
				)
			);
		}

		// Fall back to post-type default (single type).
		$post_type = get_post_type( $post_id );
		if ( ! $post_type ) {
			return array();
		}

		$default = $this->get_default_type( $post_type );

		return '' !== $default ? array( $default ) : array();
	}

	// -------------------------------------------------------------------------
	// Author Resolution
	// -------------------------------------------------------------------------

	/**
	 * Valid author sources.
	 *
	 * @var array<string, string>
	 */
	private const AUTHOR_SOURCES = array(
		'user'    => 'Use the post author',
		'website' => 'Use your site name',
		'custom'  => 'Enter a custom author',
	);

	/**
	 * Get resolved author context for a post and schema type.
	 *
	 * @param int    $post_id     Post ID.
	 * @param string $schema_type Schema type slug (e.g. 'Recipe').
	 * @return array{source: string, author: array<string, mixed>|null}
	 */
	public function get_resolved_author( int $post_id, string $schema_type = '' ): array {
		$source = $this->resolve_author_source( $post_id, $schema_type );

		return array(
			'source' => $source,
			'author' => $this->get_author_data_for_source( $post_id, $source ),
		);
	}

	/**
	 * Get resolved author data for Open Graph output.
	 *
	 * Reuses the same author source resolution chain as JSON-LD output.
	 *
	 * @param int $post_id Post ID.
	 * @return array<string, mixed>|null
	 */
	public function get_open_graph_author( int $post_id ): ?array {
		$resolved_author = $this->get_resolved_author( $post_id );

		return $resolved_author['author'];
	}

	/**
	 * Resolve the effective author source for a post.
	 *
	 * Priority: per-post > per-post-type > per-schema-type > global default.
	 *
	 * @param int    $post_id     Post ID.
	 * @param string $schema_type Schema type slug (e.g. 'Recipe').
	 * @return string 'user', 'website', or 'custom'.
	 */
	private function resolve_author_source( int $post_id, string $schema_type ): string {
		// 1. Per-post override.
		$per_post = (string) get_post_meta( $post_id, '_pwseo_schema_author_source', true );
		if ( '' !== $per_post && isset( self::AUTHOR_SOURCES[ $per_post ] ) ) {
			return $per_post;
		}

		// 2. Per-post-type override.
		$post_type = get_post_type( $post_id );
		if ( $post_type ) {
			$pt_source = \PressWOW\SEO\Options\Settings_Repository::shared()->string( "pwseo_schema_author_pt_{$post_type}" );
			if ( '' !== $pt_source && isset( self::AUTHOR_SOURCES[ $pt_source ] ) ) {
				return $pt_source;
			}
		}

		// 3. Per-schema-type override.
		if ( '' !== $schema_type ) {
			$type_source = \PressWOW\SEO\Options\Settings_Repository::shared()->string( "pwseo_schema_author_type_{$schema_type}" );
			if ( '' !== $type_source && isset( self::AUTHOR_SOURCES[ $type_source ] ) ) {
				return $type_source;
			}
		}

		// 4. Global default.
		$global = \PressWOW\SEO\Options\Settings_Repository::shared()->string( 'pwseo_schema_author_default', 'user' );

		return isset( self::AUTHOR_SOURCES[ $global ] ) ? $global : 'user';
	}

	/**
	 * Build author data array for JSON-LD output.
	 *
	 * @param int    $post_id     Post ID.
	 * @param string $schema_type Schema type slug.
	 * @return array<string, mixed>|null Author data or null if unavailable.
	 */
	private function get_author_data( int $post_id, string $schema_type ): ?array {
		$source = $this->resolve_author_source( $post_id, $schema_type );

		return $this->get_author_data_for_source( $post_id, $source );
	}

	/**
	 * Build author data for a specific resolved source.
	 *
	 * @param int    $post_id Post ID.
	 * @param string $source  Resolved author source.
	 * @return array<string, mixed>|null Author data or null if unavailable.
	 */
	private function get_author_data_for_source( int $post_id, string $source ): ?array {
		switch ( $source ) {
			case 'user':
				return $this->get_user_author( $post_id );

			case 'website':
				return $this->get_website_author();

			case 'custom':
				return $this->get_custom_author( $post_id );

			default:
				return null;
		}
	}

	/**
	 * Get author data from the WordPress post author.
	 *
	 * @param int $post_id Post ID.
	 * @return array<string, mixed>|null
	 */
	private function get_user_author( int $post_id ): ?array {
		$post = get_post( $post_id );
		if ( ! $post instanceof \WP_Post ) {
			return null;
		}

		$author_id = (int) $post->post_author;
		$name      = get_the_author_meta( 'display_name', $author_id );
		if ( ! $name ) {
			return null;
		}

		$author = array(
			'@type' => 'Person',
			'name'  => $name,
			'url'   => get_author_posts_url( $author_id ),
		);

		$avatar_url = get_avatar_url( $author_id, array( 'size' => 96 ) );
		if ( $avatar_url ) {
			$author['image'] = $avatar_url;
		}

		return $author;
	}

	/**
	 * Get author data from the site-wide Organization settings.
	 *
	 * @return array<string, mixed>|null
	 */
	private function get_website_author(): ?array {
		$name        = '';
		$name_custom = \PressWOW\SEO\Options\Settings_Repository::shared()->bool( 'pwseo_schema_org_name_custom' );
		if ( $name_custom ) {
			$lang = $this->language_provider->get_current_language();
			$name = \PressWOW\SEO\Options\Settings_Repository::shared()->string( "pwseo_schema_org_name_{$lang}" );
		}
		if ( '' === $name ) {
			$name = get_bloginfo( 'name' );
		}

		if ( '' === $name ) {
			return null;
		}

		$author = array(
			'@type' => 'Organization',
			'name'  => $name,
		);

		$url        = '';
		$url_custom = \PressWOW\SEO\Options\Settings_Repository::shared()->bool( 'pwseo_schema_org_url_custom' );
		if ( $url_custom ) {
			$lang = $lang ?? $this->language_provider->get_current_language();
			$url  = \PressWOW\SEO\Options\Settings_Repository::shared()->string( "pwseo_schema_org_url_{$lang}" );
		}
		if ( '' !== $url ) {
			$author['url'] = $url;
		} else {
			$author['url'] = home_url( '/' );
		}

		$logo_id = \PressWOW\SEO\Options\Settings_Repository::shared()->int( 'pwseo_schema_org_logo' );
		if ( $logo_id > 0 ) {
			$logo_url = wp_get_attachment_url( $logo_id );
			if ( $logo_url ) {
				$author['logo'] = array(
					'@type' => 'ImageObject',
					'url'   => $logo_url,
				);
			}
		}

		return $author;
	}

	/**
	 * Get custom author data (per-post or global fallback).
	 *
	 * @param int $post_id Post ID.
	 * @return array<string, mixed>|null
	 */
	private function get_custom_author( int $post_id ): ?array {
		// Try per-post custom fields first.
		$name  = (string) get_post_meta( $post_id, '_pwseo_schema_author_name', true );
		$url   = (string) get_post_meta( $post_id, '_pwseo_schema_author_url', true );
		$image = (string) get_post_meta( $post_id, '_pwseo_schema_author_image', true );

		// Fall back to global custom fields.
		if ( '' === $name ) {
			$name = \PressWOW\SEO\Options\Settings_Repository::shared()->string( 'pwseo_schema_author_custom_name' );
		}
		if ( '' === $url ) {
			$url = \PressWOW\SEO\Options\Settings_Repository::shared()->string( 'pwseo_schema_author_custom_url' );
		}
		if ( '' === $image ) {
			$image_id = \PressWOW\SEO\Options\Settings_Repository::shared()->int( 'pwseo_schema_author_custom_image' );
			if ( $image_id > 0 ) {
				$image = (string) wp_get_attachment_url( $image_id );
			}
		}

		if ( '' === $name ) {
			return null;
		}

		$author = array(
			'@type' => 'Person',
			'name'  => $name,
		);

		if ( '' !== $url ) {
			$author['url'] = $url;
		}
		if ( '' !== $image ) {
			$author['image'] = $image;
		}

		return $author;
	}

	// -------------------------------------------------------------------------
	// JSON-LD Output (Graph_Node_Provider)
	// -------------------------------------------------------------------------

	/**
	 * Provide the rich-type and FAQPage nodes this feature owns for the current request.
	 *
	 * @param Schema_Context $context Current request context.
	 * @return array<int, array<string, mixed>>
	 */
	public function provide_nodes( Schema_Context $context ): array {
		if ( ! $context->is_singular() ) {
			return array();
		}

		$post     = $context->get_post();
		$snapshot = $context->get_singular_snapshot();
		if ( null === $post || null === $snapshot ) {
			return array();
		}

		$types       = $this->resolve_schema_types( $post->ID );
		$raw_data    = $snapshot->get_schema_data();
		$block_items = null !== $this->details_faq_service
		? $this->details_faq_service->collect_items_from_post( $post->ID )
		: array();

		return $this->schema_builder->build_nodes(
			$context,
			$types,
			$raw_data,
			$block_items,
			fn( int $post_id, string $schema_type ): ?array => $this->get_author_data( $post_id, $schema_type ),
			fn(): ?array => $this->get_website_author(),
		);
	}

	// -------------------------------------------------------------------------
	// Settings UI
	// -------------------------------------------------------------------------

	/**
	 * Render the settings form content.
	 *
	 * @return void
	 */
	public function render_settings(): void {
		$this->render_schema_type_settings();
		?>
		<hr class="pwseo-divider">
		<?php
		$this->render_author_settings();
	}

	/**
	 * Render available schema types and post type defaults.
	 *
	 * @return void
	 */
	public function render_schema_type_settings(): void {
		$enabled = \PressWOW\SEO\Options\Settings_Repository::shared()->array( 'pwseo_schema_post_enabled', array( 'Product', 'Event' ) );

		?>
		<div class="pwseo-section-heading"><?php esc_html_e( 'Available Schema Types', 'presswow-seo' ); ?></div>
		<p class="pwseo-field__description">
		<?php esc_html_e( 'Enable the schema types editors can assign in Gutenberg, such as Product, Event, Recipe, FAQ, and LocalBusiness. Disabled schema types stay hidden from post settings and defaults.', 'presswow-seo' ); ?>
		</p>

		<div class="pwseo-schema-types">
		<?php foreach ( Schema_Type_Catalog::TYPES as $slug => $type ) : ?>
				<label class="pwseo-schema-types__item">
					<input
						type="checkbox"
						name="pwseo_schema_post_enabled[]"
						value="<?php echo esc_attr( $slug ); ?>"
			<?php checked( in_array( $slug, $enabled, true ) ); ?>
						class="pwseo-schema-type-toggle"
						data-type="<?php echo esc_attr( $slug ); ?>"
					>
					<span class="pwseo-schema-types__text">
						<span class="pwseo-schema-types__label">
							<span class="dashicons dashicons-<?php echo esc_attr( $type['icon'] ); ?>"></span>
			<?php echo esc_html( $type['label'] ); ?>
						</span>
						<span class="pwseo-schema-types__desc"><?php echo esc_html( $type['description'] ); ?></span>
					</span>
				</label>
			<?php endforeach; ?>
		</div>

		<hr class="pwseo-divider">

		<div class="pwseo-section-heading"><?php esc_html_e( 'Default Schema Types', 'presswow-seo' ); ?></div>
		<p class="pwseo-field__description">
		<?php esc_html_e( 'Choose the schema type that new items of each WordPress post type should use by default. Editors can override the default on individual posts.', 'presswow-seo' ); ?>
		</p>

		<table class="pwseo-post-type-overrides">
		<?php
		$post_types = get_post_types( array( 'public' => true ), 'objects' );
		foreach ( $post_types as $post_type ) :
			if ( 'attachment' === $post_type->name ) {
				continue;
			}
			$current = \PressWOW\SEO\Options\Settings_Repository::shared()->string( "pwseo_schema_post_default_{$post_type->name}" );
			?>
				<tr>
					<td><?php echo esc_html( $post_type->labels->singular_name ); ?></td>
					<td>
						<select
							name="pwseo_schema_post_default_<?php echo esc_attr( $post_type->name ); ?>"
							class="pwseo-schema-default-select"
						>
							<option value=""><?php esc_html_e( 'None', 'presswow-seo' ); ?></option>
			<?php foreach ( Schema_Type_Catalog::TYPES as $slug => $type ) : ?>
								<option
									value="<?php echo esc_attr( $slug ); ?>"
				<?php selected( $current, $slug ); ?>
									data-type="<?php echo esc_attr( $slug ); ?>"
				<?php echo ! in_array( $slug, $enabled, true ) ? 'disabled hidden' : ''; ?>
								>
				<?php echo esc_html( $type['label'] ); ?>
								</option>
							<?php endforeach; ?>
						</select>
					</td>
				</tr>
			<?php endforeach; ?>
		</table>
		<?php
	}

	/**
	 * Render global and exception-based schema author settings.
	 *
	 * @return void
	 */
	public function render_author_settings(): void {
		$enabled = \PressWOW\SEO\Options\Settings_Repository::shared()->array( 'pwseo_schema_post_enabled', array( 'Product', 'Event' ) );

		// --- Author Section ---
		$post_types     = get_post_types( array( 'public' => true ), 'objects' );
		$author_default = \PressWOW\SEO\Options\Settings_Repository::shared()->string( 'pwseo_schema_author_default', 'user' );
		$custom_name    = \PressWOW\SEO\Options\Settings_Repository::shared()->string( 'pwseo_schema_author_custom_name' );
		$custom_url     = \PressWOW\SEO\Options\Settings_Repository::shared()->string( 'pwseo_schema_author_custom_url' );
		$custom_image   = \PressWOW\SEO\Options\Settings_Repository::shared()->int( 'pwseo_schema_author_custom_image' );
		$custom_img_url = $custom_image > 0 ? wp_get_attachment_url( $custom_image ) : '';
		?>

		<div class="pwseo-section-heading"><?php esc_html_e( 'Author Information', 'presswow-seo' ); ?></div>
		<p class="pwseo-field__description">
		<?php esc_html_e( 'Choose the author data used for schema types that include an author property, and add exceptions when specific post types or schema types need a different author.', 'presswow-seo' ); ?>
		</p>

		<div class="pwseo-field">
			<label class="pwseo-field__label"><?php esc_html_e( 'Who should be shown as the author?', 'presswow-seo' ); ?></label>
		<?php foreach ( self::AUTHOR_SOURCES as $src_key => $src_label ) : ?>
				<div class="pwseo-field__checkbox-group">
					<label>
						<input
							type="radio"
							name="pwseo_schema_author_default"
							value="<?php echo esc_attr( $src_key ); ?>"
			<?php checked( $author_default, $src_key ); ?>
							class="pwseo-author-source-radio"
						>
			<?php echo esc_html( $src_label ); ?>
					</label>
				</div>
			<?php endforeach; ?>
		</div>

		<div class="pwseo-schema-author-custom" style="<?php echo 'custom' !== $author_default ? 'display:none' : ''; ?>">
			<div class="pwseo-field">
				<label class="pwseo-field__label" for="pwseo-author-custom-name"><?php esc_html_e( 'Custom Author Name', 'presswow-seo' ); ?></label>
				<input
					type="text"
					id="pwseo-author-custom-name"
					name="pwseo_schema_author_custom_name"
					value="<?php echo esc_attr( $custom_name ); ?>"
					class="pwseo-field__input"
				>
			</div>

			<div class="pwseo-field">
				<label class="pwseo-field__label" for="pwseo-author-custom-url"><?php esc_html_e( 'Custom Author URL', 'presswow-seo' ); ?></label>
				<input
					type="url"
					id="pwseo-author-custom-url"
					name="pwseo_schema_author_custom_url"
					value="<?php echo esc_attr( $custom_url ); ?>"
					class="pwseo-field__input"
					placeholder="https://"
				>
			</div>

			<div class="pwseo-field">
				<label class="pwseo-field__label"><?php esc_html_e( 'Custom Author Image', 'presswow-seo' ); ?></label>
				<div class="pwseo-media-picker" data-target="pwseo-author-custom-image">
					<input type="hidden" name="pwseo_schema_author_custom_image" id="pwseo-author-custom-image" value="<?php echo esc_attr( (string) $custom_image ); ?>">
					<div class="pwseo-media-picker__preview" <?php echo $custom_img_url ? '' : 'style="display:none;"'; ?>>
						<img src="<?php echo esc_url( $custom_img_url ); ?>" alt="" class="pwseo-media-picker__image">
						<button type="button" class="button pwseo-media-picker__remove"><?php esc_html_e( 'Remove', 'presswow-seo' ); ?></button>
					</div>
					<button type="button" class="button pwseo-media-picker__select" <?php echo $custom_img_url ? 'style="display:none;"' : ''; ?>><?php esc_html_e( 'Select Image', 'presswow-seo' ); ?></button>
				</div>
			</div>
		</div>

		<div class="pwseo-field">
			<label class="pwseo-field__label"><?php esc_html_e( 'Exceptions by WordPress Post Type', 'presswow-seo' ); ?></label>
			<p class="pwseo-field__description">
		<?php esc_html_e( 'Use a different author for specific WordPress post types.', 'presswow-seo' ); ?>
			</p>
			<table class="pwseo-post-type-overrides">
		<?php foreach ( $post_types as $pt_obj ) : ?>
			<?php
			if ( 'attachment' === $pt_obj->name ) {
				continue;
			}
			$pt_author = \PressWOW\SEO\Options\Settings_Repository::shared()->string( "pwseo_schema_author_pt_{$pt_obj->name}" );
			?>
					<tr>
						<td><?php echo esc_html( $pt_obj->labels->singular_name ); ?></td>
						<td>
							<select name="pwseo_schema_author_pt_<?php echo esc_attr( $pt_obj->name ); ?>">
								<option value=""><?php esc_html_e( 'Use default', 'presswow-seo' ); ?></option>
			<?php foreach ( self::AUTHOR_SOURCES as $src_key => $src_label ) : ?>
									<option value="<?php echo esc_attr( $src_key ); ?>" <?php selected( $pt_author, $src_key ); ?>>
				<?php echo esc_html( $src_label ); ?>
									</option>
								<?php endforeach; ?>
							</select>
						</td>
					</tr>
				<?php endforeach; ?>
			</table>
		</div>

		<div class="pwseo-field">
			<label class="pwseo-field__label"><?php esc_html_e( 'Exceptions by Schema Type', 'presswow-seo' ); ?></label>
			<p class="pwseo-field__description">
		<?php esc_html_e( 'Use a different author for specific schema types (e.g., always show company name for recipes).', 'presswow-seo' ); ?>
			</p>
			<table class="pwseo-post-type-overrides">
		<?php foreach ( Schema_Type_Catalog::TYPES as $type_slug => $type_def ) : ?>
			<?php
			if ( ! in_array( $type_slug, $enabled, true ) ) {
				continue;
			}
			$type_author = \PressWOW\SEO\Options\Settings_Repository::shared()->string( "pwseo_schema_author_type_{$type_slug}" );
			?>
					<tr>
						<td><?php echo esc_html( $type_def['label'] ); ?></td>
						<td>
							<select name="pwseo_schema_author_type_<?php echo esc_attr( $type_slug ); ?>">
								<option value=""><?php esc_html_e( 'Use default', 'presswow-seo' ); ?></option>
			<?php foreach ( self::AUTHOR_SOURCES as $src_key => $src_label ) : ?>
									<option value="<?php echo esc_attr( $src_key ); ?>" <?php selected( $type_author, $src_key ); ?>>
				<?php echo esc_html( $src_label ); ?>
									</option>
								<?php endforeach; ?>
							</select>
						</td>
					</tr>
				<?php endforeach; ?>
			</table>
		</div>
		<?php
	}

	/**
	 * Save settings from POST data.
	 *
	 * @param array<string, mixed> $post_data POST data.
	 * @return void
	 */
	public function save_settings( array $post_data ): void {
		// Save enabled types.
		$raw_enabled = $post_data['pwseo_schema_post_enabled'] ?? array();
		if ( ! is_array( $raw_enabled ) ) {
			$raw_enabled = array();
		}

		$valid_types = Schema_Type_Catalog::keys();
		$enabled     = array_values( array_intersect( $raw_enabled, $valid_types ) );
		\PressWOW\SEO\Options\Settings_Repository::shared()->update( 'pwseo_schema_post_enabled', $enabled );

		// Save post type defaults.
		$post_types = get_post_types( array( 'public' => true ), 'names' );
		foreach ( $post_types as $pt ) {
			if ( 'attachment' === $pt ) {
				continue;
			}

			$key   = "pwseo_schema_post_default_{$pt}";
			$value = is_string( $post_data[ $key ] ?? null ) ? sanitize_text_field( $post_data[ $key ] ) : '';

			// Validate against enabled types.
			if ( '' !== $value && ! in_array( $value, $enabled, true ) ) {
				$value = '';
			}

			\PressWOW\SEO\Options\Settings_Repository::shared()->update( $key, $value );
		}

		// Save author settings.
		$valid_sources = array_keys( self::AUTHOR_SOURCES );

		$author_default = is_string( $post_data['pwseo_schema_author_default'] ?? null ) ? sanitize_text_field( $post_data['pwseo_schema_author_default'] ) : 'user';
		if ( ! in_array( $author_default, $valid_sources, true ) ) {
			$author_default = 'user';
		}
		\PressWOW\SEO\Options\Settings_Repository::shared()->update( 'pwseo_schema_author_default', $author_default );

		$custom_name  = is_string( $post_data['pwseo_schema_author_custom_name'] ?? null ) ? sanitize_text_field( $post_data['pwseo_schema_author_custom_name'] ) : '';
		$custom_url   = is_string( $post_data['pwseo_schema_author_custom_url'] ?? null ) ? esc_url_raw( $post_data['pwseo_schema_author_custom_url'] ) : '';
		$custom_image = is_scalar( $post_data['pwseo_schema_author_custom_image'] ?? null ) ? absint( (string) $post_data['pwseo_schema_author_custom_image'] ) : 0;
		\PressWOW\SEO\Options\Settings_Repository::shared()->update( 'pwseo_schema_author_custom_name', $custom_name );
		\PressWOW\SEO\Options\Settings_Repository::shared()->update( 'pwseo_schema_author_custom_url', $custom_url );
		\PressWOW\SEO\Options\Settings_Repository::shared()->update( 'pwseo_schema_author_custom_image', $custom_image );

		// Per-post-type author overrides.
		foreach ( $post_types as $pt ) {
			if ( 'attachment' === $pt ) {
				continue;
			}

			$pt_key   = "pwseo_schema_author_pt_{$pt}";
			$pt_value = is_string( $post_data[ $pt_key ] ?? null ) ? sanitize_text_field( $post_data[ $pt_key ] ) : '';

			if ( '' !== $pt_value && ! in_array( $pt_value, $valid_sources, true ) ) {
				$pt_value = '';
			}

			\PressWOW\SEO\Options\Settings_Repository::shared()->update( $pt_key, $pt_value );
		}

		// Per-schema-type author overrides.
		foreach ( Schema_Type_Catalog::keys() as $type_slug ) {
			$type_key   = "pwseo_schema_author_type_{$type_slug}";
			$type_value = is_string( $post_data[ $type_key ] ?? null ) ? sanitize_text_field( $post_data[ $type_key ] ) : '';

			if ( '' !== $type_value && ! in_array( $type_value, $valid_sources, true ) ) {
				$type_value = '';
			}

			\PressWOW\SEO\Options\Settings_Repository::shared()->update( $type_key, $type_value );
		}
	}

	// -------------------------------------------------------------------------
	// Save Post (Classic Editor)
	// -------------------------------------------------------------------------

	/**
	 * Handle post save — classic meta box save for schema data.
	 *
	 * @param mixed $post_id Post ID.
	 * @param mixed $post    Post object.
	 * @return void
	 */
	public function handle_save_post( mixed $post_id, mixed $post ): void {
		unset( $post );

		$post_id = is_numeric( $post_id ) ? (int) $post_id : 0;
		if ( $post_id <= 0 || wp_is_post_autosave( $post_id ) || wp_is_post_revision( $post_id ) ) {
			return;
		}

		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput
		$raw_nonce = $_POST['_pwseo_schema_nonce'] ?? null;
		if ( ! is_string( $raw_nonce ) ) {
			return;
		}

		$nonce = sanitize_text_field( wp_unslash( $raw_nonce ) );
		if ( ! wp_verify_nonce( $nonce, 'pwseo_save_schema_post' ) ) {
			return;
		}

		if ( ! current_user_can( 'edit_post', $post_id ) ) {
			return;
		}

		// Schema type (legacy single value — kept for bulk editor compatibility).
		$raw_type = $_POST['_pwseo_schema_type'] ?? null;
		$type     = is_string( $raw_type ) ? sanitize_text_field( wp_unslash( $raw_type ) ) : '';
		if ( '' !== $type && ! Schema_Type_Catalog::has( $type ) ) {
			$type = '';
		}
		update_post_meta( $post_id, '_pwseo_schema_type', wp_slash( $type ) );

		// Schema types (array).
		$raw_types = is_array( $_POST['_pwseo_schema_types'] ?? null ) ? wp_unslash( $_POST['_pwseo_schema_types'] ) : array();
		$types     = $this->sanitize_schema_types( $raw_types );
		update_post_meta( $post_id, '_pwseo_schema_types', wp_slash( $types ) );

		// Schema data.
		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
		$raw_data  = is_array( $_POST['_pwseo_schema_data'] ?? null ) ? wp_unslash( $_POST['_pwseo_schema_data'] ) : array();
		$sanitized = $this->sanitize_schema_data( $raw_data );
		update_post_meta( $post_id, '_pwseo_schema_data', wp_slash( $sanitized ) );

		// Author source per-post override.
		$raw_author_source = $_POST['_pwseo_schema_author_source'] ?? null;
		$author_source     = is_string( $raw_author_source ) ? sanitize_text_field( wp_unslash( $raw_author_source ) ) : '';
		if ( '' !== $author_source && ! isset( self::AUTHOR_SOURCES[ $author_source ] ) ) {
			$author_source = '';
		}
		update_post_meta( $post_id, '_pwseo_schema_author_source', wp_slash( $author_source ) );

		// Custom author fields.
		$author_name  = is_string( $_POST['_pwseo_schema_author_name'] ?? null ) ? sanitize_text_field( wp_unslash( $_POST['_pwseo_schema_author_name'] ) ) : '';
		$author_url   = is_string( $_POST['_pwseo_schema_author_url'] ?? null ) ? esc_url_raw( wp_unslash( $_POST['_pwseo_schema_author_url'] ) ) : '';
		$author_image = is_string( $_POST['_pwseo_schema_author_image'] ?? null ) ? esc_url_raw( wp_unslash( $_POST['_pwseo_schema_author_image'] ) ) : '';
		update_post_meta( $post_id, '_pwseo_schema_author_name', wp_slash( $author_name ) );
		update_post_meta( $post_id, '_pwseo_schema_author_url', wp_slash( $author_url ) );
		update_post_meta( $post_id, '_pwseo_schema_author_image', wp_slash( $author_image ) );
	}

	// -------------------------------------------------------------------------
	// Gutenberg Sidebar Data
	// -------------------------------------------------------------------------

	/**
	 * Localize schema type configuration for the Gutenberg sidebar.
	 *
	 * @return void
	 */
	public function localize_sidebar_data(): void {
		$types  = $this->get_enabled_types();
		$config = array();

		foreach ( $types as $slug => $type ) {
			$config[ $slug ] = array(
				'label'  => $type['label'],
				'fields' => $type['fields'],
			);
		}

		// Determine default type for the current post type.
		$default_type = '';
		$screen       = get_current_screen();
		if ( $screen && ! empty( $screen->post_type ) ) {
			$default_type = $this->get_default_type( $screen->post_type );
		}

		wp_add_inline_script(
			'pwseo-seo-sidebar',
			'var pwseoSchema = ' . wp_json_encode(
				array(
					'types'               => $config,
					'defaultType'         => $default_type,
					'authorSources'       => self::AUTHOR_SOURCES,
					'locations'           => $this->get_sidebar_locations(),
					'locationSettingsUrl' => admin_url( 'options-general.php?page=pwseo-locations' ),
					'wpDefaults'          => array(
						'siteName'  => get_bloginfo( 'name' ),
						'siteUrl'   => home_url( '/' ),
						'postTitle' => '',
					),
				),
				JSON_HEX_TAG | JSON_UNESCAPED_UNICODE
			) . ';',
			'before'
		);
	}

	/**
	 * Build the locations list for the sidebar selector.
	 *
	 * Loads all saved locations from the pwseo_locations option, skips any
	 * records that are not arrays, and returns a minimal payload for each one.
	 *
	 * @return array<int, array{value: string, label: string, description: string}>
	 */
	private function get_sidebar_locations(): array {
		$locations = array();

		foreach ( $this->schema_builder->get_valid_locations() as $id => $location ) {
			$locations[] = array(
				'value'       => (string) $id,
				'label'       => $this->get_location_label( $location ),
				'description' => $this->get_location_summary( $location ),
			);
		}

		return $locations;
	}

	/**
	 * Get the admin-facing label for a location record.
	 *
	 * @param array<string, mixed> $location Location data.
	 * @return string
	 */
	private function get_location_label( array $location ): string {
		$internal_name = trim( (string) ( $location['internal_name'] ?? '' ) );
		if ( '' !== $internal_name ) {
			return $internal_name;
		}

		return __( 'Unnamed Location', 'presswow-seo' );
	}

	/**
	 * Get a short descriptive summary for a location record.
	 *
	 * Returns city and country when available, otherwise street address.
	 *
	 * @param array<string, mixed> $location Location data.
	 * @return string
	 */
	private function get_location_summary( array $location ): string {
		$city    = trim( (string) ( $location['city'] ?? '' ) );
		$country = trim( (string) ( $location['country'] ?? '' ) );

		if ( '' !== $city && '' !== $country ) {
			return $city . ', ' . $country;
		}

		if ( '' !== $city ) {
			return $city;
		}

		$street = trim( (string) ( $location['street'] ?? '' ) );
		if ( '' !== $street ) {
			return $street;
		}

		return __( 'No address set', 'presswow-seo' );
	}

	// -------------------------------------------------------------------------
	// Bulk Editor Integration
	// -------------------------------------------------------------------------

	/**
	 * Register schema type field with the PressWOW Bulk Editor.
	 *
	 * @param mixed $fields    Existing field definitions.
	 * @param mixed $post_type Current post type.
	 * @return array<int, array<string, mixed>>
	 */
	public function register_bulk_fields( mixed $fields, mixed $post_type ): array {
		$fields = is_array( $fields ) ? $fields : array();

		if ( ! is_string( $post_type ) || '' === $post_type ) {
			return $fields;
		}
		$post_types = get_post_types( array( 'public' => true ), 'names' );
		if ( ! in_array( $post_type, $post_types, true ) || 'attachment' === $post_type ) {
			return $fields;
		}

		$enabled = $this->get_enabled_types();
		$options = array( '' => __( 'None', 'presswow-seo' ) );
		foreach ( $enabled as $slug => $type ) {
			$options[ $slug ] = $type['label'];
		}

		$fields[] = array(
			'name'       => __( 'Schema Type', 'presswow-seo' ),
			'key'        => '_pwseo_schema_type',
			'type'       => 'select',
			'field_type' => 'meta',
			'options'    => $options,
			'default'    => false,
			// phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter -- Bulk editor validators share a common callback signature.
			'validate'   => function ( mixed $value, int $post_id, array $field_def ): true|\WP_Error {
				$value = sanitize_text_field( (string) $value );
				if ( '' !== $value && ! Schema_Type_Catalog::has( $value ) ) {
					return new \WP_Error( 'invalid_schema_type', __( 'Invalid schema type.', 'presswow-seo' ) );
				}
				return true;
			},
		);

		return $fields;
	}
}
