<?php

declare(strict_types=1);

namespace Drupal\Tests\search_api_relevance\Kernel;

use Drupal\Core\Session\AccountInterface;
use Drupal\search_api\Event\QueryPreExecuteEvent;
use Drupal\search_api\Event\SearchApiEvents;
use Drupal\search_api_relevance\Entity\ProposalInterface;
use Drupal\search_api_relevance\Logging\LogStorage;
use Drupal\search_api_relevance\Proposal\ProposalManager;
use Drupal\search_api_relevance\Overlay;
use Drupal\search_api_relevance\QueryOptions;
use Drupal\search_api_relevance\Replay\ReplayReport;
use Drupal\search_api_relevance\Replay\ReplayRunner;
use Drupal\search_api_relevance_test\SteppingTime;
use Drupal\user\Entity\Role;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests replaying logged queries with and without a candidate change.
 */
#[Group('search_api_relevance')]
#[CoversClass(ReplayRunner::class)]
#[CoversClass(ReplayReport::class)]
#[RunTestsInSeparateProcesses]
final class ReplayTest extends RelevanceKernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->addItems([
      1 => 'Acme television stand',
      2 => 'Northwind telly remote',
      3 => 'Acme laptop bag',
      4 => 'Acme walnut desk',
      5 => 'Northwind desk lamp',
    ]);
    $rows = [];
    foreach (['tv' => 12, 'desk' => 7, 'laptop' => 3, 'sofa' => 2] as $keys => $times) {
      for ($i = 0; $i < $times; $i++) {
        $rows[] = ['search_keys' => $keys, 'result_count' => 0];
      }
    }
    // Old searches fall outside the replay period.
    $rows[] = [
      'search_keys' => 'ancient',
      'created' => $this->container->get('datetime.time')->getRequestTime() - 400 * 86400,
    ];
    $this->insertLogRows($rows);
  }

  /**
   * Returns a synonym overlay making tv, television and telly equivalent.
   */
  protected function tvOverlay(): Overlay {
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
   * The replay finds what the candidate changes, with real counts.
   */
  public function testSynonymReplay(): void {
    $log_rows = $this->container->get(LogStorage::class)->count();
    $report = $this->container->get(ReplayRunner::class)->run($this->index, $this->tvOverlay(), ['television']);

    $this->assertSame(5, $report['requested']);
    $this->assertSame(5, $report['completed']);
    $this->assertFalse($report['truncated']);
    $this->assertSame(0, $report['errors']);
    $this->assertSame([
      'changed' => 2,
      'gained' => 1,
      'lost' => 0,
      'count_up' => 2,
      'count_down' => 0,
      'reordered' => 0,
    ], $report['summary']);

    $rows = array_column($report['rows'], NULL, 'keys');
    $this->assertSame(['gained', 0, 2, 12], [
      $rows['tv']['change'],
      $rows['tv']['before']['count'],
      $rows['tv']['after']['count'],
      $rows['tv']['searches'],
    ]);
    $this->assertEqualsCanonicalizing([$this->itemId(1), $this->itemId(2)], $rows['tv']['entered']);
    // The priority query is replayed although nobody searched for it.
    $this->assertSame(['changed', 1, 2, 0], [
      $rows['television']['change'],
      $rows['television']['before']['count'],
      $rows['television']['after']['count'],
      $rows['television']['searches'],
    ]);
    $this->assertSame('unchanged', $rows['desk']['change']);
    $this->assertSame(2, $rows['desk']['after']['count']);
    $this->assertSame('unchanged', $rows['sofa']['change']);
    $this->assertArrayNotHasKey('ancient', $rows);

    // Read-only: the replay's own searches are not logged.
    $this->flushLog();
    $this->assertSame($log_rows, $this->container->get(LogStorage::class)->count());
  }

  /**
   * Replays search as an anonymous visitor and are tagged as replays.
   */
  public function testReplayQueriesAreAnonymousAndTagged(): void {
    $seen = [];
    $this->container->get('event_dispatcher')->addListener(SearchApiEvents::QUERY_PRE_EXECUTE, static function (QueryPreExecuteEvent $event) use (&$seen): void {
      $query = $event->getQuery();
      $account = $query->getOption('search_api_access_account');
      $seen[] = [
        $query->hasTag(QueryOptions::REPLAY_TAG),
        (bool) $query->getOption(QueryOptions::SKIP_LOG),
        $account instanceof AccountInterface && $account->isAnonymous(),
        $query->getSearchId(),
      ];
    });
    $this->container->get(ReplayRunner::class)->run($this->index, $this->tvOverlay(), [], ['query_limit' => 1]);
    $this->assertSame([
      [TRUE, TRUE, TRUE, ReplayRunner::SEARCH_ID],
      [TRUE, TRUE, TRUE, ReplayRunner::SEARCH_ID],
      // The count of items the audience can see at all.
      [TRUE, TRUE, TRUE, ReplayRunner::SEARCH_ID],
    ], $seen);
  }

  /**
   * The query cap is honored, most searched first.
   */
  public function testQueryLimit(): void {
    $report = $this->container->get(ReplayRunner::class)->run($this->index, $this->tvOverlay(), [], [
      'query_limit' => 2,
    ]);
    $this->assertSame(2, $report['requested']);
    $this->assertEqualsCanonicalizing(['tv', 'desk'], array_column($report['rows'], 'keys'));
  }

  /**
   * The time budget stops the replay between queries.
   */
  public function testTimeBudget(): void {
    // Each clock read advances 2 seconds; a 5 second budget allows two
    // queries (each needs two reads: the budget check and the elapsed one
    // is taken once at the end).
    $this->container->set('datetime.time', new SteppingTime($this->container->get('datetime.time')->getRequestTime(), 2.0));
    $this->container->set(ReplayRunner::class, NULL);
    $report = $this->container->get(ReplayRunner::class)->run($this->index, $this->tvOverlay(), [], [
      'time_limit' => 5,
    ]);
    $this->assertTrue($report['truncated']);
    $this->assertSame(4, $report['requested']);
    $this->assertSame(2, $report['completed']);
  }

  /**
   * Limits outside the allowed range are clamped.
   */
  public function testLimitsAreClamped(): void {
    $report = $this->container->get(ReplayRunner::class)->run($this->index, $this->tvOverlay(), [], [
      'query_limit' => 100000,
      'time_limit' => 100000,
      'days' => 100000,
      'results_compared' => 0,
    ]);
    $this->assertSame([500, 120, 365, 1], [
      $report['query_limit'],
      $report['time_limit'],
      $report['days'],
      $report['results_compared'],
    ]);
    // Only the top result is compared.
    foreach ($report['rows'] as $row) {
      $this->assertLessThanOrEqual(1, count($row['after']['top']));
    }
  }

  /**
   * A rule candidate shows up as changed top results.
   */
  public function testRuleReplay(): void {
    $overlay = new Overlay([], [
      'candidate' => [
        'id' => 'candidate',
        'weight' => 0,
        'match' => 'exact',
        'triggers' => ['desk'],
        'pins' => [$this->itemId(3)],
        'boosts' => [],
        'status' => TRUE,
      ],
    ]);
    $report = $this->container->get(ReplayRunner::class)->run($this->index, $overlay);
    $rows = array_column($report['rows'], NULL, 'keys');
    $this->assertSame('changed', $rows['desk']['change']);
    $this->assertSame([2, 3], [$rows['desk']['before']['count'], $rows['desk']['after']['count']]);
    $this->assertSame($this->itemId(3), $rows['desk']['after']['top'][0]);
    $this->assertSame([$this->itemId(3)], $rows['desk']['entered']);
    $this->assertSame(1, $report['summary']['changed']);
  }

  /**
   * Makes one audience see nothing, as an intranet does for the public.
   *
   * @param string $audience
   *   The value 'anonymous' blinds anonymous visitors; any other blinds nobody.
   */
  protected function blindTo(string $audience): void {
    $this->container->get('event_dispatcher')->addListener(SearchApiEvents::QUERY_PRE_EXECUTE, static function (QueryPreExecuteEvent $event) use ($audience): void {
      $account = $event->getQuery()->getOption('search_api_access_account');
      if ($account instanceof AccountInterface && $account->isAnonymous() && $audience === 'anonymous') {
        $event->getQuery()->abort('The public may not see content.');
      }
    });
  }

  /**
   * A replay whose audience sees nothing is flagged and cannot be approved.
   *
   * Without the flag every query reads "no results before, none after" and
   * the change looks harmless (the review's finding M6).
   */
  public function testReplayAsBlindAudience(): void {
    $this->blindTo('anonymous');
    $report = $this->container->get(ReplayRunner::class)->run($this->index, $this->tvOverlay());
    $this->assertSame('anonymous', $report['role']);
    $this->assertSame(0, $report['visible_items']);
    $this->assertSame(0, $report['summary']['changed']);

    $manager = $this->container->get(ProposalManager::class);
    $proposal = $manager->create(self::INDEX_ID, ProposalInterface::TYPE_SYNONYM, 'tv', [
      'type' => 'equivalent',
      'terms' => ['tv', 'television'],
    ], ProposalInterface::SOURCE_MANUAL);
    $manager->replay($proposal);
    try {
      $manager->approve($proposal);
      $this->fail('A replay that saw nothing must not be approvable.');
    }
    catch (\LogicException $e) {
      $this->assertStringContainsString('could see no items', $e->getMessage());
    }
  }

  /**
   * Replays can run as a signed-in role.
   */
  public function testReplayAsRole(): void {
    $this->blindTo('anonymous');
    Role::create(['id' => 'member', 'label' => 'Member'])->save();
    $this->config('search_api_relevance.settings')->set('replay.role', 'member')->save();
    $runner = $this->container->get(ReplayRunner::class);
    $this->assertSame('member', $runner->role());
    $this->assertFalse($runner->account()->isAnonymous());
    $this->assertTrue($runner->account()->hasRole('member'));

    $report = $runner->run($this->index, $this->tvOverlay(), ['television']);
    $this->assertSame('member', $report['role']);
    $this->assertSame(5, $report['visible_items']);
    $rows = array_column($report['rows'], NULL, 'keys');
    $this->assertSame([0, 2], [$rows['tv']['before']['count'], $rows['tv']['after']['count']]);

    // A role that no longer exists falls back to the public.
    Role::load('member')->delete();
    $this->assertSame('anonymous', $runner->role());
  }

}
