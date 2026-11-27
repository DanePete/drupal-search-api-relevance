<?php

declare(strict_types=1);

namespace Drupal\Tests\search_api_relevance\Kernel;

use Drupal\search_api\Entity\Server;
use Drupal\search_api_relevance\Entity\SynonymSet;
use Drupal\search_api_relevance\Plugin\search_api\processor\QuerySynonyms;
use Drupal\search_api_relevance\Synonym\SolrClauseCounter;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RequiresMethod;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Runs the synonym processor's keys through Search API Solr's own flattening.
 *
 * Needs no Solr server: only Search API Solr's code, which turns parsed keys
 * into a query string and throws "Incompatible parse mode" for a nested
 * group in EDisMax mode. Every parse mode the module offers is covered, with
 * the same index served by a Solr backend that is never contacted.
 */
#[Group('search_api_relevance')]
#[CoversClass(QuerySynonyms::class)]
#[CoversClass(SolrClauseCounter::class)]
#[RequiresMethod('Drupal\search_api_solr\Utility\Utility', 'flattenKeys')]
#[RunTestsInSeparateProcesses]
final class SolrParseModeTest extends RelevanceKernelTestBase {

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
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installConfig(['language', 'search_api_solr']);
    $server = Server::create([
      'id' => 'relevance_unreachable_solr',
      'name' => 'Solr that is never contacted',
      'backend' => 'search_api_solr',
      'backend_config' => [
        'connector' => 'standard',
        'connector_config' => [
          'scheme' => 'http',
          'host' => 'solr.example.test',
          'port' => 8983,
          'path' => '/',
          'core' => 'none',
          'timeout' => 1,
          'index_timeout' => 1,
          'optimize_timeout' => 1,
          'finalize_timeout' => 1,
          'commit_within' => 0,
        ],
        'site_hash' => TRUE,
        'domain' => 'generic',
      ],
    ]);
    $server->save();
    $this->index->setServer($server);
    $this->index->save();
    SynonymSet::create([
      'id' => 'seating',
      'label' => 'Seating',
      'index' => self::INDEX_ID,
      'type' => 'equivalent',
      'terms' => ['couch', 'sofa'],
    ])->save();
  }

  /**
   * Returns the keys the processor leaves on a query.
   *
   * @return array{keys: mixed, fields: list<string>|null, query: \Drupal\search_api\Query\QueryInterface}
   *   The keys after the processor ran, the Solr fields searched and the query.
   */
  protected function processed(string $keys, string $parse_mode): array {
    $query = $this->index->query();
    $query->setParseMode($this->container->get('plugin.manager.search_api.parse_mode')->createInstance($parse_mode));
    $query->keys($keys);
    $this->index->getProcessor('search_api_relevance_synonyms')->preprocessSearchQuery($query);
    return ['keys' => $query->getKeys(), 'fields' => SolrClauseCounter::fieldNames($query), 'query' => $query];
  }

  /**
   * No parse mode ends up with keys Search API Solr refuses.
   */
  public function testEveryParseModeFlattens(): void {
    $manager = $this->container->get('plugin.manager.search_api.parse_mode');
    foreach (array_keys($manager->getDefinitions()) as $mode) {
      if ($mode === 'direct') {
        // The text goes to Solr as typed; the processor never touches it.
        $this->assertSame('couch', $this->processed('couch', $mode)['keys']);
        continue;
      }
      if ($mode === 'complex') {
        // Search API Solr has no case for this parse mode: it refuses the
        // keys with or without synonyms, so the processor must leave them
        // exactly as typed.
        $result = $this->processed('couch', $mode);
        $this->assertNull(SolrClauseCounter::count($result['keys'], $result['fields'], $mode));
        $this->assertSame(['#conjunction' => 'AND', 'couch'], $result['keys']);
        continue;
      }
      foreach (['couch', 'northwind couch', 'couch -leather', '"couch"'] as $typed) {
        $result = $this->processed($typed, $mode);
        $keys = $result['keys'];
        $this->assertIsArray($keys, "$mode $typed");
        $fields = $result['fields'];
        $this->assertNotEmpty($fields);
        // The same call the backend makes before it sends the query.
        $clauses = SolrClauseCounter::count($keys, $fields, $mode);
        if ($mode === 'edismax' && $typed === 'couch -leather') {
          // A typed exclusion is a nested group, which EDisMax refuses with
          // or without synonyms: Search API Solr's rule, not ours. The
          // processor leaves such keys exactly as typed.
          $this->assertNull($clauses);
          $exclusion = ['#conjunction' => 'AND', '#negation' => TRUE, 'leather'];
          $this->assertEquals(['#conjunction' => 'AND', 'couch', $exclusion], $keys);
          continue;
        }
        $this->assertNotNull($clauses, "$mode $typed gives keys Search API Solr refuses");
      }
    }
  }

  /**
   * EDisMax keys are left as typed: Solr's nested parser reads one key only.
   */
  public function testEdismaxIsLeftAlone(): void {
    $result = $this->processed('couch', 'edismax');
    $this->assertSame(['#conjunction' => 'AND', 'couch'], $result['keys']);
    $this->assertSame(['#conjunction' => 'AND', 'northwind', 'couch'], $this->processed('northwind couch', 'edismax')['keys']);
    // Other modes get the expansion, in the shape Solr reads right.
    $terms = $this->processed('northwind couch', 'terms')['keys'];
    $this->assertSame('OR', $terms['#conjunction']);
  }

  /**
   * The count follows the languages and fields, not the number of terms.
   */
  public function testCountFollowsLanguagesAndFields(): void {
    $one = $this->processed('couch', 'terms');
    $names_one = count($one['fields'] ?? []);
    $this->assertGreaterThanOrEqual(1, $names_one);
    $branch = ['#conjunction' => 'OR', ['#conjunction' => 'AND', 'a', 'b'], ['#conjunction' => 'AND', 'c', 'd']];
    // Two-word alternatives: every term written twice per field.
    $this->assertSame(4 * 2 * $names_one, SolrClauseCounter::count($branch, $one['fields'], 'terms'));
    // Single-word alternatives: once per field.
    $single = ['#conjunction' => 'OR', 'a', 'b', 'c'];
    // ... and once more inside the field's own group: Search API Solr writes
    // both, so a flat OR of single words costs twice per term and field.
    $this->assertSame(6 * $names_one, SolrClauseCounter::count($single, $one['fields'], 'terms'));
  }

}
