<?php
/**
 * Lazy singular schema input snapshot.
 *
 * @package PressWOW\SEO\Schema
 */

declare( strict_types=1 );

namespace PressWOW\SEO\Schema;

/**
 * Memoizes request-stable post data shared by singular graph providers.
 */
final class Singular_Schema_Snapshot {

	private bool $title_resolved             = false;
	private string $title                    = '';
	private bool $permalink_resolved         = false;
	private string|false $permalink          = false;
	private bool $published_date_resolved    = false;
	private string $published_date           = '';
	private bool $modified_date_resolved     = false;
	private string $modified_date            = '';
	private bool $seo_description_resolved   = false;
	private string $seo_description          = '';
	private bool $excerpt_resolved           = false;
	private string $excerpt                  = '';
	private bool $thumbnail_id_resolved      = false;
	private int $thumbnail_id                = 0;
	private bool $article_image_resolved     = false;
	private bool $article_image              = false;
	private bool $primary_image_url_resolved = false;
	private string $primary_image_url        = '';
	private bool $rich_image_url_resolved    = false;
	private string $rich_image_url           = '';
	private bool $image_metadata_resolved    = false;

	/** @var array<string, mixed> */
	private array $image_metadata = array();

	private bool $image_caption_resolved = false;
	private string $image_caption        = '';
	private bool $schema_data_resolved   = false;

	/** @var array<array-key, mixed> */
	private array $schema_data = array();

	private bool $rich_base_data_resolved = false;

	/** @var array<string, mixed> */
	private array $rich_base_data = array();

	private function __construct(
		private \WP_Post $post,
	) {}

	/**
	 * Create a snapshot for one queried post.
	 *
	 * @param \WP_Post $post Queried post.
	 * @return self
	 */
	public static function for_post( \WP_Post $post ): self {
		return new self( $post );
	}

	/** @return \WP_Post Queried post. */
	public function get_post(): \WP_Post {
		return $this->post;
	}

	/** @return int Queried post identifier. */
	public function get_post_id(): int {
		return $this->post->ID;
	}

	/** @return string Post title with the existing site-name fallback. */
	public function get_title(): string {
		if ( ! $this->title_resolved ) {
			$this->title = get_the_title( $this->post );
			if ( '' === $this->title ) {
				$this->title = (string) get_bloginfo( 'name' );
			}
			$this->title_resolved = true;
		}

		return $this->title;
	}

	/** @return string|false Post permalink. */
	public function get_permalink(): string|false {
		if ( ! $this->permalink_resolved ) {
			$this->permalink          = get_permalink( $this->post );
			$this->permalink_resolved = true;
		}

		return $this->permalink;
	}

	/** @return string ISO 8601 publication date. */
	public function get_published_date(): string {
		if ( ! $this->published_date_resolved ) {
			$this->published_date          = (string) get_the_date( 'c', $this->post );
			$this->published_date_resolved = true;
		}

		return $this->published_date;
	}

	/** @return string ISO 8601 modification date. */
	public function get_modified_date(): string {
		if ( ! $this->modified_date_resolved ) {
			$this->modified_date          = (string) get_the_modified_date( 'c', $this->post );
			$this->modified_date_resolved = true;
		}

		return $this->modified_date;
	}

	/** @return string WebPage description with explicit-excerpt fallback. */
	public function get_webpage_description(): string {
		$description = $this->get_seo_description();
		if ( '' !== $description ) {
			return $description;
		}

		if ( ! has_excerpt( $this->post ) ) {
			return '';
		}

		return wp_strip_all_tags( $this->get_excerpt() );
	}

	/** @return string Article description with WordPress excerpt fallback. */
	public function get_article_description(): string {
		$description = $this->get_seo_description();
		if ( '' !== $description ) {
			return $description;
		}

		return trim( $this->get_excerpt() );
	}

	/** @return string Rich-type description with excerpt and content fallbacks. */
	public function get_rich_description(): string {
		$description = $this->get_seo_description();
		if ( '' !== $description ) {
			return $description;
		}

		if ( '' !== $this->post->post_excerpt ) {
			return wp_strip_all_tags( $this->post->post_excerpt );
		}

		return wp_trim_words( wp_strip_all_tags( $this->post->post_content ), 30 );
	}

	/** @return bool Whether the post has a featured image identifier. */
	public function has_primary_image(): bool {
		return $this->get_thumbnail_id() > 0;
	}

	/** @return bool Whether Article schema should reference the featured image. */
	public function has_article_image(): bool {
		if ( ! $this->article_image_resolved ) {
			$this->article_image          = (bool) apply_filters(
				'has_post_thumbnail',
				$this->has_primary_image(),
				$this->post,
				$this->get_thumbnail_id()
			);
			$this->article_image_resolved = true;
		}

		return $this->article_image;
	}

	/** @return string Full-size featured-image URL for the ImageObject node. */
	public function get_primary_image_url(): string {
		if ( ! $this->primary_image_url_resolved ) {
			$url                              = wp_get_attachment_image_url( $this->get_thumbnail_id(), 'full' );
			$this->primary_image_url          = is_string( $url ) ? $url : '';
			$this->primary_image_url_resolved = true;
		}

		return $this->primary_image_url;
	}

	/** @return string Featured-image URL used by rich-type builders. */
	public function get_rich_image_url(): string {
		if ( ! $this->rich_image_url_resolved ) {
			$url                           = wp_get_attachment_url( $this->get_thumbnail_id() );
			$this->rich_image_url          = is_string( $url ) ? $url : '';
			$this->rich_image_url_resolved = true;
		}

		return $this->rich_image_url;
	}

	/** @return array<string, mixed> Featured-image attachment metadata. */
	public function get_primary_image_metadata(): array {
		if ( ! $this->image_metadata_resolved ) {
			$metadata                      = wp_get_attachment_metadata( $this->get_thumbnail_id() );
			$this->image_metadata          = is_array( $metadata ) ? $metadata : array();
			$this->image_metadata_resolved = true;
		}

		return $this->image_metadata;
	}

	/** @return string Featured-image caption. */
	public function get_primary_image_caption(): string {
		if ( ! $this->image_caption_resolved ) {
			$caption                      = wp_get_attachment_caption( $this->get_thumbnail_id() );
			$this->image_caption          = is_string( $caption ) ? $caption : '';
			$this->image_caption_resolved = true;
		}

		return $this->image_caption;
	}

	/** @return array<array-key, mixed> Raw stored schema data. */
	public function get_schema_data(): array {
		if ( ! $this->schema_data_resolved ) {
			$this->schema_data          = (array) get_post_meta( $this->post->ID, '_pwseo_schema_data', true );
			$this->schema_data_resolved = true;
		}

		return $this->schema_data;
	}

	/**
	 * Get the shared base data consumed by rich-type builders.
	 *
	 * @return array<string, mixed>
	 */
	public function get_rich_base_data(): array {
		if ( ! $this->rich_base_data_resolved ) {
			$this->rich_base_data = array(
				'name'        => $this->get_title(),
				'url'         => $this->get_permalink(),
				'description' => $this->get_rich_description(),
			);

			$image_url = $this->get_rich_image_url();
			if ( '' !== $image_url ) {
				$this->rich_base_data['image'] = $image_url;
			}

			$this->rich_base_data_resolved = true;
		}

		return $this->rich_base_data;
	}

	/** @return string Stored SEO description. */
	private function get_seo_description(): string {
		if ( ! $this->seo_description_resolved ) {
			$this->seo_description          = (string) get_post_meta( $this->post->ID, '_pwseo_description', true );
			$this->seo_description_resolved = true;
		}

		return $this->seo_description;
	}

	/** @return string WordPress-resolved excerpt. */
	private function get_excerpt(): string {
		if ( ! $this->excerpt_resolved ) {
			$this->excerpt          = (string) get_the_excerpt( $this->post );
			$this->excerpt_resolved = true;
		}

		return $this->excerpt;
	}

	/** @return int Featured-image attachment identifier. */
	private function get_thumbnail_id(): int {
		if ( ! $this->thumbnail_id_resolved ) {
			$this->thumbnail_id          = (int) get_post_thumbnail_id( $this->post );
			$this->thumbnail_id_resolved = true;
		}

		return $this->thumbnail_id;
	}
}
