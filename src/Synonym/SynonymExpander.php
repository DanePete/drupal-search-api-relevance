<?php

declare(strict_types=1);

namespace Drupal\search_api_relevance\Synonym;

use Drupal\search_api_relevance\Text\KeysNormalizer;

/**
 * Rewrites a parsed keys tree so matched terms also find their synonyms.
 *
 * Expansion happens on Search API's parsed keys, not on a backend's query
 * syntax, so the same rewrite works on the database backend, Solr and any
 * other backend that understands nested '#conjunction' groups. A matched
 * term T with alternatives A and B becomes the group (T OR A OR B); a
 * multi-word alternative is passed as one key, which backends treat as a
 * phrase.
 *
 * Deliberately not expanded:
 * - negated groups ("-tv", "NOT tv"), so exclusions stay exactly as typed;
 * - part of a quoted phrase (only a whole phrase that equals a term);
 * - keys given as a plain string (the "direct" parse mode hands its syntax
 *   to the backend untouched, and rewriting it could break that syntax).
 */
final class SynonymExpander {

  public function __construct(
    private readonly KeysNormalizer $normalizer = new KeysNormalizer(),
  ) {}

  /**
   * Expands parsed keys.
   *
   * @param array<int|string, mixed> $keys
   *   Parsed keys, as returned by a parse mode plugin.
   * @param \Drupal\search_api_relevance\Synonym\SynonymMap $map
   *   The synonyms.
   * @param int $max_expansions
   *   The most alternative terms that may be added to the whole query; keeps
   *   a huge synonym list from turning one search into hundreds of clauses.
   *
   * @return array{keys: array<int|string, mixed>, added: int}
   *   The rewritten keys and the number of alternatives added.
   */
  public function expand(array $keys, SynonymMap $map, int $max_expansions): array {
    $budget = max(0, $max_expansions);
    if ($map->isEmpty() || $budget === 0) {
      return ['keys' => $keys, 'added' => 0];
    }
    $added = 0;
    $result = $this->expandGroup($keys, $map, $budget, $added);
    return ['keys' => $result, 'added' => $added];
  }

  /**
   * Expands one group of the keys tree.
   *
   * @param array<int|string, mixed> $group
   *   The group.
   * @param \Drupal\search_api_relevance\Synonym\SynonymMap $map
   *   The synonyms.
   * @param int $budget
   *   Remaining alternatives that may be added.
   * @param int $added
   *   Alternatives added so far.
   *
   * @return array<int|string, mixed>
   *   The rewritten group.
   */
  private function expandGroup(array $group, SynonymMap $map, int &$budget, int &$added): array {
    if (!empty($group['#negation'])) {
      return $group;
    }
    $conjunction = isset($group['#conjunction']) && strtoupper((string) $group['#conjunction']) === 'OR' ? 'OR' : 'AND';

    $properties = [];
    $children = [];
    foreach ($group as $key => $value) {
      if (is_string($key) && str_starts_with($key, '#')) {
        $properties[$key] = $value;
      }
      else {
        $children[] = $value;
      }
    }

    $output = $properties;
    $count = count($children);
    $i = 0;
    while ($i < $count) {
      $child = $children[$i];
      if (is_array($child)) {
        $output[] = $this->expandGroup($child, $map, $budget, $added);
        $i++;
        continue;
      }
      if (!is_scalar($child) || $budget <= 0) {
        $output[] = $child;
        $i++;
        continue;
      }

      $text = (string) $child;
      $normalized = $this->normalizer->normalizeText($text);
      if ($normalized === '') {
        $output[] = $child;
        $i++;
        continue;
      }

      if (str_contains($normalized, ' ')) {
        // A quoted phrase: only the whole phrase can match.
        $words = $this->normalizer->words($normalized);
        $match = $map->match($words, 0);
        if ($match !== NULL && $match['length'] === count($words)) {
          $output[] = $this->alternativesGroup($child, $match['alternatives'], $normalized, $budget, $added);
        }
        else {
          $output[] = $child;
        }
        $i++;
        continue;
      }

      // A run of single words: try the longest term starting here.
      $run = [];
      for ($j = $i; $j < $count; $j++) {
        if (!is_scalar($children[$j])) {
          break;
        }
        $word = $this->normalizer->normalizeText((string) $children[$j]);
        if ($word === '' || str_contains($word, ' ')) {
          break;
        }
        $run[] = $word;
      }
      $match = $map->match($run, 0);
      if ($match === NULL) {
        $output[] = $child;
        $i++;
        continue;
      }
      $length = $match['length'];
      if ($length === 1) {
        $original = $child;
      }
      else {
        // Keep the typed words together with the parent's conjunction, so
        // "cell phone" still means what it meant, then add the alternatives.
        $original = ['#conjunction' => $conjunction];
        for ($k = $i; $k < $i + $length; $k++) {
          $original[] = $children[$k];
        }
      }
      $output[] = $this->alternativesGroup($original, $match['alternatives'], implode(' ', array_slice($run, 0, $length)), $budget, $added);
      $i += $length;
    }
    return $output;
  }

  /**
   * Builds "(original OR alternative OR ...)" within the remaining budget.
   *
   * @param mixed $original
   *   The original key or group.
   * @param list<string> $alternatives
   *   Normalized alternatives.
   * @param string $normalized_original
   *   The normalized original, never repeated as its own alternative.
   * @param int $budget
   *   Remaining alternatives that may be added.
   * @param int $added
   *   Alternatives added so far.
   *
   * @return mixed
   *   The OR group, or the original when nothing could be added.
   */
  private function alternativesGroup(mixed $original, array $alternatives, string $normalized_original, int &$budget, int &$added): mixed {
    $group = ['#conjunction' => 'OR', $original];
    foreach ($alternatives as $alternative) {
      if ($budget <= 0) {
        break;
      }
      if ($alternative === $normalized_original) {
        continue;
      }
      $group[] = $alternative;
      $budget--;
      $added++;
    }
    return count($group) > 2 ? $group : $original;
  }

}
