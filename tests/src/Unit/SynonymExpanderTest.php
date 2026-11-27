<?php

declare(strict_types=1);

namespace Drupal\Tests\search_api_relevance\Unit;

use Drupal\search_api_relevance\Synonym\SynonymExpander;
use Drupal\search_api_relevance\Synonym\SynonymMap;
use Drupal\search_api_relevance\Text\KeysNormalizer;
use Drupal\Tests\UnitTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;

/**
 * Tests the rewrite of parsed keys trees.
 */
#[Group('search_api_relevance')]
#[CoversClass(SynonymExpander::class)]
#[CoversClass(SynonymMap::class)]
final class SynonymExpanderTest extends UnitTestCase {

  /**
   * Builds a map from definitions.
   *
   * @param list<array<string, mixed>> $definitions
   *   Synonym set definitions.
   */
  private function map(array $definitions): SynonymMap {
    return SynonymMap::fromDefinitions($definitions, new KeysNormalizer());
  }

  /**
   * Expands keys.
   *
   * @param array<int|string, mixed> $keys
   *   Parsed keys.
   * @param \Drupal\search_api_relevance\Synonym\SynonymMap $map
   *   The map.
   * @param int $budget
   *   The expansion budget.
   *
   * @return array{keys: array<int|string, mixed>, added: int}
   *   The result.
   */
  private function expand(array $keys, SynonymMap $map, int $budget = 20): array {
    return (new SynonymExpander())->expand($keys, $map, $budget);
  }

  /**
   * Single words in an equivalent set.
   */
  public function testEquivalent(): void {
    $map = $this->map([['type' => 'equivalent', 'terms' => ['TV', 'Television', 'telly']]]);
    $result = $this->expand(['#conjunction' => 'AND', 'Stand', 'TV'], $map);
    $this->assertSame([
      '#conjunction' => 'AND',
      0 => 'Stand',
      1 => ['#conjunction' => 'OR', 'TV', 'television', 'telly'],
    ], $result['keys']);
    $this->assertSame(2, $result['added']);
  }

  /**
   * One-way sets expand their terms only.
   */
  public function testOneWay(): void {
    $map = $this->map([
      ['type' => 'one_way', 'terms' => ['laptop', 'lap top'], 'expansions' => ['notebook', 'laptop']],
    ]);
    $this->assertSame([
      '#conjunction' => 'AND',
      0 => ['#conjunction' => 'OR', 'laptop', 'notebook'],
    ], $this->expand(['#conjunction' => 'AND', 'laptop'], $map)['keys']);
    $this->assertSame([
      '#conjunction' => 'AND',
      0 => 'notebook',
    ], $this->expand(['#conjunction' => 'AND', 'notebook'], $map)['keys']);
    // A multi-word trigger keeps its typed words together.
    $this->assertSame([
      '#conjunction' => 'AND',
      0 => ['#conjunction' => 'OR', ['#conjunction' => 'AND', 'lap', 'top'], 'notebook', 'laptop'],
    ], $this->expand(['#conjunction' => 'AND', 'lap', 'top'], $map)['keys']);
  }

  /**
   * The longest term wins, and matching resumes after it.
   */
  public function testLongestMatch(): void {
    $map = $this->map([
      ['type' => 'equivalent', 'terms' => ['phone', 'handset']],
      ['type' => 'equivalent', 'terms' => ['cell phone', 'mobile phone']],
    ]);
    $result = $this->expand(['#conjunction' => 'AND', 'cell', 'phone', 'case', 'phone'], $map);
    $this->assertSame([
      '#conjunction' => 'AND',
      0 => ['#conjunction' => 'OR', ['#conjunction' => 'AND', 'cell', 'phone'], 'mobile phone'],
      1 => 'case',
      2 => ['#conjunction' => 'OR', 'phone', 'handset'],
    ], $result['keys']);
  }

  /**
   * Phrases match only as a whole; negations and direct keys never change.
   */
  public function testWhatIsLeftAlone(): void {
    $map = $this->map([['type' => 'equivalent', 'terms' => ['tv', 'television', 'big tv']]]);
    // A whole phrase that equals a term.
    $this->assertSame([
      '#conjunction' => 'AND',
      0 => ['#conjunction' => 'OR', 'big tv', 'tv', 'television'],
    ], $this->expand(['#conjunction' => 'AND', 'big tv'], $map)['keys']);
    // A phrase that merely contains a term.
    $this->assertSame([
      '#conjunction' => 'AND',
      0 => 'tv stand',
    ], $this->expand(['#conjunction' => 'AND', 'tv stand'], $map)['keys']);
    // A negated group.
    $negated = ['#conjunction' => 'AND', 'stand', ['#negation' => TRUE, '#conjunction' => 'AND', 'tv']];
    $this->assertSame($negated, $this->expand($negated, $map)['keys']);
    // Nested groups from the complex parse mode are expanded inside.
    $nested = ['#conjunction' => 'OR', ['#conjunction' => 'AND', 'tv', 'stand'], 'desk'];
    $this->assertSame([
      '#conjunction' => 'OR',
      0 => ['#conjunction' => 'AND', ['#conjunction' => 'OR', 'tv', 'television', 'big tv'], 'stand'],
      1 => 'desk',
    ], $this->expand($nested, $map)['keys']);
  }

  /**
   * The budget limits alternatives across the whole query.
   */
  public function testBudget(): void {
    $map = $this->map([
      ['type' => 'one_way', 'terms' => ['a'], 'expansions' => ['a1', 'a2', 'a3']],
      ['type' => 'one_way', 'terms' => ['b'], 'expansions' => ['b1', 'b2']],
    ]);
    $result = $this->expand(['#conjunction' => 'AND', 'a', 'b'], $map, 4);
    $this->assertSame([
      '#conjunction' => 'AND',
      0 => ['#conjunction' => 'OR', 'a', 'a1', 'a2', 'a3'],
      1 => ['#conjunction' => 'OR', 'b', 'b1'],
    ], $result['keys']);
    $this->assertSame(4, $result['added']);
    $this->assertSame(['#conjunction' => 'AND', 'a'], $this->expand(['#conjunction' => 'AND', 'a'], $map, 0)['keys']);
  }

  /**
   * Overlapping sets merge; disabled and empty sets are ignored.
   */
  public function testMapBuilding(): void {
    $map = $this->map([
      ['type' => 'equivalent', 'terms' => ['sofa', 'couch']],
      ['type' => 'equivalent', 'terms' => ['couch', 'settee']],
      ['type' => 'equivalent', 'terms' => ['sofa', 'divan'], 'status' => FALSE],
      ['type' => 'equivalent', 'terms' => []],
      ['type' => 'one_way', 'terms' => ['1080'], 'expansions' => ['full hd']],
    ]);
    $this->assertSame(['length' => 1, 'alternatives' => ['sofa', 'settee']], $map->match(['couch'], 0));
    $this->assertSame(['length' => 1, 'alternatives' => ['couch']], $map->match(['sofa'], 0));
    // Numeric terms survive PHP's integer array keys.
    $this->assertSame(['length' => 1, 'alternatives' => ['full hd']], $map->match(['1080'], 0));
    $this->assertNull($map->match(['divan'], 0));
    $this->assertNull($map->match([], 0));

    $rebuilt = SynonymMap::fromArray($map->toArray());
    $this->assertEquals($map->match(['couch'], 0), $rebuilt->match(['couch'], 0));
    $this->assertTrue($this->map([])->isEmpty());
  }

  /**
   * A map with ten thousand sets still expands quickly.
   */
  public function testLargeMap(): void {
    $definitions = [];
    for ($i = 0; $i < 10000; $i++) {
      $definitions[] = ['type' => 'equivalent', 'terms' => ["term$i", "alias$i", "other words $i"]];
    }
    $start = microtime(TRUE);
    $map = $this->map($definitions);
    $built = microtime(TRUE) - $start;
    $start = microtime(TRUE);
    for ($i = 0; $i < 1000; $i++) {
      $this->expand(['#conjunction' => 'AND', 'red', "term$i", 'chair'], $map);
    }
    $per_query = (microtime(TRUE) - $start) / 1000;
    // Budgets with a wide margin for slow CI machines: building happens once
    // per cache miss, expanding once per search.
    $this->assertLessThan(2.0, $built);
    $this->assertLessThan(0.002, $per_query);
  }

  /**
   * A longer term wins over a shorter one that starts with the same word.
   *
   * With {phone, telephone} and {phone case, cover}, "phone case" is the
   * accessory, not the device with a stray word after it.
   */
  public function testLongestTermWins(): void {
    $map = $this->map([
      ['type' => 'equivalent', 'terms' => ['phone', 'telephone']],
      ['type' => 'equivalent', 'terms' => ['phone case', 'cover']],
    ]);
    $this->assertSame([
      '#conjunction' => 'AND',
      0 => ['#conjunction' => 'OR', ['#conjunction' => 'AND', 'phone', 'case'], 'cover'],
    ], $this->expand(['#conjunction' => 'AND', 'phone', 'case'], $map)['keys']);
    // Without the second word the short term applies.
    $this->assertSame([
      '#conjunction' => 'AND',
      0 => ['#conjunction' => 'OR', 'phone', 'telephone'],
    ], $this->expand(['#conjunction' => 'AND', 'phone'], $map)['keys']);
  }

}
