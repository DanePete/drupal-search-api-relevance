<?php

declare(strict_types=1);

namespace Drupal\Tests\search_api_relevance\Kernel;

use Drupal\Core\Cache\RefinableCacheableDependencyInterface;
use Drupal\Core\Form\FormState;
use Drupal\search_api\Event\QueryPreExecuteEvent;
use Drupal\search_api\Event\SearchApiEvents;
use Drupal\search_api_relevance\Entity\SynonymSet;
use Drupal\search_api_relevance\Overlay;
use Drupal\search_api_relevance\Plugin\search_api\processor\QuerySynonyms;
use Drupal\search_api_relevance\QueryOptions;
use Drupal\search_api_relevance\Synonym\SynonymRepository;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests query-time synonyms on the database backend.
 */
#[Group('search_api_relevance')]
#[CoversClass(QuerySynonyms::class)]
#[CoversClass(SynonymRepository::class)]
#[CoversClass(SynonymSet::class)]
#[RunTestsInSeparateProcesses]
final class SynonymProcessorTest extends RelevanceKernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->addItems([
      1 => 'Acme television stand',
      2 => 'Northwind telly remote',
      3 => 'Acme laptop bag',
      4 => 'Northwind notebook sleeve',
      5 => 'Acme mobile phone case',
      6 => 'Northwind cell phone holder',
      7 => 'Acme walnut desk',
    ]);
  }

  /**
   * Creates and saves a synonym set.
   *
   * @param string $id
   *   The machine name.
   * @param string $type
   *   The synonym type.
   * @param list<string> $terms
   *   The terms.
   * @param list<string> $expansions
   *   The expansions.
   * @param array<string, mixed> $values
   *   Other values.
   */
  protected function createSet(string $id, string $type, array $terms, array $expansions = [], array $values = []): SynonymSet {
    $set = SynonymSet::create($values + [
      'id' => $id,
      'label' => $id,
      'index' => self::INDEX_ID,
      'type' => $type,
      'terms' => $terms,
      'expansions' => $expansions,
    ]);
    $set->save();
    return $set;
  }

  /**
   * Equivalent terms find each other.
   */
  public function testEquivalentSet(): void {
    $this->assertSame([], $this->search('tv'));
    $this->createSet('tv', 'equivalent', ['TV', 'television', 'telly']);
    // The set applies on the very next query of the same process: the
    // repository drops its compiled map when the list cache tag is cleared.
    $this->assertSame([1, 2], $this->sorted($this->search('tv')));
    $this->assertSame([1, 2], $this->sorted($this->search('Television')));
    $this->assertSame([2], $this->search('telly remote'));
  }

  /**
   * One-way sets expand only from their terms.
   */
  public function testOneWaySet(): void {
    $this->createSet('laptop', 'one_way', ['laptop'], ['notebook']);
    $this->assertSame([3, 4], $this->sorted($this->search('laptop')));
    $this->assertSame([4], $this->search('notebook'));
  }

  /**
   * Multi-word terms match the typed words in order and as a phrase.
   */
  public function testMultiWordTerms(): void {
    $this->createSet('phone', 'equivalent', ['cell phone', 'mobile phone']);
    $this->assertSame([5, 6], $this->sorted($this->search('cell phone')));
    $this->assertSame([5, 6], $this->sorted($this->search('mobile phone')));
    // "phone cell" is not the term.
    $this->assertSame([6], $this->search('phone cell'));
    // Other typed words still apply.
    $this->assertSame([5], $this->search('cell phone case'));
  }

  /**
   * A whole quoted phrase or a phrase-mode query matches a term.
   */
  public function testPhrases(): void {
    $this->createSet('phone', 'equivalent', ['cell phone', 'mobile phone']);
    $this->assertSame([5, 6], $this->sorted($this->search('"cell phone"')));

    $query = $this->query('mobile phone');
    $query->setParseMode($this->container->get('plugin.manager.search_api.parse_mode')->createInstance('phrase'));
    $query->keys('mobile phone');
    $this->assertSame([5, 6], $this->sorted($this->entityIds(array_keys($query->execute()->getResultItems()))));
  }

  /**
   * Disabled sets, other indexes and the per-query switch change nothing.
   */
  public function testWhenSynonymsDoNotApply(): void {
    $this->createSet('tv', 'equivalent', ['tv', 'television'], [], ['status' => FALSE]);
    $this->createSet('other', 'equivalent', ['tv', 'telly'], [], ['index' => 'some_other_index']);
    $this->assertSame([], $this->search('tv'));

    $this->createSet('tv_live', 'equivalent', ['tv', 'television']);
    $this->assertSame([1], $this->search('tv'));
    $this->assertSame([], $this->search('tv', 0, NULL, static function ($query): void {
      $query->setOption(QueryOptions::DISABLE_SYNONYMS, TRUE);
    }));

    // Without the processor on the index, nothing expands.
    $this->index->removeProcessor('search_api_relevance_synonyms');
    $this->index->save();
    $this->assertSame([], $this->search('tv'));
  }

  /**
   * Negated keys are left exactly as typed.
   */
  public function testNegationIsNotExpanded(): void {
    $this->createSet('tv', 'equivalent', ['tv', 'television']);
    // "-tv" excludes only what mentions "tv" literally: nothing here, so the
    // stand stays in the results even though it is a television stand.
    $this->assertSame([1, 3, 5, 7], $this->sorted($this->search('acme -tv')));
    $this->assertSame([3, 5, 7], $this->sorted($this->search('acme -television')));
  }

  /**
   * The expansion budget caps how many terms a query gains.
   */
  public function testExpansionBudget(): void {
    $terms = ['desk'];
    for ($i = 1; $i <= 40; $i++) {
      $terms[] = 'synonym' . $i;
    }
    $this->createSet('big', 'one_way', ['walnut'], $terms);
    $processor = $this->index->getProcessor('search_api_relevance_synonyms');
    $processor->setConfiguration(['max_expansions' => 3] + $processor->getConfiguration());
    $this->index->save();

    // The database backend rewrites the keys in place while searching, so
    // they are captured once the processors are done.
    $captured = NULL;
    $this->container->get('event_dispatcher')->addListener(SearchApiEvents::QUERY_PRE_EXECUTE, static function (QueryPreExecuteEvent $event) use (&$captured): void {
      $captured = $event->getQuery()->getKeys();
    });
    $this->query('walnut')->execute();
    // The original plus three alternatives.
    $this->assertSame([
      '#conjunction' => 'AND',
      ['#conjunction' => 'OR', 'walnut', 'desk', 'synonym1', 'synonym2'],
    ], $captured);
  }

  /**
   * The automatic form is nested on the database backend.
   *
   * Search API Solr servers get alternatives of the whole query instead
   * (SolrBackendTest). The database backend drops words repeated anywhere in
   * the keys, so alternatives cannot work on it: "(acme tv) OR (acme telly)"
   * loses its second "acme" and finds Northwind's telly too. The processor
   * form refuses that combination.
   */
  public function testQueryForms(): void {
    $this->createSet('tv', 'equivalent', ['tv', 'television', 'telly']);
    $this->createSet('phone', 'equivalent', ['cell phone', 'mobile phone']);
    $captured = NULL;
    $this->container->get('event_dispatcher')->addListener(SearchApiEvents::QUERY_PRE_EXECUTE, static function (QueryPreExecuteEvent $event) use (&$captured): void {
      $captured = $event->getQuery()->getKeys();
    });
    $queries = ['acme tv', 'northwind tv remote', 'cell phone case', 'acme -tv', 'tv phone', 'acme mobile phone', 'tv'];
    $found = [];
    $shapes = [];
    foreach ([QuerySynonyms::FORM_AUTO, QuerySynonyms::FORM_NESTED, QuerySynonyms::FORM_ALTERNATIVES] as $form) {
      $processor = $this->index->getProcessor('search_api_relevance_synonyms');
      $processor->setConfiguration(['query_form' => $form] + $processor->getConfiguration());
      $this->index->save();
      foreach ($queries as $keys) {
        $found[$form][$keys] = $this->sorted($this->search($keys));
        $shapes[$form][$keys] = $captured;
      }
    }
    $this->assertSame([
      'acme tv' => [1],
      'northwind tv remote' => [2],
      'cell phone case' => [5],
      'acme -tv' => [1, 3, 5, 7],
      'tv phone' => [],
      'acme mobile phone' => [5],
      'tv' => [1, 2],
    ], $found[QuerySynonyms::FORM_NESTED]);
    $this->assertSame($found[QuerySynonyms::FORM_NESTED], $found[QuerySynonyms::FORM_AUTO]);
    // The backend quirk the form validation guards against.
    $this->assertSame([1, 2], $found[QuerySynonyms::FORM_ALTERNATIVES]['acme tv']);
    $this->assertSame($shapes[QuerySynonyms::FORM_NESTED], $shapes[QuerySynonyms::FORM_AUTO]);

    $this->assertSame([
      '#conjunction' => 'AND',
      0 => 'acme',
      1 => ['#conjunction' => 'OR', 'tv', 'television', 'telly'],
    ], $shapes[QuerySynonyms::FORM_NESTED]['acme tv']);
    $this->assertSame([
      '#conjunction' => 'OR',
      0 => ['#conjunction' => 'AND', 'acme', 'tv'],
      1 => ['#conjunction' => 'AND', 'acme', 'television'],
      2 => ['#conjunction' => 'AND', 'acme', 'telly'],
    ], $shapes[QuerySynonyms::FORM_ALTERNATIVES]['acme tv']);
    // A lone expanded word is read right by every backend, so it is left
    // nested; so are queries nothing was added to.
    $this->assertSame($shapes[QuerySynonyms::FORM_NESTED]['tv'], $shapes[QuerySynonyms::FORM_ALTERNATIVES]['tv']);
    $this->assertSame($shapes[QuerySynonyms::FORM_NESTED]['acme -tv'], $shapes[QuerySynonyms::FORM_ALTERNATIVES]['acme -tv']);
  }

  /**
   * The processor form refuses alternatives on the database backend.
   */
  public function testAlternativesRefusedOnTheDatabaseBackend(): void {
    $processor = $this->index->getProcessor('search_api_relevance_synonyms');
    $this->assertInstanceOf(QuerySynonyms::class, $processor);
    $form = $processor->buildConfigurationForm([], new FormState());
    $this->assertSame(QuerySynonyms::FORM_AUTO, $form['query_form']['#default_value']);
    $refusals = [
      QuerySynonyms::FORM_AUTO => FALSE,
      QuerySynonyms::FORM_NESTED => FALSE,
      QuerySynonyms::FORM_ALTERNATIVES => TRUE,
    ];
    foreach ($refusals as $value => $refused) {
      $form_state = (new FormState())->setValues(['max_expansions' => 20, 'query_form' => $value]);
      $processor->validateConfigurationForm($form, $form_state);
      $this->assertSame($refused, $form_state->hasAnyErrors(), $value);
    }
    // Unknown values are saved as automatic.
    $form_state = (new FormState())->setValues(['max_expansions' => 5, 'query_form' => 'bogus']);
    $processor->submitConfigurationForm($form, $form_state);
    $configuration = $processor->getConfiguration();
    $this->assertSame(5, $configuration['max_expansions']);
    $this->assertSame(QuerySynonyms::FORM_AUTO, $configuration['query_form']);
  }

  /**
   * Alternatives too large for the backend lose synonyms, not the search.
   *
   * Forced on the database backend only to look at the rewritten keys; the
   * results there are not meaningful (see testQueryForms()). The bound is
   * the processor's clause budget, here set low to make it visible.
   */
  public function testAlternativesWithinTheClauseBudget(): void {
    $this->createSet('tv', 'equivalent', ['tv', 'television', 'telly', 'screen', 'goggle box']);
    $processor = $this->index->getProcessor('search_api_relevance_synonyms');
    $max_terms = 100;
    $processor->setConfiguration(['query_form' => QuerySynonyms::FORM_ALTERNATIVES, 'max_clauses' => $max_terms] + $processor->getConfiguration());
    $this->index->save();
    $captured = NULL;
    $this->container->get('event_dispatcher')->addListener(SearchApiEvents::QUERY_PRE_EXECUTE, static function (QueryPreExecuteEvent $event) use (&$captured): void {
      $captured = $event->getQuery()->getKeys();
    });

    // Five words with five alternatives each (3,125 alternatives) do not fit.
    $this->search('tv tv tv tv tv');
    $this->assertIsArray($captured);
    $this->assertSame('OR', $captured['#conjunction']);
    $alternatives = array_filter($captured, 'is_int', ARRAY_FILTER_USE_KEY);
    $terms = array_sum(array_map(static fn (array $branch): int => count($branch) - 1, $alternatives));
    $this->assertLessThanOrEqual($max_terms, $terms);
    $this->assertGreaterThan(1, count($alternatives));

    // Two words with every synonym still fit in full.
    $this->search('tv tv');
    $this->assertCount(1 + 25, $captured);
  }

  /**
   * An overlay evaluates an unsaved set without touching the live map.
   */
  public function testOverlay(): void {
    $overlay = new Overlay([
      'candidate' => [
        'id' => 'candidate',
        'type' => 'equivalent',
        'terms' => ['tv', 'television'],
        'expansions' => [],
        'status' => TRUE,
      ],
    ]);
    $this->assertSame([1], $this->search('tv', 0, NULL, static function ($query) use ($overlay): void {
      $query->setOption(Overlay::QUERY_OPTION, $overlay->toArray());
    }));
    $this->assertSame([], $this->search('tv'));
  }

  /**
   * Queries carry the synonym list cache tag so cached results refresh.
   */
  public function testCacheTag(): void {
    $query = $this->query('desk');
    $query->execute();
    $this->assertInstanceOf(RefinableCacheableDependencyInterface::class, $query);
    $this->assertContains(SynonymRepository::CACHE_TAG, $query->getCacheTags());
  }

  /**
   * Terms are cleaned on save and the set depends on its index.
   */
  public function testEntityCleanupAndDependencies(): void {
    $set = $this->createSet('messy', 'equivalent', ['  TV ', 'tv', '', 'Television  set']);
    $this->assertSame(['TV', 'Television set'], $set->getTerms());
    $this->assertContains('search_api.index.' . self::INDEX_ID, $set->getDependencies()['config']);

    $this->index->delete();
    $this->assertNull(SynonymSet::load('messy'));
  }

  /**
   * Sorts entity IDs.
   *
   * @param list<int> $ids
   *   IDs.
   *
   * @return list<int>
   *   Sorted IDs.
   */
  protected function sorted(array $ids): array {
    sort($ids);
    return $ids;
  }

}
