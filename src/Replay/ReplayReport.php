<?php

declare(strict_types=1);

namespace Drupal\search_api_relevance\Replay;

/**
 * Builds and reads replay reports, which are plain arrays.
 *
 * Plain arrays, because a report is stored as JSON on the proposal it was
 * run for and shown again later; there is nothing to rehydrate.
 *
 * A report has:
 * - index: the index ID.
 * - ran, elapsed, requested, completed, truncated, errors: what ran.
 * - query_limit, time_limit, days, results_compared: the limits used.
 * - summary: changed, gained, lost, count_up, count_down, reordered.
 * - rows: one per query with keys, parse_mode, searches, before, after
 *   (each with count and top), entered, left, change and error.
 * - payload_hash: added by the proposal manager.
 */
final class ReplayReport {

  /**
   * The change category of a row whose results did not change.
   */
  public const UNCHANGED = 'unchanged';

  /**
   * A query that found nothing before and something after.
   */
  public const GAINED = 'gained';

  /**
   * A query that found something before and nothing after.
   */
  public const LOST = 'lost';

  /**
   * A query whose count or top results changed otherwise.
   */
  public const CHANGED = 'changed';

  /**
   * A query that could not be run.
   */
  public const FAILED = 'failed';

  /**
   * Compares one query's before and after results.
   *
   * @param array{keys: string, parse_mode: string, searches: int, langcode?: string} $query
   *   The replayed query.
   * @param array{count: int, top: list<string>} $before
   *   Results without the candidate.
   * @param array{count: int, top: list<string>} $after
   *   Results with the candidate.
   *
   * @return array<string, mixed>
   *   The report row.
   */
  public static function compare(array $query, array $before, array $after): array {
    $entered = array_values(array_diff($after['top'], $before['top']));
    $left = array_values(array_diff($before['top'], $after['top']));
    if ($before['count'] === 0 && $after['count'] > 0) {
      $change = self::GAINED;
    }
    elseif ($before['count'] > 0 && $after['count'] === 0) {
      $change = self::LOST;
    }
    elseif ($before['count'] !== $after['count'] || $before['top'] !== $after['top']) {
      $change = self::CHANGED;
    }
    else {
      $change = self::UNCHANGED;
    }
    return [
      'keys' => $query['keys'],
      'parse_mode' => $query['parse_mode'],
      'langcode' => (string) ($query['langcode'] ?? ''),
      'searches' => $query['searches'],
      'before' => $before,
      'after' => $after,
      'entered' => $entered,
      'left' => $left,
      'reordered' => $entered === [] && $left === [] && $before['top'] !== $after['top'],
      'change' => $change,
      'error' => NULL,
    ];
  }

  /**
   * Builds the row for a query that failed.
   *
   * @param array{keys: string, parse_mode: string, searches: int, langcode?: string} $query
   *   The replayed query.
   * @param string $message
   *   The failure.
   *
   * @return array<string, mixed>
   *   The report row.
   */
  public static function failed(array $query, string $message): array {
    return [
      'keys' => $query['keys'],
      'parse_mode' => $query['parse_mode'],
      'langcode' => (string) ($query['langcode'] ?? ''),
      'searches' => $query['searches'],
      'before' => ['count' => 0, 'top' => []],
      'after' => ['count' => 0, 'top' => []],
      'entered' => [],
      'left' => [],
      'reordered' => FALSE,
      'change' => self::FAILED,
      'error' => mb_substr($message, 0, 255),
    ];
  }

  /**
   * Assembles a report from rows.
   *
   * @param string $index_id
   *   The index ID.
   * @param list<array<string, mixed>> $rows
   *   Rows from compare() or failed().
   * @param array<string, mixed> $meta
   *   What ran and the limits used.
   *
   * @return array<string, mixed>
   *   The report.
   */
  public static function build(string $index_id, array $rows, array $meta): array {
    $summary = [
      'changed' => 0,
      'gained' => 0,
      'lost' => 0,
      'count_up' => 0,
      'count_down' => 0,
      'reordered' => 0,
    ];
    foreach ($rows as $row) {
      if ($row['change'] === self::FAILED || $row['change'] === self::UNCHANGED) {
        continue;
      }
      $summary['changed']++;
      if ($row['change'] === self::GAINED) {
        $summary['gained']++;
      }
      if ($row['change'] === self::LOST) {
        $summary['lost']++;
      }
      if ($row['after']['count'] > $row['before']['count']) {
        $summary['count_up']++;
      }
      if ($row['after']['count'] < $row['before']['count']) {
        $summary['count_down']++;
      }
      if (!empty($row['reordered'])) {
        $summary['reordered']++;
      }
    }
    // Changed rows first, the biggest effect on traffic first.
    usort($rows, static function (array $a, array $b): int {
      $rank = static fn (array $row): int => match ($row['change']) {
        self::LOST => 0,
        self::GAINED => 1,
        self::CHANGED => 2,
        self::FAILED => 3,
        default => 4,
      };
      return [$rank($a), -$a['searches'], $a['keys']] <=> [$rank($b), -$b['searches'], $b['keys']];
    });
    return [
      'index' => $index_id,
      'completed' => count($rows),
      'summary' => $summary,
      'rows' => $rows,
    ] + $meta;
  }

}
