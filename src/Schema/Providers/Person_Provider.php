<?php
/**
 * Person graph node provider.
 *
 * @package PressWOW\SEO\Schema\Providers
 */

declare( strict_types=1 );

namespace PressWOW\SEO\Schema\Providers;

use PressWOW\SEO\Contracts\Graph_Node_Provider;
use PressWOW\SEO\Schema\Schema_Context;
use PressWOW\SEO\Schema\Schema_Ids;
use PressWOW\SEO\Schema\Site_Entity;

/**
 * Emits the Person node(s) referenced by other nodes in the graph: the post
 * author on singular views, the profile subject on author archives, and the
 * site Person when the site represents a person.
 *
 * Person fields are read from the curated `pwseo_person_*` user meta written by
 * the Person profile editor, falling back to WordPress core user data.
 */
final class Person_Provider implements Graph_Node_Provider {

	/**
	 * Provide the Person nodes this request requires.
	 *
	 * @param Schema_Context $context Current request context.
	 * @return array<int, array<string, mixed>>
	 */
	public function provide_nodes( Schema_Context $context ): array {
		if ( $context->is_404() ) {
			return array();
		}

		$nodes = array();

		// Author of a singular post (so Article/rich author refs resolve).
		if ( $context->is_singular() && null !== $context->get_post() ) {
			$author_id = (int) $context->get_post()->post_author;
			if ( $author_id > 0 ) {
				$node = $this->build_person( $author_id );
				if ( array() !== $node ) {
					$nodes[] = $node;
				}
			}
		}

		// Queried author (referenced by ProfilePage.mainEntity).
		if ( $context->is_author() && null !== $context->get_author() ) {
			$node = $this->build_person( $context->get_author()->ID );
			if ( array() !== $node ) {
				$nodes[] = $node;
			}
		}

		// Site Person, on every page, when the site represents a person.
		if ( Site_Entity::is_person() ) {
			$user_id = Site_Entity::person_user_id();
			if ( $user_id > 0 ) {
				$node = $this->build_person( $user_id, Schema_Ids::site_person( $context->get_home_url() ) );
				if ( array() !== $node ) {
					$nodes[] = $node;
				}
			}
		}

		return $nodes;
	}

	/**
	 * Build a Person node from a WordPress user.
	 *
	 * @param int         $user_id     User id.
	 * @param string|null $id_override Override the default author-anchored `@id`.
	 * @return array<string, mixed> Empty array when the user does not exist.
	 */
	private function build_person( int $user_id, ?string $id_override = null ): array {
		$user = get_userdata( $user_id );
		if ( false === $user ) {
			return array();
		}

		$author_url = get_author_posts_url( $user_id );

		$node = array(
			'@type' => 'Person',
			'@id'   => $id_override ?? Schema_Ids::person_author( $author_url ),
			'name'  => (string) $user->display_name,
			'url'   => $author_url,
		);

		// Image (custom meta, else avatar).
		$image = $this->resolve_image( $user_id );
		if ( array() !== $image ) {
			$node['image'] = $image;
		}

		// Bio (core description).
		$bio = (string) get_the_author_meta( 'description', $user_id );
		if ( '' !== $bio ) {
			$node['description'] = $bio;
		}

		// Curated comprehensive meta fields.
		$given = $this->meta( $user_id, 'pwseo_person_given_name' );
		if ( '' !== $given ) {
			$node['givenName'] = $given;
		}

		$family = $this->meta( $user_id, 'pwseo_person_family_name' );
		if ( '' !== $family ) {
			$node['familyName'] = $family;
		}

		$alternate = $this->meta( $user_id, 'pwseo_person_alternate_name' );
		if ( '' !== $alternate ) {
			$node['alternateName'] = $alternate;
		}

		$job_title = $this->meta( $user_id, 'pwseo_person_job_title' );
		if ( '' !== $job_title ) {
			$node['jobTitle'] = $job_title;
		}

		$short_bio = $this->meta( $user_id, 'pwseo_person_short_bio' );
		if ( '' !== $short_bio ) {
			$node['disambiguatingDescription'] = $short_bio;
		}

		$knows_about = $this->meta( $user_id, 'pwseo_person_knows_about' );
		if ( '' !== $knows_about ) {
			$values = array_filter( array_map( 'trim', explode( ',', $knows_about ) ) );
			if ( array() !== $values ) {
				$node['knowsAbout'] = array_values( $values );
			}
		}

		$knows_language = $this->meta( $user_id, 'pwseo_person_knows_language' );
		if ( '' !== $knows_language ) {
			$node['knowsLanguage'] = $knows_language;
		}

		$nationality = $this->meta( $user_id, 'pwseo_person_nationality' );
		if ( '' !== $nationality ) {
			$node['nationality'] = array(
				'@type' => 'Country',
				'name'  => $nationality,
			);
		}

		$home_location = $this->meta( $user_id, 'pwseo_person_home_location' );
		if ( '' !== $home_location ) {
			$node['homeLocation'] = array(
				'@type' => 'Place',
				'name'  => $home_location,
			);
		}

		$affiliation = $this->meta( $user_id, 'pwseo_person_affiliation' );
		if ( '' !== $affiliation ) {
			$node['affiliation'] = array(
				'@type' => 'Organization',
				'name'  => $affiliation,
			);
		}

		$alumni_of = $this->meta( $user_id, 'pwseo_person_alumni_of' );
		if ( '' !== $alumni_of ) {
			$node['alumniOf'] = array(
				'@type' => 'Organization',
				'name'  => $alumni_of,
			);
		}

		// sameAs: core user_url plus curated profile URLs (newline-separated).
		$same_as = $this->resolve_same_as( $user_id );
		if ( array() !== $same_as ) {
			$node['sameAs'] = $same_as;
		}

		// worksFor: link to the site organization when the site is an organization.
		if ( ! Site_Entity::is_person() ) {
			$node['worksFor'] = Site_Entity::ref( home_url( '/' ) );
		}

		return $node;
	}

	/**
	 * Resolve the Person image (custom meta URL or Gravatar avatar).
	 *
	 * @param int $user_id User id.
	 * @return array<string, mixed> ImageObject array, or empty when none.
	 */
	private function resolve_image( int $user_id ): array {
		$custom = $this->meta( $user_id, 'pwseo_person_image' );
		$url    = '' !== $custom ? $custom : (string) get_avatar_url( $user_id, array( 'size' => 192 ) );

		if ( '' === $url ) {
			return array();
		}

		return array(
			'@type'      => 'ImageObject',
			'url'        => $url,
			'contentUrl' => $url,
		);
	}

	/**
	 * Resolve the sameAs profile URL list.
	 *
	 * Combines the core user website with the curated newline-separated
	 * `pwseo_person_same_as` meta. Each URL is escaped and de-duplicated.
	 *
	 * @param int $user_id User id.
	 * @return array<int, string>
	 */
	private function resolve_same_as( int $user_id ): array {
		$urls = array();

		$website = (string) get_the_author_meta( 'user_url', $user_id );
		if ( '' !== $website ) {
			$urls[] = $website;
		}

		$raw = (string) get_user_meta( $user_id, 'pwseo_person_same_as', true );
		if ( '' !== $raw ) {
			foreach ( preg_split( '/\r\n|\r|\n/', $raw ) as $line ) {
				$line = trim( (string) $line );
				if ( '' !== $line ) {
					$urls[] = $line;
				}
			}
		}

		$clean = array();
		foreach ( $urls as $url ) {
			$escaped = esc_url_raw( $url );
			if ( '' !== $escaped && ! in_array( $escaped, $clean, true ) ) {
				$clean[] = $escaped;
			}
		}

		return $clean;
	}

	/**
	 * Read a single-line trimmed user meta value.
	 *
	 * @param int    $user_id User id.
	 * @param string $key     Meta key.
	 * @return string
	 */
	private function meta( int $user_id, string $key ): string {
		return trim( (string) get_user_meta( $user_id, $key, true ) );
	}
}
