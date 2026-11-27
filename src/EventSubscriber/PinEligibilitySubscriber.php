<?php

declare(strict_types=1);

namespace Drupal\search_api_relevance\EventSubscriber;

use Drupal\search_api\Event\QueryPreExecuteEvent;
use Drupal\search_api\Event\SearchApiEvents;
use Drupal\search_api\Query\QueryInterface;
use Drupal\search_api\SearchApiException;
use Drupal\search_api_relevance\QueryOptions;
use Drupal\search_api_relevance\Rules\RankingPlan;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;

/**
 * Finalizes a ranking plan once every filter is on the query.
 *
 * A pinned item must still respect what the visitor may see and what they
 * filtered by: access checks, language, exposed filters and active facets.
 * Facets add their conditions in this same event, so this subscriber runs
 * late and checks the pins with a filter-only copy of the finished query,
 * sent straight to the backend (no processors, no events, no static result
 * cache) so it cannot recurse or disturb facet results.
 */
final class PinEligibilitySubscriber implements EventSubscriberInterface {

  public function __construct(
    #[Autowire(service: 'logger.channel.search_api_relevance')]
    protected LoggerInterface $logger,
  ) {}

  /**
   * {@inheritdoc}
   */
  public static function getSubscribedEvents(): array {
    // After facets (priority 0) and other alterations.
    return [SearchApiEvents::QUERY_PRE_EXECUTE => ['onQueryPreExecute', -100]];
  }

  /**
   * Checks pins against the query's filters and sets the backend range.
   */
  public function onQueryPreExecute(QueryPreExecuteEvent $event): void {
    $query = $event->getQuery();
    $plan = $query->getOption(QueryOptions::PLAN);
    if (!is_array($plan) || !empty($plan['prepared'])) {
      return;
    }

    $pins = array_values(array_map('strval', (array) ($plan['pins'] ?? [])));
    $eligible = $pins === [] ? [] : $this->eligiblePins($query, $pins);
    // A pinned item is placed, not boosted.
    $boosts = array_diff_key((array) ($plan['boosts'] ?? []), array_flip($eligible));

    $hidden = array_values(array_map('strval', (array) ($plan['hidden'] ?? [])));
    if ($hidden !== []) {
      $query->addCondition('search_api_id', $hidden, 'NOT IN');
    }

    $plan['prepared'] = TRUE;
    $plan['eligible'] = $eligible;
    $plan['boosts'] = $boosts;
    $plan['active'] = $eligible !== [] || $boosts !== [];
    if (!$plan['active']) {
      $query->setOption(QueryOptions::PLAN, $plan);
      return;
    }

    $offset = (int) ($query->getOption('offset') ?? 0);
    $limit = $query->getOption('limit');
    $layout = RankingPlan::plan($offset, $limit === NULL ? NULL : (int) $limit, count($eligible), $boosts !== [], (int) ($plan['window'] ?? 50));
    $plan['layout'] = $layout;
    $plan['requested'] = ['offset' => $offset, 'limit' => $limit === NULL ? NULL : (int) $limit];

    if ($eligible !== []) {
      $query->addCondition('search_api_id', $eligible, 'NOT IN');
    }
    $query->range($layout['fetch_offset'], $layout['fetch_limit']);
    // Remembered so post-processing can tell when the range was set again.
    $plan['applied'] = ['offset' => $layout['fetch_offset'], 'limit' => $layout['fetch_limit']];
    $query->setOption(QueryOptions::PLAN, $plan);
  }

  /**
   * Returns the pins the query's filters let through, in pin order.
   *
   * @param \Drupal\search_api\Query\QueryInterface $query
   *   The fully altered query.
   * @param list<string> $pins
   *   Pinned item IDs.
   *
   * @return list<string>
   *   The eligible item IDs.
   */
  private function eligiblePins(QueryInterface $query, array $pins): array {
    $check = clone $query;
    $check->getResults()->setResultItems([]);
    // Words the visitor excluded ("tv -samsung") stay in the check, so a pin
    // never overrides an exclusion; the positive words go, since a pin is
    // placed whether or not it matches them.
    $negated = self::exclusions($query->getKeys());
    $check->keys($negated === [] ? NULL : ['#conjunction' => 'AND'] + $negated);
    $sorts = &$check->getSorts();
    $sorts = [];
    $check->addCondition('search_api_id', $pins, 'IN');
    $check->range(0, count($pins));
    $check->setOption(QueryOptions::INTERNAL, TRUE);
    $check->setOption(QueryOptions::PLAN, NULL);
    $check->setOption('search_api_facets', NULL);
    $check->setOption('skip result count', TRUE);
    try {
      $query->getIndex()->getServerInstance()->search($check);
    }
    catch (SearchApiException $e) {
      // Fail open: without the check the pins are dropped, the search works.
      // Backend messages can echo the query, so only the class is logged.
      $this->logger->warning('Pinned items were skipped because the eligibility check failed on index %index (@class).', [
        '%index' => $query->getIndex()->id(),
        '@class' => get_class($e),
      ]);
      return [];
    }
    $found = $check->getResults()->getResultItems();
    return array_values(array_filter($pins, static fn (string $id): bool => isset($found[$id])));
  }

  /**
   * Returns the groups the visitor excluded from the search.
   *
   * Only exclusions that are ANDed with everything else count: an exclusion
   * inside an OR group does not rule an item out on its own.
   *
   * @param array<int|string, mixed>|string|null $keys
   *   The query's keys.
   *
   * @return list<array<int|string, mixed>>
   *   The negated groups.
   */
  private static function exclusions(array|string|null $keys): array {
    if (!is_array($keys) || strtoupper((string) ($keys['#conjunction'] ?? 'AND')) === 'OR') {
      return [];
    }
    $groups = [];
    foreach ($keys as $key => $value) {
      if (is_string($key) && str_starts_with($key, '#')) {
        continue;
      }
      if (is_array($value) && !empty($value['#negation'])) {
        $groups[] = $value;
      }
    }
    return $groups;
  }

}
