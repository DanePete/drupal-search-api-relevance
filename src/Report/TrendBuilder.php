<?php

declare(strict_types=1);

namespace Drupal\search_api_relevance\Report;

/**
 * Turns 15-minute UTC buckets into calendar days in a time zone.
 *
 * Grouping by local day in SQL is not portable across MySQL, PostgreSQL and
 * SQLite. Every real UTC offset is a multiple of 15 minutes, so 15-minute
 * buckets can be assigned to local days exactly in PHP, including on the
 * 23- and 25-hour days around daylight saving changes.
 */
final class TrendBuilder {

  /**
   * The bucket width in seconds.
   */
  public const BUCKET = 900;

  /**
   * Builds one row per local day between two timestamps.
   *
   * @param array<int|string, array<string, float|int>> $buckets
   *   Values keyed by bucket start timestamp (UTC); each value maps a metric
   *   name to a number.
   * @param \DateTimeZone $timezone
   *   The time zone defining the days.
   * @param int $from
   *   The first timestamp of the period.
   * @param int $to
   *   The last timestamp of the period.
   * @param list<string> $metrics
   *   Metric names to include, zero-filled.
   *
   * @return array<string, array<string, float|int>>
   *   Rows keyed by local date (Y-m-d), oldest first, every day present.
   */
  public static function daily(array $buckets, \DateTimeZone $timezone, int $from, int $to, array $metrics): array {
    $empty = array_fill_keys($metrics, 0);
    $days = [];
    if ($to < $from) {
      return $days;
    }
    $day = (new \DateTimeImmutable('@' . $from))->setTimezone($timezone)->setTime(0, 0);
    $last = (new \DateTimeImmutable('@' . $to))->setTimezone($timezone)->format('Y-m-d');
    // Bounded by the period: at most a few hundred iterations.
    while (($date = $day->format('Y-m-d')) <= $last) {
      $days[$date] = $empty;
      $day = $day->modify('+1 day');
    }
    foreach ($buckets as $bucket => $values) {
      $date = (new \DateTimeImmutable('@' . (int) $bucket))->setTimezone($timezone)->format('Y-m-d');
      if (!isset($days[$date])) {
        continue;
      }
      foreach ($metrics as $metric) {
        $days[$date][$metric] += $values[$metric] ?? 0;
      }
    }
    return $days;
  }

}
