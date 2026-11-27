<?php

declare(strict_types=1);

namespace Drupal\search_api_relevance\Synonym;

use Drupal\search_api\IndexInterface;
use Drupal\search_api\Query\QueryInterface;

/**
 * Counts the clauses Search API Solr will send for a keys tree.
 *
 * Solr refuses a query with more than 1,024 nested clauses (its
 * maxBooleanClauses), and the visitor then sees "An error occurred while
 * searching". How many clauses a tree costs is not its term count: Search
 * API Solr writes every term once per Solr field, and a Solr field exists per
 * fulltext field per language (all site languages for a Views query, plus
 * the language-independent one), and a term of a multi-word alternative is
 * written twice per field. So the count is taken from the real thing: the
 * keys are flattened by Search API Solr's own function, with the field names
 * of the languages the backend will use, and the field references are
 * counted. Measured against SolrCloud 9.11 this equals the number Solr
 * checks, to the clause.
 *
 * Search API Solr is named by strings, so this module needs no dependency on
 * it; every method answers "not applicable" without it.
 */
final class SolrClauseCounter {

  /**
   * The Search API Solr utility class.
   */
  private const UTILITY = 'Drupal\search_api_solr\Utility\Utility';

  /**
   * The Search API Solr backend interface.
   */
  private const BACKEND_INTERFACE = 'Drupal\search_api_solr\SolrBackendInterface';

  /**
   * Tells whether an index is served by Search API Solr or a backend of it.
   */
  public static function isSolr(IndexInterface $index): bool {
    return is_a($index->getServerInstanceIfAvailable()?->getBackend(), self::BACKEND_INTERFACE) && class_exists(self::UTILITY);
  }

  /**
   * Lists the Solr fields a query will search, across its languages.
   *
   * @return list<string>|null
   *   Solr field names, NULL when the index is not on Search API Solr.
   */
  public static function fieldNames(QueryInterface $query): ?array {
    $index = $query->getIndex();
    if (!self::isSolr($index)) {
      return NULL;
    }
    /** @var \Drupal\search_api_solr\SolrBackendInterface $backend */
    $backend = $index->getServerInstance()->getBackend();
    /** @var class-string $utility */
    $utility = self::UTILITY;
    // The backend adds its language conditions to the query; a copy keeps
    // that out of the real one.
    $language_ids = $utility::ensureLanguageCondition(clone $query);
    $by_language = $backend->getSolrFieldNamesKeyedByLanguage($language_ids, $index);
    $single = $backend->getSolrFieldNames($index);
    $fulltext = $query->getFulltextFields() ?? $index->getFulltextFields();
    $names = [];
    foreach ($fulltext as $field_id) {
      $solr_name = (string) ($single[$field_id] ?? '');
      // The backend leaves suggester and spellcheck fields out of searches.
      if ($solr_name === 'twm_suggest' || str_starts_with($solr_name, 'spellcheck')) {
        continue;
      }
      $per_language = $by_language[$field_id] ?? [];
      $first = (string) reset($per_language);
      // Only text fields exist once per language.
      foreach (str_starts_with($first, 't') ? array_values($per_language) : [$first] as $name) {
        if ($name !== '') {
          $names[] = (string) $name;
        }
      }
    }
    return array_values(array_unique($names));
  }

  /**
   * Counts the clauses of keys, or returns NULL when they cannot be counted.
   *
   * @param array<int|string, mixed> $keys
   *   Parsed keys.
   * @param list<string> $field_names
   *   The Solr fields searched.
   * @param string $parse_mode_id
   *   The query's parse mode plugin ID.
   * @param array<string, mixed> $options
   *   The index's term modifiers.
   *
   * @return int|null
   *   The clause count; NULL when Search API Solr refuses this combination of
   *   keys and parse mode (the search would fail with or without synonyms).
   */
  public static function count(array $keys, array $field_names, string $parse_mode_id, array $options = []): ?int {
    if ($field_names === []) {
      return 0;
    }
    /** @var class-string $utility */
    $utility = self::UTILITY;
    // Search API Solr reads this key without checking it exists.
    $options += ['fuzzy_analyzer' => FALSE];
    try {
      // The same call the backend makes before it sends the query; it throws
      // for keys the parse mode cannot take.
      $flat = (string) $utility::flattenKeys($keys, $field_names, $parse_mode_id, $options);
    }
    catch (\Exception) {
      return NULL;
    }
    if ($parse_mode_id === 'edismax') {
      // One edismax query spreads each key over the fields on the Solr side.
      return self::keyCount($keys) * count($field_names);
    }
    // A field reference is one clause, and "field:(+a +b)" is one per term in
    // the parentheses; Solr counts the terms, not the references.
    $total = 0;
    foreach ($field_names as $name) {
      $start = '/(?<![A-Za-z0-9_])' . preg_quote($name, '/') . ':';
      $total += (int) preg_match_all($start . '(?!\()/', $flat);
      if (preg_match_all($start . '\(((?:[^()"\\\\]|\\\\.|"(?:[^"\\\\]|\\\\.)*")*)\)/', $flat, $groups) > 0) {
        foreach ($groups[1] as $group) {
          $total += (int) preg_match_all('/[+-]?(?:"(?:[^"\\\\]|\\\\.)*"|[^\s"]+)/', $group);
        }
      }
    }
    return $total;
  }

  /**
   * Counts the plain keys of a tree.
   *
   * @param array<int|string, mixed> $keys
   *   Parsed keys.
   */
  private static function keyCount(array $keys): int {
    $count = 0;
    foreach ($keys as $key => $value) {
      if (is_string($key) && str_starts_with($key, '#')) {
        continue;
      }
      $count += is_array($value) ? self::keyCount($value) : 1;
    }
    return $count;
  }

}
