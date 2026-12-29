<?php
/**
 * Per-Post Schema feature.
 *
 * @package PressWOW\SEO\Features\SchemaPost
 */

declare( strict_types=1 );

namespace PressWOW\SEO\Features\SchemaPost;

use PressWOW\SEO\Contracts\Admin_Feature_Interface;
use PressWOW\SEO\Contracts\Feature_Interface;
use PressWOW\SEO\Contracts\Graph_Node_Provider;
use PressWOW\SEO\Contracts\Language_Provider_Interface;
use PressWOW\SEO\Features\Post_Meta_Support;
use PressWOW\SEO\Features\Settings_UI;
use PressWOW\SEO\Options\Settings_Repository;
use PressWOW\SEO\Schema\Graph_Collector;
use PressWOW\SEO\Schema\Schema_Context;
use PressWOW\SEO\Schema\Schema_Nodes;
use PressWOW\SEO\Schema\Site_Entity;
use PressWOW\SEO\Services\Details_FAQ_Service;

/**
 * Per-post rich schema assignment, author resolution, and settings UI.
 */
class Feature implements Feature_Interface, Admin_Feature_Interface, Graph_Node_Provider {

	/** @var array<string, string> */
	private const AUTHOR_SOURCES = array(
		'user'    => 'Use the post author',
		'website' => 'Use your site name',
		'custom'  => 'Enter a custom author',
	);

	/** @var array<string, string> */
	private const AUTHOR_META_SANITIZERS = array(
		'_pwseo_schema_author_source' => 'sanitize_text_field',
		'_pwseo_schema_author_name'   => 'sanitize_text_field',
		'_pwseo_schema_author_url'    => 'esc_url_raw',
		'_pwseo_schema_author_image'  => 'esc_url_raw',
	);

	private ?Details_FAQ_Service $details_faq_service = null;
	private ?Graph_Collector $graph_collector         = null;
	private Rich_Schema_Builder $schema_builder;

	/** @var array<string, array{source: string, author: array<string, mixed>|null}> */
	private array $author_cache = array();

	public function __construct( private Language_Provider_Interface $language_provider ) {
		$this->schema_builder = new Rich_Schema_Builder();
	}

	public function set_details_faq_service( Details_FAQ_Service $service ): void {
		$this->details_faq_service = $service;
	}

	public function set_graph_collector( Graph_Collector $collector ): void {
		$this->graph_collector = $collector;
	}

	public function get_name(): string {
		return __( 'Schema Types (Rich)', 'presswow-seo' );
	}

	public function get_description(): string {
		return '';
	}

	public function register_hooks(): void {
		add_action( 'init', array( $this, 'register_meta' ) );
		add_filter( 'pwbulk_register_fields', array( $this, 'register_bulk_fields' ), 10, 2 );

		if ( ! is_admin() && null !== $this->graph_collector ) {
			$this->graph_collector->register_provider( $this, 60 );
		}
	}

	public function register_admin_hooks(): void {
		add_action( 'enqueue_block_editor_assets', array( $this, 'localize_sidebar_data' ), 20 );
	}

	public function register_meta(): void {
		$specs = array(
			'_pwseo_schema_types' => array(
				'type'              => 'array',
				'show_in_rest'      => array(
					'schema' => array(
						'type'  => 'array',
						'items' => array( 'type' => 'string' ),
					),
				),
				'sanitize_callback' => array( $this, 'sanitize_schema_types' ),
				'default'           => array(),
			),
			'_pwseo_schema_data'  => array(
				'type'              => 'object',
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
								),
							),
						),
					),
				),
				'sanitize_callback' => array( $this, 'sanitize_schema_data' ),
				'default'           => array(),
			),
		);

		foreach ( self::AUTHOR_META_SANITIZERS as $meta_key => $sanitizer ) {
			$specs[ $meta_key ] = array(
				'sanitize_callback' => $sanitizer,
				'default'           => '',
			);
		}

		Post_Meta_Support::register_post_meta_map( $specs );
	}

	/** @return array<string, mixed> */
	public function sanitize_schema_data( mixed $value ): array {
		return is_array( $value ) ? Schema_Type_Catalog::normalize_schema_data( $value ) : array();
	}

	/** @return array<int, string> */
	public function sanitize_schema_types( mixed $value ): array {
		return is_array( $value )
		? array_values( array_filter( array_map( 'sanitize_text_field', $value ), static fn( string $t ): bool => Schema_Type_Catalog::has( $t ) ) )
		: array();
	}

	/** @return array<string, array<string, mixed>> */
	public function get_enabled_types(): array {
		$enabled = Settings_Repository::shared()->array( 'pwseo_schema_post_enabled', array( 'Product', 'Event' ) );

		return array() !== $enabled ? array_intersect_key( Schema_Type_Catalog::all(), array_flip( $enabled ) ) : array();
	}

	public function get_default_type( string $post_type ): string {
		$default = Settings_Repository::shared()->string( "pwseo_schema_post_default_{$post_type}" );

		return '' !== $default && isset( $this->get_enabled_types()[ $default ] ) ? $default : '';
	}

	/** @return array<int, string> */
	private function resolve_schema_types( int $post_id ): array {
		$types = array_values( array_filter( (array) get_post_meta( $post_id, '_pwseo_schema_types', true ), static fn( mixed $t ): bool => is_string( $t ) && Schema_Type_Catalog::has( $t ) ) );
		if ( array() !== $types ) {
			return $types;
		}

		$post_type = get_post_type( $post_id );
		$default   = is_string( $post_type ) ? $this->get_default_type( $post_type ) : '';

		return '' !== $default ? array( $default ) : array();
	}

	public function resolve_author_source( int $post_id, ?string $schema_type = '' ): string {
		$repo       = Settings_Repository::shared();
		$post_type  = get_post_type( $post_id );
		$candidates = array( (string) get_post_meta( $post_id, '_pwseo_schema_author_source', true ) );

		if ( is_string( $post_type ) && '' !== $post_type ) {
			$candidates[] = $repo->string( "pwseo_schema_author_pt_{$post_type}" );
		}
		if ( is_string( $schema_type ) && '' !== $schema_type ) {
			$candidates[] = $repo->string( "pwseo_schema_author_type_{$schema_type}" );
		}
		$candidates[] = $repo->string( 'pwseo_schema_author_default', 'user' );

		foreach ( $candidates as $source ) {
			if ( isset( self::AUTHOR_SOURCES[ $source ] ) ) {
				return $source;
			}
		}

		return 'user';
	}

	/** @return array{source: string, author: array<string, mixed>|null} */
	public function get_resolved_author( int $post_id, ?string $schema_type = '', bool $include_image = true ): array {
		$this->hook_author_cache_invalidation();

		$cache_key = $post_id . '|' . (string) $schema_type . '|' . ( $include_image ? '1' : '0' );
		if ( isset( $this->author_cache[ $cache_key ] ) ) {
			return $this->author_cache[ $cache_key ];
		}

		$source = $this->resolve_author_source( $post_id, $schema_type );
		$author = match ( $source ) {
			'user'    => $this->get_user_author( $post_id, $include_image ),
			'website' => $this->get_website_author(),
			'custom'  => $this->get_custom_author( $post_id, $include_image ),
			default   => null,
		};

		$resolved                         = array(
			'source' => $source,
			'author' => $author,
		);
		$this->author_cache[ $cache_key ] = $resolved;

		return $resolved;
	}

	/** @return array<string, mixed>|null */
	public function get_open_graph_author( int $post_id ): ?array {
		return $this->get_resolved_author( $post_id, '', false )['author'];
	}

	public function reset_author_cache(): void {
		$this->author_cache = array();
	}

	public function handle_author_meta_change( mixed $mid, mixed $oid, mixed $key ): void {
		unset( $mid, $oid );
		if ( is_string( $key ) && str_starts_with( $key, '_pwseo_schema_author_' ) ) {
			$this->author_cache = array();
		}
	}

	public function handle_author_option_change( mixed $option ): void {
		if ( is_string( $option ) && ( str_starts_with( $option, 'pwseo_schema_author_' ) || str_starts_with( $option, 'pwseo_schema_org_' ) ) ) {
			$this->author_cache = array();
		}
	}

	private function hook_author_cache_invalidation(): void {
		if ( has_action( 'switch_blog', array( $this, 'reset_author_cache' ) ) ) {
			return;
		}

		foreach ( array( 'added_post_meta', 'updated_post_meta', 'deleted_post_meta' ) as $hook ) {
			add_action( $hook, array( $this, 'handle_author_meta_change' ), 10, 3 );
		}
		foreach ( array( 'added_option', 'updated_option', 'deleted_option' ) as $hook ) {
			add_action( $hook, array( $this, 'handle_author_option_change' ), 10, 1 );
		}
		foreach ( array( 'switch_blog', 'profile_update', 'save_post' ) as $hook ) {
			add_action( $hook, array( $this, 'reset_author_cache' ), 10, 0 );
		}
	}

	/** @return array<string, mixed>|null */
	private function get_user_author( int $post_id, bool $include_image = true ): ?array {
		$post      = get_post( $post_id );
		$author_id = $post instanceof \WP_Post ? (int) $post->post_author : 0;
		$name      = $author_id > 0 ? get_the_author_meta( 'display_name', $author_id ) : '';
		if ( ! $name ) {
			return null;
		}

		$author = array(
			'@type' => 'Person',
			'name'  => $name,
			'url'   => get_author_posts_url( $author_id ),
		);
		if ( $include_image ) {
			$avatar_url = get_avatar_url( $author_id, array( 'size' => 96 ) );
			if ( is_string( $avatar_url ) && '' !== $avatar_url ) {
				$author['image'] = $avatar_url;
			}
		}

		return $author;
	}

	/** @return array<string, mixed>|null */
	private function get_website_author(): ?array {
		$identity = Site_Entity::org_identity( $this->language_provider );
		if ( '' === $identity['name'] ) {
			return null;
		}

		$author = array(
			'@type' => 'Organization',
			'name'  => $identity['name'],
			'url'   => $identity['url'],
		);
		if ( '' !== $identity['logo_url'] ) {
			$author['logo'] = array(
				'@type' => 'ImageObject',
				'url'   => $identity['logo_url'],
			);
		}

		return $author;
	}

	/** @return array<string, mixed>|null */
	private function get_custom_author( int $post_id, bool $include_image = true ): ?array {
		$repo = Settings_Repository::shared();
		$name = (string) get_post_meta( $post_id, '_pwseo_schema_author_name', true );
		$name = '' !== $name ? $name : $repo->string( 'pwseo_schema_author_custom_name' );
		if ( '' === $name ) {
			return null;
		}

		$author = array(
			'@type' => 'Person',
			'name'  => $name,
		);
		$url    = (string) get_post_meta( $post_id, '_pwseo_schema_author_url', true );
		$url    = '' !== $url ? $url : $repo->string( 'pwseo_schema_author_custom_url' );
		if ( '' !== $url ) {
			$author['url'] = $url;
		}
		if ( $include_image ) {
			$image = (string) get_post_meta( $post_id, '_pwseo_schema_author_image', true );
			if ( '' === $image ) {
				$image_id = $repo->int( 'pwseo_schema_author_custom_image' );
				$image    = $image_id > 0 ? (string) wp_get_attachment_url( $image_id ) : '';
			}
			if ( '' !== $image ) {
				$author['image'] = $image;
			}
		}

		return $author;
	}

	/** @return array<int, array<string, mixed>> */
	public function provide_nodes( Schema_Context $context ): array {
		$post     = $context->is_singular() ? $context->get_post() : null;
		$snapshot = null !== $post ? $context->get_singular_snapshot() : null;
		if ( null === $post || null === $snapshot ) {
			return array();
		}

		return $this->schema_builder->build_nodes(
			$context,
			$this->resolve_schema_types( $post->ID ),
			$snapshot->get_schema_data(),
			$this->details_faq_service?->collect_items_from_post( $post->ID ) ?? array(),
			fn( int $post_id, string $schema_type ): ?array => $this->get_resolved_author( $post_id, $schema_type )['author'],
			fn(): ?array => $this->get_website_author(),
		);
	}

	public function render_settings(): void {
		$this->render_schema_type_settings();
		echo '<hr class="pwseo-divider">';
		$this->render_author_settings();
	}

	public function render_schema_type_settings(): void {
		$repo    = Settings_Repository::shared();
		$enabled = $repo->array( 'pwseo_schema_post_enabled', array( 'Product', 'Event' ) );
		$catalog = Schema_Type_Catalog::all();

		Settings_UI::section( __( 'Available Schema Types', 'presswow-seo' ), false );
		echo '<p class="pwseo-field__description">' . esc_html__( 'Enable the schema types editors can assign in Gutenberg, such as Product, Event, Recipe, FAQ, and LocalBusiness. Disabled schema types stay hidden from post settings and defaults.', 'presswow-seo' ) . '</p><div class="pwseo-schema-types">';
		foreach ( $catalog as $slug => $type ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- checked() outputs safe attribute.
			echo '<label class="pwseo-schema-types__item"><input type="checkbox" name="pwseo_schema_post_enabled[]" value="' . esc_attr( $slug ) . '" ' . checked( in_array( $slug, $enabled, true ), true, false ) . ' class="pwseo-schema-type-toggle" data-type="' . esc_attr( $slug ) . '"><span class="pwseo-schema-types__text"><span class="pwseo-schema-types__label"><span class="dashicons dashicons-' . esc_attr( $type['icon'] ) . '"></span> ' . esc_html( $type['label'] ) . '</span><span class="pwseo-schema-types__desc">' . esc_html( $type['description'] ) . '</span></span></label>';
		}
		echo '</div>';

		Settings_UI::section( __( 'Default Schema Types', 'presswow-seo' ) );
		echo '<p class="pwseo-field__description">' . esc_html__( 'Choose the schema type that new items of each WordPress post type should use by default. Editors can override the default on individual posts.', 'presswow-seo' ) . '</p><table class="pwseo-post-type-overrides">';
		foreach ( Settings_UI::public_content_post_types( 'objects' ) as $pt ) {
			if ( ! $pt instanceof \WP_Post_Type ) {
				continue;
			}
			$current = $repo->string( "pwseo_schema_post_default_{$pt->name}" );
			echo '<tr><td>' . esc_html( (string) $pt->labels->singular_name ) . '</td><td><select name="pwseo_schema_post_default_' . esc_attr( $pt->name ) . '" class="pwseo-schema-default-select"><option value="">' . esc_html__( 'None', 'presswow-seo' ) . '</option>';
			foreach ( $catalog as $slug => $type ) {
				$hidden = ! in_array( $slug, $enabled, true ) ? ' disabled hidden' : '';
				// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- selected() and static literal $hidden are safe.
				echo '<option value="' . esc_attr( $slug ) . '" ' . selected( $current, $slug, false ) . ' data-type="' . esc_attr( $slug ) . '"' . $hidden . '>' . esc_html( $type['label'] ) . '</option>';
			}
			echo '</select></td></tr>';
		}
		echo '</table>';
	}

	public function render_author_settings(): void {
		$repo           = Settings_Repository::shared();
		$author_default = $repo->string( 'pwseo_schema_author_default', 'user' );
		$post_type_rows = array();
		foreach ( Settings_UI::public_content_post_types( 'objects' ) as $pt ) {
			if ( $pt instanceof \WP_Post_Type ) {
				$post_type_rows[ $pt->name ] = (string) $pt->labels->singular_name;
			}
		}

		Settings_UI::section( __( 'Author Information', 'presswow-seo' ), false );
		echo '<p class="pwseo-field__description">' . esc_html__( 'Choose the author data used for schema types that include an author property, and add exceptions when specific post types or schema types need a different author.', 'presswow-seo' ) . '</p>';
		echo '<div class="pwseo-field"><label class="pwseo-field__label">' . esc_html__( 'Who should be shown as the author?', 'presswow-seo' ) . '</label>';
		foreach ( self::AUTHOR_SOURCES as $src_key => $src_label ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- checked() outputs safe attribute.
			echo '<div class="pwseo-field__checkbox-group"><label><input type="radio" name="pwseo_schema_author_default" value="' . esc_attr( $src_key ) . '" ' . checked( $author_default, $src_key, false ) . ' class="pwseo-author-source-radio"> ' . esc_html( $src_label ) . '</label></div>';
		}
		echo '</div><div class="pwseo-schema-author-custom"' . ( 'custom' !== $author_default ? ' style="display:none"' : '' ) . '>';

		Settings_UI::input(
			'pwseo_schema_author_custom_name',
			__( 'Custom Author Name', 'presswow-seo' ),
			$repo->string( 'pwseo_schema_author_custom_name' ),
			array(
				'id'    => 'pwseo-author-custom-name',
				'class' => 'pwseo-field__input',
			)
		);
		Settings_UI::input(
			'pwseo_schema_author_custom_url',
			__( 'Custom Author URL', 'presswow-seo' ),
			$repo->string( 'pwseo_schema_author_custom_url' ),
			array(
				'id'          => 'pwseo-author-custom-url',
				'type'        => 'url',
				'class'       => 'pwseo-field__input',
				'placeholder' => 'https://',
			)
		);
		echo '<div class="pwseo-field"><label class="pwseo-field__label">' . esc_html__( 'Custom Author Image', 'presswow-seo' ) . '</label>';
		Settings_UI::render_media_picker( 'pwseo-author-custom-image', 'pwseo_schema_author_custom_image', $repo->int( 'pwseo_schema_author_custom_image' ), __( 'Select Image', 'presswow-seo' ) );
		echo '</div></div>';

		$default_label    = __( 'Use default', 'presswow-seo' );
		$schema_type_rows = array_map( static fn( array $def ): string => (string) $def['label'], $this->get_enabled_types() );
		Settings_UI::override_table( __( 'Exceptions by WordPress Post Type', 'presswow-seo' ), __( 'Use a different author for specific WordPress post types.', 'presswow-seo' ), 'pwseo_schema_author_pt_', $post_type_rows, self::AUTHOR_SOURCES, static fn( string $slug ): string => $repo->string( "pwseo_schema_author_pt_{$slug}" ), $default_label );
		Settings_UI::override_table( __( 'Exceptions by Schema Type', 'presswow-seo' ), __( 'Use a different author for specific schema types (e.g., always show company name for recipes).', 'presswow-seo' ), 'pwseo_schema_author_type_', $schema_type_rows, self::AUTHOR_SOURCES, static fn( string $slug ): string => $repo->string( "pwseo_schema_author_type_{$slug}" ), $default_label );
	}

	/** @param array<string, mixed> $post_data */
	public function save_settings( array $post_data ): void {
		$repo        = Settings_Repository::shared();
		$raw_enabled = is_array( $post_data['pwseo_schema_post_enabled'] ?? null ) ? array_filter( $post_data['pwseo_schema_post_enabled'], 'is_string' ) : array();
		$enabled     = array_values( array_intersect( $raw_enabled, Schema_Type_Catalog::keys() ) );
		$repo->update( 'pwseo_schema_post_enabled', $enabled );

		$post_types = array_values( array_map( 'strval', Settings_UI::public_content_post_types( 'names' ) ) );
		foreach ( $post_types as $pt ) {
			$key   = "pwseo_schema_post_default_{$pt}";
			$value = is_string( $post_data[ $key ] ?? null ) ? sanitize_text_field( $post_data[ $key ] ) : '';
			$repo->update( $key, '' !== $value && in_array( $value, $enabled, true ) ? $value : '' );
		}

		$author_default = is_string( $post_data['pwseo_schema_author_default'] ?? null ) ? sanitize_text_field( $post_data['pwseo_schema_author_default'] ) : 'user';
		$repo->update( 'pwseo_schema_author_default', isset( self::AUTHOR_SOURCES[ $author_default ] ) ? $author_default : 'user' );
		$repo->update( 'pwseo_schema_author_custom_name', is_string( $post_data['pwseo_schema_author_custom_name'] ?? null ) ? sanitize_text_field( $post_data['pwseo_schema_author_custom_name'] ) : '' );
		$repo->update( 'pwseo_schema_author_custom_url', is_string( $post_data['pwseo_schema_author_custom_url'] ?? null ) ? esc_url_raw( $post_data['pwseo_schema_author_custom_url'] ) : '' );
		$repo->update( 'pwseo_schema_author_custom_image', is_scalar( $post_data['pwseo_schema_author_custom_image'] ?? null ) ? absint( (string) $post_data['pwseo_schema_author_custom_image'] ) : 0 );

		foreach (
			array(
				'pwseo_schema_author_pt_'   => $post_types,
				'pwseo_schema_author_type_' => Schema_Type_Catalog::keys(),
			) as $prefix => $slugs
		) {
			foreach ( $slugs as $slug ) {
				$key   = $prefix . $slug;
				$value = is_string( $post_data[ $key ] ?? null ) ? sanitize_text_field( $post_data[ $key ] ) : '';
				$repo->update( $key, isset( self::AUTHOR_SOURCES[ $value ] ) ? $value : '' );
			}
		}
	}

	public function localize_sidebar_data(): void {
		$config = array();
		foreach ( $this->get_enabled_types() as $slug => $type ) {
			$config[ $slug ] = array(
				'label'  => $type['label'],
				'fields' => $type['fields'],
			);
		}

		$locations = array();
		foreach ( Schema_Nodes::get_valid_locations() as $id => $location ) {
			$internal_name = trim( (string) ( $location['internal_name'] ?? '' ) );
			$locations[]   = array(
				'value' => $id,
				'label' => '' !== $internal_name ? $internal_name : __( 'Unnamed Location', 'presswow-seo' ),
			);
		}

		wp_add_inline_script(
			'pwseo-seo-sidebar',
			'var pwseoSchema = ' . wp_json_encode(
				array(
					'types'               => $config,
					'authorSources'       => self::AUTHOR_SOURCES,
					'locations'           => $locations,
					'locationSettingsUrl' => admin_url( 'options-general.php?page=pwseo-locations' ),
					'wpDefaults'          => array(
						'siteName'  => (string) get_bloginfo( 'name' ),
						'siteUrl'   => home_url( '/' ),
						'postTitle' => '',
					),
				),
				JSON_HEX_TAG | JSON_UNESCAPED_UNICODE
			) . ';',
			'before'
		);
	}

	/** @return array<int, array<string, mixed>> */
	public function register_bulk_fields( mixed $fields, mixed $post_type ): array {
		$fields = is_array( $fields ) ? $fields : array();
		if ( ! is_string( $post_type ) || '' === $post_type || ! isset( Settings_UI::public_content_post_types( 'names' )[ $post_type ] ) ) {
			return $fields;
		}

		$fields[] = array(
			'name'        => __( 'Schema Types', 'presswow-seo' ),
			'key'         => '_pwseo_schema_types',
			'type'        => 'multi_select',
			'field_type'  => 'meta',
			'options'     => array_map( static fn( array $type ): string => (string) $type['label'], $this->get_enabled_types() ),
			'operations'  => array( 'set', 'add', 'remove' ),
			'empty_label' => __( 'No schema types', 'presswow-seo' ),
			'default'     => false,
			// phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter -- Bulk editor validators share a common callback signature.
			'validate'    => static fn( mixed $value, int $post_id, array $field_def ): true|\WP_Error => Post_Meta_Support::validate_bulk_multi_select( $value, Schema_Type_Catalog::keys(), 'pwseo_bulk_schema_types', __( 'Schema types', 'presswow-seo' ), true ),
		);

		return $fields;
	}
}
