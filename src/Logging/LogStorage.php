<?php

declare(strict_types=1);

namespace Drupal\search_api_relevance\Logging;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Database\Connection;
use Drupal\Core\State\StateInterface;

/**
 * Reads and writes the search and click tables.
 */
class LogStorage {

  /**
   * The search log table.
   */
  public const LOG_TABLE = 'search_api_relevance_log';

  /**
   * The click table.
   */
  public const CLICK_TABLE = 'search_api_relevance_click';

  /**
   * Rows deleted per statement when purging, to keep locks short.
   */
  public const PURGE_CHUNK = 1000;

  /**
   * The state key remembering the last day an index reached its daily cap.
   */
  public const STATE_CAP = 'search_api_relevance.cap_hit';

  public function __construct(
    protected Connection $database,
    protected ConfigFactoryInterface $configFactory,
    protected StateInterface $state,
    protected TimeInterface $time,
  ) {}

  /**
   * Writes entries in one multi-row insert.
   *
   * @param \Drupal\search_api_relevance\Logging\LogEntry[] $entries
   *   The entries.
   */
  public function insertEntries(array $entries): void {
    $entries = $this->withinDailyCap($entries);
    if ($entries === []) {
      return;
    }
    $insert = $this->database->insert(self::LOG_TABLE)->fields([
      'index_id',
      'search_id',
      'search_keys',
      'parse_mode',
      'langcode',
      'result_count',
      'zero_results',
      'page',
      'sample_rate',
      'created',
    ]);
    foreach ($entries as $entry) {
      $insert->values($entry->toRow());
    }
    $insert->execute();
  }

  /**
   * Drops the entries an index may no longer store today.
   *
   * A crawler that does not announce itself writes a row per request, and the
   * reports aggregate raw rows, so a flood would slow every report page and
   * fill the table. Sampling is the right way to log less; this cap is the
   * safety valve behind it. Once an index has stored its share for the day,
   * further searches that day are not stored, and the status report says
   * which day and index it was, because the day's totals are then low.
   *
   * @param \Drupal\search_api_relevance\Logging\LogEntry[] $entries
   *   The entries about to be written.
   *
   * @return \Drupal\search_api_relevance\Logging\LogEntry[]
   *   The entries that fit.
   */
  protected function withinDailyCap(array $entries): array {
    $cap = (int) $this->configFactory->get('search_api_relevance.settings')->get('logging.max_per_day');
    if ($cap <= 0 || $entries === []) {
      return $entries;
    }
    $now = $this->time->getRequestTime();
    $day_start = $now - ($now % 86400);
    $by_index = [];
    foreach ($entries as $entry) {
      $by_index[$entry->indexId][] = $entry;
    }
    $kept = [];
    foreach ($by_index as $index_id => $index_entries) {
      $stored = (int) $this->database->select(self::LOG_TABLE, 'l')
        ->condition('l.index_id', $index_id)
        ->condition('l.created', $day_start, '>=')
        ->countQuery()
        ->execute()
        ->fetchField();
      $room = max(0, $cap - $stored);
      if (count($index_entries) > $room) {
        $this->state->set(self::STATE_CAP, ['date' => gmdate('Y-m-d', $now), 'index' => $index_id, 'cap' => $cap]);
      }
      $kept = array_merge($kept, array_slice($index_entries, 0, $room));
    }
    return $kept;
  }

  /**
   * Records one click on a search result.
   */
  public function insertClick(string $index_id, string $keys, int $position, int $created): void {
    $this->database->insert(self::CLICK_TABLE)
      ->fields([
        'index_id' => $index_id,
        'search_keys' => $keys,
        'position' => max(0, $position),
        'created' => $created,
      ])
      ->execute();
  }

  /**
   * Whether a search for these keys was logged since a time.
   *
   * Clicks are only accepted for searches the log has seen, so the public
   * click endpoint cannot be used to inject arbitrary text into reports.
   */
  public function hasSearchSince(string $index_id, string $keys, int $since): bool {
    return (bool) $this->database->select(self::LOG_TABLE, 'l')
      ->fields('l', ['lid'])
      ->condition('index_id', $index_id)
      ->condition('search_keys', $keys)
      ->condition('created', $since, '>=')
      ->range(0, 1)
      ->execute()
      ->fetchField();
  }

  /**
   * Deletes rows older than a time, a chunk at a time, within a deadline.
   *
   * @param string $table
   *   self::LOG_TABLE or self::CLICK_TABLE.
   * @param int $before
   *   Rows created before this timestamp are deleted.
   * @param float $deadline
   *   A microtime(TRUE) value after which no further chunk is started.
   *
   * @return array{deleted: int, complete: bool}
   *   Rows deleted, and whether nothing older remains.
   */
  public function purgeBefore(string $table, int $before, float $deadline): array {
    $id_column = $table === self::CLICK_TABLE ? 'cid' : 'lid';
    $deleted = 0;
    do {
      $ids = $this->database->select($table, 't')
        ->fields('t', [$id_column])
        ->condition('created', $before, '<')
        ->orderBy($id_column)
        ->range(0, self::PURGE_CHUNK)
        ->execute()
        ->fetchCol();
      if ($ids === []) {
        return ['deleted' => $deleted, 'complete' => TRUE];
      }
      $deleted += (int) $this->database->delete($table)
        ->condition($id_column, $ids, 'IN')
        ->execute();
    } while (microtime(TRUE) < $deadline);
    return ['deleted' => $deleted, 'complete' => FALSE];
  }

  /**
   * Deletes one chunk of searches or clicks, optionally only some.
   *
   * Never more than $limit rows per statement, so an erasure on a log of tens
   * of millions of rows holds no long lock and runs past no gateway timeout:
   * the caller repeats until nothing is left, within whatever time it has.
   *
   * @param string $table
   *   self::LOG_TABLE or self::CLICK_TABLE.
   * @param string|null $index_id
   *   Limit to one index.
   * @param string|null $containing
   *   Limit to rows whose keys contain this normalized text.
   * @param int $limit
   *   The most rows to delete.
   *
   * @return int
   *   The number of rows deleted; 0 means nothing matching is left.
   */
  public function deleteChunk(string $table, ?string $index_id = NULL, ?string $containing = NULL, int $limit = self::PURGE_CHUNK): int {
    $id_column = $table === self::CLICK_TABLE ? 'cid' : 'lid';
    $query = $this->database->select($table, 't')->fields('t', [$id_column]);
    if ($index_id !== NULL) {
      $query->condition('index_id', $index_id);
    }
    if ($containing !== NULL && $containing !== '') {
      $query->condition('search_keys', '%' . $this->database->escapeLike($containing) . '%', 'LIKE');
    }
    $ids = $query->orderBy($id_column)->range(0, max(1, $limit))->execute()->fetchCol();
    if ($ids === []) {
      return 0;
    }
    return (int) $this->database->delete($table)->condition($id_column, $ids, 'IN')->execute();
  }

  /**
   * Deletes every logged search and click, or the ones matching a filter.
   *
   * @param string|null $index_id
   *   Limit to one index, or NULL for all.
   * @param string|null $containing
   *   Limit to keys containing this normalized text.
   * @param float|null $deadline
   *   A microtime(TRUE) value after which no further chunk is started; NULL
   *   to finish.
   *
   * @return int
   *   The number of search rows deleted.
   */
  public function deleteAll(?string $index_id = NULL, ?string $containing = NULL, ?float $deadline = NULL): int {
    if ($index_id === NULL && ($containing === NULL || $containing === '')) {
      // Everything: emptying a table is one cheap statement, where deleting
      // millions of rows one chunk at a time is not.
      $count = $this->count(self::LOG_TABLE);
      $this->database->truncate(self::CLICK_TABLE)->execute();
      $this->database->truncate(self::LOG_TABLE)->execute();
      return $count;
    }
    $deleted = 0;
    foreach ([self::CLICK_TABLE, self::LOG_TABLE] as $table) {
      do {
        $chunk = $this->deleteChunk($table, $index_id, $containing);
        if ($table === self::LOG_TABLE) {
          $deleted += $chunk;
        }
      } while ($chunk > 0 && ($deadline === NULL || microtime(TRUE) < $deadline));
    }
    return $deleted;
  }

  /**
   * Counts rows in a table.
   */
  public function count(string $table = self::LOG_TABLE): int {
    return (int) $this->database->select($table, 't')->countQuery()->execute()->fetchField();
  }

}
