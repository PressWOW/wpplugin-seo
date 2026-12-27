<?php
/**
 * Person_Provider graph-node integration tests.
 *
 * @package PressWOW\SEO\Tests
 */

declare( strict_types=1 );

use PressWOW\SEO\Language\Null_Provider;
use PressWOW\SEO\Schema\Graph_Collector;
use PressWOW\SEO\Schema\Providers\Person_Provider;
use PressWOW\SEO\Schema\Schema_Context;
use PressWOW\SEO\Schema\Schema_Ids;

final class PersonProviderTest extends WP_UnitTestCase {

	private function make_language_provider( string $current = 'en' ): Null_Provider {
		return new class( $current ) extends Null_Provider {
			public function __construct( private string $current ) {}

			public function get_active_languages(): array {
				return array( $this->current );
			}

			public function get_current_language(): string {
				return $this->current;
			}

			public function get_default_language(): string {
				return $this->current;
			}
		};
	}

	/**
	 * Build the graph after navigating to a URL.
	 *
	 * @param string $url Destination URL.
	 * @return array<int, array<string, mixed>>
	 */
	private function graph_nodes_for( string $url ): array {
		$lang     = $this->make_language_provider();
		$provider = new Person_Provider( $lang );

		$collector = new Graph_Collector( $lang );
		$collector->register_provider( $provider );

		$this->go_to( $url );

		$graph = $collector->build_graph( Schema_Context::for_current_request( $lang ) );

		return $graph['@graph'];
	}

	/**
	 * Find the Person node with a specific @id.
	 *
	 * @param array<int, array<string, mixed>> $nodes Node list.
	 * @param string                           $id    Node @id.
	 * @return array<string, mixed>|null
	 */
	private function person_by_id( array $nodes, string $id ): ?array {
		foreach ( $nodes as $node ) {
			if ( isset( $node['@type'], $node['@id'] ) && 'Person' === $node['@type'] && $id === $node['@id'] ) {
				return $node;
			}
		}

		return null;
	}

	public function test_singular_emits_author_person_with_curated_fields(): void {
		$author_id = self::factory()->user->create(
			array(
				'display_name' => 'Curated Author',
				'description'  => 'The long biography.',
				'user_url'     => 'https://example.com/me',
			)
		);

		update_user_meta( $author_id, 'pwseo_person_given_name', 'Curated' );
		update_user_meta( $author_id, 'pwseo_person_family_name', 'Author' );
		update_user_meta( $author_id, 'pwseo_person_job_title', 'Writer' );
		update_user_meta( $author_id, 'pwseo_person_short_bio', 'Writes things.' );
		update_user_meta( $author_id, 'pwseo_person_knows_about', 'SEO, Schema, WordPress' );
		update_user_meta( $author_id, 'pwseo_person_nationality', 'Switzerland' );
		update_user_meta( $author_id, 'pwseo_person_same_as', "https://twitter.com/curated\nhttps://github.com/curated" );

		$post_id = self::factory()->post->create(
			array(
				'post_status' => 'publish',
				'post_author' => $author_id,
			)
		);

		$author_url = get_author_posts_url( $author_id );
		$nodes      = $this->graph_nodes_for( get_permalink( $post_id ) );

		$node = $this->person_by_id( $nodes, Schema_Ids::person_author( $author_url ) );
		$this->assertNotNull( $node );

		$this->assertSame( 'Curated Author', $node['name'] );
		$this->assertSame( $author_url, $node['url'] );
		$this->assertSame( 'The long biography.', $node['description'] );
		$this->assertSame( 'Curated', $node['givenName'] );
		$this->assertSame( 'Author', $node['familyName'] );
		$this->assertSame( 'Writer', $node['jobTitle'] );
		$this->assertSame( 'Writes things.', $node['disambiguatingDescription'] );
		$this->assertSame( array( 'SEO', 'Schema', 'WordPress' ), $node['knowsAbout'] );
		$this->assertSame( array( '@type' => 'Country', 'name' => 'Switzerland' ), $node['nationality'] );

		// sameAs combines user_url and curated profiles.
		$this->assertContains( 'https://example.com/me', $node['sameAs'] );
		$this->assertContains( 'https://twitter.com/curated', $node['sameAs'] );
		$this->assertContains( 'https://github.com/curated', $node['sameAs'] );
	}

	public function test_author_archive_emits_queried_person(): void {
		$author_id = self::factory()->user->create(
			array(
				'role'         => 'author',
				'display_name' => 'Archive Author',
			)
		);
		self::factory()->post->create(
			array(
				'post_status' => 'publish',
				'post_author' => $author_id,
			)
		);

		$author_url = get_author_posts_url( $author_id );
		$nodes      = $this->graph_nodes_for( $author_url );

		$node = $this->person_by_id( $nodes, Schema_Ids::person_author( $author_url ) );
		$this->assertNotNull( $node );
		$this->assertSame( 'Archive Author', $node['name'] );
	}

	public function test_site_person_node_emitted_when_site_represents_person(): void {
		$user_id = self::factory()->user->create(
			array(
				'role'         => 'administrator',
				'display_name' => 'Site Owner',
			)
		);

		update_option( 'pwseo_schema_site_represents', 'person' );
		update_option( 'pwseo_schema_site_person_user', $user_id );

		$post_id = self::factory()->post->create( array( 'post_status' => 'publish' ) );

		$home  = home_url( '/' );
		$nodes = $this->graph_nodes_for( get_permalink( $post_id ) );

		$site_person = $this->person_by_id( $nodes, Schema_Ids::site_person( $home ) );
		$this->assertNotNull( $site_person );
		$this->assertSame( 'Site Owner', $site_person['name'] );

		// Site person does not link worksFor to itself.
		$this->assertArrayNotHasKey( 'worksFor', $site_person );

		update_option( 'pwseo_schema_site_represents', 'organization' );
		update_option( 'pwseo_schema_site_person_user', 0 );
	}

	public function test_no_site_person_when_site_represents_organization(): void {
		update_option( 'pwseo_schema_site_represents', 'organization' );

		$post_id = self::factory()->post->create( array( 'post_status' => 'publish' ) );

		$home  = home_url( '/' );
		$nodes = $this->graph_nodes_for( get_permalink( $post_id ) );

		$this->assertNull( $this->person_by_id( $nodes, Schema_Ids::site_person( $home ) ) );
	}
}
