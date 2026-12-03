<?php

declare(strict_types=1);

namespace Drupal\search_api_relevance\Plugin\search_api\processor;

use Drupal\Core\Cache\RefinableCacheableDependencyInterface;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Plugin\PluginFormInterface;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\search_api\Attribute\SearchApiProcessor;
use Drupal\search_api\Plugin\PluginFormTrait;
use Drupal\search_api\Processor\ProcessorPluginBase;
use Drupal\search_api\Query\ConditionGroupInterface;
use Drupal\search_api\Query\QueryInterface;
use Drupal\search_api\Query\ResultSetInterface;
use Drupal\search_api\SearchApiException;
use Drupal\search_api_relevance\EventSubscriber\PinEligibilitySubscriber;
use Drupal\search_api_relevance\Overlay;
use Drupal\search_api_relevance\QueryOptions;
use Drupal\search_api_relevance\Rules\RankingPlan;
use Drupal\search_api_relevance\Rules\RuleRepository;
use Drupal\search_api_relevance\Text\KeysNormalizer;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Pins, boosts and hides items for queries matching a rule.
 *
 * Works in three steps, because the right moment for each differs:
 * 1. preprocess_query (this class): match rules against the typed query and
 *    record a plan on the query.
 * 2. search_api.query_pre_execute (PinEligibilitySubscriber, after facets
 *    added their filters): exclude the pins and hidden items from the
 *    natural results and set the range the backend must return.
 * 3. postprocess_query (this class, before highlighting): keep only the pins
 *    that pass the query's final filters (including those added by tag
 *    listeners and alter hooks, which run after step 2), put them on top,
 *    re-rank the boost window and fix the result count.
 *
 * Pins and boosts apply only while results are ordered by relevance; hidden
 * items stay hidden under any order.
 *
 * @see \Drupal\search_api_relevance\EventSubscriber\PinEligibilitySubscriber
 * @see \Drupal\search_api_relevance\Rules\RankingPlan
 */
#[SearchApiProcessor(
  id: 'search_api_relevance_rules',
  label: new TranslatableMarkup('Ranking rules (pins, boosts, hidden items)'),
  description: new TranslatableMarkup('Pins chosen items to the top, boosts or buries others and hides some when a query matches a rule. Pins and boosts apply only while results are sorted by relevance.'),
  stages: [
    'preprocess_query' => -45,
    'postprocess_query' => -50,
  ],
)]
class PinsAndBoosts extends ProcessorPluginBase implements PluginFormInterface {

  use PluginFormTrait;

  /**
   * The largest configurable re-rank window.
   */
  public const MAX_WINDOW = 500;

  /**
   * The largest configurable number of pins per query.
   */
  public const MAX_PINS = 50;

  /**
   * The rule repository.
   */
  protected RuleRepository $ruleRepository;

  /**
   * The keys normalizer.
   */
  protected KeysNormalizer $keysNormalizer;

  /**
   * The logger.
   */
  protected LoggerInterface $logger;

  /**
   * {@inheritdoc}
   *
   * @param \Symfony\Component\DependencyInjection\ContainerInterface $container
   *   The service container.
   * @param array<string, mixed> $configuration
   *   The plugin configuration.
   * @param string $plugin_id
   *   The plugin ID.
   * @param mixed $plugin_definition
   *   The plugin definition.
   */
  public static function create(ContainerInterface $container, array $configuration, $plugin_id, $plugin_definition): static {
    $processor = parent::create($container, $configuration, $plugin_id, $plugin_definition);
    $processor->ruleRepository = $container->get(RuleRepository::class);
    $processor->keysNormalizer = $container->get(KeysNormalizer::class);
    $processor->logger = $container->get('logger.channel.search_api_relevance');
    return $processor;
  }

  /**
   * {@inheritdoc}
   *
   * @return array<string, mixed>
   *   The default configuration.
   */
  public function defaultConfiguration(): array {
    return [
      'rerank_window' => 50,
      'max_pins' => 10,
    ];
  }

  /**
   * {@inheritdoc}
   *
   * @param array<string, mixed> $form
   *   The form.
   * @param \Drupal\Core\Form\FormStateInterface $form_state
   *   The form state.
   *
   * @return array<string, mixed>
   *   The configuration form.
   */
  public function buildConfigurationForm(array $form, FormStateInterface $form_state): array {
    $form['rerank_window'] = [
      '#type' => 'number',
      '#title' => $this->t('Re-rank window'),
      '#description' => $this->t('Boosts re-order this many leading results. While a page falls inside the window, the backend returns the whole window, so keep it small on slow backends.'),
      '#min' => 1,
      '#max' => self::MAX_WINDOW,
      '#required' => TRUE,
      '#default_value' => $this->configuration['rerank_window'],
    ];
    $form['max_pins'] = [
      '#type' => 'number',
      '#title' => $this->t('Maximum pinned items per query'),
      '#min' => 1,
      '#max' => self::MAX_PINS,
      '#required' => TRUE,
      '#default_value' => $this->configuration['max_pins'],
    ];
    return $form;
  }

  /**
   * {@inheritdoc}
   *
   * @param array<mixed> $form
   *   The form.
   * @param \Drupal\Core\Form\FormStateInterface $form_state
   *   The form state.
   */
  public function submitConfigurationForm(array &$form, FormStateInterface $form_state): void {
    $this->setConfiguration([
      'rerank_window' => (int) $form_state->getValue('rerank_window'),
      'max_pins' => (int) $form_state->getValue('max_pins'),
    ] + $this->configuration);
  }

  /**
   * {@inheritdoc}
   *
   * @param array<string, mixed>|null $old_settings
   *   The previous settings.
   * @param array<string, mixed>|null $new_settings
   *   The new settings.
   */
  public function requiresReindexing(?array $old_settings = NULL, ?array $new_settings = NULL): bool {
    return FALSE;
  }

  /**
   * {@inheritdoc}
   */
  public function preprocessSearchQuery(QueryInterface $query): void {
    if ($query->getOption(QueryOptions::DISABLE_RULES)) {
      return;
    }
    if ($query instanceof RefinableCacheableDependencyInterface) {
      $query->addCacheTags([RuleRepository::CACHE_TAG]);
    }
    $keys = $this->keysNormalizer->normalize($query->getOriginalKeys());
    if ($keys === '') {
      return;
    }
    $rules = $this->ruleRepository->matching((string) $this->index->id(), $keys, Overlay::fromQuery($query));
    if ($rules === []) {
      return;
    }

    $max_pins = max(1, min(self::MAX_PINS, (int) ($this->configuration['max_pins'] ?? 10)));
    $pins = [];
    $boosts = [];
    $hidden = [];
    foreach ($rules as $rule) {
      foreach ((array) ($rule['hidden'] ?? []) as $item_id) {
        $hidden[(string) $item_id] = (string) $item_id;
      }
      foreach ((array) ($rule['pins'] ?? []) as $item_id) {
        $item_id = (string) $item_id;
        if ($item_id !== '' && count($pins) < $max_pins && !in_array($item_id, $pins, TRUE)) {
          $pins[] = $item_id;
        }
      }
      foreach ((array) ($rule['boosts'] ?? []) as $boost) {
        if (!is_array($boost) || !isset($boost['item_id'], $boost['factor'])) {
          continue;
        }
        $item_id = (string) $boost['item_id'];
        // Two matching rules boosting one item multiply, as two independent
        // reasons to rank it higher would.
        $boosts[$item_id] = ($boosts[$item_id] ?? 1.0) * (float) $boost['factor'];
      }
    }
    // A visitor who sorted by date or price asked for that order: pins and
    // boosts stand down, hiding still applies.
    if (!QueryOptions::isSortedByRelevance($query)) {
      $pins = [];
      $boosts = [];
    }
    // Hiding wins over pinning and boosting the same item.
    unset($hidden['']);
    $pins = array_values(array_diff($pins, $hidden));
    $boosts = array_diff_key($boosts, $hidden);
    if ($pins === [] && $boosts === [] && $hidden === []) {
      return;
    }
    $query->setOption(QueryOptions::PLAN, [
      'rules' => array_map(static fn (array $rule): string => (string) ($rule['id'] ?? ''), $rules),
      'pins' => $pins,
      'hidden' => array_values($hidden),
      'boosts' => $boosts,
      'window' => max(1, min(self::MAX_WINDOW, (int) ($this->configuration['rerank_window'] ?? 50))),
      'prepared' => FALSE,
    ]);
  }

  /**
   * {@inheritdoc}
   *
   * @param \Drupal\search_api\Query\ResultSetInterface<string, \Drupal\search_api\Item\ItemInterface> $results
   *   The results.
   */
  public function postprocessSearchResults(ResultSetInterface $results): void {
    $query = $results->getQuery();
    $plan = $query->getOption(QueryOptions::PLAN);
    if (!is_array($plan) || empty($plan['prepared']) || empty($plan['active'])) {
      return;
    }
    $planned_pins = count((array) $plan['eligible']);
    $eligible = (array) $plan['eligible'];
    if (empty($plan['checked'])) {
      // Only now is every filter on the query: Search API runs the
      // "search_api.query_pre_execute.TAG" listeners and the alter hooks
      // after the event that planned the page, and a pin must pass their
      // filters as well as the visitor's.
      $eligible = $eligible === [] ? [] : $this->eligiblePins($query, array_values(array_map('strval', $eligible)));
      $plan['eligible'] = $eligible;
      $plan['checked'] = TRUE;
      $query->setOption(QueryOptions::PLAN, $plan);
    }
    $layout = $plan['layout'];
    $items = $results->getResultItems();

    // Something set the range again after the plan was made. Views' Search
    // API cache plugins pre-execute the query to build their cache key and
    // only then set the pager's range, so the backend fetched the visitor's
    // page instead of the planned natural slice. That range is the real
    // request: plan for it and fetch the right natural slice. The same
    // happens when fewer pins passed the final check than were planned for.
    $offset = $query->getOption('offset');
    $limit = $query->getOption('limit');
    $actual = ['offset' => (int) ($offset ?? 0), 'limit' => $limit === NULL ? NULL : (int) $limit];
    $range_moved = !isset($plan['applied']) || $plan['applied'] !== $actual;
    if ($range_moved || count($eligible) !== $planned_pins) {
      $requested = $range_moved || !is_array($plan['requested'] ?? NULL) ? $actual : $plan['requested'];
      $actual = [
        'offset' => (int) ($requested['offset'] ?? 0),
        'limit' => isset($requested['limit']) ? (int) $requested['limit'] : NULL,
      ];
      $layout = RankingPlan::plan($actual['offset'], $actual['limit'], count($eligible), (array) $plan['boosts'] !== [], (int) $plan['window']);
      $natural_items = $this->fetchNatural($query, $layout);
      if ($natural_items === NULL) {
        // The backend failed: show the page as the backend returned it.
        return;
      }
      $items = $natural_items;
      $plan['layout'] = $layout;
      $plan['requested'] = $actual;
      $query->setOption(QueryOptions::PLAN, $plan);
    }

    $list = [];
    $top_score = 0.0;
    foreach ($items as $id => $item) {
      $score = (float) $item->getScore();
      $top_score = max($top_score, $score);
      $list[] = ['id' => (string) $id, 'score' => $score];
    }
    if ($layout['rerank']) {
      $list = RankingPlan::rerank($list, (array) $plan['boosts'], (int) $plan['window']);
    }
    $natural = array_slice($list, (int) $layout['natural_start'], $layout['natural_length'] === NULL ? NULL : (int) $layout['natural_length']);

    $final = [];
    $fields_helper = $this->getFieldsHelper();
    foreach (array_slice($eligible, (int) $layout['pin_start'], (int) $layout['pin_length']) as $item_id) {
      $item = $fields_helper->createItem($this->index, (string) $item_id);
      // Pins carry the page's top score so score-based displays stay sane.
      $item->setScore($top_score > 0 ? $top_score : 1.0);
      $final[(string) $item_id] = $item;
    }
    foreach ($natural as $row) {
      if (!isset($items[$row['id']])) {
        continue;
      }
      $item = $items[$row['id']];
      $item->setScore($row['score']);
      $final[$row['id']] = $item;
    }
    $results->setResultItems($final);

    $count = $results->getResultCount();
    if ($count !== NULL) {
      $results->setResultCount((int) $count + count($eligible));
    }
  }

  /**
   * Returns the pins the finished query's filters let through, in pin order.
   *
   * A filter-only copy of the query is sent straight to the backend (no
   * processors, no events, no results cache), so it cannot recurse or
   * disturb facets.
   *
   * @param \Drupal\search_api\Query\QueryInterface $query
   *   The executed query, with every filter on it.
   * @param list<string> $pins
   *   Pinned item IDs.
   *
   * @return list<string>
   *   The eligible item IDs.
   */
  protected function eligiblePins(QueryInterface $query, array $pins): array {
    $check = clone $query;
    $check->getResults()->setResultItems([]);
    // The pins were excluded from the natural results; the check must see
    // them.
    $conditions = &$check->getConditionGroup()->getConditions();
    $conditions = array_values(array_filter($conditions, static fn ($condition): bool => !($condition instanceof ConditionGroupInterface && $condition->hasTag(PinEligibilitySubscriber::PIN_EXCLUSION_TAG))));
    unset($conditions);
    // Words the visitor excluded ("tv -samsung") stay in the check, so a pin
    // never overrides an exclusion; the positive words go, since a pin is
    // placed whether or not it matches them.
    $negated = self::exclusions($query->getKeys());
    $check->keys($negated === [] ? NULL : ['#conjunction' => 'AND'] + $negated);
    $sorts = &$check->getSorts();
    $sorts = [];
    unset($sorts);
    $check->addCondition('search_api_id', $pins, 'IN');
    $check->range(0, count($pins));
    $check->setOption(QueryOptions::INTERNAL, TRUE);
    $check->setOption(QueryOptions::PLAN, NULL);
    $check->setOption('search_api_facets', NULL);
    $check->setOption('skip result count', TRUE);
    try {
      $this->index->getServerInstance()->search($check);
    }
    catch (SearchApiException $e) {
      // Fail closed for the pins, open for the search: without the check the
      // pins are dropped and the search works. Backend messages can echo the
      // query, so only the class is logged.
      $this->logger->warning('Pinned items were skipped because the eligibility check failed on index %index (@class).', [
        '%index' => $this->index->id(),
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
  protected static function exclusions(array|string|null $keys): array {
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

  /**
   * Fetches a natural slice with a copy of the finished query.
   *
   * @param \Drupal\search_api\Query\QueryInterface $query
   *   The executed query; its conditions already exclude the pins.
   * @param array<string, mixed> $layout
   *   The layout from RankingPlan::plan().
   *
   * @return array<string, \Drupal\search_api\Item\ItemInterface<string, \Drupal\search_api\Item\FieldInterface>>|null
   *   The items in backend order, or NULL when the backend failed.
   */
  protected function fetchNatural(QueryInterface $query, array $layout): ?array {
    $fetch = clone $query;
    $fetch->getResults()->setResultItems([]);
    $fetch->range($layout['fetch_offset'], $layout['fetch_limit']);
    $fetch->setOption(QueryOptions::INTERNAL, TRUE);
    $fetch->setOption(QueryOptions::PLAN, NULL);
    $fetch->setOption('search_api_facets', NULL);
    $fetch->setOption('skip result count', TRUE);
    try {
      $this->index->getServerInstance()->search($fetch);
    }
    catch (SearchApiException $e) {
      // Backend messages can echo the query, so only the class is logged.
      $this->logger->warning('Pins and boosts were skipped on index %index because a search failed (@class).', [
        '%index' => $this->index->id(),
        '@class' => get_class($e),
      ]);
      return NULL;
    }
    return $fetch->getResults()->getResultItems();
  }

}
