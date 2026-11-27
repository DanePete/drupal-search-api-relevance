<?php

declare(strict_types=1);

namespace Drupal\search_api_relevance\Report;

/**
 * Which slice of the log a report covers.
 */
final class ReportFilter {

  /**
   * Constructs a ReportFilter.
   *
   * @param int $since
   *   Earliest timestamp included.
   * @param int $until
   *   Latest timestamp included.
   * @param string|null $indexId
   *   One index, or NULL for every index.
   * @param string|null $langcode
   *   One language, or NULL for every language.
   */
  public function __construct(
    public readonly int $since,
    public readonly int $until,
    public readonly ?string $indexId = NULL,
    public readonly ?string $langcode = NULL,
  ) {}

  /**
   * Builds a filter for the last $days days before $now.
   */
  public static function lastDays(int $days, int $now, ?string $index_id = NULL, ?string $langcode = NULL): self {
    return new self($now - max(1, $days) * 86400, $now, $index_id === '' ? NULL : $index_id, $langcode === '' ? NULL : $langcode);
  }

}
