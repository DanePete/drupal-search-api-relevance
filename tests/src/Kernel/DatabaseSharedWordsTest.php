<?php

declare(strict_types=1);

namespace Drupal\Tests\search_api_relevance\Kernel;

use Drupal\search_api_relevance\Entity\SynonymSet;
use Drupal\search_api_relevance\Plugin\search_api\processor\QuerySynonyms;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests synonyms that share a word with the query on the database backend.
 *
 * Search API Database drops every word it has already seen anywhere in the
 * keys, across OR branches, so "cell phone" with the alternative "mobile
 * phone" lost its second "phone" and found anything with "mobile" (the
 * review's finding M1). The fixtures include items that hold only one of the
 * words, which is what makes that visible.
 */
#[Group('search_api_relevance')]
#[CoversClass(QuerySynonyms::class)]
#[RunTestsInSeparateProcesses]
final class DatabaseSharedWordsTest extends RelevanceKernelTestBase {

  /**
   * Indexes the fixture with a phrase setting.
   *
   * @param string $phrase
   *   The server's phrase indexing: 'bigram' or 'disabled'.
   */
  protected function indexWith(string $phrase): void {
    $server = $this->index->getServerInstance();
    $server->setBackendConfig(['phrase' => $phrase] + $server->getBackendConfig());
    $server->save();
    $this->addItems([
      1 => 'Acme cell phone case',
      2 => 'Northwind mobile phone holder',
      3 => 'Acme mobile home insurance',
      4 => 'Northwind cell tower map',
      5 => 'Acme laptop sleeve',
      6 => 'Northwind laptop stand',
      7 => 'Acme notebook cover',
      8 => 'Northwind notebook paper',
    ]);
  }

  /**
   * Saves a synonym set.
   *
   * @param string $id
   *   The machine name.
   * @param list<string> $terms
   *   The terms.
   * @param list<string> $expansions
   *   The expansions of a one-way set.
   */
  protected function createSet(string $id, array $terms, array $expansions = []): void {
    SynonymSet::create([
      'id' => $id,
      'label' => $id,
      'index' => self::INDEX_ID,
      'type' => $expansions === [] ? 'equivalent' : 'one_way',
      'terms' => $terms,
      'expansions' => $expansions,
    ])->save();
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

  /**
   * A multi-word set whose terms share a word finds only what it should.
   */
  #[DataProvider('providerPhraseSettings')]
  public function testTermsSharingWord(string $phrase): void {
    $this->indexWith($phrase);
    // Controls: without the set each phrase finds its own item.
    $this->assertSame([1], $this->search('cell phone'));
    $this->assertSame([2], $this->search('mobile phone'));

    $this->createSet('phone', ['cell phone', 'mobile phone']);
    $this->assertSame([1, 2], $this->sorted($this->search('cell phone')), 'Not "mobile home insurance".');
    $this->assertSame([1, 2], $this->sorted($this->search('mobile phone')), 'Not "cell tower map".');
    // Other typed words still bind.
    $this->assertSame([1], $this->search('acme cell phone'));
  }

  /**
   * Provides the server's phrase settings.
   *
   * @return array<string, array{string}>
   *   Cases.
   */
  public static function providerPhraseSettings(): array {
    return ['phrases as pairs' => ['bigram'], 'phrases as single words' => ['disabled']];
  }

  /**
   * A synonym of a word the visitor typed as well adds nothing, not too much.
   */
  #[DataProvider('providerPhraseSettings')]
  public function testSynonymOfOtherTypedWord(string $phrase): void {
    $this->indexWith($phrase);
    $this->createSet('laptop', ['laptop'], ['notebook']);
    // (laptop OR notebook) AND notebook is "notebook": the laptop items are
    // not found, the backend must not widen it to "laptop OR notebook".
    $this->assertSame([7, 8], $this->sorted($this->search('laptop notebook')));
    $this->assertSame([5, 6, 7, 8], $this->sorted($this->search('laptop')));
  }

  /**
   * An alternative that contains the typed word is covered by it.
   */
  #[DataProvider('providerPhraseSettings')]
  public function testAlternativeContainingTheTypedWord(string $phrase): void {
    $this->indexWith($phrase);
    $this->createSet('phone', ['phone'], ['cell phone']);
    // "phone OR (cell AND phone)" is "phone": the second "phone" is the
    // word the backend would drop, leaving "cell" alone.
    $this->assertSame([1, 2], $this->sorted($this->search('phone')));
  }

}
