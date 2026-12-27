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
use PressWOW\SEO\Audit\Url_Fetcher;
use PressWOW\SEO\Contracts\Audit_Check_Interface;

/**
 * Evaluates Article schema, dates, bylines, and publisher transparency for Google News.
 */
final class Google_News_Check implements Audit_Check_Interface {

	public const RULE_ARTICLE_SCHEMA = 'google-news-article-schema';
	public const RULE_DATES          = 'google-news-dates';
	public const RULE_BYLINE         = 'google-news-byline';
	public const RULE_PUBLISHER      = 'google-news-publisher';

	private const RULES = array(
		self::RULE_ARTICLE_SCHEMA,
		self::RULE_DATES,
		self::RULE_BYLINE,
		self::RULE_PUBLISHER,
	);

	/**
	 * Constructor.
	 *
	 * @param string $rule_id Google News check rule identifier.
	 * @throws \InvalidArgumentException When an unknown rule ID is passed.
	 */
	public function __construct(
		private readonly string $rule_id,
	) {
		if ( ! in_array( $rule_id, self::RULES, true ) ) {
			throw new \InvalidArgumentException( sprintf( 'Unknown Google News check rule: %s', esc_html( $rule_id ) ) );
		}
	}

	/**
	 * Return all Google News check instances in registration order.
	 *
	 * @return array<int, self>
	 */
	public static function all(): array {
		return array_map(
			static fn( string $rule_id ): self => new self( $rule_id ),
			self::RULES
		);
	}

	/**
	 * {@inheritDoc}
	 */
	public function get_id(): string {
		return $this->rule_id;
	}

	/**
	 * {@inheritDoc}
	 */
	public function get_category(): string {
		return 'google-news';
	}

	/**
	 * {@inheritDoc}
	 */
	public function get_name(): string {
		return match ( $this->rule_id ) {
			self::RULE_ARTICLE_SCHEMA => __( 'Article Schema', 'presswow-seo' ),
			self::RULE_DATES          => __( 'Clear Article Dates', 'presswow-seo' ),
			self::RULE_BYLINE         => __( 'Clear Byline', 'presswow-seo' ),
			self::RULE_PUBLISHER      => __( 'Publisher Transparency', 'presswow-seo' ),
			default                   => '',
		};
	}

	/**
	 * {@inheritDoc}
	 */
	public function get_description(): string {
		return match ( $this->rule_id ) {
			self::RULE_ARTICLE_SCHEMA => __( 'Checks for Article, NewsArticle, or BlogPosting structured data.', 'presswow-seo' ),
			self::RULE_DATES          => __( 'Checks for publication or modification date signals.', 'presswow-seo' ),
			self::RULE_BYLINE         => __( 'Checks for author or byline signals.', 'presswow-seo' ),
			self::RULE_PUBLISHER      => __( 'Checks for publisher, organization, about, or contact signals.', 'presswow-seo' ),
			default                   => '',
		};
	}

	/**
	 * {@inheritDoc}
	 */
	public function run( Url_Fetcher $fetcher, string $url ): Audit_Result {
		$body = $fetcher->get_body( $url );
		if ( '' === $body ) {
			return $this->fetch_failed();
		}

		return match ( $this->rule_id ) {
			self::RULE_ARTICLE_SCHEMA => $this->run_article_schema( $body, $url ),
			self::RULE_DATES          => $this->run_dates( $body, $url ),
			self::RULE_BYLINE         => $this->run_byline( $body, $url ),
			self::RULE_PUBLISHER      => $this->run_publisher( $body, $url ),
			default                   => throw new \InvalidArgumentException( sprintf( 'Unknown Google News check rule: %s', esc_html( $this->rule_id ) ) ),
		};
	}

	/**
	 * Check for Article, NewsArticle, or BlogPosting structured data.
	 *
	 * @param string $body Response HTML.
	 * @param string $url  Audited URL.
	 * @return Audit_Result
	 */
	private function run_article_schema( string $body, string $url ): Audit_Result {
		$schema = $this->find_article_schema( ( new Meta_Extractor( $body, $url ) )->get_json_ld() );
		if ( null !== $schema ) {
			$type     = $schema['@type'] ?? 'Article';
			$type     = is_array( $type ) ? implode( ', ', array_map( 'strval', $type ) ) : (string) $type;
			$headline = (string) ( $schema['headline'] ?? '' );
			$found    = sprintf(
				/* translators: 1: schema type, 2: headline */
				esc_html__( 'Found %1$s JSON-LD%2$s.', 'presswow-seo' ),
				'<code>' . esc_html( $type ) . '</code>',
				'' !== $headline ? ': <code>' . esc_html( $headline ) . '</code>' : ''
			);

			return new Audit_Result( Audit_Result::STATUS_GREEN, $this->detail_list( array( $this->badge( 'green', 'Article' ) . $found ) ) );
		}

		return new Audit_Result(
			Audit_Result::STATUS_YELLOW,
			$this->detail_list(
				array(
					$this->badge( 'yellow', 'Article' ) . esc_html__( 'No Article, NewsArticle, or BlogPosting JSON-LD found.', 'presswow-seo' ) . $this->recommendation(
						__( 'Add Article or NewsArticle JSON-LD with headline, image, datePublished, dateModified, author, and publisher when available.', 'presswow-seo' ),
						'<script type="application/ld+json">' . "\n" . '{"@context":"https://schema.org","@type":"NewsArticle","headline":"Example headline","datePublished":"2026-05-18T09:00:00Z","author":{"@type":"Person","name":"Jane Doe"},"image":["https://example.com/image.jpg"]}' . "\n" . '</script>',
						'https://developers.google.com/search/docs/appearance/structured-data/article'
					),
				)
			)
		);
	}

	/**
	 * Check for publication or modification date signals.
	 *
	 * @param string $body Response HTML.
	 * @param string $url  Audited URL.
	 * @return Audit_Result
	 */
	private function run_dates( string $body, string $url ): Audit_Result {
		$schema = $this->find_article_schema( ( new Meta_Extractor( $body, $url ) )->get_json_ld() );
		$found  = array();

		if ( null !== $schema && ! empty( $schema['datePublished'] ) ) {
			$found[] = $this->badge( 'green', 'datePublished' ) . '<code>' . esc_html( (string) $schema['datePublished'] ) . '</code>';
		}

		if ( null !== $schema && ! empty( $schema['dateModified'] ) ) {
			$found[] = $this->badge( 'green', 'dateModified' ) . '<code>' . esc_html( (string) $schema['dateModified'] ) . '</code>';
		}

		if ( preg_match( '/<meta\s+[^>]*(?:property|name)=["\']article:published_time["\'][^>]*content=["\']([^"\']+)["\']/i', $body, $matches )
			|| preg_match( '/<meta\s+[^>]*content=["\']([^"\']+)["\'][^>]*(?:property|name)=["\']article:published_time["\']/i', $body, $matches )
		) {
			$found[] = $this->badge( 'green', 'article:published_time' ) . '<code>' . esc_html( $matches[1] ) . '</code>';
		}

		if ( preg_match( '/<time\s+[^>]*datetime=["\']([^"\']+)["\']/i', $body, $matches ) ) {
			$found[] = $this->badge( 'green', 'time' ) . '<code>' . esc_html( $matches[1] ) . '</code>';
		}

		if ( ! empty( $found ) ) {
			return new Audit_Result( Audit_Result::STATUS_GREEN, $this->detail_list( $found ) );
		}

		return new Audit_Result(
			Audit_Result::STATUS_RED,
			$this->detail_list(
				array(
					$this->badge( 'red', 'dates' ) . esc_html__( 'No clear article date signal found.', 'presswow-seo' ) . $this->recommendation(
						__( 'Show a visible publication date and add machine-readable datePublished/dateModified in Article JSON-LD.', 'presswow-seo' ),
						'<time datetime="2026-05-18T09:00:00Z">May 18, 2026</time>' . "\n" . '"datePublished": "2026-05-18T09:00:00Z"',
						'https://support.google.com/news/publisher-center/answer/6204050?hl=en-CA'
					),
				)
			)
		);
	}

	/**
	 * Check for author or byline signals.
	 *
	 * @param string $body Response HTML.
	 * @param string $url  Audited URL.
	 * @return Audit_Result
	 */
	private function run_byline( string $body, string $url ): Audit_Result {
		$schema = $this->find_article_schema( ( new Meta_Extractor( $body, $url ) )->get_json_ld() );
		if ( null !== $schema && ! empty( $schema['author'] ) ) {
			return new Audit_Result( Audit_Result::STATUS_GREEN, $this->detail_list( array( $this->badge( 'green', 'JSON-LD author' ) . '<code>' . esc_html( $this->author_name( $schema['author'] ) ) . '</code>' ) ) );
		}

		if ( preg_match( '/<meta\s+[^>]*name=["\']author["\'][^>]*content=["\']([^"\']+)["\']/i', $body, $matches )
			|| preg_match( '/<meta\s+[^>]*content=["\']([^"\']+)["\'][^>]*name=["\']author["\']/i', $body, $matches )
		) {
			return new Audit_Result( Audit_Result::STATUS_GREEN, $this->detail_list( array( $this->badge( 'green', 'meta author' ) . '<code>' . esc_html( $matches[1] ) . '</code>' ) ) );
		}

		if ( preg_match( '/<[^>]*(?:class|rel)=["\'][^"\']*(?:author|byline)[^"\']*["\'][^>]*>(.*?)<\/[^>]+>/is', $body, $matches ) ) {
			$byline = trim( html_entity_decode( wp_strip_all_tags( $matches[1] ), ENT_QUOTES, 'UTF-8' ) );
			return new Audit_Result( Audit_Result::STATUS_GREEN, $this->detail_list( array( $this->badge( 'green', 'visible byline' ) . '<code>' . esc_html( '' !== $byline ? $byline : __( 'Byline element found', 'presswow-seo' ) ) . '</code>' ) ) );
		}

		return new Audit_Result(
			Audit_Result::STATUS_RED,
			$this->detail_list(
				array(
					$this->badge( 'red', 'byline' ) . esc_html__( 'No author or byline signal found.', 'presswow-seo' ) . $this->recommendation(
						__( 'Show a visible byline and add author markup. Google News policies expect clear dates and bylines.', 'presswow-seo' ),
						'<span class="byline">By Jane Doe</span>' . "\n" . '"author": {"@type": "Person", "name": "Jane Doe", "url": "https://example.com/authors/jane-doe"}',
						'https://support.google.com/news/publisher-center/answer/6204050?hl=en-CA'
					),
				)
			)
		);
	}

	/**
	 * Check for publisher, organization, about, or contact signals.
	 *
	 * @param string $body Response HTML.
	 * @param string $url  Audited URL.
	 * @return Audit_Result
	 */
	private function run_publisher( string $body, string $url ): Audit_Result {
		$json_ld = ( new Meta_Extractor( $body, $url ) )->get_json_ld();
		$schema  = $this->find_article_schema( $json_ld );
		if ( null !== $schema && ! empty( $schema['publisher'] ) ) {
			return new Audit_Result( Audit_Result::STATUS_GREEN, $this->detail_list( array( $this->badge( 'green', 'JSON-LD publisher' ) . '<code>' . esc_html( $this->publisher_name( $schema['publisher'] ) ) . '</code>' ) ) );
		}

		foreach ( $json_ld as $item ) {
			$type = $item['@type'] ?? '';
			if ( 'Organization' === $type || ( is_array( $type ) && in_array( 'Organization', $type, true ) ) ) {
				return new Audit_Result( Audit_Result::STATUS_GREEN, $this->detail_list( array( $this->badge( 'green', 'Organization schema' ) . '<code>' . esc_html( (string) ( $item['name'] ?? __( 'Organization object found', 'presswow-seo' ) ) ) . '</code>' ) ) );
			}
		}

		if ( preg_match( '/<a\s+[^>]*href=["\']([^"\']*(?:about|contact|impressum|team|staff)[^"\']*)["\'][^>]*>(.*?)<\/a>/is', $body, $matches ) ) {
			$text = trim( html_entity_decode( wp_strip_all_tags( $matches[2] ), ENT_QUOTES, 'UTF-8' ) );

			return new Audit_Result(
				Audit_Result::STATUS_GREEN,
				$this->detail_list(
					array(
						$this->badge( 'green', 'transparency link' ) . sprintf(
							/* translators: 1: transparency link text, 2: transparency link URL. */
							esc_html__( 'Found %1$s: %2$s', 'presswow-seo' ),
							'<code>' . esc_html( '' !== $text ? $text : __( 'link', 'presswow-seo' ) ) . '</code>',
							'<code>' . esc_html( $matches[1] ) . '</code>'
						),
					)
				)
			);
		}

		return new Audit_Result(
			Audit_Result::STATUS_YELLOW,
			$this->detail_list(
				array(
					$this->badge( 'yellow', 'publisher' ) . esc_html__( 'No publisher/transparency signal found.', 'presswow-seo' ) . $this->recommendation(
						__( 'Add publisher information and visible About/Contact links. Google News transparency policy expects information about authors, publication, publisher, company/network, and contact details.', 'presswow-seo' ),
						'"publisher": {"@type": "Organization", "name": "Example News", "url": "https://example.com/"}' . "\n" . '<a href="/about/">About</a> <a href="/contact/">Contact</a>',
						'https://support.google.com/news/publisher-center/answer/6204050?hl=en-CA'
					),
				)
			)
		);
	}

	/**
	 * Extract display name from an author schema value.
	 *
	 * @param mixed $author Author value.
	 * @return string
	 */
	private function author_name( mixed $author ): string {
		if ( is_string( $author ) ) {
			return $author;
		}

		if ( is_array( $author ) && isset( $author['name'] ) ) {
			return (string) $author['name'];
		}

		if ( is_array( $author ) && isset( $author[0] ) ) {
			return $this->author_name( $author[0] );
		}

		return __( 'Author object found', 'presswow-seo' );
	}

	/**
	 * Extract display name from a publisher schema value.
	 *
	 * @param mixed $publisher Publisher value.
	 * @return string
	 */
	private function publisher_name( mixed $publisher ): string {
		if ( is_string( $publisher ) ) {
			return $publisher;
		}

		if ( is_array( $publisher ) && isset( $publisher['name'] ) ) {
			return (string) $publisher['name'];
		}

		return __( 'Publisher object found', 'presswow-seo' );
	}

	/**
	 * Find the first Article, NewsArticle, or BlogPosting JSON-LD node.
	 *
	 * @param array<int, array<string, mixed>> $items JSON-LD schema items.
	 * @return array<string, mixed>|null
	 */
	private function find_article_schema( array $items ): ?array {
		foreach ( $items as $item ) {
			$item_type = $item['@type'] ?? '';
			foreach ( array( 'NewsArticle', 'Article', 'BlogPosting' ) as $type ) {
				if ( is_array( $item_type ) && in_array( $type, $item_type, true ) ) {
					return $item;
				}
				if ( $type === $item_type ) {
					return $item;
				}
			}
		}

		return null;
	}

	/**
	 * Render a status badge.
	 *
	 * @param string $status Badge status.
	 * @param string $label  Badge label.
	 * @return string
	 */
	private function badge( string $status, string $label ): string {
		return '<span class="pwseo-audit__badge pwseo-audit__badge--' . esc_attr( $status ) . '">' . esc_html( $label ) . '</span> ';
	}

	/**
	 * Render detail list.
	 *
	 * @param array<int, string> $items Detail list item HTML.
	 * @return string
	 */
	private function detail_list( array $items ): string {
		$html = '<ul class="pwseo-audit__detail-list">';
		foreach ( $items as $item ) {
			$html .= '<li>' . $item . '</li>';
		}

		return $html . '</ul>';
	}

	/**
	 * Render remediation guidance for non-passing checks.
	 *
	 * @param string $text    Guidance text.
	 * @param string $example Optional code example.
	 * @param string $source  Optional source URL.
	 * @return string
	 */
	private function recommendation( string $text, string $example = '', string $source = '' ): string {
		$html = '<div class="pwseo-audit__recommendation"><strong>' . esc_html__( 'How to fix:', 'presswow-seo' ) . '</strong> ' . esc_html( $text );
		if ( '' !== $example ) {
			$html .= '<pre><code>' . esc_html( $example ) . '</code></pre>';
		}
		if ( '' !== $source ) {
			$html .= '<br><a href="' . esc_url( $source ) . '" target="_blank" rel="noopener noreferrer">' . esc_html__( 'Reference', 'presswow-seo' ) . '</a>';
		}

		return $html . '</div>';
	}

	/**
	 * Return standardized failure when the page could not be fetched.
	 *
	 * @return Audit_Result
	 */
	private function fetch_failed(): Audit_Result {
		return new Audit_Result( Audit_Result::STATUS_RED, '<p>' . esc_html__( 'Could not fetch the page for this Google News readiness check.', 'presswow-seo' ) . '</p>' );
	}
}
