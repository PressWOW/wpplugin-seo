<?php
/**
 * Article Schema feature.
 *
 * Outputs Article, BlogPosting, or NewsArticle JSON-LD
 * structured data on singular posts based on post type assignment.
 *
 * @package PressWOW\SEO\Features\SchemaArticle
 */

declare( strict_types=1 );

namespace PressWOW\SEO\Features\SchemaArticle;

use PressWOW\SEO\Contracts\Feature_Interface;
use PressWOW\SEO\Contracts\Graph_Node_Provider;
use PressWOW\SEO\Contracts\Language_Provider_Interface;
use PressWOW\SEO\Contracts\Settings_Feature_Interface;
use PressWOW\SEO\Features\SchemaPost\Feature as Schema_Post_Feature;
use PressWOW\SEO\Schema\Graph_Collector;
use PressWOW\SEO\Schema\Schema_Context;
use PressWOW\SEO\Schema\Schema_Ids;
use PressWOW\SEO\Schema\Site_Entity;
use PressWOW\SEO\Schema\Translation_Relationship_Builder;

/**
 * Article Schema feature implementation.
 */
class Feature implements Feature_Interface, Graph_Node_Provider, Settings_Feature_Interface {

	private Translation_Relationship_Builder $translation_relationship_builder;

	/**
	 * Valid article schema types.
	 *
	 * @var array<string>
	 */
	private const ARTICLE_TYPES = array(
		'none',
		'Article',
		'BlogPosting',
		'NewsArticle',
	);

	/**
	 * Beginner-friendly labels for article schema types.
	 *
	 * @var array<string, string>
	 */
	private const ARTICLE_TYPE_LABELS = array(
		'none'        => 'None',
		'Article'     => 'Article',
		'BlogPosting' => 'Blog Post',
		'NewsArticle' => 'News Article',
	);

	/**
	 * Reference to the Per-Post Schema feature for merged settings rendering.
	 *
	 * @var Schema_Post_Feature|null
	 */
	private ?Schema_Post_Feature $schema_post = null;

	/**
	 * Shared graph collector this feature registers itself with.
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
		Language_Provider_Interface $language_provider,
	) {
		$this->translation_relationship_builder = new Translation_Relationship_Builder( $language_provider );
	}

	/**
	 * Set the Per-Post Schema feature for merged settings rendering.
	 *
	 * @param Schema_Post_Feature $feature Per-Post Schema feature.
	 * @return void
	 */
	public function set_schema_post_feature( Schema_Post_Feature $feature ): void {
		$this->schema_post = $feature;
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
		return __( 'Schema Types', 'presswow-seo' );
	}

	/**
	 * Get a beginner-friendly description for the settings page.
	 *
	 * @return string
	 */
	public function get_description(): string {
		return __( 'Control which schema types are available, which defaults apply to WordPress post types, and how article and author schema are handled.', 'presswow-seo' );
	}

	/**
	 * Register WordPress hooks.
	 *
	 * @return void
	 */
	public function register_hooks(): void {
		if ( is_admin() ) {
			return;
		}

		if ( null !== $this->graph_collector ) {
			$this->graph_collector->register_provider( $this, 50 );
		}
	}

	/**
	 * Provide the Article/BlogPosting/NewsArticle node for the current request.
	 *
	 * Returns at most one node, only on singular posts whose post type maps to a
	 * non-'none' Article-family type. References to nodes owned by other providers
	 * (WebPage, Organization, Person, primary ImageObject) are inline `@id` stubs.
	 *
	 * @param Schema_Context $context Current request context.
	 * @return array<int, array<string, mixed>>
	 */
	public function provide_nodes( Schema_Context $context ): array {
		if ( ! $context->is_singular() ) {
			return array();
		}

		$post = $context->get_post();
		if ( null === $post ) {
			return array();
		}

		$snapshot = $context->get_singular_snapshot();
		if ( null === $snapshot ) {
			return array();
		}

		$post_type    = $context->get_post_type();
		$article_type = $this->get_article_type( '' !== $post_type ? $post_type : 'post' );

		if ( 'none' === $article_type ) {
			return array();
		}

		$home       = $context->get_home_url();
		$page       = $context->get_canonical_url();
		$webpage_id = Schema_Ids::webpage( $page );

		$headline = $snapshot->get_title();

		$node = array(
			'@type'            => $article_type,
			'@id'              => Schema_Ids::node( $page, 'article' ),
			'headline'         => $headline,
			'datePublished'    => $snapshot->get_published_date(),
			'dateModified'     => $snapshot->get_modified_date(),
			'isPartOf'         => Schema_Ids::ref( $webpage_id ),
			'mainEntityOfPage' => Schema_Ids::ref( $webpage_id ),
			'publisher'        => Site_Entity::ref( $home ),
			'inLanguage'       => $context->get_locale(),
			'url'              => $page,
		);

		// Author: reference a Person node for WP users, inline Person for custom authors.
		$author = $this->get_article_author( $post, $article_type, $page );
		if ( null !== $author ) {
			$node['author'] = $author;
		}

		// Featured image: reference the primary ImageObject owned by the WebPage provider.
		if ( $snapshot->has_article_image() ) {
			$node['image'] = Schema_Ids::ref( Schema_Ids::primary_image( $page ) );
		}

		// Description: SEO meta description, then excerpt.
		$description = $snapshot->get_article_description();
		if ( '' !== $description ) {
			$node['description'] = $description;
		}

		// Primary/first category.
		$section = $this->get_article_section( $post );
		if ( '' !== $section ) {
			$node['articleSection'] = $section;
		}

		// Tags as keywords.
		$keywords = $this->get_keywords( $post );
		if ( '' !== $keywords ) {
			$node['keywords'] = $keywords;
		}

		// Word count from stripped content.
		$word_count = $this->get_word_count( $post );
		if ( $word_count > 0 ) {
			$node['wordCount'] = $word_count;
		}

		// Comment count.
		$comment_count = (int) get_comments_number( $post );
		if ( $comment_count > 0 ) {
			$node['commentCount'] = $comment_count;
		}

		$node = array_merge(
			$node,
			$this->translation_relationship_builder->build_for_post(
				$post->ID,
				$post->post_type,
				'article'
			)
		);

		return array( $node );
	}

	/**
	 * Get the article type assignment for a post type.
	 *
	 * @param string $post_type Post type name.
	 * @return string Article type or 'none'.
	 */
	private function get_article_type( string $post_type ): string {
		$default = 'post' === $post_type ? 'BlogPosting' : 'none';
		$value   = \PressWOW\SEO\Options\Settings_Repository::shared()->string( "pwseo_schema_article_{$post_type}", $default );

		return in_array( $value, self::ARTICLE_TYPES, true ) ? $value : 'none';
	}

	/**
	 * Resolve the article author and shape it for the graph.
	 *
	 * Author resolution still delegates to schema-post (`get_resolved_author()`),
	 * preserving every author-source setting. Only the final shaping changes:
	 *
	 * - A WordPress-user author (the `user` source, or the no-schema-post
	 *   fallback) is emitted as a `@id` reference to the Person node owned by the
	 *   Person provider, anchored to the author archive URL.
	 * - A non-user "custom" Person keeps an inline Person object, given an `@id`.
	 * - A "website" (Organization) author is kept inline as resolved.
	 *
	 * @param \WP_Post $post         Queried post.
	 * @param string   $article_type Active article schema type.
	 * @param string   $page         Canonical page URL.
	 * @return array<string, mixed>|null
	 */
	private function get_article_author( \WP_Post $post, string $article_type, string $page ): ?array {
		if ( null !== $this->schema_post ) {
			$resolved = $this->schema_post->get_resolved_author( $post->ID, $article_type );
			$author   = $resolved['author'] ?? null;
			$source   = (string) $resolved['source'];

			if ( ! is_array( $author ) ) {
				return null;
			}

			if ( 'user' === $source ) {
				$author_id = (int) $post->post_author;

				return Schema_Ids::ref( Schema_Ids::person_author( get_author_posts_url( $author_id ) ) );
			}

			if ( 'custom' === $source ) {
				$author['@id'] = Schema_Ids::node( $page, 'author' );

				return $author;
			}

			// 'website' (Organization) or any other shape: keep inline as resolved.
			return $author;
		}

		// Fallback: the WordPress post author is always a WP user, so reference it.
		$author_id   = (int) $post->post_author;
		$author_name = get_the_author_meta( 'display_name', $author_id );
		if ( ! $author_name ) {
			return null;
		}

		return Schema_Ids::ref( Schema_Ids::person_author( get_author_posts_url( $author_id ) ) );
	}

	/**
	 * Resolve the primary (first) category name for `articleSection`.
	 *
	 * @param \WP_Post $post Queried post.
	 * @return string
	 */
	private function get_article_section( \WP_Post $post ): string {
		$categories = get_the_category( $post->ID );
		if ( empty( $categories ) ) {
			return '';
		}

		return (string) $categories[0]->name;
	}

	/**
	 * Build a comma-joined keyword string from the post's tags.
	 *
	 * @param \WP_Post $post Queried post.
	 * @return string
	 */
	private function get_keywords( \WP_Post $post ): string {
		$tags = get_the_tags( $post->ID );
		if ( empty( $tags ) || is_wp_error( $tags ) ) {
			return '';
		}

		$names = array();
		foreach ( $tags as $tag ) {
			$names[] = $tag->name;
		}

		return implode( ', ', $names );
	}

	/**
	 * Count the words in the post's rendered, stripped content.
	 *
	 * @param \WP_Post $post Queried post.
	 * @return int
	 */
	private function get_word_count( \WP_Post $post ): int {
		$content = wp_strip_all_tags( strip_shortcodes( (string) $post->post_content ) );

		return str_word_count( $content );
	}

	/**
	 * Render the settings form content.
	 *
	 * @return void
	 */
	public function render_settings(): void {
		if ( null !== $this->schema_post ) {
			$this->schema_post->render_schema_type_settings();
			?>
			<hr class="pwseo-divider">
			<?php
		}

		$this->render_article_type_settings();

		if ( null !== $this->schema_post ) :
			?>
			<hr class="pwseo-divider">
			<?php $this->schema_post->render_author_settings(); ?>
		<?php endif; ?>
		<?php
	}

	/**
	 * Render Article-family schema assignment settings.
	 *
	 * @return void
	 */
	private function render_article_type_settings(): void {
		$post_types = get_post_types( array( 'public' => true ), 'objects' );

		?>
		<div class="pwseo-section-heading"><?php esc_html_e( 'Article Types', 'presswow-seo' ); ?></div>
		<p class="pwseo-field__description">
		<?php esc_html_e( 'Choose the Article-family schema for each WordPress post type, such as BlogPosting or NewsArticle. Select None when a post type should not output article schema.', 'presswow-seo' ); ?>
		</p>
		<table class="pwseo-post-type-overrides">
		<?php foreach ( $post_types as $post_type ) : ?>
			<?php
			if ( 'attachment' === $post_type->name ) {
				continue;
			}
			$default = 'post' === $post_type->name ? 'BlogPosting' : 'none';
			$current = \PressWOW\SEO\Options\Settings_Repository::shared()->string( "pwseo_schema_article_{$post_type->name}", $default );
			?>
				<tr>
					<td><?php echo esc_html( $post_type->labels->singular_name ); ?></td>
					<td>
						<select name="pwseo_schema_article_<?php echo esc_attr( $post_type->name ); ?>">
			<?php foreach ( self::ARTICLE_TYPES as $type ) : ?>
								<option value="<?php echo esc_attr( $type ); ?>" <?php selected( $current, $type ); ?>>
				<?php echo esc_html( self::ARTICLE_TYPE_LABELS[ $type ] ); ?>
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
	 * Save settings from POST data.
	 *
	 * @param array<string, mixed> $post_data POST data.
	 * @return void
	 */
	public function save_settings( array $post_data ): void {
		$post_types = get_post_types( array( 'public' => true ), 'names' );

		foreach ( $post_types as $pt ) {
			if ( 'attachment' === $pt ) {
				continue;
			}

			$key   = "pwseo_schema_article_{$pt}";
			$value = is_string( $post_data[ $key ] ?? null ) ? sanitize_text_field( $post_data[ $key ] ) : 'none';

			if ( ! in_array( $value, self::ARTICLE_TYPES, true ) ) {
				$value = 'none';
			}

			\PressWOW\SEO\Options\Settings_Repository::shared()->update( $key, $value );
		}

		// Delegate Per-Post Schema save.
		if ( null !== $this->schema_post ) {
			$this->schema_post->save_settings( $post_data );
		}
	}
}
