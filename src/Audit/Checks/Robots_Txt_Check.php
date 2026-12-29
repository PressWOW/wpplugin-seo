<?php
/**
 * Robots.txt audit check.
 *
 * @package PressWOW\SEO\Audit\Checks
 */

declare( strict_types=1 );

namespace PressWOW\SEO\Audit\Checks;

use PressWOW\SEO\Audit\Audit_Result;
use PressWOW\SEO\Audit\Robots_Txt_Parser;
use PressWOW\SEO\Audit\Url_Fetcher;

class Robots_Txt_Check extends Abstract_Audit_Check {

	private const SEARCH_ENGINES = array( 'Googlebot', 'Googlebot-Image', 'Bingbot', 'Slurp', 'DuckDuckBot', 'Baiduspider', 'YandexBot' );

	private const AI_BOTS = array(
		'GPTBot',
		'ChatGPT-User',
		'OAI-SearchBot',
		'CCBot',
		'Google-Extended',
		'anthropic-ai',
		'ClaudeBot',
		'Claude-Web',
		'Bytespider',
		'PerplexityBot',
		'Cohere-ai',
		'FacebookBot',
		'Meta-ExternalAgent',
		'Applebot-Extended',
	);

	public function get_id(): string {
		return 'robots-txt';
	}

	public function get_category(): string {
		return 'technical';
	}

	public function get_name(): string {
		return __( 'Robots.txt', 'presswow-seo' );
	}

	public function get_description(): string {
		return __( 'Checks robots.txt for accessibility, syntax errors, redirects, and crawl restrictions.', 'presswow-seo' );
	}

	public function run( Url_Fetcher $fetcher, string $url ): Audit_Result {
		$robots_url = $this->url_origin( $url ) . '/robots.txt';
		$url_path   = wp_parse_url( $url )['path'] ?? '/';
		$details    = array();
		$status     = Audit_Result::STATUS_GREEN;

		// 1. Accessibility check.
		$result = $fetcher->fetch( $robots_url );
		if ( is_wp_error( $result ) ) {
			/* translators: %s: error message */
			return $this->single_result( Audit_Result::STATUS_RED, __( 'Unreachable', 'presswow-seo' ), sprintf( esc_html__( 'robots.txt is not accessible: %s', 'presswow-seo' ), esc_html( $result->get_error_message() ) ) );
		}

		// 2. Redirect check.
		if ( $fetcher->was_redirected( $robots_url ) ) {
			$chain = $fetcher->get_redirect_chain( $robots_url );
			$hops  = count( $chain ) - 1;
			if ( $hops >= 5 ) {
				$status = Audit_Result::STATUS_RED;
				/* translators: %d: number of redirects */
				$details[] = $this->badge_line( 'red', __( 'Redirects', 'presswow-seo' ), sprintf( esc_html__( 'robots.txt was redirected %d times — this may indicate a redirect loop. Search engines may give up.', 'presswow-seo' ), $hops ) );
			} elseif ( $hops > 0 ) {
				$final_url = $chain[ count( $chain ) - 1 ]['url'] ?? '';
				$status    = Audit_Result::worst( $status, Audit_Result::STATUS_YELLOW );
				/* translators: 1: number of redirects, 2: final URL */
				$details[] = $this->badge_line( 'yellow', __( 'Redirects', 'presswow-seo' ), sprintf( esc_html__( 'robots.txt redirects %1$d time(s) to %2$s. Google follows up to 5 redirects but it is best served directly.', 'presswow-seo' ), $hops, $this->code( $final_url ) ) );
			}
		}

		// 3. HTTP status check.
		$status_code = $result['status_code'];
		if ( 200 !== $status_code ) {
			if ( 404 === $status_code ) {
				$status    = Audit_Result::worst( $status, Audit_Result::STATUS_YELLOW );
				$details[] = $this->badge_line( 'yellow', __( 'Missing', 'presswow-seo' ), esc_html__( 'No robots.txt found (404). Without it, search engines assume everything is crawlable. Consider adding one with a Sitemap directive.', 'presswow-seo' ) );
			} else {
				$status = Audit_Result::STATUS_RED;
				/* translators: %d: HTTP status code */
				$details[] = $this->badge_line( 'red', 'HTTP ' . $status_code, sprintf( esc_html__( 'robots.txt returned HTTP %d. A 5xx response causes search engines to temporarily stop crawling the entire site.', 'presswow-seo' ), $status_code ) );
			}
			return new Audit_Result( $status, $this->detail_list( $details ) );
		}

		$parser    = new Robots_Txt_Parser( $result['body'] );
		$details[] = $this->badge_line( 'green', __( 'Accessible', 'presswow-seo' ), esc_html__( 'robots.txt is accessible and returns HTTP 200.', 'presswow-seo' ) );

		// 4. Syntax validation.
		$syntax_errors = $parser->get_syntax_errors();
		if ( array() !== $syntax_errors ) {
			$status    = Audit_Result::worst( $status, Audit_Result::STATUS_YELLOW );
			$details[] = $this->badge_line( 'yellow', __( 'Syntax', 'presswow-seo' ), esc_html__( 'Syntax issues found:', 'presswow-seo' ) . '<ul><li>' . implode( '</li><li>', array_map( 'esc_html', $syntax_errors ) ) . '</li></ul>' );
		} else {
			$details[] = $this->badge_line( 'green', __( 'Syntax', 'presswow-seo' ), esc_html__( 'No syntax errors detected.', 'presswow-seo' ) );
		}

		// 5. Crawl restriction check for the audited URL.
		$disallow_result = $parser->check_path( $url_path );
		if ( $disallow_result['blocked'] ) {
			$status = Audit_Result::STATUS_RED;
			/* translators: 1: URL path, 2: matching rule */
			$details[] = $this->badge_line( 'red', __( 'Blocked', 'presswow-seo' ), sprintf( esc_html__( 'The audited path %1$s is blocked by the rule: %2$s', 'presswow-seo' ), $this->code( $url_path ), $this->code( $disallow_result['rule'] ) ) );
		} else {
			/* translators: %s: URL path */
			$details[] = $this->badge_line( 'green', __( 'Allowed', 'presswow-seo' ), sprintf( esc_html__( 'The audited path %s is not blocked by any rule.', 'presswow-seo' ), $this->code( $url_path ) ) );
		}

		// 6. Bot coverage analysis — search engines vs AI crawlers.
		$bots = $this->analyse_bot_rules( $parser );
		if ( array() !== $bots['se_blocked'] ) {
			$status    = Audit_Result::STATUS_RED;
			$details[] = $this->badge_line( 'red', __( 'Search Engines', 'presswow-seo' ), esc_html__( 'The following search engine crawlers are blocked:', 'presswow-seo' ) . ' ' . $this->code_list( $bots['se_blocked'] ) );
		} elseif ( array() !== $bots['se_found'] ) {
			/* translators: %s: list of bot names */
			$details[] = $this->badge_line( 'green', __( 'Search Engines', 'presswow-seo' ), sprintf( esc_html__( 'Rules found for: %s — none fully blocked.', 'presswow-seo' ), esc_html( implode( ', ', $bots['se_found'] ) ) ) );
		}

		if ( array() !== $bots['ai_blocked'] ) {
			/* translators: %s: list of bot names */
			$details[] = $this->badge_line( 'green', __( 'AI Bots', 'presswow-seo' ), sprintf( esc_html__( 'Blocked AI crawlers: %s', 'presswow-seo' ), $this->code_list( $bots['ai_blocked'] ) ) );
		}
		if ( array() !== $bots['ai_allowed'] ) {
			/* translators: %s: list of bot names */
			$details[] = $this->badge_line( 'yellow', __( 'AI Bots', 'presswow-seo' ), sprintf( esc_html__( 'No rules found for these AI crawlers (they can crawl freely): %s', 'presswow-seo' ), $this->code_list( $bots['ai_allowed'] ) ) );
		}

		// 7. Sitemap directive check.
		$sitemaps = $parser->get_sitemaps();
		if ( array() !== $sitemaps ) {
			/* translators: %d: number of sitemaps */
			$details[] = $this->badge_line( 'green', __( 'Sitemap', 'presswow-seo' ), sprintf( esc_html__( '%d Sitemap directive(s) found.', 'presswow-seo' ), count( $sitemaps ) ) );
		} else {
			$status    = Audit_Result::worst( $status, Audit_Result::STATUS_YELLOW );
			$details[] = $this->badge_line( 'yellow', __( 'Sitemap', 'presswow-seo' ), esc_html__( 'No Sitemap directive found. Adding one helps search engines discover your XML sitemap.', 'presswow-seo' ) );
		}

		return new Audit_Result( $status, $this->detail_list( $details ) );
	}

	/**
	 * @return array{se_blocked: array<int, string>, se_found: array<int, string>, ai_blocked: array<int, string>, ai_allowed: array<int, string>}
	 */
	private function analyse_bot_rules( Robots_Txt_Parser $parser ): array {
		$wildcard = $parser->get_block( '*' );
		$result   = array(
			'se_blocked' => array(),
			'se_found'   => array(),
			'ai_blocked' => array(),
			'ai_allowed' => array(),
		);

		foreach ( self::SEARCH_ENGINES as $bot ) {
			$block = $parser->get_block( $bot ) ?? $wildcard;
			if ( null !== $block ) {
				$result[ $parser->block_disallows_all( $block ) ? 'se_blocked' : 'se_found' ][] = $bot;
			}
		}

		foreach ( self::AI_BOTS as $bot ) {
			$block            = $parser->get_block( $bot ) ?? $wildcard;
			$key              = ( null !== $block && $parser->block_disallows_all( $block ) ) ? 'ai_blocked' : 'ai_allowed';
			$result[ $key ][] = $bot;
		}

		return $result;
	}
}
