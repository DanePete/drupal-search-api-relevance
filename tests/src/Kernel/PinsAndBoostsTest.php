<?php

declare(strict_types=1);

namespace Drupal\Tests\search_api_relevance\Kernel;

use Drupal\search_api\Event\QueryPreExecuteEvent;
use Drupal\search_api\Event\SearchApiEvents;
use Drupal\search_api\Query\QueryInterface;
use Drupal\search_api_relevance\Entity\RelevanceRule;
use Drupal\search_api_relevance\EventSubscriber\PinEligibilitySubscriber;
use Drupal\search_api_relevance\Overlay;
use Drupal\search_api_relevance\Plugin\search_api\processor\PinsAndBoosts;
use Drupal\search_api_relevance\QueryOptions;
use Drupal\search_api_relevance\Rules\RuleRepository;
use Drupal\search_api_relevance\Text\KeysNormalizer;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests pins and boosts on the database backend, page by page.
 */
#[Group('search_api_relevance')]
#[CoversClass(PinsAndBoosts::class)]
#[CoversClass(PinEligibilitySubscriber::class)]
#[CoversClass(RuleRepository::class)]
#[CoversClass(RelevanceRule::class)]
#[RunTestsInSeparateProcesses]
final class PinsAndBoostsTest extends RelevanceKernelTestBase {

  /**
   * The natural order of a "widget" search, as entity IDs.
   *
   * @var list<int>
   */
  protected array $natural;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $words = ['alpha', 'beta', 'gamma', 'delta', 'epsilon', 'zeta', 'eta', 'theta', 'iota', 'kappa', 'lambda', 'mu'];
    $names = [];
    foreach ($words as $i => $word) {
      // Repeating the word in some names spreads the scores.
      $names[$i + 1] = str_repeat('widget ', 1 + $i % 3) . $word;
    }
    $this->addItems($names);
    $this->addItems([13 => 'Acme walnut desk']);
    $this->addItems([14 => 'widget for pages only'], 'page');
    $this->natural = $this->search('widget', 0, NULL, $this->articlesOnly(...));
    $this->assertCount(12, $this->natural);
  }

  /**
   * Restricts a query to the article bundle.
   */
  protected function articlesOnly(QueryInterface $query): void {
    $query->addCondition('type', 'article');
  }

  /**
   * Creates and saves a rule.
   *
   * @param list<int> $pins
   *   Pinned entity IDs.
   * @param array<int, float> $boosts
   *   Boost factors keyed by entity ID.
   * @param array<string, mixed> $values
   *   Other values.
   */
  protected function createRule(array $pins = [], array $boosts = [], array $values = []): RelevanceRule {
    $boost_values = [];
    foreach ($boosts as $id => $factor) {
      $boost_values[] = ['item_id' => $this->itemId($id), 'factor' => $factor];
    }
    $rule = RelevanceRule::create($values + [
      'id' => 'rule_' . count(RelevanceRule::loadMultiple()),
      'label' => 'Test rule',
      'index' => self::INDEX_ID,
      'match' => 'exact',
      'triggers' => ['Widget'],
      'pins' => array_map($this->itemId(...), $pins),
      'boosts' => $boost_values,
    ]);
    $rule->save();
    return $rule;
  }

  /**
   * Runs the article search and returns every page joined, plus the count.
   *
   * @return array{ids: list<int>, count: int, pages: list<list<int>>}
   *   The concatenated IDs, the reported count and each page.
   */
  protected function pages(string $keys, int $page_size, int $pages): array {
    $all = [];
    $pages_seen = [];
    $count = 0;
    for ($page = 0; $page < $pages; $page++) {
      $query = $this->query($keys, $page * $page_size, $page_size);
      $this->articlesOnly($query);
      $results = $query->execute();
      $count = (int) $results->getResultCount();
      $ids = $this->entityIds(array_keys($results->getResultItems()));
      $this->assertLessThanOrEqual($page_size, count($ids));
      $pages_seen[] = $ids;
      $all = array_merge($all, $ids);
    }
    return ['ids' => $all, 'count' => $count, 'pages' => $pages_seen];
  }

  /**
   * Pins go first on page one and every page stays consistent.
   */
  public function testPinsAcrossPages(): void {
    $first = $this->natural[5];
    $second = $this->natural[9];
    $this->createRule([$first, $second]);
    $expected = array_merge([$first, $second], array_values(array_diff($this->natural, [$first, $second])));

    foreach ([1, 3, 4, 5, 12, 20] as $page_size) {
      $result = $this->pages('widget', $page_size, (int) ceil(12 / $page_size));
      $this->assertSame($expected, $result['ids'], "Page size $page_size");
      // Both pins were natural results, so the total is unchanged.
      $this->assertSame(12, $result['count'], "Page size $page_size");
    }
  }

  /**
   * A pin never overrides a word the visitor excluded.
   */
  public function testPinRespectsExclusions(): void {
    $this->addItems([15 => 'widget samsung special']);
    $kept = $this->natural[2];
    $this->createRule([15, $kept], [], ['match' => 'contains', 'triggers' => ['widget']]);

    // Control: without an exclusion the pin leads.
    $plain = $this->pages('widget', 20, 1);
    $this->assertSame([15, $kept], array_slice($plain['ids'], 0, 2));

    $result = $this->pages('widget -samsung', 20, 1);
    $this->assertNotContains(15, $result['ids'], 'The excluded word keeps the pinned item out.');
    $this->assertSame(array_merge([$kept], array_values(array_diff($this->natural, [$kept]))), $result['ids']);
    $this->assertSame(12, $result['count']);
  }

  /**
   * A pinned item that does not match the keys is added to the total.
   */
  public function testPinOutsideTheResults(): void {
    $this->createRule([13]);
    $result = $this->pages('widget', 5, 3);
    $this->assertSame(array_merge([13], $this->natural), $result['ids']);
    $this->assertSame(13, $result['count']);
  }

  /**
   * A pin that the query's filters exclude is not shown.
   */
  public function testPinRespectsFilters(): void {
    $this->createRule([14, $this->natural[3]]);
    $result = $this->pages('widget', 6, 2);
    $this->assertSame(array_merge([
      $this->natural[3],
    ], array_values(array_diff($this->natural, [$this->natural[3]]))), $result['ids']);
    $this->assertSame(12, $result['count']);
    $this->assertNotContains(14, $result['ids']);

    // Unfiltered, the page-bundle item is eligible and pinned first.
    $ids = $this->search('widget', 0, 2);
    $this->assertSame([14, $this->natural[3]], $ids);
  }

  /**
   * A filter added later in pre-execution, as facets add theirs, binds pins.
   *
   * Facets and similar modules add their conditions in a
   * query_pre_execute listener, after every processor has run, so the pin
   * check cannot happen in the processor.
   */
  public function testPinRespectsLateFilters(): void {
    $this->createRule([14, $this->natural[3]]);
    $this->container->get('event_dispatcher')->addListener(SearchApiEvents::QUERY_PRE_EXECUTE, static function (QueryPreExecuteEvent $event): void {
      if ($event->getQuery()->getOption('search_api_relevance_test_late_filter')) {
        $event->getQuery()->addCondition('type', 'article');
      }
    });
    $expected = array_merge([$this->natural[3]], array_values(array_diff($this->natural, [$this->natural[3]])));
    foreach ([0, 6] as $offset) {
      $query = $this->query('widget', $offset, 6);
      $query->setOption('search_api_relevance_test_late_filter', TRUE);
      $results = $query->execute();
      $ids = $this->entityIds(array_keys($results->getResultItems()));
      $this->assertSame(array_slice($expected, $offset, 6), $ids, "Offset $offset");
      $this->assertSame(12, (int) $results->getResultCount());
    }
  }

  /**
   * A filter added by a tag listener, after every base listener, binds pins.
   *
   * Search API dispatches "search_api.query_pre_execute.TAG" for each of the
   * query's tags (Views adds "views" and "views_VIEW") only after the base
   * event has finished, and a module restricting what a visitor may see often
   * listens there. A pin checked before those filters existed would show an
   * item the visitor's search can never return.
   */
  public function testPinRespectsTagListenerFilters(): void {
    $this->createRule([14, $this->natural[3]]);
    $this->container->get('event_dispatcher')->addListener(SearchApiEvents::QUERY_PRE_EXECUTE . '.acme_members', static function (QueryPreExecuteEvent $event): void {
      $event->getQuery()->addCondition('type', 'article');
    });
    $expected = array_merge([$this->natural[3]], array_values(array_diff($this->natural, [$this->natural[3]])));
    foreach ([0, 6] as $offset) {
      $query = $this->query('widget', $offset, 6);
      $query->addTag('acme_members');
      $results = $query->execute();
      $ids = $this->entityIds(array_keys($results->getResultItems()));
      $this->assertNotContains(14, $ids, "Offset $offset");
      $this->assertSame(array_slice($expected, $offset, 6), $ids, "Offset $offset");
      $this->assertSame(12, (int) $results->getResultCount());
    }
  }

  /**
   * A pinned item that no longer exists is skipped silently.
   */
  public function testMissingPin(): void {
    $rule = $this->createRule([$this->natural[2]]);
    $rule->set('pins', [$this->itemId(999), $this->itemId($this->natural[2])])->save();
    $result = $this->pages('widget', 4, 3);
    $this->assertSame(array_merge([
      $this->natural[2],
    ], array_values(array_diff($this->natural, [$this->natural[2]]))), $result['ids']);
  }

  /**
   * A large boost lifts an item to the top; nothing else moves.
   */
  public function testBoost(): void {
    $boosted = $this->natural[8];
    $this->createRule([], [$boosted => 100.0]);
    $expected = array_merge([$boosted], array_values(array_diff($this->natural, [$boosted])));
    $result = $this->pages('widget', 4, 3);
    $this->assertSame($expected, $result['ids']);
    $this->assertSame(12, $result['count']);
  }

  /**
   * Boosts only re-order the window; pages straddling it stay consistent.
   */
  public function testBoostWindow(): void {
    $processor = $this->index->getProcessor('search_api_relevance_rules');
    $processor->setConfiguration(['rerank_window' => 5] + $processor->getConfiguration());
    $this->index->save();

    // Outside the window: no effect at all.
    $this->createRule([], [$this->natural[8] => 100.0]);
    $this->assertSame($this->natural, $this->pages('widget', 4, 3)['ids']);

    // Inside the window: lifted to the top, page 2 (offset 4) straddles the
    // window and must still show the right items.
    RelevanceRule::load('rule_0')->delete();
    $this->createRule([], [$this->natural[3] => 100.0]);
    $expected = array_merge([$this->natural[3]], array_slice($this->natural, 0, 3), array_slice($this->natural, 4));
    foreach ([2, 3, 4, 7] as $page_size) {
      $this->assertSame($expected, $this->pages('widget', $page_size, (int) ceil(12 / $page_size))['ids'], "Page size $page_size");
    }
  }

  /**
   * A factor below one buries an item to the end of the window.
   */
  public function testBury(): void {
    $processor = $this->index->getProcessor('search_api_relevance_rules');
    $processor->setConfiguration(['rerank_window' => 5] + $processor->getConfiguration());
    $this->index->save();
    $this->createRule([], [$this->natural[0] => 0.01]);
    $expected = array_merge(array_slice($this->natural, 1, 4), [$this->natural[0]], array_slice($this->natural, 5));
    $this->assertSame($expected, $this->pages('widget', 4, 3)['ids']);
  }

  /**
   * Pins and boosts together: pins first, boosts re-rank the rest.
   */
  public function testPinsAndBoostsTogether(): void {
    $pinned = $this->natural[10];
    $boosted = $this->natural[6];
    $this->createRule([$pinned], [$boosted => 100.0, $pinned => 100.0]);
    $rest = array_values(array_diff($this->natural, [$pinned, $boosted]));
    $this->assertSame(array_merge([$pinned, $boosted], $rest), $this->pages('widget', 5, 3)['ids']);
  }

  /**
   * The range may be set after pre-execution, as Views' cache plugins do.
   *
   * Search API's tag and time cache plugins call preExecute() to build their
   * cache key, and the Views query plugin sets the pager's range only after
   * that. Found as a five-item first page on a three-item pager.
   */
  public function testRangeSetAfterPreExecute(): void {
    $this->createRule([$this->natural[5], 13], [$this->natural[9] => 100.0]);
    $expected = array_merge([
      $this->natural[5],
      13,
      $this->natural[9],
    ], array_values(array_diff($this->natural, [$this->natural[5], $this->natural[9]])));
    $all = [];
    foreach ([0, 3, 6, 9, 12] as $offset) {
      $query = $this->query('widget', NULL, NULL);
      $this->articlesOnly($query);
      $query->preExecute();
      $query->range($offset, 3);
      $results = $query->execute();
      $ids = $this->entityIds(array_keys($results->getResultItems()));
      $this->assertLessThanOrEqual(3, count($ids));
      $this->assertSame(13, (int) $results->getResultCount());
      $all = array_merge($all, $ids);
    }
    $this->assertSame($expected, $all);
  }

  /**
   * Hidden items disappear from every page and from the count.
   */
  public function testHide(): void {
    $hidden = [$this->natural[2], $this->natural[5]];
    $this->createRule([$this->natural[5]], [], ['hidden' => array_map($this->itemId(...), $hidden)]);
    $expected = array_values(array_diff($this->natural, $hidden));
    $result = $this->pages('widget', 4, 3);
    // Hiding wins over the pin on the same item.
    $this->assertSame($expected, $result['ids']);
    $this->assertSame(10, $result['count']);

    // Hiding applies under any sort order; pins would not.
    $query = $this->index->query();
    $query->keys('widget');
    $this->articlesOnly($query);
    $query->sort('search_api_id', QueryInterface::SORT_ASC);
    $ids = $this->entityIds(array_keys($query->execute()->getResultItems()));
    $this->assertCount(10, $ids);
    $this->assertEmpty(array_intersect($hidden, $ids));
  }

  /**
   * Rules only apply to relevance-sorted searches with a matching query.
   */
  public function testWhenRulesDoNotApply(): void {
    $this->createRule([13]);
    $this->createRule([13], [], ['triggers' => ['blue widget'], 'match' => 'exact']);

    // Sorted by something else: the visitor's order wins.
    $query = $this->index->query();
    $query->keys('widget');
    $query->sort('search_api_id', QueryInterface::SORT_ASC);
    $this->assertNotContains(13, $this->entityIds(array_keys($query->execute()->getResultItems())));

    // Exact triggers do not fire on a longer query.
    $this->assertNotContains(13, $this->search('widget alpha'));

    // Per-query switch.
    $this->assertNotContains(13, $this->search('widget', 0, NULL, static function ($query): void {
      $query->setOption(QueryOptions::DISABLE_RULES, TRUE);
    }));

    // Disabled rules are ignored.
    foreach (RelevanceRule::loadMultiple() as $rule) {
      $rule->disable()->save();
    }
    $this->assertNotContains(13, $this->search('widget'));
  }

  /**
   * Triggers set to "contains" fire on whole words inside longer queries.
   */
  public function testContainsMatch(): void {
    $this->createRule([13], [], ['triggers' => ['widget'], 'match' => 'contains']);
    $this->assertSame(13, $this->search('alpha widget', 0, 1)[0]);
    $this->assertNotContains(13, $this->search('widgets'));
  }

  /**
   * Punctuation around a word does not stop a rule; punctuation inside does.
   *
   * Backends' tokenizers drop the question mark of "tv?" and the full stop
   * of "tv.", so those searches return what "tv" returns; a rule for "tv"
   * must fire for them too, or its hidden items show. Punctuation that is
   * part of a term (c++, at&t, 3.5, .net, c#) still has to match exactly.
   */
  public function testTriggersIgnoreSurroundingPunctuation(): void {
    $rules = [
      'tv' => ['tv', 'exact'],
      'tv_contains' => ['tv', 'contains'],
      'cpp' => ['c++', 'exact'],
      'att' => ['AT&T', 'exact'],
      'version' => ['3.5', 'exact'],
      'dotnet' => ['.net', 'exact'],
      'csharp' => ['c#', 'exact'],
    ];
    foreach ($rules as $id => [$trigger, $match]) {
      RelevanceRule::create([
        'id' => $id,
        'label' => $id,
        'index' => self::INDEX_ID,
        'match' => $match,
        'triggers' => [$trigger],
        'pins' => [$this->itemId(13)],
      ])->save();
    }
    $repository = $this->container->get(RuleRepository::class);
    $normalizer = $this->container->get(KeysNormalizer::class);
    $matched = function (string $typed) use ($repository, $normalizer): array {
      $ids = array_column($repository->matching(self::INDEX_ID, $normalizer->normalize($typed)), 'id');
      sort($ids);
      return $ids;
    };
    foreach (['tv?', 'TV.', 'tv!', '¿tv?', '(tv)', 'tv...', 'tv,'] as $typed) {
      $this->assertSame(['tv', 'tv_contains'], $matched($typed), $typed);
    }
    $this->assertSame(['tv_contains'], $matched('cheap tv!'));
    $this->assertSame(['tv_contains'], $matched('tv, cheap'));
    $this->assertSame([], $matched('tvs'));
    $this->assertSame([], $matched('tv-'));

    $this->assertSame(['cpp'], $matched('c++'));
    $this->assertSame(['cpp'], $matched('C++?'));
    $this->assertSame([], $matched('c'));
    $this->assertSame(['att'], $matched('at&t'));
    $this->assertSame(['att'], $matched('at&t.'));
    $this->assertSame([], $matched('at t'));
    $this->assertSame(['version'], $matched('3.5'));
    $this->assertSame(['version'], $matched('3.5.'));
    $this->assertSame([], $matched('35'));
    $this->assertSame([], $matched('3'));
    $this->assertSame(['dotnet'], $matched('.net'));
    $this->assertSame([], $matched('net'));
    $this->assertSame(['csharp'], $matched('c#'));

    // End to end: the hidden item of a rule for "widget" stays hidden for
    // "widget?".
    RelevanceRule::create([
      'id' => 'hide_widget',
      'label' => 'Hide',
      'index' => self::INDEX_ID,
      'triggers' => ['widget'],
      'hidden' => [$this->itemId($this->natural[0])],
    ])->save();
    $this->assertNotContains($this->natural[0], $this->search('widget?', 0, NULL, $this->articlesOnly(...)));
  }

  /**
   * An overlay rule applies only to the query carrying it.
   */
  public function testOverlay(): void {
    $overlay = new Overlay([], [
      'candidate' => [
        'id' => 'candidate',
        'weight' => 0,
        'match' => 'exact',
        'triggers' => ['widget'],
        'pins' => [$this->itemId(13)],
        'boosts' => [],
        'status' => TRUE,
      ],
    ]);
    $ids = $this->search('widget', 0, 3, static function ($query) use ($overlay): void {
      $query->setOption(Overlay::QUERY_OPTION, $overlay->toArray());
    });
    $this->assertSame(13, $ids[0]);
    $this->assertNotContains(13, $this->search('widget', 0, 3));
  }

  /**
   * The log records the page the visitor asked for, not the backend range.
   */
  public function testLoggedPageIsTheRequestedOne(): void {
    $this->createRule([13]);
    // Forget the setUp search.
    $this->flushLog();
    $this->search('widget', 8, 4);
    $this->flushLog();
    $rows = $this->loggedRows();
    $row = end($rows);
    $this->assertSame('2', (string) $row['page']);
    $this->assertSame('14', (string) $row['result_count']);
  }

  /**
   * Rules are cleaned on save and depend on their index.
   */
  public function testEntityCleanup(): void {
    $rule = RelevanceRule::create([
      'id' => 'messy',
      'label' => 'Messy',
      'index' => self::INDEX_ID,
      'triggers' => [' Widget ', 'widget', ''],
      'pins' => [' ' . $this->itemId(1) . ' ', $this->itemId(1), ''],
      'boosts' => [
        ['item_id' => $this->itemId(2), 'factor' => 1000],
        ['item_id' => $this->itemId(3), 'factor' => 0],
        ['item_id' => '', 'factor' => 2],
        ['item_id' => $this->itemId(2), 'factor' => 3],
      ],
    ]);
    $rule->save();
    $this->assertSame(['Widget'], $rule->getTriggers());
    $this->assertSame([$this->itemId(1)], $rule->getPins());
    $this->assertSame([['item_id' => $this->itemId(2), 'factor' => 3.0]], $rule->getBoosts());
    $this->assertSame([], $rule->getHidden());
    $this->assertContains('search_api.index.' . self::INDEX_ID, $rule->getDependencies()['config']);
  }

}
