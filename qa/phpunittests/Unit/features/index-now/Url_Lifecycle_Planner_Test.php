<?php
/**
 * URL lifecycle planning tests.
 *
 * @package PressWOW\SEO\Tests
 */

declare( strict_types=1 );

namespace PressWOW\SEO\Tests\Unit\Features\IndexNow;

use PHPUnit\Framework\TestCase;
use PressWOW\SEO\Features\IndexNow\Url_Lifecycle_Planner;

final class Url_Lifecycle_Planner_Test extends TestCase {

	private Url_Lifecycle_Planner $planner;

	protected function setUp(): void {
		parent::setUp();

		$this->planner = new Url_Lifecycle_Planner();
	}

	public function test_exposes_lifecycle_event_names(): void {
		$this->assertSame( 'published', Url_Lifecycle_Planner::EVENT_PUBLISHED );
		$this->assertSame( 'updated', Url_Lifecycle_Planner::EVENT_UPDATED );
		$this->assertSame( 'permalink_added', Url_Lifecycle_Planner::EVENT_PERMALINK_ADDED );
		$this->assertSame( 'removed', Url_Lifecycle_Planner::EVENT_REMOVED );
	}

	/**
	 * @dataProvider transition_provider
	 *
	 * @param array<int, array{url: string, event: string}> $expected
	 */
	public function test_plans_status_transitions(
		string $new_status,
		string $old_status,
		string $before_url,
		string $after_url,
		array $expected
	): void {
		$this->assertSame( $expected, $this->planner->plan_transition( $new_status, $old_status, $before_url, $after_url ) );
	}

	/**
	 * @return array<string, array{0: string, 1: string, 2: string, 3: string, 4: array<int, array{url: string, event: string}>}>
	 */
	public function transition_provider(): array {
		return array(
			'published'         => array(
				'publish',
				'draft',
				'https://example.com/new',
				'https://example.com/new',
				array(
					array(
						'url'   => 'https://example.com/new',
						'event' => Url_Lifecycle_Planner::EVENT_PUBLISHED,
					),
				),
			),
			'removed'           => array(
				'draft',
				'publish',
				'https://example.com/old',
				'https://example.com/old',
				array(
					array(
						'url'   => 'https://example.com/old',
						'event' => Url_Lifecycle_Planner::EVENT_REMOVED,
					),
				),
			),
			'same status'       => array( 'publish', 'publish', 'https://example.com/old', 'https://example.com/new', array() ),
			'other transition'  => array( 'private', 'draft', 'https://example.com/old', 'https://example.com/new', array() ),
			'empty publish URL' => array( 'publish', 'draft', '', '', array() ),
			'empty removal URL' => array( 'draft', 'publish', '', '', array() ),
		);
	}

	/**
	 * @dataProvider update_provider
	 *
	 * @param array<int, array{url: string, event: string}> $expected
	 */
	public function test_plans_published_updates(
		string $before_status,
		string $after_status,
		string $before_url,
		string $after_url,
		array $expected
	): void {
		$this->assertSame( $expected, $this->planner->plan_update( $before_status, $after_status, $before_url, $after_url ) );
	}

	/**
	 * @return array<string, array{0: string, 1: string, 2: string, 3: string, 4: array<int, array{url: string, event: string}>}>
	 */
	public function update_provider(): array {
		return array(
			'unchanged URL'        => array(
				'publish',
				'publish',
				'https://example.com/page',
				'https://example.com/page',
				array(
					array(
						'url'   => 'https://example.com/page',
						'event' => Url_Lifecycle_Planner::EVENT_UPDATED,
					),
				),
			),
			'permalink changed'    => array(
				'publish',
				'publish',
				'https://example.com/old',
				'https://example.com/new',
				array(
					array(
						'url'   => 'https://example.com/old',
						'event' => Url_Lifecycle_Planner::EVENT_REMOVED,
					),
					array(
						'url'   => 'https://example.com/new',
						'event' => Url_Lifecycle_Planner::EVENT_PERMALINK_ADDED,
					),
				),
			),
			'old URL empty'        => array(
				'publish',
				'publish',
				'',
				'https://example.com/new',
				array(
					array(
						'url'   => 'https://example.com/new',
						'event' => Url_Lifecycle_Planner::EVENT_PERMALINK_ADDED,
					),
				),
			),
			'new URL empty'        => array(
				'publish',
				'publish',
				'https://example.com/old',
				'',
				array(
					array(
						'url'   => 'https://example.com/old',
						'event' => Url_Lifecycle_Planner::EVENT_REMOVED,
					),
				),
			),
			'both URLs empty'      => array( 'publish', 'publish', '', '', array() ),
			'before not published' => array( 'draft', 'publish', 'https://example.com/old', 'https://example.com/new', array() ),
			'after not published'  => array( 'publish', 'draft', 'https://example.com/old', 'https://example.com/new', array() ),
		);
	}

	/**
	 * @dataProvider deletion_provider
	 *
	 * @param array<int, array{url: string, event: string}> $expected
	 */
	public function test_plans_deletions( string $status, string $url, array $expected ): void {
		$this->assertSame( $expected, $this->planner->plan_deletion( $status, $url ) );
	}

	/**
	 * @return array<string, array{0: string, 1: string, 2: array<int, array{url: string, event: string}>}>
	 */
	public function deletion_provider(): array {
		return array(
			'published' => array(
				'publish',
				'https://example.com/page',
				array(
					array(
						'url'   => 'https://example.com/page',
						'event' => Url_Lifecycle_Planner::EVENT_REMOVED,
					),
				),
			),
			'draft'     => array( 'draft', 'https://example.com/page', array() ),
			'empty URL' => array( 'publish', '', array() ),
		);
	}

	public function test_deduplicates_identical_event_and_url_records_without_reordering(): void {
		$method = new \ReflectionMethod( Url_Lifecycle_Planner::class, 'normalize' );

		$records = $method->invoke(
			$this->planner,
			array(
				array(
					'url'   => 'https://example.com/a',
					'event' => Url_Lifecycle_Planner::EVENT_REMOVED,
				),
				array(
					'url'   => 'https://example.com/b',
					'event' => Url_Lifecycle_Planner::EVENT_REMOVED,
				),
				array(
					'url'   => 'https://example.com/a',
					'event' => Url_Lifecycle_Planner::EVENT_REMOVED,
				),
				array(
					'url'   => 'https://example.com/a',
					'event' => Url_Lifecycle_Planner::EVENT_PUBLISHED,
				),
			)
		);

		$this->assertSame(
			array(
				array(
					'url'   => 'https://example.com/a',
					'event' => Url_Lifecycle_Planner::EVENT_REMOVED,
				),
				array(
					'url'   => 'https://example.com/b',
					'event' => Url_Lifecycle_Planner::EVENT_REMOVED,
				),
				array(
					'url'   => 'https://example.com/a',
					'event' => Url_Lifecycle_Planner::EVENT_PUBLISHED,
				),
			),
			$records
		);
	}
}
