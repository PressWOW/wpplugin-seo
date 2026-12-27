<?php
/**
 * Test-only fixtures for feed-control browser scenarios.
 *
 * @package PressWOW\SEO\Tests
 */

declare( strict_types=1 );

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

const PWSEO_FEED_E2E_GATE_OPTION     = 'pwseo_feed_e2e_objects_enabled';
const PWSEO_FEED_E2E_FIXTURE_OPTION  = 'pwseo_feed_e2e_fixture_ids';
const PWSEO_FEED_E2E_DISABLED_OPTION = 'pwseo_disabled_feed_families';
const PWSEO_FEED_E2E_MARKER_META     = '_pwseo_feed_e2e';

/**
 * Register the test taxonomy and archive post type when their gate is open.
 */
function pwseo_feed_e2e_register_objects(): void {
	if ( ! taxonomy_exists( 'pwseo_feed_e2e_topic' ) ) {
		register_taxonomy(
			'pwseo_feed_e2e_topic',
			array( 'post', 'pwseo_feed_e2e_event' ),
			array(
				'labels'             => array(
					'name'          => 'E2E Topics',
					'singular_name' => 'E2E Topic',
				),
				'public'             => true,
				'publicly_queryable' => true,
				'show_ui'            => false,
				'show_in_rest'       => false,
				'query_var'          => true,
				'rewrite'            => array(
					'slug'       => 'feed-topics',
					'with_front' => false,
				),
			)
		);
	}

	if ( ! post_type_exists( 'pwseo_feed_e2e_event' ) ) {
		register_post_type(
			'pwseo_feed_e2e_event',
			array(
				'labels'             => array(
					'name'          => 'E2E Events',
					'singular_name' => 'E2E Event',
				),
				'public'             => true,
				'publicly_queryable' => true,
				'show_ui'            => false,
				'show_in_rest'       => false,
				'has_archive'        => true,
				'query_var'          => true,
				'rewrite'            => array(
					'slug'       => 'feed-events',
					'with_front' => false,
					'feeds'      => true,
				),
				'supports'           => array( 'title', 'editor', 'excerpt', 'author', 'comments' ),
				'taxonomies'         => array( 'pwseo_feed_e2e_topic' ),
			)
		);
	}
}

add_action(
	'init',
	static function (): void {
		if ( '1' === get_option( PWSEO_FEED_E2E_GATE_OPTION, '' ) ) {
			pwseo_feed_e2e_register_objects();
		}
	},
	0
);

/**
 * Convert an absolute URL to a decoded site-relative URL.
 */
function pwseo_feed_e2e_relative_url( string $url ): string {
	return wp_make_link_relative( html_entity_decode( $url, ENT_QUOTES | ENT_HTML5, 'UTF-8' ) );
}

/**
 * Add a feed format to a year archive URL.
 */
function pwseo_feed_e2e_date_feed_url( string $mode, string $feed ): string {
	if ( 'pretty' === $mode ) {
		$suffix = 'rss2' === $feed ? 'feed/' : 'feed/' . $feed . '/';

		return trailingslashit( get_year_link( 2026 ) ) . $suffix;
	}

	return add_query_arg(
		array(
			'm'    => '2026',
			'feed' => $feed,
		),
		home_url( '/' )
	);
}

/**
 * Change permalink mode and flush rules from the matching in-memory state.
 */
function pwseo_feed_e2e_set_permalink_structure( string $structure ): void {
	global $wp_rewrite;

	$wp_rewrite->set_permalink_structure( $structure );
	$wp_rewrite->init();
	flush_rewrite_rules();
}

/**
 * Return one feed-family URL map.
 *
 * @return array{rss2: string, atom: string, marker: string}
 */
function pwseo_feed_e2e_family_urls( string $rss2, string $atom, string $marker ): array {
	return array(
		'rss2'   => pwseo_feed_e2e_relative_url( $rss2 ),
		'atom'   => pwseo_feed_e2e_relative_url( $atom ),
		'marker' => $marker,
	);
}

/**
 * Persist one fixture identifier as soon as its object exists.
 */
function pwseo_feed_e2e_track_fixture( string $group, int $object_id, string $taxonomy = '' ): void {
	if ( $object_id <= 0 ) {
		return;
	}

	$fixtures = get_option( PWSEO_FEED_E2E_FIXTURE_OPTION, array() );
	$fixtures = is_array( $fixtures ) ? $fixtures : array();

	if ( 'term_ids' === $group ) {
		$taxonomy = sanitize_key( $taxonomy );
		if ( '' === $taxonomy ) {
			return;
		}

		$term_ids              = isset( $fixtures['term_ids'] ) && is_array( $fixtures['term_ids'] ) ? $fixtures['term_ids'] : array();
		$tracked_ids           = isset( $term_ids[ $taxonomy ] ) && is_array( $term_ids[ $taxonomy ] ) ? $term_ids[ $taxonomy ] : array();
		$tracked_ids[]         = $object_id;
		$term_ids[ $taxonomy ] = array_values( array_unique( $tracked_ids ) );
		$fixtures['term_ids']  = $term_ids;
	} elseif ( in_array( $group, array( 'comment_ids', 'post_ids', 'user_ids' ), true ) ) {
		$tracked_ids        = isset( $fixtures[ $group ] ) && is_array( $fixtures[ $group ] ) ? $fixtures[ $group ] : array();
		$tracked_ids[]      = $object_id;
		$fixtures[ $group ] = array_values( array_unique( $tracked_ids ) );
	} else {
		return;
	}

	update_option( PWSEO_FEED_E2E_FIXTURE_OPTION, $fixtures, false );
}

/**
 * Delete prior fixtures without touching unrelated content.
 */
function pwseo_feed_e2e_reset_fixtures(): void {
	$fixtures = get_option( PWSEO_FEED_E2E_FIXTURE_OPTION, array() );
	$fixtures = is_array( $fixtures ) ? $fixtures : array();

	foreach ( (array) ( $fixtures['comment_ids'] ?? array() ) as $comment_id ) {
		wp_delete_comment( absint( $comment_id ), true );
	}

	foreach ( (array) ( $fixtures['post_ids'] ?? array() ) as $post_id ) {
		wp_delete_post( absint( $post_id ), true );
	}

	foreach ( (array) ( $fixtures['term_ids'] ?? array() ) as $taxonomy => $term_ids ) {
		$taxonomy = sanitize_key( (string) $taxonomy );
		foreach ( (array) $term_ids as $term_id ) {
			if ( taxonomy_exists( $taxonomy ) ) {
				wp_delete_term( absint( $term_id ), $taxonomy );
			}
		}
	}

	foreach ( (array) ( $fixtures['user_ids'] ?? array() ) as $user_id ) {
		$user_id = absint( $user_id );
		if ( $user_id > 0 && get_user_by( 'id', $user_id ) ) {
			require_once ABSPATH . 'wp-admin/includes/user.php';
			wp_delete_user( $user_id );
		}
	}

	$fallback_posts = get_posts(
		array(
			'post_type'        => 'any',
			'post_status'      => 'any',
			'numberposts'      => -1,
			'fields'           => 'ids',
			'meta_key'         => PWSEO_FEED_E2E_MARKER_META,
			'meta_value'       => '1',
			'suppress_filters' => true,
		)
	);
	foreach ( $fallback_posts as $post_id ) {
		wp_delete_post( (int) $post_id, true );
	}

	delete_option( PWSEO_FEED_E2E_FIXTURE_OPTION );
}

/**
 * Create a fixture term and return its identifier.
 */
function pwseo_feed_e2e_create_term( string $name, string $taxonomy, string $slug ): int|WP_Error {
	$result = wp_insert_term( $name, $taxonomy, array( 'slug' => $slug ) );

	if ( is_wp_error( $result ) ) {
		if ( 'term_exists' === $result->get_error_code() ) {
			return (int) $result->get_error_data();
		}

		return $result;
	}

	return (int) $result['term_id'];
}

/**
 * Build all browser fixtures and generated feed URLs.
 */
function pwseo_feed_e2e_setup( WP_REST_Request $request ): WP_REST_Response|WP_Error {
	$mode = sanitize_key( (string) $request->get_param( 'mode' ) );
	if ( ! in_array( $mode, array( 'pretty', 'plain' ), true ) ) {
		return new WP_Error( 'pwseo_feed_e2e_invalid_mode', 'Mode must be pretty or plain.', array( 'status' => 400 ) );
	}

	pwseo_feed_e2e_register_objects();
	pwseo_feed_e2e_reset_fixtures();
	update_option( PWSEO_FEED_E2E_GATE_OPTION, '1' );
	pwseo_feed_e2e_register_objects();
	delete_option( PWSEO_FEED_E2E_DISABLED_OPTION );
	pwseo_feed_e2e_set_permalink_structure( 'pretty' === $mode ? '/%postname%/' : '' );

	$author_id = username_exists( 'pwseo-feed-author' );
	if ( ! $author_id ) {
		$author_id = wp_insert_user(
			array(
				'user_login'   => 'pwseo-feed-author',
				'user_pass'    => wp_generate_password( 32, true, true ),
				'display_name' => 'Feed E2E Author',
				'role'         => 'author',
			)
		);
	}
	if ( is_wp_error( $author_id ) ) {
		return $author_id;
	}
	$author_id = (int) $author_id;
	pwseo_feed_e2e_track_fixture( 'user_ids', $author_id );

	$category_id = pwseo_feed_e2e_create_term( 'Feed E2E Category', 'category', 'pwseo-feed-e2e-category' );
	if ( is_wp_error( $category_id ) ) {
		return $category_id;
	}
	pwseo_feed_e2e_track_fixture( 'term_ids', (int) $category_id, 'category' );

	$tag_id = pwseo_feed_e2e_create_term( 'Feed E2E Tag', 'post_tag', 'pwseo-feed-e2e-tag' );
	if ( is_wp_error( $tag_id ) ) {
		return $tag_id;
	}
	pwseo_feed_e2e_track_fixture( 'term_ids', (int) $tag_id, 'post_tag' );

	$topic_id = pwseo_feed_e2e_create_term( 'Feed E2E Topic', 'pwseo_feed_e2e_topic', 'pwseo-feed-e2e-topic' );
	if ( is_wp_error( $topic_id ) ) {
		return $topic_id;
	}
	pwseo_feed_e2e_track_fixture( 'term_ids', (int) $topic_id, 'pwseo_feed_e2e_topic' );

	$post_id = wp_insert_post(
		array(
			'post_author'    => $author_id,
			'post_content'   => 'Feed E2E Core Post Body',
			'post_date'      => '2026-08-01 12:00:00',
			'post_date_gmt'  => '2026-08-01 12:00:00',
			'post_excerpt'   => 'Feed E2E Core Post Excerpt',
			'post_status'    => 'publish',
			'post_title'     => 'Feed E2E Core Post',
			'post_type'      => 'post',
			'post_name'      => 'feed-e2e-core-post',
			'comment_status' => 'open',
			'ping_status'    => 'open',
		),
		true
	);
	if ( is_wp_error( $post_id ) ) {
		return $post_id;
	}
	pwseo_feed_e2e_track_fixture( 'post_ids', $post_id );
	update_post_meta( $post_id, PWSEO_FEED_E2E_MARKER_META, '1' );
	wp_set_post_categories( $post_id, array( (int) $category_id ) );
	wp_set_post_tags( $post_id, array( (int) $tag_id ) );
	wp_set_object_terms( $post_id, array( (int) $topic_id ), 'pwseo_feed_e2e_topic' );

	$event_id = wp_insert_post(
		array(
			'post_author'    => $author_id,
			'post_content'   => 'Feed E2E Event Body',
			'post_excerpt'   => 'Feed E2E Event Excerpt',
			'post_status'    => 'publish',
			'post_title'     => 'Feed E2E Event',
			'post_type'      => 'pwseo_feed_e2e_event',
			'post_name'      => 'feed-e2e-event',
			'comment_status' => 'open',
		),
		true
	);
	if ( is_wp_error( $event_id ) ) {
		return $event_id;
	}
	pwseo_feed_e2e_track_fixture( 'post_ids', $event_id );
	update_post_meta( $event_id, PWSEO_FEED_E2E_MARKER_META, '1' );

	$comment_id = wp_insert_comment(
		array(
			'comment_approved'     => 1,
			'comment_author'       => 'Feed E2E Commenter',
			'comment_author_email' => 'feed-commenter@example.test',
			'comment_content'      => 'Feed E2E approved comment',
			'comment_post_ID'      => $post_id,
		)
	);
	if ( ! $comment_id ) {
		return new WP_Error( 'pwseo_feed_e2e_comment_failed', 'Could not create the feed comment fixture.', array( 'status' => 500 ) );
	}
	pwseo_feed_e2e_track_fixture( 'comment_ids', $comment_id );
	clean_post_cache( $post_id );
	clean_post_cache( $event_id );

	$families = array(
		'general'                         => pwseo_feed_e2e_family_urls( get_feed_link( 'rss2' ), get_feed_link( 'atom' ), 'Feed E2E Core Post' ),
		'global_comments'                 => pwseo_feed_e2e_family_urls( get_feed_link( 'comments_rss2' ), get_feed_link( 'comments_atom' ), 'Feed E2E approved comment' ),
		'post_comments'                   => pwseo_feed_e2e_family_urls( get_post_comments_feed_link( $post_id, 'rss2' ), get_post_comments_feed_link( $post_id, 'atom' ), 'Feed E2E approved comment' ),
		'author'                          => pwseo_feed_e2e_family_urls( get_author_feed_link( $author_id, 'rss2' ), get_author_feed_link( $author_id, 'atom' ), 'Feed E2E Core Post' ),
		'search'                          => pwseo_feed_e2e_family_urls( get_search_feed_link( 'Feed E2E Core', 'rss2' ), get_search_feed_link( 'Feed E2E Core', 'atom' ), 'Feed E2E Core Post' ),
		'date'                            => pwseo_feed_e2e_family_urls( pwseo_feed_e2e_date_feed_url( $mode, 'rss2' ), pwseo_feed_e2e_date_feed_url( $mode, 'atom' ), 'Feed E2E Core Post' ),
		'taxonomy__category'              => pwseo_feed_e2e_family_urls( get_category_feed_link( (int) $category_id, 'rss2' ), get_category_feed_link( (int) $category_id, 'atom' ), 'Feed E2E Core Post' ),
		'taxonomy__post_tag'              => pwseo_feed_e2e_family_urls( get_tag_feed_link( (int) $tag_id, 'rss2' ), get_tag_feed_link( (int) $tag_id, 'atom' ), 'Feed E2E Core Post' ),
		'taxonomy__pwseo_feed_e2e_topic'  => pwseo_feed_e2e_family_urls( get_term_feed_link( (int) $topic_id, 'pwseo_feed_e2e_topic', 'rss2' ), get_term_feed_link( (int) $topic_id, 'pwseo_feed_e2e_topic', 'atom' ), 'Feed E2E Core Post' ),
		'post_type__pwseo_feed_e2e_event' => pwseo_feed_e2e_family_urls( get_post_type_archive_feed_link( 'pwseo_feed_e2e_event', 'rss2' ), get_post_type_archive_feed_link( 'pwseo_feed_e2e_event', 'atom' ), 'Feed E2E Event' ),
	);

	return new WP_REST_Response(
		array(
			'mode'     => $mode,
			'ids'      => array(
				'author'   => $author_id,
				'category' => (int) $category_id,
				'event'    => $event_id,
				'post'     => $post_id,
				'tag'      => (int) $tag_id,
				'topic'    => (int) $topic_id,
			),
			'families' => $families,
			'contexts' => array(
				'home'  => '/',
				'post'  => pwseo_feed_e2e_relative_url( get_permalink( $post_id ) ),
				'topic' => pwseo_feed_e2e_relative_url( (string) get_term_link( (int) $topic_id, 'pwseo_feed_e2e_topic' ) ),
			),
			'aliases'  => array(
				'feed'            => '/feed/',
				'rss'             => '/feed/rss/',
				'rss2'            => '/feed/rss2/',
				'rdf'             => '/feed/rdf/',
				'atom'            => '/feed/atom/',
				'direct_atom'     => '/atom/',
				'query_atom'      => '/?feed=atom',
				'legacy_comments' => '/wp-commentsrss2.php',
				'search_comments' => '/?s=Feed%20E2E%20Core&feed=comments-rss2',
			),
		)
	);
}

/**
 * Store a bounded disabled-family list for one browser assertion.
 */
function pwseo_feed_e2e_disable( WP_REST_Request $request ): WP_REST_Response {
	$allowed   = array(
		'general',
		'global_comments',
		'post_comments',
		'author',
		'search',
		'date',
		'taxonomy__category',
		'taxonomy__post_tag',
		'taxonomy__pwseo_feed_e2e_topic',
		'post_type__pwseo_feed_e2e_event',
	);
	$submitted = $request->get_param( 'families' );
	$submitted = is_array( $submitted ) ? $submitted : array();
	$disabled  = array_values(
		array_unique(
			array_intersect(
				$allowed,
				array_map( 'sanitize_key', array_filter( $submitted, 'is_string' ) )
			)
		)
	);
	sort( $disabled, SORT_STRING );
	update_option( PWSEO_FEED_E2E_DISABLED_OPTION, $disabled );

	return new WP_REST_Response( array( 'disabled' => $disabled ) );
}

/**
 * Restore all shared state owned by this helper.
 */
function pwseo_feed_e2e_reset(): WP_REST_Response {
	pwseo_feed_e2e_register_objects();
	pwseo_feed_e2e_reset_fixtures();
	delete_option( PWSEO_FEED_E2E_DISABLED_OPTION );
	delete_option( PWSEO_FEED_E2E_GATE_OPTION );
	unregister_post_type( 'pwseo_feed_e2e_event' );
	unregister_taxonomy( 'pwseo_feed_e2e_topic' );
	pwseo_feed_e2e_set_permalink_structure( '/%postname%/' );

	return new WP_REST_Response( array( 'reset' => true ) );
}

add_action(
	'rest_api_init',
	static function (): void {
		$permission = static fn (): bool => current_user_can( 'manage_options' );

		register_rest_route(
			'pwseo-feed-e2e/v1',
			'/setup',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'permission_callback' => $permission,
				'callback'            => 'pwseo_feed_e2e_setup',
				'args'                => array(
					'mode' => array(
						'type'     => 'string',
						'required' => true,
						'enum'     => array( 'pretty', 'plain' ),
					),
				),
			)
		);

		register_rest_route(
			'pwseo-feed-e2e/v1',
			'/disabled',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'permission_callback' => $permission,
				'callback'            => 'pwseo_feed_e2e_disable',
				'args'                => array(
					'families' => array(
						'type'     => 'array',
						'required' => true,
						'items'    => array( 'type' => 'string' ),
					),
				),
			)
		);

		register_rest_route(
			'pwseo-feed-e2e/v1',
			'/reset',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'permission_callback' => $permission,
				'callback'            => 'pwseo_feed_e2e_reset',
			)
		);
	}
);
