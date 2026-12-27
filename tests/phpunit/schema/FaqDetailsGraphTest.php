<?php
/**
 * FAQPage @graph integration tests (FAQ-flagged core/details blocks).
 *
 * Exercises the unified JSON-LD graph end-to-end through the fully-booted
 * plugin and asserts the first-principles behaviour of the FAQPage node that
 * the schema-post feature builds from Details_FAQ_Service-collected items.
 *
 * First principles encoded here:
 *  - A singular post/page with >= 1 valid FAQ details block emits exactly ONE
 *    FAQPage node: @id = node($page,'faqpage'), mainEntityOfPage -> webpage,
 *    inLanguage set, and mainEntity = list of Question/acceptedAnswer entries.
 *  - Each FAQ item needs both a non-empty question and answer; empties skip.
 *  - Duplicate questions are de-duplicated case-insensitively (first wins).
 *  - A core/details block WITHOUT pwseoIsFaqQuestion contributes nothing.
 *  - No valid FAQ items => NO FAQPage node at all.
 *  - The FAQPage coexists with the default BlogPosting Article and with rich
 *    post types without breaking referential integrity or script-safety.
 *
 * @package PressWOW\SEO\Tests
 */

declare( strict_types=1 );

use PressWOW\SEO\Schema\Schema_Ids;

/**
 * End-to-end FAQPage graph scenarios sourced from FAQ details blocks.
 */
final class FaqDetailsGraphTest extends Schema_Graph_TestCase {

	/* --------------------------------------------------------------------- */
	/* Local helpers                                                          */
	/* --------------------------------------------------------------------- */

	/**
	 * Fetch the single FAQPage node from a graph (or null).
	 *
	 * @param array<int, array<string, mixed>> $graph Graph nodes.
	 * @return array<string, mixed>|null
	 */
	private function faq_node( array $graph ): ?array {
		return $this->node_of_type( $graph, 'FAQPage' );
	}

	/**
	 * Extract the question names from a FAQPage node's mainEntity list.
	 *
	 * @param array<string, mixed> $faq FAQPage node.
	 * @return array<int, string>
	 */
	private function question_names( array $faq ): array {
		$names = array();
		foreach ( (array) ( $faq['mainEntity'] ?? array() ) as $question ) {
			if ( is_array( $question ) && isset( $question['name'] ) ) {
				$names[] = (string) $question['name'];
			}
		}

		return $names;
	}

	/* --------------------------------------------------------------------- */
	/* Scenarios                                                              */
	/* --------------------------------------------------------------------- */

	/**
	 * 1. A single FAQ question yields a FAQPage node with exactly one Question,
	 *    a stable @id, a mainEntityOfPage ref to the WebPage, and matching
	 *    question name + answer text.
	 */
	public function test_single_faq_question_emits_one_question_node(): void {
		$post_id = $this->make_post_with_faq(
			array(
				array(
					'question' => 'Is the cake ready?',
					'answer'   => 'Yes, the cake is fully baked.',
				),
			),
			array( 'post_title' => 'Single FAQ Post' )
		);

		$page  = get_permalink( $post_id );
		$graph = $this->graph_for( $page );
		$this->assertGraphInvariants();

		$faq = $this->faq_node( $graph );
		$this->assertNotNull( $faq, 'A FAQPage node is expected when one valid FAQ block exists.' );

		// Exactly one FAQPage node.
		$this->assertCount( 1, $this->nodes_of_type( $graph, 'FAQPage' ) );

		// Correct @id and WebPage wiring.
		$this->assertSame( Schema_Ids::node( $page, 'faqpage' ), $faq['@id'] );
		$this->assertSame( Schema_Ids::webpage( $page ), $faq['mainEntityOfPage']['@id'] );
		$this->assertArrayHasKey( 'inLanguage', $faq );

		// The single Question and its answer.
		$this->assertCount( 1, $faq['mainEntity'] );
		$question = $faq['mainEntity'][0];
		$this->assertSame( 'Question', $question['@type'] );
		$this->assertSame( 'Is the cake ready?', $question['name'] );
		$this->assertSame( 'Answer', $question['acceptedAnswer']['@type'] );
		$this->assertStringContainsString(
			'Yes, the cake is fully baked.',
			$question['acceptedAnswer']['text'],
			'acceptedAnswer.text must carry the rendered answer body.'
		);
	}

	/**
	 * 2. Three FAQ questions produce three Question entries in document order.
	 */
	public function test_multiple_faq_questions_preserve_order(): void {
		$post_id = $this->make_post_with_faq(
			array(
				array(
					'question' => 'First question?',
					'answer'   => 'First answer.',
				),
				array(
					'question' => 'Second question?',
					'answer'   => 'Second answer.',
				),
				array(
					'question' => 'Third question?',
					'answer'   => 'Third answer.',
				),
			),
			array( 'post_title' => 'Three FAQ Post' )
		);

		$graph = $this->graph_for( get_permalink( $post_id ) );
		$this->assertGraphInvariants();

		$faq = $this->faq_node( $graph );
		$this->assertNotNull( $faq );
		$this->assertCount( 3, $faq['mainEntity'] );

		$this->assertSame(
			array( 'First question?', 'Second question?', 'Third question?' ),
			$this->question_names( $faq ),
			'Question entries must keep their authored order.'
		);
	}

	/**
	 * 3. Duplicate questions (case-insensitive) collapse to one Question;
	 *    the first occurrence wins.
	 */
	public function test_duplicate_questions_are_deduplicated_case_insensitively(): void {
		$post_id = $this->make_post_with_faq(
			array(
				array(
					'question' => 'How?',
					'answer'   => 'The first way.',
				),
				array(
					'question' => 'how?',
					'answer'   => 'The second way.',
				),
			),
			array( 'post_title' => 'Duplicate FAQ Post' )
		);

		$graph = $this->graph_for( get_permalink( $post_id ) );
		$this->assertGraphInvariants();

		$faq = $this->faq_node( $graph );
		$this->assertNotNull( $faq );

		// 'How?' and 'how?' are the same question; only the first survives.
		$this->assertCount( 1, $faq['mainEntity'], 'Case-insensitive duplicate questions must collapse to one.' );
		$question = $faq['mainEntity'][0];
		$this->assertSame( 'How?', $question['name'], 'First occurrence wins on dedup.' );
		$this->assertStringContainsString( 'The first way.', $question['acceptedAnswer']['text'] );
	}

	/**
	 * 4. A core/details block WITHOUT pwseoIsFaqQuestion is not collected; when
	 *    it is the only details block there is NO FAQPage node at all.
	 */
	public function test_plain_details_block_without_faq_flag_is_ignored(): void {
		$plain_details = '<!-- wp:details -->'
			. '<details class="wp-block-details"><summary>Just a disclosure</summary>'
			. '<!-- wp:paragraph --><p>Plain expandable content.</p><!-- /wp:paragraph -->'
			. '</details>'
			. '<!-- /wp:details -->';

		$post_id = $this->make_post(
			array(
				'post_title'   => 'Plain Details Post',
				'post_content' => $plain_details,
			)
		);

		$graph = $this->graph_for( get_permalink( $post_id ) );
		$this->assertGraphInvariants();

		$this->assertNull(
			$this->faq_node( $graph ),
			'A details block without pwseoIsFaqQuestion must not produce a FAQPage node.'
		);
	}

	/**
	 * 5. A FAQ block with an empty answer is skipped; when it is the only FAQ
	 *    block, no FAQPage node is emitted.
	 */
	public function test_faq_block_with_empty_answer_is_skipped(): void {
		// A FAQ-flagged details block with a summary but no body content after the
		// </summary> — a genuinely empty answer (not an empty paragraph).
		$block = '<!-- wp:details {"summary":"A question with no answer?","pwseoIsFaqQuestion":true} -->'
			. '<details class="wp-block-details"><summary>A question with no answer?</summary></details>'
			. '<!-- /wp:details -->';

		$post_id = $this->make_post(
			array(
				'post_title'   => 'Empty Answer FAQ Post',
				'post_content' => $block,
			)
		);

		$graph = $this->graph_for( get_permalink( $post_id ) );
		$this->assertGraphInvariants();

		$this->assertNull(
			$this->faq_node( $graph ),
			'A FAQ item with an empty answer is invalid; no FAQPage node should exist.'
		);
	}

	/**
	 * 6. FAQ blocks coexist with the default BlogPosting Article: both nodes
	 *    are present and both link the WebPage.
	 */
	public function test_faq_coexists_with_default_blogposting_article(): void {
		$post_id = $this->make_post_with_faq(
			array(
				array(
					'question' => 'Does the article still render?',
					'answer'   => 'Yes, alongside the FAQ.',
				),
			),
			array(
				'post_title'   => 'FAQ Plus Article',
				'post_content' => 'A real body of article prose with plenty of words.',
			)
		);

		$page  = get_permalink( $post_id );
		$graph = $this->graph_for( $page );
		$this->assertGraphInvariants();

		$article = $this->node_of_type( $graph, 'BlogPosting' );
		$faq     = $this->faq_node( $graph );

		$this->assertNotNull( $article, 'Default BlogPosting Article must still be present.' );
		$this->assertNotNull( $faq, 'FAQPage must be present alongside the Article.' );

		$webpage_id = Schema_Ids::webpage( $page );
		$this->assertSame( $webpage_id, $article['mainEntityOfPage']['@id'] );
		$this->assertSame( $webpage_id, $faq['mainEntityOfPage']['@id'] );
	}

	/**
	 * 7. FAQ coexists with rich types: Product + FAQPage + BlogPosting all
	 *    present, no duplicate @id, and all in-page refs resolve.
	 */
	public function test_faq_coexists_with_rich_product_type(): void {
		$post_id = $this->make_post_with_faq(
			array(
				array(
					'question' => 'Is it in stock?',
					'answer'   => 'Yes, ready to ship.',
				),
			),
			array( 'post_title' => 'FAQ Plus Product' )
		);

		$this->set_schema_types(
			$post_id,
			array( 'Product' ),
			array(
				'Product' => array(
					'price'    => '9.99',
					'currency' => 'USD',
				),
			)
		);

		$page  = get_permalink( $post_id );
		$graph = $this->graph_for( $page );

		// assertGraphInvariants covers duplicate-@id and dangling-ref checks.
		$this->assertGraphInvariants();

		$this->assertNotNull( $this->node_of_type( $graph, 'Product' ), 'Product node expected.' );
		$this->assertNotNull( $this->node_of_type( $graph, 'BlogPosting' ), 'BlogPosting node expected.' );
		$this->assertNotNull( $this->faq_node( $graph ), 'FAQPage node expected.' );

		// Each owned node links the WebPage.
		$webpage_id = Schema_Ids::webpage( $page );
		foreach ( array( 'Product', 'FAQPage', 'BlogPosting' ) as $type ) {
			$node = $this->node_of_type( $graph, $type );
			$this->assertSame( $webpage_id, $node['mainEntityOfPage']['@id'], "{$type} must link the WebPage." );
		}
	}

	/**
	 * 8. HTML/special characters in question and answer keep the single JSON-LD
	 *    block valid and </script>-safe; the question text round-trips and the
	 *    JSON parses (assertGraphInvariants enforces script-safety).
	 */
	public function test_faq_with_special_characters_stays_script_safe(): void {
		// Ampersands stress JSON encoding without the block-attribute serialization
		// quirk that embedded double-quotes introduce in the test harness markup.
		$question = 'Tom & Jerry & Co?';
		$answer   = 'Use A & B, then ship & smile.';

		$post_id = $this->make_post_with_faq(
			array(
				array(
					'question' => $question,
					'answer'   => $answer,
				),
			),
			array( 'post_title' => 'Special Chars FAQ' )
		);

		$graph = $this->graph_for( get_permalink( $post_id ) );

		// Confirms exactly one JSON-LD block (graph_for) + HEX_TAG escaping + valid JSON.
		$this->assertGraphInvariants();
		$this->assertCount(
			1,
			$this->ld_json_blocks( $this->last_head ),
			'Special characters must not split the page into multiple JSON-LD blocks.'
		);

		$faq = $this->faq_node( $graph );
		$this->assertNotNull( $faq );
		$this->assertCount( 1, $faq['mainEntity'] );

		// The question round-trips (save filters may entity-encode the ampersand).
		$name = html_entity_decode( (string) $faq['mainEntity'][0]['name'], ENT_QUOTES | ENT_HTML5 );
		$this->assertStringContainsString( 'Tom & Jerry', $name );
		$this->assertStringContainsString( 'ship', (string) $faq['mainEntity'][0]['acceptedAnswer']['text'] );
	}

	/**
	 * 9. FAQ collection is per singular post, not post-type specific: a PAGE
	 *    (post_type page) with FAQ details blocks also yields a FAQPage node.
	 */
	public function test_faq_on_a_page_post_type_also_emits_faqpage(): void {
		$post_id = $this->make_post_with_faq(
			array(
				array(
					'question' => 'Does this work on a Page?',
					'answer'   => 'Yes, FAQ collection is per singular post.',
				),
			),
			array(
				'post_type'  => 'page',
				'post_title' => 'FAQ Page Type',
			)
		);

		$page  = get_permalink( $post_id );
		$graph = $this->graph_for( $page );
		$this->assertGraphInvariants();

		$faq = $this->faq_node( $graph );
		$this->assertNotNull( $faq, 'A page-type post with FAQ blocks must also emit a FAQPage node.' );
		$this->assertSame( Schema_Ids::node( $page, 'faqpage' ), $faq['@id'] );
		$this->assertCount( 1, $faq['mainEntity'] );
	}

	/**
	 * 10. Many FAQ items (8) produce eight Question entries in one JSON-LD
	 *     block while preserving all invariants.
	 */
	public function test_many_faq_items_all_collected(): void {
		$faqs = array();
		for ( $i = 1; $i <= 8; $i++ ) {
			$faqs[] = array(
				'question' => sprintf( 'Question number %d?', $i ),
				'answer'   => sprintf( 'Answer number %d.', $i ),
			);
		}

		$post_id = $this->make_post_with_faq( $faqs, array( 'post_title' => 'Eight FAQ Post' ) );

		$graph = $this->graph_for( get_permalink( $post_id ) );
		$this->assertGraphInvariants();
		$this->assertCount(
			1,
			$this->ld_json_blocks( $this->last_head ),
			'All FAQ items belong to a single JSON-LD block.'
		);

		$faq = $this->faq_node( $graph );
		$this->assertNotNull( $faq );
		$this->assertCount( 8, $faq['mainEntity'], 'All eight FAQ questions must be collected.' );

		$expected = array();
		for ( $i = 1; $i <= 8; $i++ ) {
			$expected[] = sprintf( 'Question number %d?', $i );
		}
		$this->assertSame( $expected, $this->question_names( $faq ) );
	}
}
