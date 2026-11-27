<?php

declare(strict_types=1);

namespace Drupal\search_api_relevance\Synonym;

use Drupal\search_api_relevance\Entity\SynonymSetInterface;
use Drupal\search_api_relevance\Text\KeysNormalizer;

/**
 * A compiled lookup from normalized terms to their alternatives.
 *
 * Built once per index from every enabled synonym set and cached, so a query
 * pays for a few array lookups, never for loading config entities.
 */
final class SynonymMap {

  /**
   * Entries keyed by first word, longest phrase first.
   *
   * @param array<string, list<array{words: list<string>, alternatives: list<string>}>> $entries
   *   The entries.
   */
  private function __construct(
    private readonly array $entries,
  ) {}

  /**
   * Builds a map from synonym set definitions.
   *
   * @param iterable<array{type?: string, terms?: list<string>, expansions?: list<string>, status?: bool}> $definitions
   *   Definitions as returned by SynonymSetInterface::toDefinition().
   * @param \Drupal\search_api_relevance\Text\KeysNormalizer $normalizer
   *   The normalizer, so terms compare like query keys.
   */
  public static function fromDefinitions(iterable $definitions, KeysNormalizer $normalizer): self {
    // Alternatives keyed by the normalized term, merged across sets.
    $alternatives = [];
    foreach ($definitions as $definition) {
      if (isset($definition['status']) && !$definition['status']) {
        continue;
      }
      $terms = self::normalizeList($definition['terms'] ?? [], $normalizer);
      if ($terms === []) {
        continue;
      }
      if (($definition['type'] ?? '') === SynonymSetInterface::TYPE_ONE_WAY) {
        $expansions = self::normalizeList($definition['expansions'] ?? [], $normalizer);
        foreach ($terms as $term) {
          self::merge($alternatives, $term, $expansions);
        }
      }
      else {
        foreach ($terms as $term) {
          self::merge($alternatives, $term, $terms);
        }
      }
    }

    $entries = [];
    foreach ($alternatives as $term => $list) {
      $words = $normalizer->words((string) $term);
      $entries[$words[0]][] = ['words' => $words, 'alternatives' => $list];
    }
    foreach ($entries as &$candidates) {
      usort($candidates, static fn (array $a, array $b): int => count($b['words']) <=> count($a['words']));
    }
    return new self($entries);
  }

  /**
   * Rebuilds a map from its cached array form.
   *
   * @param array<string, list<array{words: list<string>, alternatives: list<string>}>> $entries
   *   The value returned by toArray().
   */
  public static function fromArray(array $entries): self {
    return new self($entries);
  }

  /**
   * Returns the map in a form suitable for the cache.
   *
   * @return array<string, list<array{words: list<string>, alternatives: list<string>}>>
   *   The entries.
   */
  public function toArray(): array {
    return $this->entries;
  }

  /**
   * Whether the map has no entries.
   */
  public function isEmpty(): bool {
    return $this->entries === [];
  }

  /**
   * Finds the longest term starting at a position in a word sequence.
   *
   * @param list<string> $words
   *   Normalized words.
   * @param int $start
   *   The position to match at.
   *
   * @return array{length: int, alternatives: list<string>}|null
   *   The number of words matched and their alternatives, or NULL.
   */
  public function match(array $words, int $start): ?array {
    $first = $words[$start] ?? NULL;
    if ($first === NULL || !isset($this->entries[$first])) {
      return NULL;
    }
    foreach ($this->entries[$first] as $candidate) {
      $length = count($candidate['words']);
      if (array_slice($words, $start, $length) === $candidate['words']) {
        return ['length' => $length, 'alternatives' => $candidate['alternatives']];
      }
    }
    return NULL;
  }

  /**
   * Normalizes and de-duplicates a term list.
   *
   * @param array<mixed> $terms
   *   Raw terms.
   * @param \Drupal\search_api_relevance\Text\KeysNormalizer $normalizer
   *   The normalizer.
   *
   * @return list<string>
   *   Normalized, unique, non-empty terms.
   */
  private static function normalizeList(array $terms, KeysNormalizer $normalizer): array {
    $list = [];
    foreach ($terms as $term) {
      if (!is_scalar($term)) {
        continue;
      }
      $normalized = $normalizer->normalizeText((string) $term);
      if ($normalized !== '') {
        $list[$normalized] = $normalized;
      }
    }
    return array_values($list);
  }

  /**
   * Adds alternatives for a term, excluding the term itself.
   *
   * @param array<string, list<string>> $alternatives
   *   The collected alternatives.
   * @param string $term
   *   The normalized term.
   * @param list<string> $candidates
   *   Normalized candidate alternatives.
   */
  private static function merge(array &$alternatives, string $term, array $candidates): void {
    $existing = $alternatives[$term] ?? [];
    foreach ($candidates as $candidate) {
      if ($candidate !== $term && !in_array($candidate, $existing, TRUE)) {
        $existing[] = $candidate;
      }
    }
    if ($existing !== []) {
      $alternatives[$term] = $existing;
    }
  }

}
