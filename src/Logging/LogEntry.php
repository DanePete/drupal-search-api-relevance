<?php

declare(strict_types=1);

namespace Drupal\search_api_relevance\Logging;

/**
 * One logged search. Holds no user, session or client identifiers.
 */
final class LogEntry {

  /**
   * Constructs a LogEntry.
   *
   * @param string $indexId
   *   The search index ID.
   * @param string $searchId
   *   The Search API search ID (for example a Views display), never personal.
   * @param string $keys
   *   The redacted, normalized search keys.
   * @param string $parseMode
   *   The parse mode plugin ID, so a replay parses the keys the same way.
   * @param string $langcode
   *   The content language of the page, so a replay applies the synonym sets
   *   of that language.
   * @param int $resultCount
   *   The number of results reported to the visitor.
   * @param int $page
   *   The zero-based results page.
   * @param int $sampleRate
   *   The sampling percentage in force when this entry was taken.
   * @param int $created
   *   The request time.
   */
  public function __construct(
    public readonly string $indexId,
    public readonly string $searchId,
    public readonly string $keys,
    public readonly string $parseMode,
    public readonly string $langcode,
    public readonly int $resultCount,
    public readonly int $page,
    public readonly int $sampleRate,
    public readonly int $created,
  ) {}

  /**
   * Returns the entry as a database row.
   *
   * @return array<string, int|string>
   *   Column values.
   */
  public function toRow(): array {
    return [
      'index_id' => $this->indexId,
      'search_id' => $this->searchId,
      'search_keys' => $this->keys,
      'parse_mode' => $this->parseMode,
      'langcode' => $this->langcode,
      'result_count' => max(0, $this->resultCount),
      'zero_results' => $this->resultCount > 0 ? 0 : 1,
      'page' => max(0, $this->page),
      'sample_rate' => $this->sampleRate,
      'created' => $this->created,
    ];
  }

}
