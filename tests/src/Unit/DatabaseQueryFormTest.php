<?php

declare(strict_types=1);

namespace Drupal\Tests\search_api_relevance\Unit;

use Drupal\search_api_relevance\Synonym\AlternativeQueries;
use Drupal\search_api_relevance\Synonym\SynonymExpander;
use Drupal\search_api_relevance\Synonym\SynonymMap;
use Drupal\search_api_relevance\Text\KeysNormalizer;
use Drupal\Tests\UnitTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;

/**
 * Tests the query form for the database backend against its duplicate rule.
 *
 * Search API Database removes every word it has already seen anywhere in the
 * keys ("eliminateDuplicates"), across OR branches and up into the parent.
 * The tests carry a copy of that rule and check that what the processor sends
 * means the same after the backend has applied it (the review's finding M1).
 */
#[Group('search_api_relevance')]
#[CoversClass(AlternativeQueries::class)]
final class DatabaseQueryFormTest extends UnitTestCase {

  /**
   * Splits a key like the backend with the given phrase setting.
   *
   * @return list<string>
   *   Tokens.
   */
  private static function tokens(string $key, string $phrase): array {
    $words = array_values(array_filter(preg_split('/[^\p{L}\p{N}]+/u', mb_strtolower($key)) ?: [], static fn (string $word): bool => $word !== ''));
    if ($phrase !== 'bigram' || count($words) < 2) {
      return $words;
    }
    $pairs = [];
    for ($i = 0; $i < count($words) - 1; $i++) {
      $pairs[] = $words[$i] . ' ' . $words[$i + 1];
    }
    return $pairs;
  }

  /**
   * Applies the backend's phrase split and duplicate elimination.
   *
   * Mirrors Database::splitKeys() and ::eliminateDuplicates().
   *
   * @param mixed $node
   *   A key or a group.
   * @param string $phrase
   *   One of 'disabled' or 'bigram'.
   * @param array<string, bool> $seen
   *   Words met so far, shared by the whole tree.
   *
   * @return mixed
   *   The keys the backend searches for; NULL when nothing is left.
   */
  private static function backendKeys(mixed $node, string $phrase, array &$seen): mixed {
    if (!is_array($node)) {
      $tokens = self::tokens((string) $node, $phrase);
      $kept = [];
      foreach ($tokens as $token) {
        if (!isset($seen[$token])) {
          $seen[$token] = TRUE;
          $kept[] = $token;
        }
      }
      return match (count($kept)) {
        0 => NULL,
        1 => $kept[0],
        default => ['#conjunction' => 'AND'] + $kept,
      };
    }
    $group = [];
    foreach ($node as $key => $child) {
      if (is_string($key) && str_starts_with($key, '#')) {
        $group[$key] = $child;
        continue;
      }
      $result = self::backendKeys($child, $phrase, $seen);
      if ($result !== NULL) {
        $group[] = $result;
      }
    }
    return $group;
  }

  /**
   * Evaluates keys against a document made of tokens.
   *
   * @param mixed $node
   *   A key or a group.
   * @param list<string> $document
   *   The document's words.
   * @param string $phrase
   *   Either 'disabled' or 'bigram'.
   */
  private static function evaluate(mixed $node, array $document, string $phrase): bool {
    if (!is_array($node)) {
      // A document holds words; a pair matches when both words are there.
      return array_diff(explode(' ', (string) $node), $document) === [];
    }
    $or = strtoupper((string) ($node['#conjunction'] ?? 'AND')) === 'OR';
    $result = !$or;
    $count = 0;
    foreach ($node as $key => $child) {
      if (is_string($key) && str_starts_with($key, '#')) {
        continue;
      }
      $count++;
      $value = self::evaluate($child, $document, $phrase);
      $result = $or ? ($result || $value) : ($result && $value);
    }
    if ($count === 0) {
      // A group with nothing left matches nothing, as the backend drops it.
      $result = FALSE;
    }
    return empty($node['#negation']) ? $result : !$result;
  }

  /**
   * Evaluates an expanded keys tree as written, the meaning to preserve.
   *
   * @param mixed $node
   *   A key or a group.
   * @param list<string> $document
   *   The document's words.
   */
  private static function meaning(mixed $node, array $document): bool {
    if (!is_array($node)) {
      return array_diff(explode(' ', mb_strtolower((string) $node)), $document) === [];
    }
    $or = strtoupper((string) ($node['#conjunction'] ?? 'AND')) === 'OR';
    $result = !$or;
    foreach ($node as $key => $child) {
      if (is_string($key) && str_starts_with($key, '#')) {
        continue;
      }
      $value = self::meaning($child, $document);
      $result = $or ? ($result || $value) : ($result && $value);
    }
    return empty($node['#negation']) ? $result : !$result;
  }

  /**
   * Builds a map from definitions.
   *
   * @param list<array<string, mixed>> $definitions
   *   Synonym set definitions.
   */
  private static function map(array $definitions): SynonymMap {
    return SynonymMap::fromDefinitions($definitions, new KeysNormalizer());
  }

  /**
   * Expands a typed query and shapes it as the processor does for the DB.
   *
   * @param array<int|string, mixed> $typed
   *   The typed keys.
   * @param \Drupal\search_api_relevance\Synonym\SynonymMap $map
   *   The synonyms.
   * @param string $phrase
   *   Either 'disabled' or 'bigram'.
   *
   * @return array{nested: array<int|string, mixed>, sent: array<int|string, mixed>|null}
   *   The nested expansion (the meaning) and what is sent, NULL when the
   *   expansion cannot be sent safely.
   */
  private static function shape(array $typed, SynonymMap $map, string $phrase): array {
    $nested = (new SynonymExpander())->expand($typed, $map, 100)['keys'];
    $tokenize = static fn (string $key): array => self::tokens($key, $phrase);
    $split = $phrase === 'bigram' ? NULL : $tokenize;
    $sent = AlternativeQueries::repeatsOnly($nested, $tokenize) ? $nested : AlternativeQueries::factored($nested, $tokenize, $split);
    return ['nested' => $nested, 'sent' => $sent];
  }

  /**
   * Provides the review's three failing cases and their neighbors.
   *
   * @return array<string, array{string, string, list<array<string, mixed>>, list<string>}>
   *   Cases: phrase setting, typed query, sets, and the words a matching
   *   document may hold.
   */
  public static function providerCases(): array {
    $phone = [['type' => 'equivalent', 'terms' => ['cell phone', 'mobile phone']]];
    $laptop = [['type' => 'one_way', 'terms' => ['laptop'], 'expansions' => ['notebook']]];
    $phone_one_way = [['type' => 'one_way', 'terms' => ['phone'], 'expansions' => ['cell phone']]];
    return [
      'cell phone, phrases disabled' => ['disabled', 'cell phone', $phone, []],
      'mobile phone, phrases disabled' => ['disabled', 'mobile phone', $phone, []],
      'cell phone, bigram' => ['bigram', 'cell phone', $phone, []],
      'laptop notebook, bigram' => ['bigram', 'laptop notebook', $laptop, []],
      'laptop notebook, disabled' => ['disabled', 'laptop notebook', $laptop, []],
      'word shared with an alternative' => ['disabled', 'phone', $phone_one_way, []],
    ];
  }

  /**
   * What the backend searches for means what the visitor meant.
   *
   * @param string $phrase
   *   The server's phrase setting.
   * @param string $typed
   *   The typed query.
   * @param list<array<string, mixed>> $definitions
   *   The synonym sets.
   * @param list<string> $unused
   *   Unused.
   */
  #[DataProvider('providerCases')]
  public function testBackendMeaning(string $phrase, string $typed, array $definitions, array $unused): void {
    $words = ['cell', 'mobile', 'phone', 'laptop', 'notebook'];
    $typed_keys = ['#conjunction' => 'AND'] + array_map('strval', explode(' ', $typed));
    $shaped = self::shape($typed_keys, self::map($definitions), $phrase);
    if ($shaped['sent'] === NULL) {
      // Refusing to expand is allowed; a wrong answer is not.
      $this->addToAssertionCount(1);
      return;
    }
    $seen = [];
    $backend = self::backendKeys($shaped['sent'], $phrase, $seen);
    for ($mask = 0; $mask < 2 ** count($words); $mask++) {
      $document = array_values(array_filter($words, static fn (string $word, int $i): bool => (bool) ($mask & (1 << $i)), ARRAY_FILTER_USE_BOTH));
      $this->assertSame(
        self::meaning($shaped['nested'], $document),
        self::evaluate($backend, $document, $phrase),
        sprintf('%s [%s] on [%s]: %s', $typed, $phrase, implode(' ', $document), json_encode($shaped['sent'])),
      );
    }
  }

  /**
   * The canonical example is still expanded where it can be done safely.
   */
  public function testMultiWordSetIsKeptWhenWordsFactorOut(): void {
    $map = self::map([['type' => 'equivalent', 'terms' => ['cell phone', 'mobile phone']]]);
    $bigram = self::shape(['#conjunction' => 'AND', 'cell', 'phone'], $map, 'bigram');
    $this->assertNotNull($bigram['sent'], 'Bigram pairs are different tokens, so nothing is dropped.');
    // With single words the shared "phone" is factored out.
    $disabled = self::shape(['#conjunction' => 'AND', 'cell', 'phone'], $map, 'disabled');
    $this->assertSame(
      ['#conjunction' => 'AND', 'phone', ['#conjunction' => 'OR', 'cell', 'mobile']],
      $disabled['sent'],
    );
  }

  /**
   * Random queries and sets: nothing sent ever changes meaning.
   */
  public function testRandomQueriesKeepTheirMeaning(): void {
    mt_srand(20261127);
    $vocabulary = ['a', 'b', 'c', 'd', 'e'];
    $documents = [];
    for ($mask = 0; $mask < 2 ** count($vocabulary); $mask++) {
      $documents[] = array_values(array_filter($vocabulary, static fn (string $word, int $i): bool => (bool) ($mask & (1 << $i)), ARRAY_FILTER_USE_BOTH));
    }
    $sent = 0;
    $refused = 0;
    foreach (['disabled', 'bigram'] as $phrase) {
      for ($n = 0; $n < 400; $n++) {
        $definitions = [];
        for ($i = 0, $sets = mt_rand(1, 3); $i < $sets; $i++) {
          $terms = [];
          for ($t = 0, $count = mt_rand(2, 3); $t < $count; $t++) {
            $terms[] = implode(' ', array_map(static fn (): string => $vocabulary[mt_rand(0, 4)], range(1, mt_rand(1, 2))));
          }
          $definitions[] = mt_rand(0, 1)
            ? ['type' => 'equivalent', 'terms' => $terms]
            : ['type' => 'one_way', 'terms' => [$terms[0]], 'expansions' => array_slice($terms, 1)];
        }
        $typed = ['#conjunction' => 'AND'];
        for ($w = 0, $count = mt_rand(1, 3); $w < $count; $w++) {
          $typed[] = $vocabulary[mt_rand(0, 4)];
        }
        $shaped = self::shape($typed, self::map($definitions), $phrase);
        if ($shaped['sent'] === NULL) {
          $refused++;
          continue;
        }
        $sent++;
        $seen = [];
        $backend = self::backendKeys($shaped['sent'], $phrase, $seen);
        foreach ($documents as $document) {
          $this->assertSame(
            self::meaning($shaped['nested'], $document),
            self::evaluate($backend, $document, $phrase),
            sprintf('%s: %s with %s on [%s] sent %s', $phrase, json_encode($typed), json_encode($definitions), implode(' ', $document), json_encode($shaped['sent'])),
          );
        }
      }
    }
    $this->assertGreaterThan(200, $sent, 'Most expansions can be sent safely.');
    $this->assertGreaterThan(0, $refused, 'Some are refused rather than sent wrong.');
  }

  /**
   * The nested form really is wrong on the backend (the control).
   */
  public function testNestedFormLosesWordsOnTheBackend(): void {
    $map = self::map([['type' => 'equivalent', 'terms' => ['cell phone', 'mobile phone']]]);
    $nested = (new SynonymExpander())->expand(['#conjunction' => 'AND', 'cell', 'phone'], $map, 100)['keys'];
    $seen = [];
    $backend = self::backendKeys($nested, 'disabled', $seen);
    // A document with "mobile" but no "phone" is found: the bug.
    $this->assertTrue(self::evaluate($backend, ['mobile'], 'disabled'));
    $this->assertFalse(self::meaning($nested, ['mobile']));
  }

}
