<?php
/**
 * Shared title resolution service.
 *
 * Encapsulates the full title resolution chain used by the <title> tag,
 * Open Graph tags, and oEmbed responses.
 *
 * @package PressWOW\SEO\Services
 */

declare( strict_types=1 );

namespace PressWOW\SEO\Services;

use PressWOW\SEO\Contracts\Language_Provider_Interface;

/**
 * Resolves the SEO title for any context.
 */
class Title_Resolver {

	/**
	 * Setting defaults for the <title> tag context.
	 *
	 * @var array<string, string>
	 */
	public const DEFAULTS = array(
		'pwseo_title_separator'        => 'pipe',
		'pwseo_title_separator_custom' => '',
		'pwseo_title_default_pattern'  => '{post_title} {separator} {site_name}',
	);

	/**
	 * Setting defaults for the social title context (og:title, oEmbed).
	 *
	 * @var array<string, string>
	 */
	public const SOCIAL_DEFAULTS = array(
		'pwseo_social_title_separator'        => 'pipe',
		'pwseo_social_title_separator_custom' => '',
		'pwseo_social_title_default_pattern'  => '{post_title}',
	);

	/**
	 * Option key prefixes by context.
	 *
	 * @var array<string, string>
	 */
	private const CONTEXT_PREFIXES = array(
		'title'  => 'pwseo_title_',
		'social' => 'pwseo_social_title_',
	);

	/**
	 * Available separator presets.
	 *
	 * @var array<string, string>
	 */
	public const SEPARATOR_PRESETS = array(
		'pipe'   => '|',
		'dash'   => '-',
		'slash'  => '/',
		'middot' => "\u{00B7}",
		'endash' => "\u{2013}",
		'bullet' => "\u{2022}",
		'emdash' => "\u{2014}",
	);

	/**
	 * Constructor.
	 *
	 * @param Language_Provider_Interface $language_provider Language provider.
	 */
	public function __construct(
		private Language_Provider_Interface $language_provider,
	) {}

	/**
	 * Resolve the SEO title for the current request or a specific post.
	 *
	 * Current-request resolution uses a front-page pattern, then a singular
	 * post-type pattern, then the default. Explicit-post resolution does not
	 * inspect request conditionals and uses the object's post-type pattern,
	 * then the default.
	 *
	 * If a per-post _pwseo_title is set, it replaces the {post_title}
	 * placeholder in whichever pattern the chain resolves to.
	 *
	 * @param int|null $post_id Optional post ID. Uses current context if null.
	 * @param string   $context Resolution context: 'title' for <title> tag, 'social' for og:title/oEmbed.
	 * @return string The resolved title, or empty string to keep original.
	 */
	public function resolve( ?int $post_id = null, string $context = 'title' ): string {
		$prefix = self::CONTEXT_PREFIXES[ $context ] ?? self::CONTEXT_PREFIXES['title'];

		if ( null !== $post_id ) {
			return $this->resolve_explicit_post( $post_id, $context, $prefix );
		}

		return $this->resolve_current_request( $context, $prefix );
	}

	/**
	 * Resolve a specific post independently of ambient request conditionals.
	 *
	 * @param int    $post_id Post ID.
	 * @param string $context Resolution context.
	 * @param string $prefix  Option key prefix.
	 * @return string Resolved title.
	 */
	private function resolve_explicit_post( int $post_id, string $context, string $prefix ): string {
		$resolve = fn(): string => $this->resolve_post_pattern( $post_id, $context, $prefix, false );

		$language = $this->language_provider->get_post_language( $post_id );
		if ( '' !== $language ) {
			return (string) $this->language_provider->with_language( $language, $resolve );
		}

		return $resolve();
	}

	/**
	 * Resolve the title for the current WordPress request.
	 *
	 * @param string $context Resolution context.
	 * @param string $prefix  Option key prefix.
	 * @return string Resolved title.
	 */
	private function resolve_current_request( string $context, string $prefix ): string {
		$post_id = is_singular() ? get_queried_object_id() : null;

		// 1. Front page: use per-language homepage pattern if set.
		// Supports both blog-as-homepage and static page front pages.
		// The value is a pattern with placeholders (e.g. {post_title} {separator} {site_name}).
		if ( is_front_page() ) {
			$lang             = $this->language_provider->get_current_language();
			$homepage_pattern = $this->get_setting( "{$prefix}homepage_{$lang}", $context );

			if ( '' !== $homepage_pattern ) {
				return $this->resolve_pattern( $homepage_pattern, $post_id, $context, true );
			}
		}

		if ( null !== $post_id ) {
			return $this->resolve_post_pattern( $post_id, $context, $prefix, true );
		}

		return $this->resolve_default_pattern( null, $context, $prefix, true );
	}

	/**
	 * Resolve a post through its post-type pattern and the default fallback.
	 *
	 * @param int    $post_id                 Post ID.
	 * @param string $context                 Resolution context.
	 * @param string $prefix                  Option key prefix.
	 * @param bool   $use_request_placeholders Whether request-only placeholders may inspect conditionals.
	 * @return string Resolved title.
	 */
	private function resolve_post_pattern(
		int $post_id,
		string $context,
		string $prefix,
		bool $use_request_placeholders
	): string {
		$pattern   = '';
		$post_type = get_post_type( $post_id );
		if ( $post_type ) {
			$pattern = $this->get_setting( "{$prefix}pattern_{$post_type}", $context );
		}

		if ( '' === $pattern ) {
			return $this->resolve_default_pattern( $post_id, $context, $prefix, $use_request_placeholders );
		}

		return $this->resolve_pattern( $pattern, $post_id, $context, $use_request_placeholders );
	}

	/**
	 * Resolve the default pattern for an object or request.
	 *
	 * @param int|null $post_id                 Optional post ID.
	 * @param string   $context                 Resolution context.
	 * @param string   $prefix                  Option key prefix.
	 * @param bool     $use_request_placeholders Whether request-only placeholders may inspect conditionals.
	 * @return string Resolved title, or empty string to preserve the original.
	 */
	private function resolve_default_pattern(
		?int $post_id,
		string $context,
		string $prefix,
		bool $use_request_placeholders
	): string {
		$pattern = $this->get_setting( "{$prefix}default_pattern", $context );

		if ( '' === $pattern ) {
			return '';
		}

		return $this->resolve_pattern( $pattern, $post_id, $context, $use_request_placeholders );
	}

	/**
	 * Resolve placeholders in a title pattern.
	 *
	 * If a per-post _pwseo_title is set, it replaces the {post_title}
	 * placeholder so the custom title feeds through the template.
	 *
	 * @param string   $pattern                  Pattern string with {placeholder} tokens.
	 * @param int|null $post_id                  Optional post ID for context.
	 * @param string   $context                  Resolution context for separator lookup.
	 * @param bool     $use_request_placeholders Whether request-only placeholders may inspect conditionals.
	 * @return string Resolved title.
	 */
	private function resolve_pattern(
		string $pattern,
		?int $post_id = null,
		string $context = 'title',
		bool $use_request_placeholders = true
	): string {
		$resolvers = array(
			'{separator}'       => fn(): string => $this->get_title_separator( $context ),
			'{site_name}'       => static fn(): string => (string) get_bloginfo( 'name' ),
			'{tagline}'         => static fn(): string => (string) get_bloginfo( 'description' ),
			'{post_title}'      => function () use ( $post_id ): string {
				$post_title = $this->get_custom_post_title( $post_id );

				return '' !== $post_title ? $post_title : $this->get_context_post_title( $post_id );
			},
			'{post_type_label}' => fn(): string => $this->get_context_post_type_label( $post_id ),
			'{archive_title}'   => fn(): string => $use_request_placeholders ? $this->get_context_archive_title() : '',
			'{blog_home}'       => fn(): string => $this->get_blog_home_title(),
		);

		$replacements = array();
		foreach ( $resolvers as $token => $resolver ) {
			if ( str_contains( $pattern, $token ) ) {
				$replacements[ $token ] = $resolver();
			}
		}

		if ( array() === $replacements ) {
			return $pattern;
		}

		return strtr( $pattern, $replacements );
	}

	/**
	 * Get the active separator character for the given context.
	 *
	 * @param string $context Resolution context.
	 * @return string
	 */
	public function get_title_separator( string $context = 'title' ): string {
		$prefix    = self::CONTEXT_PREFIXES[ $context ] ?? self::CONTEXT_PREFIXES['title'];
		$separator = $this->get_setting( "{$prefix}separator", $context );

		if ( 'custom' === $separator ) {
			return $this->get_setting( "{$prefix}separator_custom", $context );
		}

		return self::SEPARATOR_PRESETS[ $separator ] ?? $separator;
	}

	/**
	 * Get the per-post custom SEO title, if set.
	 *
	 * @param int|null $post_id Optional post ID.
	 * @return string Custom title or empty string.
	 */
	private function get_custom_post_title( ?int $post_id = null ): string {
		if ( null === $post_id ) {
			return '';
		}

		return (string) get_post_meta( $post_id, '_pwseo_title', true );
	}

	/**
	 * Get the post title for the current context.
	 *
	 * @param int|null $post_id Optional post ID.
	 * @return string
	 */
	private function get_context_post_title( ?int $post_id = null ): string {
		if ( null !== $post_id ) {
			return get_the_title( $post_id );
		}

		if ( is_singular() ) {
			return get_the_title();
		}

		// Static blog page (is_home with page_for_posts).
		if ( is_home() ) {
			$posts_page_id = (int) get_option( 'page_for_posts' );
			if ( $posts_page_id > 0 ) {
				return get_the_title( $posts_page_id );
			}
		}

		return '';
	}

	/**
	 * Get the post type label for the current context.
	 *
	 * @param int|null $post_id Optional post ID.
	 * @return string
	 */
	private function get_context_post_type_label( ?int $post_id = null ): string {
		$post_type = null;

		if ( null !== $post_id ) {
			$post_type = get_post_type( $post_id );
		} elseif ( is_singular() || is_post_type_archive() ) {
			$post_type = get_post_type();
		}

		if ( is_string( $post_type ) && '' !== $post_type ) {
			$obj = get_post_type_object( $post_type );
			if ( $obj instanceof \WP_Post_Type && is_string( $obj->labels->singular_name ?? null ) ) {
				return $obj->labels->singular_name;
			}
		}

		return '';
	}

	/**
	 * Get the archive title for the current context.
	 *
	 * @return string
	 */
	private function get_context_archive_title(): string {
		if ( is_category() ) {
			$title = single_cat_title( '', false );

			return is_string( $title ) ? $title : '';
		}

		if ( is_tag() ) {
			$title = single_tag_title( '', false );

			return is_string( $title ) ? $title : '';
		}

		if ( is_author() ) {
			$author = get_the_author();
			if ( is_string( $author ) && '' !== $author ) {
				return $author;
			}

			$queried = get_queried_object();

			return $queried instanceof \WP_User ? $queried->display_name : '';
		}

		if ( is_post_type_archive() ) {
			$title = post_type_archive_title( '', false );

			return is_string( $title ) ? $title : '';
		}

		if ( is_tax() ) {
			$title = single_term_title( '', false );

			return is_string( $title ) ? $title : '';
		}

		if ( is_date() ) {
			$parts = $this->get_archive_date_parts();

			if ( is_year() ) {
				$date = get_the_date( 'Y' );
				if ( is_string( $date ) && '' !== $date ) {
					return $date;
				}

				return $parts['year'] > 0 ? sprintf( '%04d', $parts['year'] ) : '';
			}

			if ( is_month() ) {
				$title = single_month_title( ' ', false );
				if ( is_string( $title ) && '' !== trim( $title ) ) {
					return trim( $title );
				}

				$date = get_the_date( 'F Y' );
				if ( is_string( $date ) && '' !== $date ) {
					return $date;
				}

				if ( $parts['year'] > 0 && $parts['month'] >= 1 && $parts['month'] <= 12 ) {
					$timezone = wp_timezone();
					$dt       = date_create_immutable( sprintf( '%04d-%02d-01', $parts['year'], $parts['month'] ), $timezone );
					if ( false !== $dt ) {
						$formatted = wp_date( 'F Y', $dt->getTimestamp(), $timezone );

						return is_string( $formatted ) ? $formatted : '';
					}
				}

				return '';
			}

			$date = get_the_date();
			if ( is_string( $date ) && '' !== $date ) {
				return $date;
			}

			if ( $parts['year'] > 0 && $parts['month'] >= 1 && $parts['day'] >= 1 && checkdate( $parts['month'], $parts['day'], $parts['year'] ) ) {
				$timezone = wp_timezone();
				$dt       = date_create_immutable( sprintf( '%04d-%02d-%02d', $parts['year'], $parts['month'], $parts['day'] ), $timezone );
				if ( false !== $dt ) {
					$formatted = wp_date( (string) get_option( 'date_format', 'Y-m-d' ), $dt->getTimestamp(), $timezone );

					return is_string( $formatted ) ? $formatted : '';
				}
			}

			return '';
		}

		if ( is_search() ) {
			$query = get_search_query();

			return is_string( $query ) ? $query : '';
		}

		if ( is_404() ) {
			return __( 'Page Not Found', 'presswow-seo' );
		}

		return '';
	}

	/**
	 * Extract year, month, and day query variables for empty date archives.
	 *
	 * @return array{year: int, month: int, day: int}
	 */
	private function get_archive_date_parts(): array {
		$year  = absint( get_query_var( 'year' ) );
		$month = absint( get_query_var( 'monthnum' ) );
		$day   = absint( get_query_var( 'day' ) );

		$m = get_query_var( 'm' );
		if ( is_scalar( $m ) ) {
			$digits = preg_replace( '/\D+/', '', (string) $m );
			if ( is_string( $digits ) && '' !== $digits ) {
				if ( 0 === $year && strlen( $digits ) >= 4 ) {
					$year = (int) substr( $digits, 0, 4 );
				}
				if ( 0 === $month && strlen( $digits ) >= 6 ) {
					$month = (int) substr( $digits, 4, 2 );
				}
				if ( 0 === $day && strlen( $digits ) >= 8 ) {
					$day = (int) substr( $digits, 6, 2 );
				}
			}
		}

		return array(
			'year'  => $year,
			'month' => $month,
			'day'   => $day,
		);
	}

	/**
	 * Get the blog home page title (page_for_posts).
	 *
	 * Returns the title of the static posts page when one is configured,
	 * or empty string otherwise.
	 *
	 * @return string
	 */
	private function get_blog_home_title(): string {
		$posts_page_id = (int) get_option( 'page_for_posts' );
		if ( $posts_page_id > 0 ) {
			return get_the_title( $posts_page_id );
		}

		return '';
	}

	/**
	 * Get a setting value with fallback to defaults.
	 *
	 * @param string $key     Option key.
	 * @param string $context Resolution context for selecting the right defaults.
	 * @return string
	 */
	private function get_setting( string $key, string $context = 'title' ): string {
		$defaults = 'social' === $context ? self::SOCIAL_DEFAULTS : self::DEFAULTS;
		$default  = $defaults[ $key ] ?? '';

		return \PressWOW\SEO\Options\Settings_Repository::shared()->string( $key, $default );
	}
}
