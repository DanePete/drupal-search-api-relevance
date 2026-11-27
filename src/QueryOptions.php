<?php

declare(strict_types=1);

namespace Drupal\search_api_relevance;

use Drupal\search_api\Query\QueryInterface;

/**
 * Names of the Search API query options and tags this module reads.
 *
 * Other modules may set these on their own queries, for example to keep a
 * background search out of the analytics.
 */
final class QueryOptions {

  /**
   * Option: TRUE keeps the query out of the search log.
   */
  public const SKIP_LOG = 'search_api_relevance_skip_log';

  /**
   * Option: TRUE marks a query this module runs itself (pin checks, replays).
   *
   * Internal queries are never logged, expanded twice or re-ranked twice.
   */
  public const INTERNAL = 'search_api_relevance_internal';

  /**
   * Option: TRUE disables query-time synonyms for this query.
   */
  public const DISABLE_SYNONYMS = 'search_api_relevance_disable_synonyms';

  /**
   * Option: TRUE disables pins and boosts for this query.
   */
  public const DISABLE_RULES = 'search_api_relevance_disable_rules';

  /**
   * Option: the ranking plan, set and consumed by this module.
   *
   * The plan holds a matched rule's pins, boosts and hidden items.
   */
  public const PLAN = 'search_api_relevance_plan';

  /**
   * Option: the language code whose synonym sets apply (replays set it).
   */
  public const LANGCODE = 'search_api_relevance_langcode';

  /**
   * Tag added to replay queries.
   */
  public const REPLAY_TAG = 'search_api_relevance_replay';

  /**
   * Whether a query is one this module runs for its own purposes.
   */
  public static function isInternal(QueryInterface $query): bool {
    return (bool) $query->getOption(self::INTERNAL);
  }

  /**
   * Whether the query's results are ordered by relevance.
   *
   * Pins and boosts only make sense then; a visitor who sorted by date or
   * price asked for that order and gets it untouched.
   */
  public static function isSortedByRelevance(QueryInterface $query): bool {
    $sorts = $query->getSorts();
    if ($sorts === []) {
      return TRUE;
    }
    $first = array_key_first($sorts);
    return $first === 'search_api_relevance' && strtoupper((string) $sorts[$first]) === QueryInterface::SORT_DESC;
  }

}
