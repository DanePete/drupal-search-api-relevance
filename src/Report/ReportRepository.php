<?php

declare(strict_types=1);

namespace Drupal\search_api_relevance\Report;

use Drupal\Core\Database\Connection;
use Drupal\Core\Database\Query\SelectInterface;
use Drupal\search_api_relevance\Logging\LogStorage;

/**
 * Aggregates the search log into report rows.
 *
 * Every count is an estimate scaled by the sampling rate stored on each row
 * (SUM(100 / sample_rate)), so changing the rate never distorts history.
 * With sampling at 100% the estimates are exact counts.
 */
class ReportRepository {

  /**
   * SQL for the estimated number of searches.
   */
  private const ESTIMATE = 'SUM(100.0 / l.sample_rate)';

  /**
   * SQL for the estimated number of zero-result searches.
   */
  private const ZERO_ESTIMATE = 'SUM(CASE WHEN l.zero_results = 1 THEN 100.0 / l.sample_rate ELSE 0 END)';

  public function __construct(
    protected Connection $database,
  ) {}

  /**
   * Returns headline numbers for a period.
   *
   * @return array{searches: int, logged: int, distinct: int, zero: int, zero_rate: float, clicks: int}
   *   Estimated searches, logged rows, distinct queries, estimated
   *   zero-result searches, zero-result share (0-1) and recorded clicks.
   */
  public function summary(ReportFilter $filter): array {
    $query = $this->base($filter);
    $query->addExpression(self::ESTIMATE, 'searches');
    $query->addExpression(self::ZERO_ESTIMATE, 'zero');
    $query->addExpression('COUNT(*)', 'logged');
    $query->addExpression('COUNT(DISTINCT l.search_keys)', 'distinct_keys');
    $row = $query->execute()->fetchAssoc() ?: [];
    $searches = (float) ($row['searches'] ?? 0);
    $zero = (float) ($row['zero'] ?? 0);
    return [
      'searches' => (int) round($searches),
      'logged' => (int) ($row['logged'] ?? 0),
      'distinct' => (int) ($row['distinct_keys'] ?? 0),
      'zero' => (int) round($zero),
      'zero_rate' => $searches > 0 ? $zero / $searches : 0.0,
      'clicks' => $this->clickCount($filter),
    ];
  }

  /**
   * Returns the most frequent queries.
   *
   * @return list<array{keys: string, langcode: string, searches: int, avg_results: float, zero_rate: float, last_seen: int}>
   *   Rows, most searched first. The same words in two languages are two
   *   different questions, so rows are per query and language.
   */
  public function topQueries(ReportFilter $filter, int $limit, int $offset = 0): array {
    $query = $this->grouped($filter);
    $query->orderBy('searches', 'DESC')->orderBy('l.search_keys')->orderBy('l.langcode');
    $query->range($offset, $limit);
    $rows = [];
    foreach ($query->execute() as $row) {
      $searches = (float) $row->searches;
      $rows[] = [
        'keys' => (string) $row->search_keys,
        'langcode' => (string) $row->langcode,
        'searches' => (int) round($searches),
        'avg_results' => (float) $row->avg_results,
        'zero_rate' => $searches > 0 ? (float) $row->zero / $searches : 0.0,
        'last_seen' => (int) $row->last_seen,
      ];
    }
    return $rows;
  }

  /**
   * Counts the rows topQueries() pages through.
   */
  public function countQueries(ReportFilter $filter): int {
    return (int) $this->grouped($filter)->countQuery()->execute()->fetchField();
  }

  /**
   * Returns queries that found nothing at least once.
   *
   * A query that later returned results (a synonym fixed it, content was
   * added) is flagged 'recovered' rather than hidden, so reviewers can see
   * a fix working.
   *
   * @return list<array{keys: string, langcode: string, zero: int, searches: int, last_zero: int, last_seen: int, recovered: bool}>
   *   Rows, most frequent zero-result query first.
   */
  public function zeroResultQueries(ReportFilter $filter, int $limit, int $offset = 0): array {
    $query = $this->zeroGrouped($filter);
    $query->orderBy('zero', 'DESC')->orderBy('l.search_keys')->orderBy('l.langcode');
    $query->range($offset, $limit);
    $rows = [];
    foreach ($query->execute() as $row) {
      $rows[] = [
        'keys' => (string) $row->search_keys,
        'langcode' => (string) $row->langcode,
        'zero' => (int) round((float) $row->zero),
        'searches' => (int) round((float) $row->searches),
        'last_zero' => (int) $row->last_zero,
        'last_seen' => (int) $row->last_seen,
        'recovered' => (int) $row->last_seen > (int) $row->last_zero,
      ];
    }
    return $rows;
  }

  /**
   * Counts the rows zeroResultQueries() pages through.
   */
  public function countZeroResultQueries(ReportFilter $filter): int {
    return (int) $this->zeroGrouped($filter)->countQuery()->execute()->fetchField();
  }

  /**
   * Returns click-through for the most searched queries.
   *
   * @param \Drupal\search_api_relevance\Report\ReportFilter $filter
   *   The period and index.
   * @param int $min_searches
   *   Queries searched fewer times are left out; their rates are noise.
   * @param int $limit
   *   How many of the most searched queries to consider.
   *
   * @return list<array{keys: string, searches: int, clicks: int, ctr: float, mean_position: float|null}>
   *   Rows, lowest click-through first.
   */
  public function clickThrough(ReportFilter $filter, int $min_searches, int $limit): array {
    // Clicks are not stored per language, so searches are counted per query
    // across languages here.
    $searched = $this->base($filter);
    $searched->fields('l', ['search_keys']);
    $searched->addExpression(self::ESTIMATE, 'searches');
    $searched->groupBy('l.search_keys');
    $searched->orderBy('searches', 'DESC')->orderBy('l.search_keys');
    $searched->range(0, $limit);
    $top = [];
    foreach ($searched->execute() as $row) {
      $searches = (int) round((float) $row->searches);
      if ($searches >= $min_searches) {
        $top[] = ['keys' => (string) $row->search_keys, 'searches' => $searches];
      }
    }
    if ($top === []) {
      return [];
    }
    $keys = array_column($top, 'keys');
    $clicks = $this->database->select(LogStorage::CLICK_TABLE, 'c')
      ->fields('c', ['search_keys'])
      ->condition('c.search_keys', $keys, 'IN')
      ->condition('c.created', [$filter->since, $filter->until], 'BETWEEN')
      ->groupBy('c.search_keys');
    if ($filter->indexId !== NULL) {
      $clicks->condition('c.index_id', $filter->indexId);
    }
    $clicks->addExpression('COUNT(*)', 'clicks');
    $clicks->addExpression('AVG(CASE WHEN c.position > 0 THEN c.position ELSE NULL END)', 'mean_position');
    $by_keys = [];
    foreach ($clicks->execute() as $row) {
      $by_keys[(string) $row->search_keys] = $row;
    }
    $rows = [];
    foreach ($top as $row) {
      $click = $by_keys[$row['keys']] ?? NULL;
      $count = $click ? (int) $click->clicks : 0;
      $rows[] = [
        'keys' => $row['keys'],
        'searches' => $row['searches'],
        'clicks' => $count,
        'ctr' => $row['searches'] > 0 ? min(1.0, $count / $row['searches']) : 0.0,
        'mean_position' => $click && $click->mean_position !== NULL ? (float) $click->mean_position : NULL,
      ];
    }
    usort($rows, static function (array $a, array $b): int {
      return [$a['ctr'], -$a['searches'], $a['keys']] <=> [$b['ctr'], -$b['searches'], $b['keys']];
    });
    return $rows;
  }

  /**
   * Returns daily totals in a time zone.
   *
   * @return array<string, array{searches: float|int, zero: float|int, clicks: float|int}>
   *   Rows keyed by local date, every day of the period present.
   */
  public function trend(ReportFilter $filter, \DateTimeZone $timezone): array {
    $bucket = 'l.created - (l.created % ' . TrendBuilder::BUCKET . ')';
    $query = $this->base($filter);
    $query->addExpression($bucket, 'bucket');
    $query->addExpression(self::ESTIMATE, 'searches');
    $query->addExpression(self::ZERO_ESTIMATE, 'zero');
    $query->groupBy('bucket');
    $buckets = [];
    foreach ($query->execute() as $row) {
      $buckets[(int) $row->bucket] = ['searches' => (float) $row->searches, 'zero' => (float) $row->zero];
    }

    $clicks = $this->database->select(LogStorage::CLICK_TABLE, 'c')
      ->condition('c.created', [$filter->since, $filter->until], 'BETWEEN');
    if ($filter->indexId !== NULL) {
      $clicks->condition('c.index_id', $filter->indexId);
    }
    $clicks->addExpression('c.created - (c.created % ' . TrendBuilder::BUCKET . ')', 'bucket');
    $clicks->addExpression('COUNT(*)', 'clicks');
    $clicks->groupBy('bucket');
    foreach ($clicks->execute() as $row) {
      $buckets[(int) $row->bucket]['clicks'] = (int) $row->clicks;
    }

    $days = TrendBuilder::daily($buckets, $timezone, $filter->since, $filter->until, ['searches', 'zero', 'clicks']);
    foreach ($days as &$day) {
      $day['searches'] = (int) round((float) $day['searches']);
      $day['zero'] = (int) round((float) $day['zero']);
    }
    return $days;
  }

  /**
   * Returns the most searched queries with the parse mode most used for each.
   *
   * @return list<array{keys: string, parse_mode: string, langcode: string, searches: int, search_id: string}>
   *   Queries for a replay, most searched first, once per language, each with
   *   the search (a Views display, say) it was most often run through.
   */
  public function replayQueries(string $index_id, int $since, int $until, int $limit): array {
    $query = $this->base(new ReportFilter($since, $until, $index_id));
    $query->fields('l', ['search_keys', 'parse_mode', 'langcode', 'search_id']);
    $query->addExpression(self::ESTIMATE, 'searches');
    $query->groupBy('l.search_keys')->groupBy('l.parse_mode')->groupBy('l.langcode')->groupBy('l.search_id');
    $query->orderBy('searches', 'DESC')->orderBy('l.search_keys')->orderBy('l.langcode');
    // A query may appear once per parse mode; fetch a little extra.
    $query->range(0, $limit * 4);
    $rows = [];
    foreach ($query->execute() as $row) {
      $key = $row->search_keys . "\0" . $row->langcode;
      if (isset($rows[$key])) {
        continue;
      }
      $rows[$key] = [
        'keys' => (string) $row->search_keys,
        'parse_mode' => (string) $row->parse_mode,
        'langcode' => (string) $row->langcode,
        'searches' => (int) round((float) $row->searches),
        'search_id' => (string) $row->search_id,
      ];
      if (count($rows) >= $limit) {
        break;
      }
    }
    return array_values($rows);
  }

  /**
   * Returns the IDs of indexes that have logged searches.
   *
   * @return list<string>
   *   Index IDs.
   */
  public function loggedIndexes(): array {
    return array_values(array_map('strval', $this->database->select(LogStorage::LOG_TABLE, 'l')
      ->fields('l', ['index_id'])
      ->distinct()
      ->orderBy('l.index_id')
      ->execute()
      ->fetchCol()));
  }

  /**
   * Returns the language codes that have logged searches.
   *
   * @return list<string>
   *   Language codes.
   */
  public function loggedLanguages(): array {
    return array_values(array_map('strval', $this->database->select(LogStorage::LOG_TABLE, 'l')
      ->fields('l', ['langcode'])
      ->distinct()
      ->orderBy('l.langcode')
      ->execute()
      ->fetchCol()));
  }

  /**
   * Counts clicks in a period.
   */
  protected function clickCount(ReportFilter $filter): int {
    $query = $this->database->select(LogStorage::CLICK_TABLE, 'c')
      ->condition('c.created', [$filter->since, $filter->until], 'BETWEEN');
    if ($filter->indexId !== NULL) {
      $query->condition('c.index_id', $filter->indexId);
    }
    return (int) $query->countQuery()->execute()->fetchField();
  }

  /**
   * Starts a query on the log restricted to the filter.
   *
   * Only the first results page counts as a search: paging through five
   * pages, or toggling a facet, logs more rows but asks no new question, and
   * counting them would inflate ranks and the click-through denominators.
   * The later pages stay in the log for anyone who wants them.
   */
  protected function base(ReportFilter $filter): SelectInterface {
    $query = $this->database->select(LogStorage::LOG_TABLE, 'l')
      ->condition('l.page', 0)
      ->condition('l.created', [$filter->since, $filter->until], 'BETWEEN');
    if ($filter->indexId !== NULL) {
      $query->condition('l.index_id', $filter->indexId);
    }
    if ($filter->langcode !== NULL) {
      $query->condition('l.langcode', $filter->langcode);
    }
    return $query;
  }

  /**
   * Starts a per-query zero-result aggregate.
   */
  protected function zeroGrouped(ReportFilter $filter): SelectInterface {
    $query = $this->grouped($filter);
    $query->addExpression('MAX(CASE WHEN l.zero_results = 1 THEN l.created ELSE 0 END)', 'last_zero');
    $query->having(self::ZERO_ESTIMATE . ' > 0');
    return $query;
  }

  /**
   * Starts a per-query, per-language aggregate.
   */
  protected function grouped(ReportFilter $filter): SelectInterface {
    $query = $this->base($filter);
    $query->fields('l', ['search_keys', 'langcode']);
    $query->addExpression(self::ESTIMATE, 'searches');
    $query->addExpression(self::ZERO_ESTIMATE, 'zero');
    $query->addExpression('AVG(l.result_count)', 'avg_results');
    $query->addExpression('MAX(l.created)', 'last_seen');
    $query->groupBy('l.search_keys')->groupBy('l.langcode');
    return $query;
  }

}
