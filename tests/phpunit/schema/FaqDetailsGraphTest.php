<?php
/**
 * FAQPage @graph integration tests sourced from FAQ-flagged core/details blocks.
 *
 * @package PressWOW\SEO\Tests
 */

declare( strict_types=1 );

use PressWOW\SEO\Schema\Schema_Ids;

final class FaqDetailsGraphTest extends Schema_Graph_TestCase {

	/**
	 * @param array<string, mixed> $faq FAQPage node.
	 * @return array<int, string>
	 */
	private function question_names( array $faq ): array {
		return array_values(
			array_map(
				static fn( array $q ): string => (string) ( $q['name'] ?? '' ),
				array_filter( (array) ( $faq['mainEntity'] ?? array() ), 'is_array' )
			)
		);
	}

	public function test_faq_details_blocks_emit_single_faqpage_in_document_order(): void {
		$post_id = $this->make_post_with_faq(
			array(
				array( 'question' => 'First question?', 'answer' => 'First answer.' ),
				array( 'question' => 'Second question?', 'answer' => 'Second answer.' ),
				array( 'question' => 'Third question?', 'answer' => 'Third answer.' ),
			),
			array( 'post_title' => 'Three FAQ Post' )
		);

		$page  = (string) get_permalink( $post_id );
		$graph = $this->graph_for( $page );
		$this->assertGraphInvariants();

		$this->assertCount( 1, $this->nodes_of_type( $graph, 'FAQPage' ) );
		$faq = $this->node_of_type( $graph, 'FAQPage' );
		$this->assertNotNull( $faq );

		$this->assertSame( Schema_Ids::node( $page, 'faqpage' ), $faq['@id'] );
		$this->assertSame( Schema_Ids::webpage( $page ), $faq['mainEntityOfPage']['@id'] );
		$this->assertArrayHasKey( 'inLanguage', $faq );
		$this->assertSame( array( 'First question?', 'Second question?', 'Third question?' ), $this->question_names( $faq ) );

		$first = $faq['mainEntity'][0];
		$this->assertSame( 'Question', $first['@type'] );
		$this->assertSame( 'Answer', $first['acceptedAnswer']['@type'] );
		$this->assertStringContainsString( 'First answer.', $first['acceptedAnswer']['text'] );
	}

	public function test_duplicate_questions_are_deduplicated_case_insensitively(): void {
		$post_id = $this->make_post_with_faq(
			array(
				array( 'question' => 'How?', 'answer' => 'The first way.' ),
				array( 'question' => 'how?', 'answer' => 'The second way.' ),
			),
			array( 'post_title' => 'Duplicate FAQ Post' )
		);

		$graph = $this->graph_for( (string) get_permalink( $post_id ) );
		$this->assertGraphInvariants();

		$faq = $this->node_of_type( $graph, 'FAQPage' );
		$this->assertNotNull( $faq );
		$this->assertCount( 1, $faq['mainEntity'] );
		$this->assertSame( 'How?', $faq['mainEntity'][0]['name'], 'First occurrence wins on dedup.' );
		$this->assertStringContainsString( 'The first way.', $faq['mainEntity'][0]['acceptedAnswer']['text'] );
	}

	/**
	 * @return array<string, array{0: string}>
	 */
	public static function ignored_details_block_provider(): array {
		return array(
			'plain details without faq flag' => array(
				'<!-- wp:details --><details class="wp-block-details"><summary>Just a disclosure</summary>'
				. '<!-- wp:paragraph --><p>Plain expandable content.</p><!-- /wp:paragraph --></details><!-- /wp:details -->',
			),
			'faq block with empty answer'    => array(
				'<!-- wp:details {"summary":"A question with no answer?","pwseoIsFaqQuestion":true} -->'
				. '<details class="wp-block-details"><summary>A question with no answer?</summary></details><!-- /wp:details -->',
			),
		);
	}

	/**
	 * @dataProvider ignored_details_block_provider
	 */
	public function test_invalid_or_plain_details_block_emits_no_faqpage( string $block_markup ): void {
		$post_id = $this->make_post( array( 'post_title' => 'No FAQ', 'post_content' => $block_markup ) );
		$graph   = $this->graph_for( (string) get_permalink( $post_id ) );
		$this->assertGraphInvariants();

		$this->assertNull( $this->node_of_type( $graph, 'FAQPage' ) );
	}

	public function test_faq_on_page_post_type_emits_faqpage(): void {
		$post_id = $this->make_post_with_faq(
			array( array( 'question' => 'Does this work on a Page?', 'answer' => 'Yes.' ) ),
			array( 'post_type' => 'page', 'post_title' => 'FAQ Page Type' )
		);

		$page  = (string) get_permalink( $post_id );
		$graph = $this->graph_for( $page );
		$this->assertGraphInvariants();

		$faq = $this->node_of_type( $graph, 'FAQPage' );
		$this->assertNotNull( $faq );
		$this->assertSame( Schema_Ids::node( $page, 'faqpage' ), $faq['@id'] );
		$this->assertCount( 1, $faq['mainEntity'] );
	}
}
