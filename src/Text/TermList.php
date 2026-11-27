<?php

declare(strict_types=1);

namespace Drupal\search_api_relevance\Text;

/**
 * Cleans lists of terms entered by people or produced by a model.
 */
final class TermList {

  /**
   * Trims, drops empties and removes entries that normalize the same.
   *
   * @param array<mixed> $terms
   *   Raw terms.
   * @param int $max_length
   *   Terms longer than this many characters are dropped.
   *
   * @return list<string>
   *   The cleaned terms, first spelling kept, original order preserved.
   */
  public static function clean(array $terms, int $max_length = 128): array {
    $normalizer = new KeysNormalizer();
    $seen = [];
    $clean = [];
    foreach ($terms as $term) {
      if (!is_scalar($term)) {
        continue;
      }
      $term = trim(preg_replace('/\s+/u', ' ', (string) $term) ?? '');
      $key = $normalizer->normalizeText($term);
      if ($key === '' || mb_strlen($term) > $max_length || isset($seen[$key])) {
        continue;
      }
      $seen[$key] = TRUE;
      $clean[] = $term;
    }
    return $clean;
  }

  /**
   * Splits text with one term per line.
   *
   * Commas are kept: they occur in real queries and product names.
   *
   * @return list<string>
   *   The raw terms.
   */
  public static function fromText(string $text): array {
    $parts = preg_split('/[\r\n]+/u', $text) ?: [];
    return array_values(array_filter(array_map('trim', $parts), static fn (string $part): bool => $part !== ''));
  }

}
