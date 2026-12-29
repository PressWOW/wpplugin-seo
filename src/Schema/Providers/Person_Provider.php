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
 * Emits Person nodes for post authors, queried author archives, and the site Person.
 */
final class Person_Provider implements Graph_Node_Provider {

	/** @var array<string, string> */
	private const SCALAR_META_MAP = array(
		'pwseo_person_given_name'     => 'givenName',
		'pwseo_person_family_name'    => 'familyName',
		'pwseo_person_alternate_name' => 'alternateName',
		'pwseo_person_job_title'      => 'jobTitle',
		'pwseo_person_short_bio'      => 'disambiguatingDescription',
		'pwseo_person_knows_language' => 'knowsLanguage',
	);

	/** @var array<string, array{0: string, 1: string}> */
	private const TYPED_ENTITY_META_MAP = array(
		'pwseo_person_nationality'   => array( 'nationality', 'Country' ),
		'pwseo_person_home_location' => array( 'homeLocation', 'Place' ),
		'pwseo_person_affiliation'   => array( 'affiliation', 'Organization' ),
		'pwseo_person_alumni_of'     => array( 'alumniOf', 'Organization' ),
	);

	/** @return array<int, array<string, mixed>> */
	public function provide_nodes( Schema_Context $context ): array {
		if ( $context->is_404() ) {
			return array();
		}

		$home_url = $context->get_home_url();
		$snapshot = $context->get_singular_snapshot();
		$built    = array();
		$nodes    = array();

		$add_person = function ( int $user_id, ?string $id_override = null ) use ( &$built, &$nodes, $home_url, $snapshot ): void {
			if ( $user_id <= 0 ) {
				return;
			}

			if ( ! isset( $built[ $user_id ] ) ) {
				$author_url        = null !== $snapshot && (int) $snapshot->get_post()->post_author === $user_id
				? $snapshot->get_author_posts_url()
				: null;
				$built[ $user_id ] = $this->build_person( $user_id, $home_url, $author_url );
			}

			$node = $built[ $user_id ];
			if ( array() === $node ) {
				return;
			}

			if ( null !== $id_override ) {
				$node['@id'] = $id_override;
			}

			$nodes[] = $node;
		};

		if ( $context->is_singular() && null !== $context->get_post() ) {
			$add_person( (int) $context->get_post()->post_author );
		}
		if ( $context->is_author() && null !== $context->get_author() ) {
			$add_person( $context->get_author()->ID );
		}
		if ( Site_Entity::is_person() ) {
			$add_person( Site_Entity::person_user_id(), Schema_Ids::site_person( $home_url ) );
		}

		return $nodes;
	}

	/** @return array<string, mixed> */
	private function build_person( int $user_id, string $home_url, ?string $author_url = null ): array {
		$user = get_userdata( $user_id );
		if ( false === $user ) {
			return array();
		}

		$author_url ??= get_author_posts_url( $user_id );
		$node         = array(
			'@type' => 'Person',
			'@id'   => Schema_Ids::person_author( $author_url ),
			'name'  => (string) $user->display_name,
			'url'   => $author_url,
		);

		$image_url = $this->meta( $user_id, 'pwseo_person_image' );
		$image_url = '' !== $image_url ? $image_url : (string) get_avatar_url( $user_id, array( 'size' => 192 ) );
		if ( '' !== $image_url ) {
			$node['image'] = array(
				'@type'      => 'ImageObject',
				'url'        => $image_url,
				'contentUrl' => $image_url,
			);
		}

		$bio = (string) get_the_author_meta( 'description', $user_id );
		if ( '' !== $bio ) {
			$node['description'] = $bio;
		}

		foreach ( self::SCALAR_META_MAP as $meta_key => $schema_prop ) {
			$value = $this->meta( $user_id, $meta_key );
			if ( '' !== $value ) {
				$node[ $schema_prop ] = $value;
			}
		}

		$knows_about = $this->meta( $user_id, 'pwseo_person_knows_about' );
		if ( '' !== $knows_about ) {
			$values = array_values( array_filter( array_map( 'trim', explode( ',', $knows_about ) ) ) );
			if ( array() !== $values ) {
				$node['knowsAbout'] = $values;
			}
		}

		foreach ( self::TYPED_ENTITY_META_MAP as $meta_key => $spec ) {
			$value = $this->meta( $user_id, $meta_key );
			if ( '' !== $value ) {
				$node[ $spec[0] ] = array(
					'@type' => $spec[1],
					'name'  => $value,
				);
			}
		}

		$same_as = $this->resolve_same_as( $user_id );
		if ( array() !== $same_as ) {
			$node['sameAs'] = $same_as;
		}

		if ( ! Site_Entity::is_person() ) {
			$node['worksFor'] = Site_Entity::ref( $home_url );
		}

		return $node;
	}

	/** @return array<int, string> */
	private function resolve_same_as( int $user_id ): array {
		$urls    = array();
		$website = (string) get_the_author_meta( 'user_url', $user_id );
		if ( '' !== $website ) {
			$urls[] = $website;
		}

		$raw = (string) get_user_meta( $user_id, 'pwseo_person_same_as', true );
		if ( '' !== $raw ) {
			$lines = preg_split( '/\r\n|\r|\n/', $raw );
			if ( is_array( $lines ) ) {
				foreach ( $lines as $line ) {
					$line = trim( $line );
					if ( '' !== $line ) {
						$urls[] = $line;
					}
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

	private function meta( int $user_id, string $key ): string {
		return trim( (string) get_user_meta( $user_id, $key, true ) );
	}
}
