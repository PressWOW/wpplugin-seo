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

	/** @var array<string, mixed> */
	private array $cache = array();

	private function __construct(
		private \WP_Post $post,
	) {}

	public static function for_post( \WP_Post $post ): self {
		return new self( $post );
	}

	public function get_post(): \WP_Post {
		return $this->post;
	}

	public function get_post_id(): int {
		return $this->post->ID;
	}

	public function get_title(): string {
		return (string) $this->memo(
			'title',
			function (): string {
				$title = get_the_title( $this->post );

				return '' !== $title ? $title : (string) get_bloginfo( 'name' );
			}
		);
	}

	public function get_permalink(): string|false {
		/** @var string|false $permalink */
		$permalink = $this->memo( 'permalink', fn(): mixed => get_permalink( $this->post ) );

		return $permalink;
	}

	public function get_published_date(): string {
		return (string) $this->memo( 'published_date', fn(): string => (string) get_the_date( 'c', $this->post ) );
	}

	public function get_modified_date(): string {
		return (string) $this->memo( 'modified_date', fn(): string => (string) get_the_modified_date( 'c', $this->post ) );
	}

	public function get_author_posts_url(): string {
		return (string) $this->memo( 'author_posts_url', fn(): string => get_author_posts_url( (int) $this->post->post_author ) );
	}

	public function get_webpage_description(): string {
		$description = $this->get_seo_description();
		if ( '' !== $description ) {
			return $description;
		}

		return has_excerpt( $this->post ) ? wp_strip_all_tags( $this->get_excerpt() ) : '';
	}

	public function get_article_description(): string {
		$description = $this->get_seo_description();

		return '' !== $description ? $description : trim( $this->get_excerpt() );
	}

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

	public function has_primary_image(): bool {
		return $this->get_thumbnail_id() > 0;
	}

	public function has_article_image(): bool {
		return (bool) $this->memo(
			'article_image',
			fn(): bool => (bool) apply_filters( 'has_post_thumbnail', $this->has_primary_image(), $this->post, $this->get_thumbnail_id() )
		);
	}

	public function get_primary_image_url(): string {
		return (string) $this->memo(
			'primary_image_url',
			function (): string {
				$thumb_id = $this->get_thumbnail_id();
				$url      = $thumb_id > 0 ? wp_get_attachment_image_url( $thumb_id, 'full' ) : false;

				return is_string( $url ) ? $url : '';
			}
		);
	}

	public function get_rich_image_url(): string {
		return (string) $this->memo(
			'rich_image_url',
			function (): string {
				$thumb_id = $this->get_thumbnail_id();
				$url      = $thumb_id > 0 ? wp_get_attachment_url( $thumb_id ) : false;

				return is_string( $url ) ? $url : '';
			}
		);
	}

	/** @return array<string, mixed> */
	public function get_primary_image_metadata(): array {
		/** @var array<string, mixed> $meta */
		$meta = $this->memo(
			'image_metadata',
			function (): array {
				$thumb_id = $this->get_thumbnail_id();
				$metadata = $thumb_id > 0 ? wp_get_attachment_metadata( $thumb_id ) : false;

				return is_array( $metadata ) ? $metadata : array();
			}
		);

		return $meta;
	}

	public function get_primary_image_caption(): string {
		return (string) $this->memo(
			'image_caption',
			function (): string {
				$thumb_id = $this->get_thumbnail_id();
				$caption  = $thumb_id > 0 ? wp_get_attachment_caption( $thumb_id ) : false;

				return is_string( $caption ) ? $caption : '';
			}
		);
	}

	/** @return array<array-key, mixed> */
	public function get_schema_data(): array {
		/** @var array<array-key, mixed> $data */
		$data = $this->memo( 'schema_data', fn(): array => (array) get_post_meta( $this->post->ID, '_pwseo_schema_data', true ) );

		return $data;
	}

	/** @return array<string, mixed> */
	public function get_rich_base_data(): array {
		/** @var array<string, mixed> $base */
		$base = $this->memo(
			'rich_base_data',
			function (): array {
				$data      = array(
					'name'        => $this->get_title(),
					'url'         => $this->get_permalink(),
					'description' => $this->get_rich_description(),
				);
				$image_url = $this->get_rich_image_url();
				if ( '' !== $image_url ) {
					$data['image'] = $image_url;
				}

				return $data;
			}
		);

		return $base;
	}

	private function get_seo_description(): string {
		return (string) $this->memo( 'seo_description', fn(): string => (string) get_post_meta( $this->post->ID, '_pwseo_description', true ) );
	}

	private function get_excerpt(): string {
		return (string) $this->memo( 'excerpt', fn(): string => (string) get_the_excerpt( $this->post ) );
	}

	private function get_thumbnail_id(): int {
		return (int) $this->memo( 'thumbnail_id', fn(): int => (int) get_post_thumbnail_id( $this->post ) );
	}

	/** @param callable(): mixed $compute */
	private function memo( string $key, callable $compute ): mixed {
		if ( ! array_key_exists( $key, $this->cache ) ) {
			$this->cache[ $key ] = $compute();
		}

		return $this->cache[ $key ];
	}
}
