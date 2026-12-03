<?php

declare(strict_types=1);

namespace Drupal\search_api_relevance\EventSubscriber;

use Drupal\search_api\Event\QueryPreExecuteEvent;
use Drupal\search_api\Event\SearchApiEvents;
use Drupal\search_api_relevance\QueryOptions;
use Drupal\search_api_relevance\Rules\RankingPlan;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;

/**
 * Applies a ranking plan's exclusions and backend range before the search.
 *
 * Hidden items and the pins are excluded from the natural results here, and
 * the range the backend must return is set, because both have to be on the
 * query before the backend runs. Whether a pin may be shown at all is decided
 * later, in PinsAndBoosts::postprocessSearchResults(): Search API runs the
 * "search_api.query_pre_execute.TAG" listeners and the query alter hooks
 * after this event, and a filter they add (a module restricting what a
 * visitor may see, say) must bind the pins too. Excluding every pin from the
 * natural results changes nothing there: a pin the final check rejects fails
 * the query's own filters, so the backend would not have returned it either.
 */
final class PinEligibilitySubscriber implements EventSubscriberInterface {

  /**
   * The tag of the condition group that keeps pins out of natural results.
   *
   * The final pin check removes this group from its copy of the query.
   */
  public const PIN_EXCLUSION_TAG = 'search_api_relevance_pins';

  /**
   * {@inheritdoc}
   */
  public static function getSubscribedEvents(): array {
    // After facets (priority 0) and other alterations.
    return [SearchApiEvents::QUERY_PRE_EXECUTE => ['onQueryPreExecute', -100]];
  }

  /**
   * Excludes hidden items and pins and sets the backend range.
   */
  public function onQueryPreExecute(QueryPreExecuteEvent $event): void {
    $query = $event->getQuery();
    $plan = $query->getOption(QueryOptions::PLAN);
    if (!is_array($plan) || !empty($plan['prepared'])) {
      return;
    }

    $pins = array_values(array_map('strval', (array) ($plan['pins'] ?? [])));
    // A pinned item is placed, not boosted.
    $boosts = array_diff_key((array) ($plan['boosts'] ?? []), array_flip($pins));

    $hidden = array_values(array_map('strval', (array) ($plan['hidden'] ?? [])));
    if ($hidden !== []) {
      $query->addCondition('search_api_id', $hidden, 'NOT IN');
    }

    $plan['prepared'] = TRUE;
    // Until the final check, every pin is assumed eligible; the layout is
    // planned for them and redone when fewer pass.
    $plan['eligible'] = $pins;
    $plan['checked'] = FALSE;
    $plan['boosts'] = $boosts;
    $plan['active'] = $pins !== [] || $boosts !== [];
    if (!$plan['active']) {
      $query->setOption(QueryOptions::PLAN, $plan);
      return;
    }

    $offset = (int) ($query->getOption('offset') ?? 0);
    $limit = $query->getOption('limit');
    $layout = RankingPlan::plan($offset, $limit === NULL ? NULL : (int) $limit, count($pins), $boosts !== [], (int) ($plan['window'] ?? 50));
    $plan['layout'] = $layout;
    $plan['requested'] = ['offset' => $offset, 'limit' => $limit === NULL ? NULL : (int) $limit];

    if ($pins !== []) {
      $exclusion = $query->createConditionGroup('AND', [self::PIN_EXCLUSION_TAG]);
      $exclusion->addCondition('search_api_id', $pins, 'NOT IN');
      $query->addConditionGroup($exclusion);
    }
    $query->range($layout['fetch_offset'], $layout['fetch_limit']);
    // Remembered so post-processing can tell when the range was set again.
    $plan['applied'] = ['offset' => $layout['fetch_offset'], 'limit' => $layout['fetch_limit']];
    $query->setOption(QueryOptions::PLAN, $plan);
  }

}
