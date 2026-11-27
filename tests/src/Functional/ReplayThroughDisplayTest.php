<?php

declare(strict_types=1);

namespace Drupal\Tests\search_api_relevance\Functional;

use Drupal\search_api\Event\QueryPreExecuteEvent;
use Drupal\search_api\Event\SearchApiEvents;
use Drupal\search_api_relevance\Overlay;
use Drupal\search_api_relevance\Replay\ReplayRunner;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests that a replay runs through the Views display a search came from.
 *
 * A bare query on the index ignores the display's filters, so "before and
 * after" counts could differ from what visitors of that page get (the
 * review's finding M6). The display brings its own conditions along.
 */
#[Group('search_api_relevance')]
#[CoversClass(ReplayRunner::class)]
#[RunTestsInSeparateProcesses]
final class ReplayThroughDisplayTest extends RelevanceBrowserTestBase {

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->createArticles(['Acme television stand', 'Northwind telly remote', 'Acme walnut desk']);
  }

  /**
   * Returns an overlay making tv, television and telly equivalent.
   */
  protected function overlay(): Overlay {
    return new Overlay([
      'candidate' => [
        'id' => 'candidate',
        'type' => 'equivalent',
        'terms' => ['tv', 'television', 'telly'],
        'expansions' => [],
        'status' => TRUE,
      ],
    ]);
  }

  /**
   * Replays and returns the searches that reached the backend.
   *
   * @param string $search_id
   *   The search ID of the logged search.
   *
   * @return array{report: array<string, mixed>, seen: list<array{id: string, views: bool}>}
   *   The report and what ran.
   */
  protected function replayLoggedAs(string $search_id): array {
    $this->insertLogRows([['search_keys' => 'tv'], ['search_keys' => 'tv']]);
    \Drupal::database()->update('search_api_relevance_log')->fields(['search_id' => $search_id])->execute();
    $seen = [];
    \Drupal::service('event_dispatcher')->addListener(SearchApiEvents::QUERY_PRE_EXECUTE, static function (QueryPreExecuteEvent $event) use (&$seen): void {
      $query = $event->getQuery();
      $seen[] = ['id' => (string) $query->getSearchId(FALSE), 'views' => $query->hasTag('views')];
    });
    $report = \Drupal::service(ReplayRunner::class)->run($this->index, $this->overlay());
    return ['report' => $report, 'seen' => $seen];
  }

  /**
   * The logged display runs the replay, and the counts are the page's.
   */
  public function testReplayRunsThroughTheLoggedDisplay(): void {
    $result = $this->replayLoggedAs('views_page:relevance_search__page_1');
    $this->assertSame(0, $result['report']['errors']);
    $row = $result['report']['rows'][0];
    $this->assertSame('tv', $row['keys']);
    $this->assertSame([0, 2], [$row['before']['count'], $row['after']['count']]);
    $views = array_filter($result['seen'], static fn (array $search): bool => $search['id'] === 'views_page:relevance_search__page_1' && $search['views']);
    // Before and after, through the display.
    $this->assertCount(2, $views);
  }

  /**
   * A display that is gone, or no display at all, falls back to the index.
   */
  public function testFallsBackToTheIndex(): void {
    foreach (['views_page:no_such_view__page_1', 'something_else', ''] as $search_id) {
      $result = $this->replayLoggedAs($search_id);
      $row = $result['report']['rows'][0];
      $this->assertSame([0, 2], [$row['before']['count'], $row['after']['count']], $search_id);
      $ids = array_unique(array_column($result['seen'], 'id'));
      $this->assertContains(ReplayRunner::SEARCH_ID, $ids, $search_id);
      $this->assertNotContains('views_page:relevance_search__page_1', $ids, $search_id);
      \Drupal::database()->truncate('search_api_relevance_log')->execute();
    }
  }

}
