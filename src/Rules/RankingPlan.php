<?php

declare(strict_types=1);

namespace Drupal\search_api_relevance\Rules;

/**
 * The arithmetic behind pins and boosts, kept free of Search API objects.
 *
 * The final ranking is: the eligible pinned items (P of them), then the
 * natural results with pinned items removed, of which the first W (the
 * re-rank window) are re-ordered by boosted score. For a requested page
 * [offset, offset + limit) this works out which slice of the pins and which
 * range of natural results are needed, so the backend is asked only for
 * what that page shows and paging stays consistent: an item never appears
 * on two pages, and nothing is skipped.
 *
 * Re-ranking only permutes the first W natural results, so pages entirely
 * past the window are fetched exactly as they would be without boosts.
 */
final class RankingPlan {

  /**
   * Plans the backend range and the slices for one page.
   *
   * @param int $offset
   *   The requested offset.
   * @param int|null $limit
   *   The requested page size, or NULL for "everything".
   * @param int $pin_count
   *   How many pinned items passed the query's filters.
   * @param bool $rerank
   *   Whether boosts apply.
   * @param int $window
   *   How many leading natural results boosts may re-order.
   *
   * @return array{pin_start: int, pin_length: int, fetch_offset: int, fetch_limit: int|null, rerank: bool, natural_start: int, natural_length: int|null}
   *   - pin_start/pin_length: the slice of the pin list on this page.
   *   - fetch_offset/fetch_limit: the range to request from the backend.
   *   - rerank: whether the fetched results start at natural position 0 and
   *     their first $window entries must be re-ordered.
   *   - natural_start/natural_length: the slice of the fetched (and possibly
   *     re-ordered) results that belongs on this page.
   */
  public static function plan(int $offset, ?int $limit, int $pin_count, bool $rerank, int $window): array {
    $offset = max(0, $offset);
    $limit = $limit === NULL ? NULL : max(0, $limit);
    $pin_count = max(0, $pin_count);
    $window = max(0, $window);

    // Pins occupy positions [0, P).
    $page_end = $limit === NULL ? NULL : $offset + $limit;
    $pin_start = min($offset, $pin_count);
    $pin_end = $page_end === NULL ? $pin_count : min($page_end, $pin_count);
    $pin_length = max(0, $pin_end - $pin_start);

    // Natural position j sits at final position P + j.
    $natural_from = max(0, $offset - $pin_count);
    $natural_to = $page_end === NULL ? NULL : max($natural_from, $page_end - $pin_count);

    if ($rerank && $window > 0 && $natural_from < $window) {
      return [
        'pin_start' => $pin_start,
        'pin_length' => $pin_length,
        'fetch_offset' => 0,
        'fetch_limit' => $natural_to === NULL ? NULL : max($window, $natural_to),
        'rerank' => TRUE,
        'natural_start' => $natural_from,
        'natural_length' => $natural_to === NULL ? NULL : $natural_to - $natural_from,
      ];
    }
    return [
      'pin_start' => $pin_start,
      'pin_length' => $pin_length,
      'fetch_offset' => $natural_from,
      'fetch_limit' => $natural_to === NULL ? NULL : $natural_to - $natural_from,
      'rerank' => FALSE,
      'natural_start' => 0,
      'natural_length' => $natural_to === NULL ? NULL : $natural_to - $natural_from,
    ];
  }

  /**
   * Re-orders the first $window entries by score times boost factor.
   *
   * @param list<array{id: string, score: float}> $results
   *   Results in backend order.
   * @param array<string, float> $factors
   *   Boost factors keyed by item ID; unlisted items keep factor 1.
   * @param int $window
   *   How many leading results may move.
   *
   * @return list<array{id: string, score: float}>
   *   The results, the window re-ordered with adjusted scores; ties keep
   *   backend order, so an unboosted page reads exactly as before.
   */
  public static function rerank(array $results, array $factors, int $window): array {
    $window = max(0, min($window, count($results)));
    $head = array_slice($results, 0, $window);
    $tail = array_slice($results, $window);
    $decorated = [];
    foreach ($head as $position => $result) {
      $factor = $factors[$result['id']] ?? 1.0;
      $decorated[] = [
        'position' => $position,
        'result' => ['id' => $result['id'], 'score' => $result['score'] * $factor],
      ];
    }
    usort($decorated, static function (array $a, array $b): int {
      return [$b['result']['score'], $a['position']] <=> [$a['result']['score'], $b['position']];
    });
    return array_merge(array_column($decorated, 'result'), $tail);
  }

}
