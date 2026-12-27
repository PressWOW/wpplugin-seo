<?php
/**
 * Robots.txt audit check.
 *
 * Analyses the site's robots.txt for accessibility, syntax errors,
 * redirect issues, and crawl restrictions on the audited URL.
 *
 * @package PressWOW\SEO\Audit\Checks
 */

declare( strict_types=1 );

namespace PressWOW\SEO\Audit\Checks;

use PressWOW\SEO\Audit\Audit_Result;
use PressWOW\SEO\Audit\Url_Fetcher;
use PressWOW\SEO\Contracts\Audit_Check_Interface;

/**
 * Dedicated robots.txt health check.
 */
class Robots_Txt_Check implements Audit_Check_Interface {

	/**
	 * Known robots.txt directives (case-insensitive).
	 */
	private const VALID_DIRECTIVES = array(
		'user-agent',
		'disallow',
		'allow',
		'sitemap',
		'crawl-delay',
		'host',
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
		$parsed     = wp_parse_url( $url );
		$origin     = ( $parsed['scheme'] ?? 'https' ) . '://' . ( $parsed['host'] ?? '' );
		$robots_url = $origin . '/robots.txt';
		$url_path   = $parsed['path'] ?? '/';
		$details    = array();
		$issues     = array();

		// Fetch robots.txt — use the fetcher which follows redirects manually.
		$result = $fetcher->fetch( $robots_url );

		// 1. Accessibility check.
		if ( is_wp_error( $result ) ) {
			return new Audit_Result(
				Audit_Result::STATUS_RED,
				'<ul class="pwseo-audit__detail-list"><li>'
				. '<span class="pwseo-audit__badge pwseo-audit__badge--red">' . esc_html__( 'Unreachable', 'presswow-seo' ) . '</span> '
				. sprintf(
					/* translators: %s: error message */
					esc_html__( 'robots.txt is not accessible: %s', 'presswow-seo' ),
					esc_html( $result->get_error_message() )
				)
				. '</li></ul>'
			);
		}

		$status_code = $result['status_code'];

		// 2. Redirect check — the fetcher records redirect chains.
		if ( $fetcher->was_redirected( $robots_url ) ) {
			$chain = $fetcher->get_redirect_chain( $robots_url );
			$hops  = count( $chain ) - 1;

			if ( $hops >= 5 ) {
				$issues[]  = 'too-many-redirects';
				$details[] = '<span class="pwseo-audit__badge pwseo-audit__badge--red">'
				. esc_html__( 'Redirects', 'presswow-seo' ) . '</span> '
				. sprintf(
						/* translators: %d: number of redirects */
					esc_html__( 'robots.txt was redirected %d times — this may indicate a redirect loop. Search engines may give up.', 'presswow-seo' ),
					$hops
				);
			} elseif ( $hops > 0 ) {
				$final_url = $chain[ count( $chain ) - 1 ]['url'] ?? '';
				$issues[]  = 'redirected';
				$details[] = '<span class="pwseo-audit__badge pwseo-audit__badge--yellow">'
				. esc_html__( 'Redirects', 'presswow-seo' ) . '</span> '
				. sprintf(
						/* translators: 1: number of redirects, 2: final URL */
					esc_html__( 'robots.txt redirects %1$d time(s) to %2$s. Google follows up to 5 redirects but it is best served directly.', 'presswow-seo' ),
					$hops,
					'<code>' . esc_html( $final_url ) . '</code>'
				);
			}
		}

		// 3. HTTP status check.
		if ( 200 !== $status_code ) {
			if ( 404 === $status_code ) {
				$issues[]  = 'not-found';
				$details[] = '<span class="pwseo-audit__badge pwseo-audit__badge--yellow">'
				. esc_html__( 'Missing', 'presswow-seo' ) . '</span> '
				. esc_html__( 'No robots.txt found (404). Without it, search engines assume everything is crawlable. Consider adding one with a Sitemap directive.', 'presswow-seo' );
			} else {
				$issues[]  = 'bad-status';
				$details[] = '<span class="pwseo-audit__badge pwseo-audit__badge--red">'
				. 'HTTP ' . $status_code . '</span> '
				. sprintf(
						/* translators: %d: HTTP status code */
					esc_html__( 'robots.txt returned HTTP %d. A 5xx response causes search engines to temporarily stop crawling the entire site.', 'presswow-seo' ),
					$status_code
				);
			}

			$html = '<ul class="pwseo-audit__detail-list">';
			foreach ( $details as $detail ) {
				$html .= '<li>' . $detail . '</li>';
			}
			$html .= '</ul>';

			$has_critical = in_array( 'bad-status', $issues, true )
			|| in_array( 'too-many-redirects', $issues, true );

			return new Audit_Result(
				$has_critical ? Audit_Result::STATUS_RED : Audit_Result::STATUS_YELLOW,
				$html
			);
		}

		// robots.txt is reachable and 200 — now validate content.
		$body = $result['body'];

		$details[] = '<span class="pwseo-audit__badge pwseo-audit__badge--green">'
		. esc_html__( 'Accessible', 'presswow-seo' ) . '</span> '
		. esc_html__( 'robots.txt is accessible and returns HTTP 200.', 'presswow-seo' );

		// 4. Syntax validation.
		$syntax_errors = $this->validate_syntax( $body );

		if ( ! empty( $syntax_errors ) ) {
			$issues[]   = 'syntax';
			$error_html = '<span class="pwseo-audit__badge pwseo-audit__badge--yellow">'
			. esc_html__( 'Syntax', 'presswow-seo' ) . '</span> '
			. esc_html__( 'Syntax issues found:', 'presswow-seo' )
			. '<ul>';

			foreach ( $syntax_errors as $error ) {
				$error_html .= '<li>' . esc_html( $error ) . '</li>';
			}
			$error_html .= '</ul>';
			$details[]   = $error_html;
		} else {
			$details[] = '<span class="pwseo-audit__badge pwseo-audit__badge--green">'
			. esc_html__( 'Syntax', 'presswow-seo' ) . '</span> '
			. esc_html__( 'No syntax errors detected.', 'presswow-seo' );
		}

		// 5. Crawl restriction check for the audited URL.
		$disallow_result = $this->check_disallow( $body, $url_path );

		if ( $disallow_result['blocked'] ) {
			$issues[]  = 'blocked';
			$details[] = '<span class="pwseo-audit__badge pwseo-audit__badge--red">'
			. esc_html__( 'Blocked', 'presswow-seo' ) . '</span> '
			. sprintf(
					/* translators: 1: URL path, 2: matching rule */
				esc_html__( 'The audited path %1$s is blocked by the rule: %2$s', 'presswow-seo' ),
				'<code>' . esc_html( $url_path ) . '</code>',
				'<code>' . esc_html( $disallow_result['rule'] ) . '</code>'
			);
		} else {
			$details[] = '<span class="pwseo-audit__badge pwseo-audit__badge--green">'
			. esc_html__( 'Allowed', 'presswow-seo' ) . '</span> '
			. sprintf(
					/* translators: %s: URL path */
				esc_html__( 'The audited path %s is not blocked by any rule.', 'presswow-seo' ),
				'<code>' . esc_html( $url_path ) . '</code>'
			);
		}

		// 6. Bot coverage analysis — search engines vs AI crawlers.
		$bot_analysis = $this->analyse_bot_rules( $body );

		if ( ! empty( $bot_analysis['search_engines_blocked'] ) ) {
			$issues[]  = 'se-blocked';
			$se_html   = '<span class="pwseo-audit__badge pwseo-audit__badge--red">'
			. esc_html__( 'Search Engines', 'presswow-seo' ) . '</span> '
			. esc_html__( 'The following search engine crawlers are blocked:', 'presswow-seo' )
			. ' <code>' . esc_html( implode( '</code>, <code>', $bot_analysis['search_engines_blocked'] ) ) . '</code>';
			$details[] = $se_html;
		} elseif ( ! empty( $bot_analysis['search_engines_found'] ) ) {
			$details[] = '<span class="pwseo-audit__badge pwseo-audit__badge--green">'
			. esc_html__( 'Search Engines', 'presswow-seo' ) . '</span> '
			. sprintf(
					/* translators: %s: list of bot names */
				esc_html__( 'Rules found for: %s — none fully blocked.', 'presswow-seo' ),
				implode( ', ', $bot_analysis['search_engines_found'] )
			);
		}

		if ( ! empty( $bot_analysis['ai_bots_blocked'] ) ) {
			$details[] = '<span class="pwseo-audit__badge pwseo-audit__badge--green">'
			. esc_html__( 'AI Bots', 'presswow-seo' ) . '</span> '
			. sprintf(
					/* translators: %s: list of bot names */
				esc_html__( 'Blocked AI crawlers: %s', 'presswow-seo' ),
				'<code>' . esc_html( implode( '</code>, <code>', $bot_analysis['ai_bots_blocked'] ) ) . '</code>'
			);
		}

		if ( ! empty( $bot_analysis['ai_bots_allowed'] ) ) {
			$details[] = '<span class="pwseo-audit__badge pwseo-audit__badge--yellow">'
			. esc_html__( 'AI Bots', 'presswow-seo' ) . '</span> '
			. sprintf(
					/* translators: %s: list of bot names */
				esc_html__( 'No rules found for these AI crawlers (they can crawl freely): %s', 'presswow-seo' ),
				'<code>' . esc_html( implode( '</code>, <code>', $bot_analysis['ai_bots_allowed'] ) ) . '</code>'
			);
		}

		if ( empty( $bot_analysis['ai_bots_blocked'] ) && empty( $bot_analysis['ai_bots_allowed'] ) ) {
			// No AI bots referenced at all — just informational.
			$details[] = '<span class="pwseo-audit__badge pwseo-audit__badge--yellow">'
			. esc_html__( 'AI Bots', 'presswow-seo' ) . '</span> '
			. esc_html__( 'No AI crawler rules found. Consider adding rules for GPTBot, ChatGPT-User, CCBot, Google-Extended, etc. if you want to control AI training access.', 'presswow-seo' );
		}

		// 7. Sitemap directive check.
		if ( preg_match_all( '/^Sitemap:\s*(.+)$/im', $body, $sm_matches ) ) {
			$details[] = '<span class="pwseo-audit__badge pwseo-audit__badge--green">'
			. esc_html__( 'Sitemap', 'presswow-seo' ) . '</span> '
			. sprintf(
					/* translators: %d: number of sitemaps */
				esc_html__( '%d Sitemap directive(s) found.', 'presswow-seo' ),
				count( $sm_matches[1] )
			);
		} else {
			$issues[]  = 'no-sitemap';
			$details[] = '<span class="pwseo-audit__badge pwseo-audit__badge--yellow">'
			. esc_html__( 'Sitemap', 'presswow-seo' ) . '</span> '
			. esc_html__( 'No Sitemap directive found. Adding one helps search engines discover your XML sitemap.', 'presswow-seo' );
		}

		// Build output HTML.
		$html = '<ul class="pwseo-audit__detail-list">';
		foreach ( $details as $detail ) {
			$html .= '<li>' . $detail . '</li>';
		}
		$html .= '</ul>';

		// Determine status.
		if ( in_array( 'blocked', $issues, true ) || in_array( 'too-many-redirects', $issues, true ) ) {
			return new Audit_Result( Audit_Result::STATUS_RED, $html );
		}

		if ( ! empty( $issues ) ) {
			return new Audit_Result( Audit_Result::STATUS_YELLOW, $html );
		}

		return new Audit_Result( Audit_Result::STATUS_GREEN, $html );
	}

	/**
	 * Validate robots.txt syntax line by line.
	 *
	 * @param string $body Full robots.txt content.
	 * @return array<string> List of human-readable error descriptions.
	 */
	private function validate_syntax( string $body ): array {
		$lines      = explode( "\n", $body );
		$errors     = array();
		$has_ua     = false;
		$max_errors = 5;

		foreach ( $lines as $index => $line ) {
			$line     = trim( $line );
			$line_num = $index + 1;

			// Skip empty lines and comments.
			if ( '' === $line || '#' === $line[0] ) {
				continue;
			}

			// Strip inline comment.
			$comment_pos = strpos( $line, '#' );
			if ( false !== $comment_pos ) {
				$line = trim( substr( $line, 0, $comment_pos ) );
			}

			if ( '' === $line ) {
				continue;
			}

			// Must contain a colon.
			if ( ! str_contains( $line, ':' ) ) {
				$errors[] = sprintf(
					/* translators: 1: line number, 2: line content */
					__( 'Line %1$d: Not a valid directive — "%2$s"', 'presswow-seo' ),
					$line_num,
					mb_substr( $line, 0, 60 )
				);
				if ( count( $errors ) >= $max_errors ) {
					break;
				}
				continue;
			}

			$parts     = explode( ':', $line, 2 );
			$directive = strtolower( trim( $parts[0] ) );

			if ( ! in_array( $directive, self::VALID_DIRECTIVES, true ) ) {
				$errors[] = sprintf(
					/* translators: 1: line number, 2: directive name */
					__( 'Line %1$d: Unknown directive "%2$s"', 'presswow-seo' ),
					$line_num,
					trim( $parts[0] )
				);
				if ( count( $errors ) >= $max_errors ) {
					break;
				}
				continue;
			}

			// Disallow/Allow before any User-agent is a common error.
			if ( ! $has_ua && in_array( $directive, array( 'disallow', 'allow' ), true ) ) {
				$errors[] = sprintf(
					/* translators: 1: line number, 2: directive name */
					__( 'Line %1$d: "%2$s" appears before any User-agent directive.', 'presswow-seo' ),
					$line_num,
					trim( $parts[0] )
				);
				if ( count( $errors ) >= $max_errors ) {
					break;
				}
			}

			if ( 'user-agent' === $directive ) {
				$has_ua = true;

				$ua_value = trim( $parts[1] ?? '' );
				if ( '' === $ua_value ) {
					$errors[] = sprintf(
						/* translators: %d: line number */
						__( 'Line %d: User-agent has no value.', 'presswow-seo' ),
						$line_num
					);
					if ( count( $errors ) >= $max_errors ) {
						break;
					}
				}
			}
		}

		return $errors;
	}

	/**
	 * Check whether a URL path is blocked by Disallow rules (respecting Allow overrides).
	 *
	 * @param string $body Full robots.txt content.
	 * @param string $path URL path to check.
	 * @return array{blocked: bool, rule: string}
	 */
	private function check_disallow( string $body, string $path ): array {
		$lines          = explode( "\n", $body );
		$applies        = false;
		$matching_block = '';
		$is_disallowed  = false;
		$disallow_rule  = '';
		$is_allowed     = false;
		$allow_len      = 0;
		$disallow_len   = 0;

		foreach ( $lines as $line ) {
			$line = trim( $line );

			// Strip comments.
			$comment_pos = strpos( $line, '#' );
			if ( false !== $comment_pos ) {
				$line = trim( substr( $line, 0, $comment_pos ) );
			}

			if ( '' === $line ) {
				continue;
			}

			if ( preg_match( '/^User-agent:\s*(.+)$/i', $line, $ua_match ) ) {
				$agent   = trim( $ua_match[1] );
				$applies = ( '*' === $agent || 'Googlebot' === $agent );
				continue;
			}

			if ( ! $applies ) {
				continue;
			}

			if ( preg_match( '/^Disallow:\s*(.*)$/i', $line, $d_match ) ) {
				$pattern = trim( $d_match[1] );
				if ( '' !== $pattern && str_starts_with( $path, $pattern ) && strlen( $pattern ) > $disallow_len ) {
					$is_disallowed = true;
					$disallow_rule = 'Disallow: ' . $pattern;
					$disallow_len  = strlen( $pattern );
				}
			}

			if ( preg_match( '/^Allow:\s*(.*)$/i', $line, $a_match ) ) {
				$pattern = trim( $a_match[1] );
				if ( '' !== $pattern && str_starts_with( $path, $pattern ) && strlen( $pattern ) > $allow_len ) {
					$is_allowed = true;
					$allow_len  = strlen( $pattern );
				}
			}
		}

		// Longest matching rule wins (Google's behaviour).
		if ( $is_allowed && $allow_len >= $disallow_len ) {
			return array(
				'blocked' => false,
				'rule'    => '',
			);
		}

		return array(
			'blocked' => $is_disallowed,
			'rule'    => $disallow_rule,
		);
	}

	/**
	 * Analyse robots.txt for search engine and AI crawler rules.
	 *
	 * Parses User-agent blocks and checks whether each known bot is
	 * fully blocked (Disallow: /) or has some rules.
	 *
	 * @param string $body Full robots.txt content.
	 * @return array{
	 *   search_engines_blocked: array<string>,
	 *   search_engines_found:   array<string>,
	 *   ai_bots_blocked:        array<string>,
	 *   ai_bots_allowed:        array<string>,
	 * }
	 */
	private function analyse_bot_rules( string $body ): array {
		// Known search engine crawlers.
		$search_engines = array(
			'Googlebot',
			'Googlebot-Image',
			'Bingbot',
			'Slurp',           // Yahoo.
			'DuckDuckBot',
			'Baiduspider',
			'YandexBot',
		);

		// Known AI / LLM crawlers.
		$ai_bots = array(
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

		// Parse all User-agent blocks with their rules.
		$blocks         = $this->parse_ua_blocks( $body );
		$wildcard_block = $blocks['*'] ?? null;

		$result = array(
			'search_engines_blocked' => array(),
			'search_engines_found'   => array(),
			'ai_bots_blocked'        => array(),
			'ai_bots_allowed'        => array(),
		);

		foreach ( $search_engines as $bot ) {
			$block = $blocks[ strtolower( $bot ) ] ?? $wildcard_block;

			if ( null === $block ) {
				continue;
			}

			if ( $this->block_disallows_all( $block ) ) {
				$result['search_engines_blocked'][] = $bot;
			} else {
				$result['search_engines_found'][] = $bot;
			}
		}

		foreach ( $ai_bots as $bot ) {
			$block = $blocks[ strtolower( $bot ) ] ?? null;

			if ( null === $block ) {
				// No specific rule — check wildcard.
				if ( null !== $wildcard_block && $this->block_disallows_all( $wildcard_block ) ) {
					$result['ai_bots_blocked'][] = $bot;
				} else {
					$result['ai_bots_allowed'][] = $bot;
				}
				continue;
			}

			if ( $this->block_disallows_all( $block ) ) {
				$result['ai_bots_blocked'][] = $bot;
			} else {
				$result['ai_bots_allowed'][] = $bot;
			}
		}

		return $result;
	}

	/**
	 * Parse robots.txt into User-agent blocks.
	 *
	 * @param string $body Full robots.txt content.
	 * @return array<string, array<string>> Blocks keyed by lowercase user-agent, values are directive lines.
	 */
	private function parse_ua_blocks( string $body ): array {
		$lines          = explode( "\n", $body );
		$blocks         = array();
		$current_agents = array();

		foreach ( $lines as $line ) {
			$line = trim( $line );

			// Strip comments.
			$comment_pos = strpos( $line, '#' );
			if ( false !== $comment_pos ) {
				$line = trim( substr( $line, 0, $comment_pos ) );
			}

			if ( '' === $line ) {
				// Blank line resets the current agent group.
				$current_agents = array();
				continue;
			}

			if ( preg_match( '/^User-agent:\s*(.+)$/i', $line, $ua_match ) ) {
				$agent            = strtolower( trim( $ua_match[1] ) );
				$current_agents[] = $agent;

				if ( ! isset( $blocks[ $agent ] ) ) {
					$blocks[ $agent ] = array();
				}
				continue;
			}

			// Append directive to all current agents.
			foreach ( $current_agents as $agent ) {
				$blocks[ $agent ][] = $line;
			}
		}

		return $blocks;
	}

	/**
	 * Check if a block's rules effectively disallow all crawling.
	 *
	 * @param array<string> $rules Directive lines for a user-agent block.
	 * @return bool True if Disallow: / is present without a counteracting Allow.
	 */
	private function block_disallows_all( array $rules ): bool {
		$disallows_root = false;
		$has_allow      = false;

		foreach ( $rules as $rule ) {
			if ( preg_match( '/^Disallow:\s*\/\s*$/i', $rule ) ) {
				$disallows_root = true;
			}
			if ( preg_match( '/^Allow:\s*\S/i', $rule ) ) {
				$has_allow = true;
			}
		}

		return $disallows_root && ! $has_allow;
	}
}
