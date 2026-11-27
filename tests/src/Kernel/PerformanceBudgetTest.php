<?php

declare(strict_types=1);

namespace Drupal\Tests\search_api_relevance\Kernel;

use Drupal\Core\Database\Database;
use Drupal\search_api_relevance\Entity\RelevanceRule;
use Drupal\search_api_relevance\Entity\SynonymSet;
use Drupal\search_api_relevance\EventSubscriber\QueryLogSubscriber;
use Drupal\search_api_relevance\Logging\LogPurger;
use Drupal\search_api_relevance\Logging\QueryLogBuffer;
use Drupal\search_api_relevance\Overlay;
use Drupal\search_api_relevance\QueryOptions;
use Drupal\search_api_relevance\Replay\ReplayRunner;
use Drupal\search_api_relevance\Report\ReportFilter;
use Drupal\search_api_relevance\Report\ReportRepository;
use Drupal\search_api_relevance\Rules\RuleRepository;
use Drupal\search_api_relevance\Synonym\SynonymRepository;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Guards the query counts and time budgets of the hot paths.
 *
 * Query counts are exact: a regression fails. Time budgets carry a wide
 * margin for slow CI machines; the measured numbers are written to
 * BROWSERTEST_OUTPUT_DIRECTORY (when set) for the performance notes.
 */
#[Group('search_api_relevance')]
#[RunTestsInSeparateProcesses]
final class PerformanceBudgetTest extends RelevanceKernelTestBase {

  /**
   * Indexed items; SEARCH_API_RELEVANCE_PERF_ITEMS overrides it.
   */
  protected int $items = 1000;

  /**
   * Logged searches; SEARCH_API_RELEVANCE_PERF_LOG_ROWS overrides it.
   */
  protected int $logRows = 100000;

  /**
   * Measurements, written out at the end.
   *
   * @var array<string, float|int>
   */
  protected array $measured = [];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    // Larger runs for the performance notes: set the variables when running
    // PHPUnit directly.
    $this->items = max(100, (int) (getenv('SEARCH_API_RELEVANCE_PERF_ITEMS') ?: $this->items));
    $this->logRows = max(10000, (int) (getenv('SEARCH_API_RELEVANCE_PERF_LOG_ROWS') ?: $this->logRows));
    $words = [
      'acme',
      'northwind',
      'walnut',
      'oak',
      'desk',
      'lamp',
      'chair',
      'stand',
      'shelf',
      'cabinet',
      'sofa',
      'table',
      'bench',
      'stool',
      'rack',
      'bed',
    ];
    $names = [];
    for ($i = 1; $i <= $this->items; $i++) {
      $names[$i] = $words[$i % 16] . ' ' . $words[intdiv($i, 16) % 16] . ' item' . $i;
    }
    $storage = $this->container->get('entity_type.manager')->getStorage('entity_test_mulrev');
    foreach ($names as $id => $name) {
      $storage->create(['id' => $id, 'name' => $name, 'type' => 'article'])->save();
    }
    // Index in batches, as cron would.
    while ($this->index->getTrackerInstance()->getRemainingItemsCount() > 0) {
      $this->index->indexItems(500);
    }
  }

  /**
   * Runs a callable repeatedly and returns the mean seconds per run.
   */
  protected function mean(callable $callback, int $runs): float {
    $start = hrtime(TRUE);
    for ($i = 0; $i < $runs; $i++) {
      $callback($i);
    }
    return (hrtime(TRUE) - $start) / 1e9 / $runs;
  }

  /**
   * Counts the database queries a callable runs.
   */
  protected function queryCount(callable $callback): int {
    $key = 'search_api_relevance_' . bin2hex(random_bytes(4));
    $logger = Database::startLog($key);
    $callback();
    $count = count($logger->get($key));
    $logger->end($key);
    return $count;
  }

  /**
   * Runs every measurement on one installed site.
   *
   * One test method, because building the corpus dominates the run time.
   */
  public function testBudgets(): void {
    $this->checkLoggingCost();
    $this->checkPinCost();
    $this->checkTuningAtScale();
    $this->checkLargeLog();
    $this->writeMeasurements();
  }

  /**
   * Logging adds no query during the request and one insert after it.
   */
  protected function checkLoggingCost(): void {
    $this->search('desk');
    $this->flushLog();

    $with = $this->queryCount(fn () => $this->search('oak desk'));
    $this->config('search_api_relevance.settings')->set('logging.enabled', FALSE)->save();
    $without = $this->queryCount(fn () => $this->search('oak desk'));
    $this->assertSame($without, $with, 'Logging must not query the database during the search.');
    $this->config('search_api_relevance.settings')->set('logging.enabled', TRUE)->save();

    $buffer = $this->container->get(QueryLogBuffer::class);
    $this->flushLog();
    for ($i = 0; $i < 150; $i++) {
      $this->search('query ' . $i);
    }
    // One multi-row INSERT on MySQL and PostgreSQL. Drupal's SQLite driver
    // runs one prepared statement per row inside a single transaction. One
    // more query counts the index's rows of the day for the daily limit.
    $expected = (Database::getConnection()->driver() === 'sqlite' ? 150 : 1) + 1;
    $this->assertSame($expected, $this->queryCount(fn () => $buffer->flush()), 'All entries of a request go out in one insert.');

    // The subscriber's own work per search.
    $subscriber = $this->container->get(QueryLogSubscriber::class);
    $query = $this->query('Refund jane.doe@example.test order 4111 1111 1111 1111');
    $query->execute();
    $per_entry = $this->mean(static fn () => $subscriber->buildEntry($query, 3, 3), 2000);
    $this->measured['log_entry_ms'] = round($per_entry * 1000, 4);
    $this->assertLessThan(0.002, $per_entry);
  }

  /**
   * Synonyms and rules at scale cost lookups, not queries.
   */
  protected function checkTuningAtScale(): void {
    $sets = max(10, (int) (getenv('SEARCH_API_RELEVANCE_PERF_SETS') ?: 300));
    $rule_count = max(10, (int) (getenv('SEARCH_API_RELEVANCE_PERF_RULES') ?: 200));
    $this->measured['synonym_sets'] = $sets;
    $this->measured['rules'] = $rule_count;
    for ($i = 0; $i < $sets; $i++) {
      SynonymSet::create([
        'id' => 'set_' . $i,
        'label' => 'Set ' . $i,
        'index' => self::INDEX_ID,
        'type' => 'equivalent',
        'terms' => ['term' . $i, 'alias' . $i, 'multi word ' . $i],
      ])->save();
    }
    for ($i = 0; $i < $rule_count; $i++) {
      RelevanceRule::create([
        'id' => 'rule_' . $i,
        'label' => 'Rule ' . $i,
        'index' => self::INDEX_ID,
        'match' => $i % 2 ? 'exact' : 'contains',
        'triggers' => ['trigger' . $i, 'phrase trigger ' . $i],
        'boosts' => [['item_id' => $this->itemId($i + 1), 'factor' => 2.0]],
      ])->save();
    }
    $repository = $this->container->get(SynonymRepository::class);
    $start = hrtime(TRUE);
    $repository->getMap(self::INDEX_ID);
    $this->measured['synonym_map_cold_ms'] = round((hrtime(TRUE) - $start) / 1e6, 2);

    // Warm: a search with matching synonyms and no matching rule runs the
    // same number of queries as with the processors switched off.
    $this->search('desk');
    $with = $this->queryCount(fn () => $this->search('term5 desk'));
    $without = $this->queryCount(fn () => $this->search('term5 desk', 0, NULL, static function ($query): void {
      $query->setOption(QueryOptions::DISABLE_SYNONYMS, TRUE);
      $query->setOption(QueryOptions::DISABLE_RULES, TRUE);
    }));
    $this->assertSame($without, $with);

    $rules = $this->container->get(RuleRepository::class);
    $rules->matching(self::INDEX_ID, 'warm up');
    $per_match = $this->mean(static fn (int $i) => $rules->matching(self::INDEX_ID, 'oak desk trigger' . ($i % $rule_count)), 500);
    $this->measured['rule_matching_ms'] = round($per_match * 1000, 4);
    $this->assertLessThan(0.005, $per_match);

    $baseline = $this->mean(fn (int $i) => $this->search('oak desk', 0, 10, static function ($query): void {
      $query->setOption(QueryOptions::DISABLE_SYNONYMS, TRUE);
      $query->setOption(QueryOptions::DISABLE_RULES, TRUE);
    }), 30);
    $tuned = $this->mean(fn (int $i) => $this->search('term' . $i . ' oak desk', 0, 10), 30);
    $boosted = $this->mean(fn (int $i) => $this->search('trigger' . ($i * 2), 0, 10), 30);
    $this->measured['search_baseline_ms'] = round($baseline * 1000, 2);
    $this->measured['search_with_synonyms_ms'] = round($tuned * 1000, 2);
    $this->measured['search_with_boost_rule_ms'] = round($boosted * 1000, 2);
  }

  /**
   * A pin costs exactly one extra backend query.
   */
  protected function checkPinCost(): void {
    RelevanceRule::create([
      'id' => 'pins',
      'label' => 'Pins',
      'index' => self::INDEX_ID,
      'triggers' => ['oak desk'],
      'pins' => [$this->itemId(7), $this->itemId(8)],
    ])->save();
    $this->search('oak desk');
    $pinned = $this->queryCount(fn () => $this->search('oak desk', 0, 10));
    $plain = $this->queryCount(fn () => $this->search('oak desk', 0, 10, static function ($query): void {
      $query->setOption(QueryOptions::DISABLE_RULES, TRUE);
    }));
    // The database backend runs a count and a fetch per search; the pin
    // check is one fetch.
    $this->assertSame($plain + 1, $pinned);
    $this->measured['search_with_pins_ms'] = round($this->mean(fn () => $this->search('oak desk', 0, 10), 30) * 1000, 2);
    RelevanceRule::load('pins')->delete();
  }

  /**
   * Reports, purge and replay on a large log.
   */
  protected function checkLargeLog(): void {
    $now = $this->container->get('datetime.time')->getRequestTime();
    $connection = $this->container->get('database');
    $start = hrtime(TRUE);
    for ($chunk = 0; $chunk < $this->logRows / 1000; $chunk++) {
      $insert = $connection->insert('search_api_relevance_log')->fields([
        'index_id', 'search_id', 'search_keys', 'parse_mode', 'result_count', 'zero_results', 'page', 'sample_rate', 'created',
      ]);
      for ($i = 0; $i < 1000; $i++) {
        $n = $chunk * 1000 + $i;
        // Spread evenly over the last 120 days.
        // A long tail: query k is searched about 1/k as often.
        $keys = 'query ' . (int) floor(5000 / (1 + ($n * 7919) % 5000));
        $count = $n % 9 === 0 ? 0 : $n % 50;
        $insert->values([
          self::INDEX_ID,
          'views_page:search__page',
          $keys,
          'terms',
          $count,
          $count ? 0 : 1,
          0,
          100,
          $now - intdiv($n * 120 * 86400, $this->logRows),
        ]);
      }
      $insert->execute();
    }
    $this->measured['log_insert_s'] = round((hrtime(TRUE) - $start) / 1e9, 2);

    $reports = $this->container->get(ReportRepository::class);
    $filter = ReportFilter::lastDays(30, $now, self::INDEX_ID);
    foreach ([
      'report_summary_ms' => fn () => $reports->summary($filter),
      'report_top_ms' => fn () => $reports->topQueries($filter, 50),
      'report_count_ms' => fn () => $reports->countQueries($filter),
      'report_zero_ms' => fn () => $reports->zeroResultQueries($filter, 50),
      'report_trend_ms' => fn () => $reports->trend($filter, new \DateTimeZone('America/Chicago')),
      'report_replay_queries_ms' => fn () => $reports->replayQueries(self::INDEX_ID, $now - 30 * 86400, $now, 50),
    ] as $name => $callback) {
      $seconds = $this->mean($callback, 3);
      $this->measured[$name] = round($seconds * 1000, 1);
      $this->assertLessThan(5.0, $seconds, $name);
    }

    $replay = $this->container->get(ReplayRunner::class)->run($this->index, new Overlay([
      'c' => ['id' => 'c', 'type' => 'equivalent', 'terms' => ['query', 'desk'], 'expansions' => [], 'status' => TRUE],
    ]), [], ['query_limit' => 50, 'time_limit' => 120]);
    $this->assertSame(50, $replay['completed']);
    $this->assertFalse($replay['truncated']);
    $this->measured['replay_50_queries_s'] = (float) $replay['elapsed'];
    $this->assertLessThan(30.0, $replay['elapsed']);

    $this->config('search_api_relevance.settings')->set('logging.retention_days', 30)->save();
    $start = hrtime(TRUE);
    $result = $this->container->get(LogPurger::class)->purge(120.0);
    $this->measured['purge_s'] = round((hrtime(TRUE) - $start) / 1e9, 2);
    $this->measured['purged_rows'] = $result['searches'];
    $this->assertTrue($result['complete']);
    $this->assertGreaterThan((int) ($this->logRows * 0.7), $result['searches']);
  }

  /**
   * Writes the measurements next to the browser output, if configured.
   */
  protected function writeMeasurements(): void {
    $directory = getenv('BROWSERTEST_OUTPUT_DIRECTORY');
    if (!$directory || !is_dir($directory)) {
      return;
    }
    $file = $directory . '/search_api_relevance_performance.json';
    $existing = is_file($file) ? (json_decode((string) file_get_contents($file), TRUE) ?: []) : [];
    $existing[$this->name()] = $this->measured + [
      'driver' => Database::getConnection()->driver(),
      'items' => $this->items,
      'log_rows' => $this->logRows,
    ];
    file_put_contents($file, json_encode($existing, JSON_PRETTY_PRINT));
  }

}
