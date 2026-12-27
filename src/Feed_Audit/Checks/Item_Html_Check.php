<?php
/**
 * Feed item HTML structure audit checks.
 *
 * @package PressWOW\SEO\Feed_Audit\Checks
 */

declare( strict_types=1 );

namespace PressWOW\SEO\Feed_Audit\Checks;

use PressWOW\SEO\Audit\Audit_Result;
use PressWOW\SEO\Audit\Url_Fetcher;
use PressWOW\SEO\Contracts\Audit_Check_Interface;

/**
 * Evaluates description and full-content HTML fragments across feed items.
 */
final class Item_Html_Check extends Abstract_Feed_Check implements Audit_Check_Interface {

	public const RULE_DESCRIPTION_HTML  = 'feed-description-html';
	public const RULE_FULL_CONTENT_HTML = 'feed-full-content-html';

	private const RULES = array(
		self::RULE_DESCRIPTION_HTML,
		self::RULE_FULL_CONTENT_HTML,
	);

	/**
	 * Tags that should not appear inside syndicated feed item HTML.
	 */
	private const UNSAFE_TAGS = array(
		'SCRIPT',
		'STYLE',
		'IFRAME',
		'FORM',
		'INPUT',
		'BUTTON',
		'OBJECT',
		'EMBED',
	);

	/**
	 * Tags that indicate a full document instead of an item fragment.
	 */
	private const DOCUMENT_TAGS = array(
		'HTML',
		'HEAD',
		'BODY',
	);

	/**
	 * Tags that make long item HTML scannable in feed readers.
	 */
	private const STRUCTURE_TAGS = array(
		'P',
		'UL',
		'OL',
		'LI',
		'H2',
		'H3',
		'H4',
		'BLOCKQUOTE',
		'FIGURE',
		'TABLE',
	);

	/**
	 * Constructor.
	 *
	 * @param string $rule_id Item HTML check rule identifier.
	 * @throws \InvalidArgumentException When an unknown rule ID is passed.
	 */
	public function __construct(
		private readonly string $rule_id,
	) {
		if ( ! in_array( $rule_id, self::RULES, true ) ) {
			throw new \InvalidArgumentException( sprintf( 'Unknown item HTML check rule: %s', esc_html( $rule_id ) ) );
		}
	}

	/**
	 * Return all item HTML check instances in registration order.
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
		return 'feed-items';
	}

	/**
	 * {@inheritDoc}
	 */
	public function get_name(): string {
		return match ( $this->rule_id ) {
			self::RULE_DESCRIPTION_HTML  => __( 'Description HTML Structure', 'presswow-seo' ),
			self::RULE_FULL_CONTENT_HTML => __( 'Full Content HTML Structure', 'presswow-seo' ),
			default                      => '',
		};
	}

	/**
	 * {@inheritDoc}
	 */
	public function get_description(): string {
		return match ( $this->rule_id ) {
			self::RULE_DESCRIPTION_HTML  => __( 'Checks whether item descriptions use clean, feed-safe HTML fragments.', 'presswow-seo' ),
			self::RULE_FULL_CONTENT_HTML => __( 'Checks whether full-content fields use clean, feed-safe HTML fragments when present.', 'presswow-seo' ),
			default                      => '',
		};
	}

	/**
	 * {@inheritDoc}
	 */
	public function run( Url_Fetcher $fetcher, string $url ): Audit_Result {
		$feed = $this->parse_feed( $fetcher, $url );

		if ( self::RULE_DESCRIPTION_HTML === $this->rule_id ) {
			return $this->analyze_item_html(
				$feed['items'],
				'summary_html',
				'summary',
				__( 'description HTML', 'presswow-seo' ),
				false
			);
		}

		return $this->analyze_item_html(
			$feed['items'],
			'content_html',
			'content',
			__( 'full-content HTML', 'presswow-seo' ),
			true
		);
	}

	/**
	 * Analyze one item HTML field across feed items.
	 *
	 * @param array<int, array<string, mixed>> $items      Feed items.
	 * @param string                           $html_key   Item key that stores raw HTML.
	 * @param string                           $text_key   Item key that stores extracted text.
	 * @param string                           $field_name Human label for details.
	 * @param bool                             $optional   Whether the field itself is optional.
	 * @return Audit_Result
	 */
	private function analyze_item_html( array $items, string $html_key, string $text_key, string $field_name, bool $optional ): Audit_Result {
		$count              = count( $items );
		$with_field         = 0;
		$html_fragments     = 0;
		$plain_text_only    = 0;
		$full_documents     = 0;
		$unsafe_tags        = 0;
		$relative_links     = 0;
		$relative_images    = 0;
		$images_without_alt = 0;
		$h1_headings        = 0;
		$unstructured_long  = 0;
		$sample_issue       = '';

		foreach ( $items as $item ) {
			$html = trim( (string) ( $item[ $html_key ] ?? '' ) );
			$text = trim( (string) ( $item[ $text_key ] ?? '' ) );

			if ( '' === $html && '' === $text ) {
				continue;
			}

			++$with_field;

			if ( ! $this->looks_like_html( $html ) ) {
				++$plain_text_only;
				$sample_issue = '' === $sample_issue ? __( 'An item contains text but no HTML structure.', 'presswow-seo' ) : $sample_issue;
				continue;
			}

			++$html_fragments;
			$analysis = $this->analyze_fragment( $html );

			$full_documents     += $analysis['full_document'];
			$unsafe_tags        += $analysis['unsafe_tags'];
			$relative_links     += $analysis['relative_links'];
			$relative_images    += $analysis['relative_images'];
			$images_without_alt += $analysis['images_without_alt'];
			$h1_headings        += $analysis['h1_headings'];
			$unstructured_long  += $analysis['unstructured_long'];

			if ( '' === $sample_issue ) {
				$sample_issue = $analysis['sample_issue'];
			}
		}

		$errors   = $full_documents + $unsafe_tags;
		$warnings = $plain_text_only + $relative_links + $relative_images + $images_without_alt + $h1_headings + $unstructured_long;
		$details  = array(
			$this->badge( 'green', __( 'Items', 'presswow-seo' ) ) . sprintf(
				/* translators: 1: items with field, 2: item count, 3: field name */
				esc_html__( '%1$d of %2$d item(s) include %3$s.', 'presswow-seo' ),
				$with_field,
				$count,
				esc_html( $field_name )
			),
			$this->badge( 'green', __( 'HTML', 'presswow-seo' ) ) . sprintf(
				/* translators: %d: HTML fragment count */
				esc_html__( '%d item(s) include HTML fragments.', 'presswow-seo' ),
				$html_fragments
			),
		);

		if ( 0 === $count ) {
			return new Audit_Result(
				Audit_Result::STATUS_RED,
				$this->detail_list(
					array(
						$this->badge( 'red', __( 'Items', 'presswow-seo' ) ) . esc_html__( 'Feed contains no items to inspect.', 'presswow-seo' ),
					)
				)
			);
		}

		if ( 0 === $with_field ) {
			$status    = $optional ? Audit_Result::STATUS_YELLOW : Audit_Result::STATUS_RED;
			$details[] = $this->badge( $optional ? 'yellow' : 'red', __( 'Missing', 'presswow-seo' ) ) . sprintf(
				/* translators: %s: field name */
				esc_html__( 'No item %s was found.', 'presswow-seo' ),
				esc_html( $field_name )
			) . $this->html_recommendation( $field_name );

			return new Audit_Result( $status, $this->detail_list( $details ) );
		}

		if ( $plain_text_only > 0 ) {
			$details[] = $this->badge( 'yellow', __( 'Plain text', 'presswow-seo' ) ) . sprintf(
				/* translators: %d: item count */
				esc_html__( '%d item(s) contain plain text only.', 'presswow-seo' ),
				$plain_text_only
			);
		}

		if ( $full_documents > 0 ) {
			$details[] = $this->badge( 'red', __( 'Document tags', 'presswow-seo' ) ) . sprintf(
				/* translators: %d: issue count */
				esc_html__( '%d full-document tag(s) found. Feed item HTML should be a fragment, not a complete HTML page.', 'presswow-seo' ),
				$full_documents
			);
		}

		if ( $unsafe_tags > 0 ) {
			$details[] = $this->badge( 'red', __( 'Unsafe tags', 'presswow-seo' ) ) . sprintf(
				/* translators: %d: issue count */
				esc_html__( '%d interactive or unsafe tag(s) found.', 'presswow-seo' ),
				$unsafe_tags
			);
		}

		if ( $relative_links > 0 ) {
			$details[] = $this->badge( 'yellow', __( 'Links', 'presswow-seo' ) ) . sprintf(
				/* translators: %d: issue count */
				esc_html__( '%d relative link(s) found. Feed readers and syndication systems work best with absolute URLs.', 'presswow-seo' ),
				$relative_links
			);
		}

		if ( $relative_images > 0 ) {
			$details[] = $this->badge( 'yellow', __( 'Images', 'presswow-seo' ) ) . sprintf(
				/* translators: %d: issue count */
				esc_html__( '%d relative image URL(s) found.', 'presswow-seo' ),
				$relative_images
			);
		}

		if ( $images_without_alt > 0 ) {
			$details[] = $this->badge( 'yellow', __( 'Image alt', 'presswow-seo' ) ) . sprintf(
				/* translators: %d: issue count */
				esc_html__( '%d image(s) are missing alt text.', 'presswow-seo' ),
				$images_without_alt
			);
		}

		if ( $h1_headings > 0 ) {
			$details[] = $this->badge( 'yellow', __( 'Headings', 'presswow-seo' ) ) . sprintf(
				/* translators: %d: issue count */
				esc_html__( '%d H1 heading(s) found. The feed item title normally acts as the top heading.', 'presswow-seo' ),
				$h1_headings
			);
		}

		if ( $unstructured_long > 0 ) {
			$details[] = $this->badge( 'yellow', __( 'Structure', 'presswow-seo' ) ) . sprintf(
				/* translators: %d: item count */
				esc_html__( '%d long item(s) do not use paragraphs, lists, headings, quotes, figures, or tables.', 'presswow-seo' ),
				$unstructured_long
			);
		}

		if ( $errors > 0 || $warnings > 0 ) {
			if ( '' !== $sample_issue ) {
				$details[] = $this->badge( $errors > 0 ? 'red' : 'yellow', __( 'Example issue', 'presswow-seo' ) ) . esc_html( $sample_issue );
			}
			$details[] = $this->html_recommendation( $field_name );
		}

		return new Audit_Result( $this->status_from_counts( $errors, $warnings ), $this->detail_list( $details ) );
	}

	/**
	 * Check whether text contains HTML tags.
	 *
	 * @param string $html HTML candidate.
	 * @return bool
	 */
	private function looks_like_html( string $html ): bool {
		return 1 === preg_match( '/<[a-z][\s\S]*>/i', $html );
	}

	/**
	 * Analyze one item HTML fragment.
	 *
	 * @param string $html HTML fragment.
	 * @return array{full_document: int, unsafe_tags: int, relative_links: int, relative_images: int, images_without_alt: int, h1_headings: int, unstructured_long: int, has_structure: int, sample_issue: string}
	 */
	private function analyze_fragment( string $html ): array {
		$analysis = array(
			'full_document'      => 0,
			'unsafe_tags'        => 0,
			'relative_links'     => 0,
			'relative_images'    => 0,
			'images_without_alt' => 0,
			'h1_headings'        => 0,
			'unstructured_long'  => 0,
			'has_structure'      => 0,
			'sample_issue'       => '',
		);

		if ( ! class_exists( '\WP_HTML_Tag_Processor' ) ) {
			return $this->analyze_fragment_with_regex( $html, $analysis );
		}

		$processor = new \WP_HTML_Tag_Processor( $html );
		while ( $processor->next_tag() ) {
			$tag = (string) $processor->get_tag();

			if ( in_array( $tag, self::DOCUMENT_TAGS, true ) ) {
				++$analysis['full_document'];
				$analysis['sample_issue'] = '' === $analysis['sample_issue'] ? sprintf( 'Found <%s> inside item HTML.', strtolower( $tag ) ) : $analysis['sample_issue'];
			}

			if ( in_array( $tag, self::UNSAFE_TAGS, true ) ) {
				++$analysis['unsafe_tags'];
				$analysis['sample_issue'] = '' === $analysis['sample_issue'] ? sprintf( 'Found <%s> inside item HTML.', strtolower( $tag ) ) : $analysis['sample_issue'];
			}

			if ( in_array( $tag, self::STRUCTURE_TAGS, true ) ) {
				$analysis['has_structure'] = 1;
			}

			if ( 'H1' === $tag ) {
				++$analysis['h1_headings'];
				$analysis['sample_issue'] = '' === $analysis['sample_issue'] ? 'Found <h1> inside item HTML.' : $analysis['sample_issue'];
			}

			if ( 'A' === $tag ) {
				$href = $processor->get_attribute( 'href' );
				if ( is_string( $href ) && '' !== $href && ! $this->is_feed_safe_url( $href ) ) {
					++$analysis['relative_links'];
					$analysis['sample_issue'] = '' === $analysis['sample_issue'] ? 'Found a relative or unsupported link URL: ' . $href : $analysis['sample_issue'];
				}
			}

			if ( 'IMG' === $tag ) {
				$src = $processor->get_attribute( 'src' );
				if ( is_string( $src ) && '' !== $src && ! $this->is_http_url( $src ) ) {
					++$analysis['relative_images'];
					$analysis['sample_issue'] = '' === $analysis['sample_issue'] ? 'Found a relative image URL: ' . $src : $analysis['sample_issue'];
				}

				$alt = $processor->get_attribute( 'alt' );
				if ( ! is_string( $alt ) || '' === trim( $alt ) ) {
					++$analysis['images_without_alt'];
					$analysis['sample_issue'] = '' === $analysis['sample_issue'] ? 'Found an image without alt text.' : $analysis['sample_issue'];
				}
			}
		}

		if ( 300 < mb_strlen( trim( wp_strip_all_tags( $html ) ) ) && 0 === $analysis['has_structure'] ) {
			$analysis['unstructured_long'] = 1;
			$analysis['sample_issue']      = '' === $analysis['sample_issue'] ? 'Long item HTML has no paragraphs, lists, headings, quotes, figures, or tables.' : $analysis['sample_issue'];
		}

		return $analysis;
	}

	/**
	 * Fallback scanner for contexts where the WordPress HTML API is unavailable.
	 *
	 * @param string                                                                                                                                                                           $html     HTML fragment.
	 * @param array{full_document: int, unsafe_tags: int, relative_links: int, relative_images: int, images_without_alt: int, h1_headings: int, unstructured_long: int, has_structure: int, sample_issue: string} $analysis Initial analysis.
	 * @return array{full_document: int, unsafe_tags: int, relative_links: int, relative_images: int, images_without_alt: int, h1_headings: int, unstructured_long: int, has_structure: int, sample_issue: string}
	 */
	private function analyze_fragment_with_regex( string $html, array $analysis ): array {
		if ( preg_match_all( '/<\s*([a-z0-9]+)/i', $html, $matches ) ) {
			foreach ( $matches[1] as $raw_tag ) {
				$tag = strtoupper( (string) $raw_tag );
				if ( in_array( $tag, self::DOCUMENT_TAGS, true ) ) {
					++$analysis['full_document'];
				}
				if ( in_array( $tag, self::UNSAFE_TAGS, true ) ) {
					++$analysis['unsafe_tags'];
				}
				if ( in_array( $tag, self::STRUCTURE_TAGS, true ) ) {
					$analysis['has_structure'] = 1;
				}
				if ( 'H1' === $tag ) {
					++$analysis['h1_headings'];
				}
			}
		}

		if ( 300 < mb_strlen( trim( wp_strip_all_tags( $html ) ) ) && 0 === $analysis['has_structure'] ) {
			$analysis['unstructured_long'] = 1;
		}

		$analysis['sample_issue'] = __( 'HTML structure issue found in item content.', 'presswow-seo' );

		return $analysis;
	}

	/**
	 * Check feed-safe URL values.
	 *
	 * @param string $url URL.
	 * @return bool
	 */
	private function is_feed_safe_url( string $url ): bool {
		return $this->is_http_url( $url )
		|| str_starts_with( $url, 'mailto:' )
		|| str_starts_with( $url, 'tel:' )
		|| str_starts_with( $url, '#' );
	}

	/**
	 * Shared HTML remediation.
	 *
	 * @param string $field_name Field label.
	 * @return string
	 */
	private function html_recommendation( string $field_name ): string {
		return $this->recommendation(
			sprintf(
				/* translators: %s: field name */
				__( 'Publish %s as clean item-level HTML fragments: paragraphs, lists, headings below H1, blockquotes, figures, and tables are useful; avoid full HTML documents, scripts, forms, iframes, and relative media URLs.', 'presswow-seo' ),
				$field_name
			),
			'RSS description: <description><![CDATA[<p>Short summary with <a href="https://example.com/story">context</a>.</p>]]></description>' . "\n" . 'RSS full text:   <content:encoded><![CDATA[<p>Full article text.</p><figure><img src="https://example.com/image.jpg" alt="Newsroom exterior"></figure>]]></content:encoded>' . "\n" . 'Atom:            <content type="html">&lt;p&gt;Full article text.&lt;/p&gt;</content>' . "\n" . 'JSON Feed:       "content_html": "<p>Full article text.</p>"',
			'https://www.rssboard.org/rss-specification'
		);
	}
}
