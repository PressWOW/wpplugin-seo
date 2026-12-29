<?php
/**
 * Single-pass robots.txt parser.
 *
 * @package PressWOW\SEO\Audit
 */

declare( strict_types=1 );

namespace PressWOW\SEO\Audit;

/**
 * Parses a robots.txt file once for syntax validation, path matching, bot coverage, and sitemaps.
 */
final class Robots_Txt_Parser {

	private const VALID_DIRECTIVES  = array( 'user-agent', 'disallow', 'allow', 'sitemap', 'crawl-delay', 'host' );
	private const MAX_SYNTAX_ERRORS = 5;

	/**
	 * @var array<string, array<int, array{directive: string, value: string}>>
	 */
	private array $blocks = array();

	/**
	 * @var array<int, string>
	 */
	private array $sitemaps = array();

	/**
	 * @var array<int, string>
	 */
	private array $syntax_errors = array();

	public function __construct( string $body ) {
		$has_ua         = false;
		$current_agents = array();
		$seen_rules     = false;

		foreach ( explode( "\n", $body ) as $index => $raw_line ) {
			$line     = trim( $raw_line );
			$line_num = $index + 1;

			if ( '' === $line ) {
				$current_agents = array();
				$seen_rules     = false;
				continue;
			}
			if ( '#' === $line[0] ) {
				continue;
			}

			$comment_pos = strpos( $line, '#' );
			if ( false !== $comment_pos ) {
				$line = trim( substr( $line, 0, $comment_pos ) );
			}
			if ( '' === $line ) {
				continue;
			}

			if ( ! str_contains( $line, ':' ) ) {
				/* translators: 1: line number, 2: line content */
				$this->add_error( sprintf( __( 'Line %1$d: Not a valid directive — "%2$s"', 'presswow-seo' ), $line_num, mb_substr( $line, 0, 60 ) ) );
				continue;
			}

			list( $raw_name, $raw_value ) = explode( ':', $line, 2 );
			$raw_name                     = trim( $raw_name );
			$directive                    = strtolower( $raw_name );
			$value                        = trim( $raw_value );

			if ( ! in_array( $directive, self::VALID_DIRECTIVES, true ) ) {
				/* translators: 1: line number, 2: directive name */
				$this->add_error( sprintf( __( 'Line %1$d: Unknown directive "%2$s"', 'presswow-seo' ), $line_num, $raw_name ) );
				continue;
			}

			if ( 'sitemap' === $directive ) {
				if ( '' !== $value ) {
					$this->sitemaps[] = $value;
				}
				continue;
			}

			if ( 'user-agent' === $directive ) {
				$has_ua = true;
				if ( '' === $value ) {
					/* translators: %d: line number */
					$this->add_error( sprintf( __( 'Line %d: User-agent has no value.', 'presswow-seo' ), $line_num ) );
					continue;
				}
				if ( $seen_rules ) {
					$current_agents = array();
					$seen_rules     = false;
				}
				$agent                  = strtolower( $value );
				$current_agents[]       = $agent;
				$this->blocks[ $agent ] = $this->blocks[ $agent ] ?? array();
				continue;
			}

			if ( ! $has_ua && in_array( $directive, array( 'disallow', 'allow' ), true ) ) {
				/* translators: 1: line number, 2: directive name */
				$this->add_error( sprintf( __( 'Line %1$d: "%2$s" appears before any User-agent directive.', 'presswow-seo' ), $line_num, $raw_name ) );
			}

			$seen_rules = true;
			foreach ( $current_agents as $agent ) {
				$this->blocks[ $agent ][] = array(
					'directive' => $directive,
					'value'     => $value,
				);
			}
		}
	}

	private function add_error( string $message ): void {
		if ( count( $this->syntax_errors ) < self::MAX_SYNTAX_ERRORS ) {
			$this->syntax_errors[] = $message;
		}
	}

	/**
	 * @return array<int, string>
	 */
	public function get_syntax_errors(): array {
		return $this->syntax_errors;
	}

	/**
	 * @return array<int, string>
	 */
	public function get_sitemaps(): array {
		return $this->sitemaps;
	}

	/**
	 * @return array<int, array{directive: string, value: string}>|null
	 */
	public function get_block( string $agent ): ?array {
		return $this->blocks[ strtolower( $agent ) ] ?? null;
	}

	/**
	 * @param array<int, string> $agents User-agent names to evaluate.
	 * @return array{blocked: bool, rule: string}
	 */
	public function check_path( string $path, array $agents = array( '*', 'googlebot' ) ): array {
		$disallow_rule = '';
		$disallow_len  = 0;
		$allow_len     = 0;

		foreach ( $agents as $agent ) {
			foreach ( $this->blocks[ strtolower( $agent ) ] ?? array() as $rule ) {
				$pattern = $rule['value'];
				if ( '' === $pattern || ! str_starts_with( $path, $pattern ) ) {
					continue;
				}
				$len = strlen( $pattern );
				if ( 'disallow' === $rule['directive'] && $len > $disallow_len ) {
					$disallow_rule = 'Disallow: ' . $pattern;
					$disallow_len  = $len;
				} elseif ( 'allow' === $rule['directive'] && $len > $allow_len ) {
					$allow_len = $len;
				}
			}
		}

		$blocked = $disallow_len > 0 && $allow_len < $disallow_len;

		return array(
			'blocked' => $blocked,
			'rule'    => $blocked ? $disallow_rule : '',
		);
	}

	/**
	 * @param array<int, string> $agents User-agent names to evaluate.
	 */
	public function is_blocked( string $path, array $agents = array( '*', 'googlebot' ) ): bool {
		return $this->check_path( $path, $agents )['blocked'];
	}

	/**
	 * @param array<int, array{directive: string, value: string}> $rules Block rules.
	 */
	public function block_disallows_all( array $rules ): bool {
		$disallows_root = false;
		$has_allow      = false;

		foreach ( $rules as $rule ) {
			if ( 'disallow' === $rule['directive'] && '/' === $rule['value'] ) {
				$disallows_root = true;
			} elseif ( 'allow' === $rule['directive'] && '' !== $rule['value'] ) {
				$has_allow = true;
			}
		}

		return $disallows_root && ! $has_allow;
	}
}
