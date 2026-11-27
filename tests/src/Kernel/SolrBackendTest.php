<?php

declare(strict_types=1);

namespace Drupal\Tests\search_api_relevance\Kernel;

use Drupal\language\Entity\ConfigurableLanguage;
use Drupal\search_api\Entity\Server;
use Drupal\search_api\Event\QueryPreExecuteEvent;
use Drupal\search_api\Event\SearchApiEvents;
use Drupal\search_api\Query\QueryInterface;
use Drupal\search_api_relevance\Entity\RelevanceRule;
use Drupal\search_api_relevance\Entity\SynonymSet;
use Drupal\search_api_relevance\Overlay;
use Drupal\search_api_relevance\Plugin\search_api\processor\QuerySynonyms;
use Drupal\search_api_relevance\QueryOptions;
use Drupal\search_api_relevance\Replay\ReplayRunner;
use Drupal\search_api_relevance\Synonym\SolrClauseCounter;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Runs synonyms, rules, logging and replay against a real Solr collection.
 *
 * Skipped unless SEARCH_API_RELEVANCE_SOLR names a SolrCloud collection
 * created from search_api_solr's configset, as
 * http://user:password@host:8983/collection. The collection is emptied of
 * this test's documents afterwards; documents of other sites are left alone.
 */
#[Group('search_api_relevance')]
#[RunTestsInSeparateProcesses]
final class SolrBackendTest extends RelevanceKernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'entity_test',
    'language',
    'search_api',
    'search_api_db',
    'search_api_relevance',
    'search_api_relevance_test',
    'search_api_solr',
    'system',
    'user',
  ];

  /**
   * The parsed connection URL.
   *
   * @var array{scheme: string, host: string, port: int, user: string, pass: string, collection: string}
   */
  protected array $solr;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    $url = (string) getenv('SEARCH_API_RELEVANCE_SOLR');
    $parts = $url === '' ? FALSE : parse_url($url);
    if (!is_array($parts) || empty($parts['host']) || empty($parts['path'])) {
      $this->markTestSkipped('Set SEARCH_API_RELEVANCE_SOLR=http://user:password@host:8983/collection to run the Solr tests.');
    }
    if (!class_exists('Drupal\search_api_solr\Plugin\search_api\backend\SearchApiSolrBackend')) {
      $this->markTestSkipped('The search_api_solr module is not available.');
    }
    $this->solr = [
      'scheme' => $parts['scheme'] ?? 'http',
      'host' => $parts['host'],
      'port' => (int) ($parts['port'] ?? 8983),
      'user' => urldecode($parts['user'] ?? ''),
      'pass' => urldecode($parts['pass'] ?? ''),
      'collection' => trim($parts['path'], '/'),
    ];
    parent::setUp();
    $this->installConfig(['language', 'search_api_solr']);

    $server = Server::create([
      'id' => 'relevance_test_solr',
      'name' => 'Relevance test Solr',
      'backend' => 'search_api_solr',
      'backend_config' => [
        'connector' => $this->solr['user'] === '' ? 'solr_cloud' : 'solr_cloud_basic_auth',
        'connector_config' => [
          'scheme' => $this->solr['scheme'],
          'host' => $this->solr['host'],
          'port' => $this->solr['port'],
          'path' => '/',
          'core' => $this->solr['collection'],
          'username' => $this->solr['user'],
          'password' => $this->solr['pass'],
          'timeout' => 30,
          'index_timeout' => 60,
          'optimize_timeout' => 10,
          'finalize_timeout' => 30,
          // Commits are explicit (see commit()), so nothing waits on a timer.
          'commit_within' => 0,
          'checkpoints_collection' => '',
        ],
        'site_hash' => TRUE,
        'retrieve_data' => FALSE,
        'highlight_data' => FALSE,
        'domain' => 'generic',
        'optimize' => FALSE,
      ],
    ]);
    $server->save();
    $this->index->setServer($server);
    $this->index->save();
    $this->addItems([
      1 => 'Acme leather couch',
      2 => 'Northwind oak sofa',
      3 => 'Acme oak table',
      4 => 'Northwind walnut table',
      5 => 'Acme television stand',
      7 => 'Acme mobile phone case',
      8 => 'Northwind cell phone holder',
    ]);
    $this->addItems([6 => 'Acme oak couch for pages'], 'page');
  }

  /**
   * {@inheritdoc}
   */
  protected function tearDown(): void {
    if (isset($this->index)) {
      $this->index->clear();
      $this->commit();
    }
    parent::tearDown();
  }

  /**
   * {@inheritdoc}
   */
  protected function addItems(array $names, string $bundle = 'article'): void {
    parent::addItems($names, $bundle);
    $this->commit();
  }

  /**
   * Makes indexed and deleted documents visible to searches.
   */
  protected function commit(): void {
    $base = sprintf('%s://%s:%d/solr/%s/update', $this->solr['scheme'], $this->solr['host'], $this->solr['port'], rawurlencode($this->solr['collection']));
    $options = ['query' => ['commit' => 'true', 'wt' => 'json']];
    if ($this->solr['user'] !== '') {
      $options['auth'] = [$this->solr['user'], $this->solr['pass']];
    }
    $this->container->get('http_client')->request('GET', $base, $options);
  }

  /**
   * Equivalent and one-way synonyms expand the query on Solr.
   */
  public function testSynonyms(): void {
    $articles = static function (QueryInterface $query): void {
      $query->addCondition('type', 'article');
    };
    $this->assertSame([1], $this->search('couch', 0, NULL, $articles));
    SynonymSet::create([
      'id' => 'seating',
      'label' => 'Seating',
      'index' => self::INDEX_ID,
      'type' => 'equivalent',
      'terms' => ['couch', 'sofa'],
    ])->save();
    SynonymSet::create([
      'id' => 'tv',
      'label' => 'TV',
      'index' => self::INDEX_ID,
      'type' => 'one_way',
      'terms' => ['tv'],
      'expansions' => ['television'],
    ])->save();
    $found = $this->search('couch', 0, NULL, $articles);
    sort($found);
    $this->assertSame([1, 2], $found);
    $this->assertSame([5], $this->search('tv'));
    // One-way: the expansion does not find the term's items.
    $this->assertSame([5], $this->search('television'));
    // Expansion keeps the other words required: Search API Solr would
    // lose that AND in nested groups, so it gets alternatives of the whole
    // query (QuerySynonyms::FORM_AUTO).
    $this->assertSame([2], $this->search('oak couch', 0, NULL, $articles));
    $this->assertSame([2], $this->search('northwind couch'));
    SynonymSet::create([
      'id' => 'phone',
      'label' => 'Phone',
      'index' => self::INDEX_ID,
      'type' => 'equivalent',
      'terms' => ['cell phone', 'mobile phone'],
    ])->save();
    $this->assertSame([7], $this->search('acme cell phone'));
    $this->assertSame([8], $this->search('northwind mobile phone'));
    $found = $this->search('cell phone');
    sort($found);
    $this->assertSame([7, 8], $found);
    // Two expanded words in one query.
    $this->assertSame([2], $this->search('northwind couch sofa'));
    $this->assertSame([1], $this->search('couch', 0, NULL, static function (QueryInterface $query) use ($articles): void {
      $articles($query);
      $query->setOption(QueryOptions::DISABLE_SYNONYMS, TRUE);
    }));
  }

  /**
   * Pins, hidden items and late filters behave on Solr as on the database.
   */
  public function testRules(): void {
    $natural = $this->search('table');
    sort($natural);
    $this->assertSame([3, 4], $natural);
    RelevanceRule::create([
      'id' => 'tables',
      'label' => 'Tables',
      'index' => self::INDEX_ID,
      'match' => 'exact',
      'triggers' => ['table'],
      'pins' => [$this->itemId(6), $this->itemId(1)],
      'hidden' => [$this->itemId(4)],
    ])->save();

    $results = $this->query('table', 0, 10)->execute();
    $this->assertSame([6, 1, 3], $this->entityIds(array_keys($results->getResultItems())));
    // Two pins outside the results, one natural result hidden.
    $this->assertSame(3, (int) $results->getResultCount());

    // A filter added in query_pre_execute, as facets add theirs, binds the
    // pins: the page-bundle pin is not eligible.
    $this->container->get('event_dispatcher')->addListener(SearchApiEvents::QUERY_PRE_EXECUTE, static function (QueryPreExecuteEvent $event): void {
      $event->getQuery()->addCondition('type', 'article');
    });
    $results = $this->query('table', 0, 10)->execute();
    $this->assertSame([1, 3], $this->entityIds(array_keys($results->getResultItems())));
    $this->assertSame(2, (int) $results->getResultCount());

    // Page two continues after the pins.
    $results = $this->query('table', 1, 1)->execute();
    $this->assertSame([3], $this->entityIds(array_keys($results->getResultItems())));
  }

  /**
   * Logged counts and the replay's before/after counts come from Solr.
   */
  public function testLoggingAndReplay(): void {
    $this->search('oak');
    $this->search('sofa');
    $this->assertSame(2, $this->flushLog());
    $rows = array_column($this->loggedRows(), 'result_count', 'search_keys');
    $this->assertEquals(['oak' => 3, 'sofa' => 1], $rows);

    $overlay = new Overlay([
      'candidate' => [
        'id' => 'candidate',
        'type' => 'equivalent',
        'terms' => ['couch', 'sofa'],
        'expansions' => [],
        'status' => TRUE,
      ],
    ]);
    $report = $this->container->get(ReplayRunner::class)->run($this->index, $overlay);
    $this->assertSame(0, $report['errors']);
    $replayed = array_column($report['rows'], NULL, 'keys');
    $this->assertSame(['changed', 1, 3], [
      $replayed['sofa']['change'],
      $replayed['sofa']['before']['count'],
      $replayed['sofa']['after']['count'],
    ]);
    $this->assertSame('unchanged', $replayed['oak']['change']);
  }

  /**
   * Runs a query through a parse mode, with the given keys.
   *
   * @param string $keys
   *   The keys.
   * @param string $parse_mode
   *   The parse mode plugin ID.
   * @param callable|null $alter
   *   Receives the query before it runs.
   *
   * @return list<int>
   *   The entity IDs found, sorted.
   *
   * @throws \Drupal\search_api\SearchApiException
   */
  protected function searchWithMode(string $keys, string $parse_mode, ?callable $alter = NULL): array {
    $query = $this->index->query();
    $query->setParseMode($this->container->get('plugin.manager.search_api.parse_mode')->createInstance($parse_mode));
    $query->keys($keys);
    $query->range(0, 20);
    if ($alter !== NULL) {
      $alter($query);
    }
    $ids = $this->entityIds(array_keys($query->execute()->getResultItems()));
    sort($ids);
    return $ids;
  }

  /**
   * Synonyms work, or are skipped safely, in every parse mode Solr offers.
   *
   * In "Multiple words with EDisMax" Search API Solr refuses any nested group
   * ("Incompatible parse mode"), so a synonym match used to make every
   * matching search fail (the review's finding H2).
   */
  public function testEveryParseMode(): void {
    SynonymSet::create([
      'id' => 'seating',
      'label' => 'Seating',
      'index' => self::INDEX_ID,
      'type' => 'equivalent',
      'terms' => ['couch', 'sofa'],
    ])->save();
    $modes = array_keys($this->container->get('plugin.manager.search_api.parse_mode')->getDefinitions());
    sort($modes);
    $this->assertSame([
      'complex',
      'direct',
      'edismax',
      'fuzzy_terms',
      'phrase',
      'sloppy_phrase',
      'sloppy_terms',
      'terms',
    ], $modes);
    foreach ($modes as $mode) {
      if ($mode === 'complex') {
        // Search API Solr has no case for this parse mode: it refuses the
        // keys with or without synonyms.
        try {
          $this->searchWithMode('couch', $mode, static function (QueryInterface $query): void {
            $query->setOption(QueryOptions::DISABLE_SYNONYMS, TRUE);
          });
          $this->fail('Search API Solr was expected to refuse the complex parse mode.');
        }
        catch (\Exception) {
          $this->addToAssertionCount(1);
        }
        continue;
      }
      // A lone synonym term finds its synonyms' items in every mode that
      // reads the parsed keys (not "direct", which hands Solr the text).
      $found = $this->searchWithMode('couch', $mode);
      $this->assertContains(1, $found, $mode);
      // "direct" hands Solr the text as typed; EDisMax cannot carry
      // alternatives (see QuerySynonyms), so neither finds the synonym.
      if ($mode !== 'direct' && $mode !== 'edismax') {
        $this->assertContains(2, $found, "$mode finds the synonym's item");
      }
      // A synonym term next to another word never throws; where it is
      // expanded, the other word stays required.
      $with_other_word = $this->searchWithMode('northwind couch', $mode);
      $without = $this->searchWithMode('northwind couch', $mode, static function (QueryInterface $query): void {
        $query->setOption(QueryOptions::DISABLE_SYNONYMS, TRUE);
      });
      $this->assertSame([], array_diff($without, $with_other_word), "$mode loses nothing it found without synonyms");
      if ($mode === 'terms') {
        $this->assertSame([2], $with_other_word, $mode);
      }
    }
    // EDisMax searches the keys as typed: no error, and no synonym.
    $this->assertSame([1, 6], $this->searchWithMode('couch', 'edismax'));
  }

  /**
   * Sets the synonym processor's limits.
   *
   * @param array<string, mixed> $values
   *   The configuration values to change.
   */
  protected function configureProcessor(array $values): void {
    $processor = $this->index->getProcessor('search_api_relevance_synonyms');
    $processor->setConfiguration($values + $processor->getConfiguration());
    $this->index->save();
  }

  /**
   * Creates two equivalent sets of $size terms each, "alpha" and "bravo".
   */
  protected function bigSets(int $size): void {
    foreach (['alpha', 'bravo'] as $word) {
      $terms = [$word];
      for ($i = 1; $i < $size; $i++) {
        $terms[] = $word . 'syn' . $i;
      }
      SynonymSet::create([
        'id' => $word,
        'label' => $word,
        'index' => self::INDEX_ID,
        'type' => 'equivalent',
        'terms' => $terms,
      ])->save();
    }
  }

  /**
   * Runs "alpha bravo" as a Views search and returns what was sent to Solr.
   *
   * @return array{found: list<int>, clauses: int|null, keys: mixed}
   *   The entity IDs found, the clause count of the keys sent, and the keys.
   */
  protected function runBigQuery(): array {
    $sent = NULL;
    $this->container->get('event_dispatcher')->addListener(SearchApiEvents::QUERY_PRE_EXECUTE, static function (QueryPreExecuteEvent $event) use (&$sent): void {
      $sent = $event->getQuery();
    }, -200);
    $query = $this->index->query();
    $query->keys('alpha bravo');
    $query->range(0, 20);
    // Views queries search every site language.
    $query->addTag('views');
    $ids = $this->entityIds(array_keys($query->execute()->getResultItems()));
    sort($ids);
    $names = SolrClauseCounter::fieldNames($sent);
    $clauses = SolrClauseCounter::count($sent->getKeys(), $names ?? [], 'terms');
    return ['found' => $ids, 'clauses' => $clauses, 'keys' => $sent->getKeys()];
  }

  /**
   * An expanded query never exceeds Solr's clause limit, whatever the sets.
   *
   * Solr refuses more than 1,024 nested clauses, and a term is written once
   * per field and language, so the budget of 256 terms let 242 terms through
   * on one language and 98 on six; both failed on Solr (finding H3).
   */
  public function testClauseBudgetOneLanguage(): void {
    $this->addItems([9 => 'alphasyn1 bravosyn1 desk']);
    $this->configureProcessor(['max_expansions' => QuerySynonyms::MAX_EXPANSIONS_LIMIT]);

    // Small sets are expanded in full: the item only synonyms reach is found.
    $this->bigSets(3);
    $small = $this->runBigQuery();
    $this->assertContains(9, $small['found']);
    $this->assertLessThanOrEqual(QuerySynonyms::DEFAULT_MAX_CLAUSES, $small['clauses']);

    // Eleven terms each is 121 alternatives: 242 terms, and Solr refused it.
    foreach (SynonymSet::loadMultiple() as $set) {
      $set->delete();
    }
    $this->bigSets(11);
    $big = $this->runBigQuery();
    $this->assertLessThanOrEqual(QuerySynonyms::DEFAULT_MAX_CLAUSES, $big['clauses']);
    $this->assertNotEmpty($big['keys']);
  }

  /**
   * Every site language multiplies the fields, so the budget shrinks.
   */
  public function testClauseBudgetSixLanguages(): void {
    foreach (['fr', 'de', 'es', 'it', 'nl'] as $code) {
      ConfigurableLanguage::createFromLangcode($code)->save();
    }
    $this->configureProcessor(['max_expansions' => QuerySynonyms::MAX_EXPANSIONS_LIMIT]);
    // Seven terms each is 49 alternatives: 98 terms, and Solr refused it.
    $this->bigSets(7);
    $result = $this->runBigQuery();
    $names = SolrClauseCounter::fieldNames($this->index->query()->addTag('views'));
    $this->assertGreaterThan(6, count($names ?? []), 'Every language has its own Solr field.');
    $this->assertLessThanOrEqual(QuerySynonyms::DEFAULT_MAX_CLAUSES, $result['clauses']);
  }

  /**
   * The count is what Solr checks: the limit is hit exactly where counted.
   *
   * Sends keys straight to Solr, bypassing the processor, at the counted
   * size just under and just over 1,024, so the model is held to the real
   * limit and not to the processor's own margin.
   */
  public function testCountMatchesSolrLimit(): void {
    $this->configureProcessor(['max_expansions' => 1, 'max_clauses' => 4096]);
    $clauses = [];
    foreach ([60, 100, 250, 400] as $branches) {
      $keys = ['#conjunction' => 'OR'];
      for ($i = 0; $i < $branches; $i++) {
        $keys[] = ['#conjunction' => 'AND', 'w' . $i . 'a', 'w' . $i . 'b'];
      }
      $query = $this->index->query();
      $query->keys($keys);
      $query->addTag('views');
      $query->setOption(QueryOptions::DISABLE_SYNONYMS, TRUE);
      $query->range(0, 1);
      $count = SolrClauseCounter::count($keys, SolrClauseCounter::fieldNames($query) ?? [], 'terms');
      $failed = FALSE;
      try {
        $query->execute();
      }
      catch (\Exception) {
        $failed = TRUE;
      }
      $clauses[$branches] = [$count, $failed];
      $this->assertSame($count > 1024, $failed, "$branches alternatives count $count clauses");
    }
    $this->assertFalse($clauses[60][1]);
    $this->assertTrue($clauses[400][1]);
  }

}
