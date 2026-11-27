<?php

declare(strict_types=1);

namespace Drupal\Tests\search_api_relevance\Unit;

use Drupal\search_api_relevance\Synonym\AlternativeQueries;
use Drupal\Tests\UnitTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;

/**
 * Tests the rewrite of keys trees into alternatives of the whole query.
 */
#[Group('search_api_relevance')]
#[CoversClass(AlternativeQueries::class)]
final class AlternativeQueriesTest extends UnitTestCase {

  /**
   * Only an AND level mixing a group with other terms needs rewriting.
   */
  public function testNeeded(): void {
    $or = ['#conjunction' => 'OR', 'couch', 'sofa'];
    $this->assertTrue(AlternativeQueries::needed(['#conjunction' => 'AND', 'oak', $or]));
    $this->assertTrue(AlternativeQueries::needed(['#conjunction' => 'AND', $or, $or]));
    // Search API's default conjunction is AND.
    $this->assertTrue(AlternativeQueries::needed(['oak', $or]));
    // Deeper down.
    $this->assertTrue(AlternativeQueries::needed(['#conjunction' => 'OR', 'desk', ['#conjunction' => 'AND', 'oak', $or]]));

    // A lone group, plain words, OR levels and exclusions are read right.
    $this->assertFalse(AlternativeQueries::needed(['#conjunction' => 'AND', $or]));
    $this->assertFalse(AlternativeQueries::needed(['#conjunction' => 'AND', 'oak', 'couch']));
    $this->assertFalse(AlternativeQueries::needed(['#conjunction' => 'OR', 'oak', $or]));
    $this->assertFalse(AlternativeQueries::needed(['#conjunction' => 'AND', $or, ['#negation' => TRUE, 'leather']]));
    $this->assertFalse(AlternativeQueries::needed(['#negation' => TRUE, 'oak', $or]));
  }

  /**
   * A word next to a synonym group becomes one alternative per synonym.
   */
  public function testRewrite(): void {
    $keys = ['#conjunction' => 'AND', 'oak', ['#conjunction' => 'OR', 'couch', 'sofa'], 'brown'];
    $this->assertSame([
      '#conjunction' => 'OR',
      0 => ['#conjunction' => 'AND', 'oak', 'couch', 'brown'],
      1 => ['#conjunction' => 'AND', 'oak', 'sofa', 'brown'],
    ], AlternativeQueries::rewrite($keys, 100));
  }

  /**
   * Phrases, exclusions and multi-word originals keep their meaning.
   */
  public function testTermsThatStayWhole(): void {
    $exclusion = ['#negation' => TRUE, '#conjunction' => 'AND', 'leather'];
    $keys = [
      '#conjunction' => 'AND',
      0 => 'oak',
      1 => ['#conjunction' => 'OR', ['#conjunction' => 'AND', 'cell', 'phone'], 'mobile', 'smart phone'],
      2 => $exclusion,
    ];
    $this->assertSame([
      '#conjunction' => 'OR',
      0 => ['#conjunction' => 'AND', 'oak', 'cell', 'phone', $exclusion],
      1 => ['#conjunction' => 'AND', 'oak', 'mobile', $exclusion],
      2 => ['#conjunction' => 'AND', 'oak', 'smart phone', $exclusion],
    ], AlternativeQueries::rewrite($keys, 100));
  }

  /**
   * Equal alternatives are merged; a single one stays a plain AND.
   */
  public function testDuplicates(): void {
    // "couch sofa" with couch = sofa: every alternative is the same pair or
    // a repeated word.
    $group = ['#conjunction' => 'OR', 'couch', 'sofa'];
    $rewritten = AlternativeQueries::rewrite(['#conjunction' => 'AND', $group, $group], 100);
    $this->assertIsArray($rewritten);
    $this->assertCount(5, $rewritten);
    $this->assertSame(
      ['#conjunction' => 'AND', 'oak', 'couch'],
      AlternativeQueries::rewrite(['#conjunction' => 'AND', 'oak', ['#conjunction' => 'OR', 'couch', 'couch']], 100),
    );
  }

  /**
   * A rewrite holding more terms than allowed is refused.
   */
  public function testTermLimit(): void {
    $keys = ['#conjunction' => 'AND', 'oak', ['#conjunction' => 'OR', 'couch', 'sofa', 'settee']];
    // Three alternatives of two terms each.
    $this->assertNotNull(AlternativeQueries::rewrite($keys, 6));
    $this->assertNull(AlternativeQueries::rewrite($keys, 5));
    // Products grow fast: 4 groups of 4 is 256 alternatives of 4 terms.
    $group = ['#conjunction' => 'OR', 'a', 'b', 'c', 'd'];
    $this->assertNull(AlternativeQueries::rewrite(['#conjunction' => 'AND', $group, $group, $group, $group], 1000));
  }

  /**
   * The rewrite matches exactly the same documents as the original.
   *
   * Random trees of words, phrases, AND and OR groups and exclusions are
   * evaluated against every combination of six words.
   */
  public function testSameMeaning(): void {
    mt_srand(20261126);
    $words = ['a', 'b', 'c', 'd', 'e', 'f'];
    $documents = [];
    for ($mask = 0; $mask < 2 ** count($words); $mask++) {
      $documents[] = array_values(array_filter($words, static fn (string $word, int $i): bool => (bool) ($mask & (1 << $i)), ARRAY_FILTER_USE_BOTH));
    }
    for ($n = 0; $n < 300; $n++) {
      $tree = $this->randomTree($words, 3);
      $rewritten = AlternativeQueries::rewrite($tree, 10000);
      $this->assertIsArray($rewritten);
      $this->assertFalse(AlternativeQueries::needed($rewritten), json_encode($rewritten) ?: '');
      foreach ($documents as $document) {
        $this->assertSame(
          self::evaluate($tree, $document),
          self::evaluate($rewritten, $document),
          sprintf('%s on [%s]', json_encode($tree), implode(' ', $document)),
        );
      }
    }
  }

  /**
   * Builds a random keys tree.
   *
   * @param list<string> $words
   *   The vocabulary.
   * @param int $depth
   *   How deep groups may nest.
   *
   * @return array<int|string, mixed>
   *   A keys group.
   */
  private function randomTree(array $words, int $depth): array {
    $group = ['#conjunction' => mt_rand(0, 2) === 0 ? 'OR' : 'AND'];
    if ($depth < 3 && mt_rand(0, 4) === 0) {
      $group['#negation'] = TRUE;
    }
    $children = mt_rand(1, 3);
    for ($i = 0; $i < $children; $i++) {
      $roll = mt_rand(0, 9);
      if ($depth > 0 && $roll < 4) {
        $group[] = $this->randomTree($words, $depth - 1);
      }
      elseif ($roll === 4) {
        $group[] = $words[mt_rand(0, 5)] . ' ' . $words[mt_rand(0, 5)];
      }
      else {
        $group[] = $words[mt_rand(0, 5)];
      }
    }
    return $group;
  }

  /**
   * Evaluates keys against a document made of words.
   *
   * A phrase matches when all its words are present; word order does not
   * matter to the rewrite, which never splits a phrase.
   *
   * @param mixed $node
   *   A key or a group.
   * @param list<string> $document
   *   The document's words.
   */
  private static function evaluate(mixed $node, array $document): bool {
    if (!is_array($node)) {
      return array_diff(explode(' ', (string) $node), $document) === [];
    }
    $or = strtoupper((string) ($node['#conjunction'] ?? 'AND')) === 'OR';
    $result = !$or;
    foreach ($node as $key => $child) {
      if (is_string($key) && str_starts_with($key, '#')) {
        continue;
      }
      $result = $or ? ($result || self::evaluate($child, $document)) : ($result && self::evaluate($child, $document));
    }
    return empty($node['#negation']) ? $result : !$result;
  }

}
