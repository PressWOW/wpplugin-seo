<?php
/**
 * Google News readiness audit checks.
 *
 * @package PressWOW\SEO\Audit\Checks
 */

declare( strict_types=1 );

namespace PressWOW\SEO\Audit\Checks;

use PressWOW\SEO\Audit\Audit_Result;
use PressWOW\SEO\Audit\Meta_Extractor;
use PressWOW\SEO\Audit\Schema_Graph_Resolver;
use PressWOW\SEO\Audit\Url_Fetcher;

/**
 * Evaluates Article schema, dates, bylines, and publisher transparency for Google News.
 */
final class Google_News_Check extends Abstract_Audit_Check {

	use Multi_Rule_Check_Trait;

	public const RULE_ARTICLE_SCHEMA = 'google-news-article-schema';
	public const RULE_DATES          = 'google-news-dates';
	public const RULE_BYLINE         = 'google-news-byline';
	public const RULE_PUBLISHER      = 'google-news-publisher';

	private const POLICY_URL = 'https://support.google.com/news/publisher-center/answer/6204050?hl=en-CA';

	protected static function rule_definitions(): array {
		return array(
			self::RULE_ARTICLE_SCHEMA => array( __( 'Article Schema', 'presswow-seo' ), __( 'Checks for Article, NewsArticle, or BlogPosting structured data.', 'presswow-seo' ) ),
			self::RULE_DATES          => array( __( 'Clear Article Dates', 'presswow-seo' ), __( 'Checks for publication or modification date signals.', 'presswow-seo' ) ),
			self::RULE_BYLINE         => array( __( 'Clear Byline', 'presswow-seo' ), __( 'Checks for author or byline signals.', 'presswow-seo' ) ),
			self::RULE_PUBLISHER      => array( __( 'Publisher Transparency', 'presswow-seo' ), __( 'Checks for publisher, organization, about, or contact signals.', 'presswow-seo' ) ),
		);
	}

	public function get_category(): string {
		return 'google-news';
	}

	protected function run_rule( string $rule_id, Url_Fetcher $fetcher, string $url ): Audit_Result {
		$body = $fetcher->get_body( $url );
		if ( '' === $body ) {
			return $this->fetch_failed( __( 'Could not fetch the page for this Google News readiness check.', 'presswow-seo' ) );
		}
		$json_ld = ( new Meta_Extractor( $body, $url ) )->get_json_ld();
		$schema  = $this->find_schema( $json_ld, array( 'NewsArticle', 'Article', 'BlogPosting' ) );

		return match ( $rule_id ) {
			self::RULE_ARTICLE_SCHEMA => $this->run_article_schema( $schema ),
			self::RULE_DATES          => $this->run_dates( $body, $schema ),
			self::RULE_BYLINE         => $this->run_byline( $body, $schema ),
			self::RULE_PUBLISHER      => $this->run_publisher( $body, $json_ld, $schema ),
			default                   => throw new \InvalidArgumentException( sprintf( 'Unknown Google News check rule: %s', esc_html( $rule_id ) ) ),
		};
	}

	/** @param array<string, mixed>|null $schema Article schema node. */
	private function run_article_schema( ?array $schema ): Audit_Result {
		if ( null !== $schema ) {
			$type     = Schema_Graph_Resolver::flatten_type( $schema['@type'] ?? 'Article' );
			$headline = (string) ( $schema['headline'] ?? '' );
			/* translators: 1: schema type, 2: headline */
			return $this->single_result( Audit_Result::STATUS_GREEN, 'Article', sprintf( esc_html__( 'Found %1$s JSON-LD%2$s.', 'presswow-seo' ), $this->code( $type ), '' !== $headline ? ': ' . $this->code( $headline ) : '' ) );
		}
		return $this->single_result( Audit_Result::STATUS_YELLOW, 'Article', esc_html__( 'No Article, NewsArticle, or BlogPosting JSON-LD found.', 'presswow-seo' ) . $this->recommendation( __( 'Add Article or NewsArticle JSON-LD with headline, image, datePublished, dateModified, author, and publisher when available.', 'presswow-seo' ), "<script type=\"application/ld+json\">\n{\"@context\":\"https://schema.org\",\"@type\":\"NewsArticle\",\"headline\":\"Example headline\",\"datePublished\":\"2026-05-18T09:00:00Z\",\"author\":{\"@type\":\"Person\",\"name\":\"Jane Doe\"},\"image\":[\"https://example.com/image.jpg\"]}\n</script>", 'https://developers.google.com/search/docs/appearance/structured-data/article' ) );
	}

	/** @param array<string, mixed>|null $schema Article schema node. */
	private function run_dates( string $body, ?array $schema ): Audit_Result {
		$found = array();
		foreach ( array( 'datePublished', 'dateModified' ) as $field ) {
			if ( ! empty( $schema[ $field ] ) ) {
				$found[] = $this->badge_line( 'green', $field, $this->code( (string) $schema[ $field ] ) );
			}
		}

		$processor = new \WP_HTML_Tag_Processor( $body );
		$found_og  = false;
		$found_tm  = false;
		while ( $processor->next_tag() ) {
			$tag = $processor->get_tag();
			if ( ! $found_og && 'META' === $tag ) {
				$prop = strtolower( (string) ( $processor->get_attribute( 'property' ) ?? $processor->get_attribute( 'name' ) ?? '' ) );
				$val  = $processor->get_attribute( 'content' );
				if ( 'article:published_time' === $prop && is_string( $val ) && '' !== $val ) {
					$found_og = true;
					$found[]  = $this->badge_line( 'green', 'article:published_time', $this->code( $val ) );
				}
			} elseif ( ! $found_tm && 'TIME' === $tag ) {
				$dt = $processor->get_attribute( 'datetime' );
				if ( is_string( $dt ) && '' !== $dt ) {
					$found_tm = true;
					$found[]  = $this->badge_line( 'green', 'time', $this->code( $dt ) );
				}
			}
			if ( $found_og && $found_tm ) {
				break;
			}
		}

		return array() !== $found
		? new Audit_Result( Audit_Result::STATUS_GREEN, $this->detail_list( $found ) )
		: $this->single_result( Audit_Result::STATUS_RED, 'dates', esc_html__( 'No clear article date signal found.', 'presswow-seo' ) . $this->recommendation( __( 'Show a visible publication date and add machine-readable datePublished/dateModified in Article JSON-LD.', 'presswow-seo' ), "<time datetime=\"2026-05-18T09:00:00Z\">May 18, 2026</time>\n\"datePublished\": \"2026-05-18T09:00:00Z\"", self::POLICY_URL ) );
	}

	/** @param array<string, mixed>|null $schema Article schema node. */
	private function run_byline( string $body, ?array $schema ): Audit_Result {
		if ( ! empty( $schema['author'] ) ) {
			return $this->single_result( Audit_Result::STATUS_GREEN, 'JSON-LD author', $this->code( $this->entity_name( $schema['author'], __( 'Author object found', 'presswow-seo' ) ) ) );
		}
		$processor = new \WP_HTML_Tag_Processor( $body );
		while ( $processor->next_tag( 'META' ) ) {
			$content = 'author' === strtolower( (string) $processor->get_attribute( 'name' ) ) ? $processor->get_attribute( 'content' ) : null;
			if ( is_string( $content ) && '' !== $content ) {
				return $this->single_result( Audit_Result::STATUS_GREEN, 'meta author', $this->code( $content ) );
			}
		}
		if ( 1 === preg_match( '/<[^>]*(?:class|rel)=["\'][^"\']*(?:author|byline)[^"\']*["\'][^>]*>(.*?)<\/[^>]+>/is', $body, $m ) ) {
			$byline = $this->plain_text( $m[1] );
			return $this->single_result( Audit_Result::STATUS_GREEN, 'visible byline', $this->code( '' !== $byline ? $byline : __( 'Byline element found', 'presswow-seo' ) ) );
		}
		return $this->single_result( Audit_Result::STATUS_RED, 'byline', esc_html__( 'No author or byline signal found.', 'presswow-seo' ) . $this->recommendation( __( 'Show a visible byline and add author markup. Google News policies expect clear dates and bylines.', 'presswow-seo' ), "<span class=\"byline\">By Jane Doe</span>\n\"author\": {\"@type\": \"Person\", \"name\": \"Jane Doe\", \"url\": \"https://example.com/authors/jane-doe\"}", self::POLICY_URL ) );
	}

	/**
	 * @param array<int, array<string, mixed>> $json_ld All flattened JSON-LD items.
	 * @param array<string, mixed>|null        $schema  Article schema node.
	 */
	private function run_publisher( string $body, array $json_ld, ?array $schema ): Audit_Result {
		if ( ! empty( $schema['publisher'] ) ) {
			return $this->single_result( Audit_Result::STATUS_GREEN, 'JSON-LD publisher', $this->code( $this->entity_name( $schema['publisher'], __( 'Publisher object found', 'presswow-seo' ) ) ) );
		}
		$org = $this->find_schema( $json_ld, array( 'Organization' ) );
		if ( null !== $org ) {
			return $this->single_result( Audit_Result::STATUS_GREEN, 'Organization schema', $this->code( (string) ( $org['name'] ?? __( 'Organization object found', 'presswow-seo' ) ) ) );
		}
		if ( 1 === preg_match( '/<a\s+[^>]*href=["\']([^"\']*(?:about|contact|impressum|team|staff)[^"\']*)["\'][^>]*>(.*?)<\/a>/is', $body, $m ) ) {
			$text = $this->plain_text( $m[2] );
			/* translators: 1: transparency link text, 2: transparency link URL. */
			return $this->single_result( Audit_Result::STATUS_GREEN, 'transparency link', sprintf( esc_html__( 'Found %1$s: %2$s', 'presswow-seo' ), $this->code( '' !== $text ? $text : __( 'link', 'presswow-seo' ) ), $this->code( $m[1] ) ) );
		}
		return $this->single_result( Audit_Result::STATUS_YELLOW, 'publisher', esc_html__( 'No publisher/transparency signal found.', 'presswow-seo' ) . $this->recommendation( __( 'Add publisher information and visible About/Contact links. Google News transparency policy expects information about authors, publication, publisher, company/network, and contact details.', 'presswow-seo' ), "\"publisher\": {\"@type\": \"Organization\", \"name\": \"Example News\", \"url\": \"https://example.com/\"}\n<a href=\"/about/\">About</a> <a href=\"/contact/\">Contact</a>", self::POLICY_URL ) );
	}

	private function plain_text( string $html ): string {
		return trim( html_entity_decode( wp_strip_all_tags( $html ), ENT_QUOTES, 'UTF-8' ) );
	}

	private function entity_name( mixed $entity, string $fallback ): string {
		return is_string( $entity ) ? $entity : ( is_array( $entity ) ? ( isset( $entity['name'] ) ? (string) $entity['name'] : ( isset( $entity[0] ) ? $this->entity_name( $entity[0], $fallback ) : $fallback ) ) : $fallback );
	}

	/**
	 * @param array<int, array<string, mixed>> $items JSON-LD schema items.
	 * @param array<int, string>               $types Accepted @type values.
	 * @return array<string, mixed>|null
	 */
	private function find_schema( array $items, array $types ): ?array {
		foreach ( $items as $item ) {
			$t = $item['@type'] ?? '';
			if ( array() !== array_intersect( $types, is_array( $t ) ? $t : array( $t ) ) ) {
				return $item;
			}
		}
		return null;
	}
}
