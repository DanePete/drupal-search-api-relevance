<?php

declare(strict_types=1);

namespace Drupal\search_api_relevance\Replay;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\Component\Plugin\Exception\PluginException;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Extension\ModuleHandlerInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\Core\Session\AnonymousUserSession;
use Drupal\Core\Session\UserSession;
use Drupal\search_api\IndexInterface;
use Drupal\search_api\ParseMode\ParseModePluginManager;
use Drupal\search_api\Plugin\views\filter\SearchApiFulltext;
use Drupal\search_api\Plugin\views\query\SearchApiQuery;
use Drupal\search_api\SearchApiException;
use Drupal\search_api_relevance\Overlay;
use Drupal\search_api_relevance\QueryOptions;
use Drupal\search_api_relevance\Report\ReportRepository;
use Drupal\user\Entity\Role;
use Drupal\views\Views;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Re-runs logged queries with and without a candidate change.
 *
 * The replay reads the live index and writes nothing: it only executes
 * searches, tagged and flagged so they are never logged. It runs them as a
 * visitor with the configured role (anonymous by default), so the comparison
 * shows what that audience gets, and through the Views display each query was
 * logged from when there is one, so its bundle, status and facet filters
 * apply as they did for the visitor. Where the display cannot be rebuilt the
 * query is run bare on the index.
 * It stops at a query count and a time budget, both capped in config schema,
 * so it can never become an unbounded load on the search backend.
 */
final class ReplayRunner {

  /**
   * The search ID replay queries carry.
   */
  public const SEARCH_ID = 'search_api_relevance:replay';

  /**
   * The made-up user ID of a replay account that is not anonymous.
   *
   * No real user has it, so ownership-based access never matches.
   */
  public const REPLAY_UID = 4294967290;

  public function __construct(
    protected ConfigFactoryInterface $configFactory,
    protected ReportRepository $reports,
    #[Autowire(service: 'plugin.manager.search_api.parse_mode')]
    protected ParseModePluginManager $parseModeManager,
    protected TimeInterface $time,
    protected ModuleHandlerInterface $moduleHandler,
    #[Autowire(service: 'logger.channel.search_api_relevance')]
    protected LoggerInterface $logger,
  ) {}

  /**
   * Runs a replay.
   *
   * @param \Drupal\search_api\IndexInterface $index
   *   The live index.
   * @param \Drupal\search_api_relevance\Overlay $candidate
   *   The unsaved change.
   * @param list<array{keys: string, langcode?: string}|string> $priority_keys
   *   Queries replayed first whatever their rank, such as the query a
   *   proposal was written for, with the language whose synonyms apply.
   * @param array{query_limit?: int, time_limit?: int, days?: int, results_compared?: int} $options
   *   Overrides of the configured limits; values are clamped to the same
   *   bounds the settings form enforces.
   *
   * @return array<string, mixed>
   *   The replay report; see ReplayReport for its keys.
   */
  public function run(IndexInterface $index, Overlay $candidate, array $priority_keys = [], array $options = []): array {
    $config = $this->configFactory->get('search_api_relevance.settings');
    $query_limit = self::clamp($options['query_limit'] ?? $config->get('replay.query_limit'), 1, 500, 50);
    $time_limit = self::clamp($options['time_limit'] ?? $config->get('replay.time_limit'), 1, 120, 20);
    $days = self::clamp($options['days'] ?? $config->get('replay.days'), 1, 365, 30);
    $top = self::clamp($options['results_compared'] ?? $config->get('replay.results_compared'), 1, 50, 10);

    $account = $this->account();
    $started = $this->time->getCurrentMicroTime();
    $deadline = $started + $time_limit;
    $now = $this->time->getRequestTime();

    $queries = [];
    foreach ($priority_keys as $priority) {
      $keys = trim(is_array($priority) ? (string) $priority['keys'] : (string) $priority);
      $langcode = is_array($priority) ? (string) ($priority['langcode'] ?? '') : '';
      if ($keys !== '') {
        $queries[$keys . "\0" . $langcode] = [
          'keys' => $keys,
          'parse_mode' => 'terms',
          'langcode' => $langcode,
          'searches' => 0,
          'search_id' => '',
        ];
      }
    }
    foreach ($this->reports->replayQueries((string) $index->id(), $now - $days * 86400, $now, $query_limit) as $row) {
      $key = $row['keys'] . "\0" . $row['langcode'];
      // A priority query without a language takes the logged one.
      $bare = $row['keys'] . "\0";
      if (isset($queries[$bare]) && !isset($queries[$key])) {
        $queries[$key] = $queries[$bare];
        unset($queries[$bare]);
        $queries[$key]['langcode'] = $row['langcode'];
      }
      if (isset($queries[$key])) {
        $queries[$key]['parse_mode'] = $row['parse_mode'];
        $queries[$key]['searches'] = $row['searches'];
        $queries[$key]['search_id'] = $row['search_id'];
      }
      else {
        $queries[$key] = $row;
      }
    }
    $queries = array_slice(array_values($queries), 0, $query_limit);

    $rows = [];
    $truncated = FALSE;
    $errors = 0;
    foreach ($queries as $query) {
      if ($this->time->getCurrentMicroTime() >= $deadline) {
        $truncated = TRUE;
        break;
      }
      try {
        $before = $this->search($index, $query['keys'], $query['parse_mode'], NULL, $top, $query['langcode'], $query['search_id'] ?? '', $account);
        $after = $this->search($index, $query['keys'], $query['parse_mode'], $candidate, $top, $query['langcode'], $query['search_id'] ?? '', $account);
        $rows[] = ReplayReport::compare($query, $before, $after);
      }
      catch (SearchApiException | PluginException $e) {
        $errors++;
        $rows[] = ReplayReport::failed($query, $e->getMessage());
      }
    }

    $report = ReplayReport::build((string) $index->id(), $rows, [
      'ran' => $now,
      'elapsed' => round($this->time->getCurrentMicroTime() - $started, 3),
      'requested' => count($queries),
      'truncated' => $truncated,
      'errors' => $errors,
      'query_limit' => $query_limit,
      'time_limit' => $time_limit,
      'days' => $days,
      'results_compared' => $top,
      'role' => $this->role(),
      // How many items that audience can see at all. A replay run as an
      // account that sees nothing proves nothing: every query would read
      // "no change, no results" and look harmless.
      'visible_items' => $this->visibleItems($index, $account),
    ]);
    $this->logger->info('Replayed @done of @total queries on index %index in @seconds s (@changed changed).', [
      '@done' => $report['completed'],
      '@total' => $report['requested'],
      '%index' => $index->id(),
      '@seconds' => $report['elapsed'],
      '@changed' => $report['summary']['changed'],
    ]);
    return $report;
  }

  /**
   * Executes one replay search.
   *
   * @return array{count: int, top: list<string>}
   *   The result count and the top item IDs.
   *
   * @throws \Drupal\search_api\SearchApiException
   * @throws \Drupal\Component\Plugin\Exception\PluginException
   */
  public function search(IndexInterface $index, string $keys, string $parse_mode, ?Overlay $overlay, int $top, string $langcode = '', string $search_id = '', ?AccountInterface $account = NULL): array {
    $account ??= $this->account();
    if ($search_id !== '') {
      $through_display = $this->searchThroughDisplay($index, $search_id, $keys, $overlay, $top, $langcode, $account);
      if ($through_display !== NULL) {
        return $through_display;
      }
    }
    $query = $index->query();
    $mode = $parse_mode !== '' && $this->parseModeManager->hasDefinition($parse_mode) ? $parse_mode : 'terms';
    /** @var \Drupal\search_api\ParseMode\ParseModeInterface $parse_mode_plugin */
    $parse_mode_plugin = $this->parseModeManager->createInstance($mode);
    $query->setParseMode($parse_mode_plugin);
    $query->keys($keys);
    $query->range(0, $top);
    $query->setSearchId(self::SEARCH_ID);
    $query->addTag(QueryOptions::REPLAY_TAG);
    $query->setOption(QueryOptions::SKIP_LOG, TRUE);
    $query->setOption('search_api_access_account', $account);
    if ($overlay !== NULL) {
      $query->setOption(Overlay::QUERY_OPTION, $overlay->toArray());
    }
    if ($langcode !== '') {
      // The language's synonym sets apply; results are not restricted.
      $query->setOption(QueryOptions::LANGCODE, $langcode);
    }
    $results = $query->execute();
    return [
      'count' => (int) ($results->getResultCount() ?? count($results->getResultItems())),
      'top' => array_map('strval', array_keys($results->getResultItems())),
    ];
  }

  /**
   * Counts the items the replay audience can find on an index.
   *
   * Used to tell a term that matches a handful of items from one that
   * matches the catalogue, and a replay that sees nothing from one that
   * means something.
   *
   * @throws \Drupal\search_api\SearchApiException
   * @throws \Drupal\Component\Plugin\Exception\PluginException
   */
  public function indexSize(IndexInterface $index, ?AccountInterface $account = NULL): int {
    $query = $index->query();
    $query->range(0, 1);
    $query->setSearchId(self::SEARCH_ID);
    $query->addTag(QueryOptions::REPLAY_TAG);
    $query->setOption(QueryOptions::SKIP_LOG, TRUE);
    $query->setOption('search_api_access_account', $account ?? $this->account());
    $results = $query->execute();
    return (int) ($results->getResultCount() ?? count($results->getResultItems()));
  }

  /**
   * Returns the role replays run as; anonymous when it is unset or gone.
   */
  public function role(): string {
    $role = (string) $this->configFactory->get('search_api_relevance.settings')->get('replay.role');
    return $role !== '' && $role !== AccountInterface::ANONYMOUS_ROLE && Role::load($role) !== NULL ? $role : AccountInterface::ANONYMOUS_ROLE;
  }

  /**
   * Returns the account replays run as.
   *
   * A stand-in user with the configured role, so what a signed-in audience
   * (customers, members, staff) sees can be compared, not only the public.
   */
  public function account(): AccountInterface {
    $role = $this->role();
    if ($role === AccountInterface::ANONYMOUS_ROLE) {
      return new AnonymousUserSession();
    }
    return new UserSession([
      'uid' => self::REPLAY_UID,
      'name' => 'search_api_relevance_replay',
      'roles' => array_values(array_unique([AccountInterface::AUTHENTICATED_ROLE, $role])),
    ]);
  }

  /**
   * Counts what the account sees, 0 when even that fails.
   */
  private function visibleItems(IndexInterface $index, AccountInterface $account): int {
    try {
      return $this->indexSize($index, $account);
    }
    catch (SearchApiException | PluginException) {
      return 0;
    }
  }

  /**
   * Runs a query through the Views display it was logged from.
   *
   * The display brings its own filters (content type, status, facets, the
   * language filter), the same ones the visitor's search had, so the replay
   * compares what that page would show. Anything that does not fit (not a
   * Views display, the display is gone or reads another index, no exposed
   * keyword filter) returns NULL and the caller searches the index directly.
   *
   * @return array{count: int, top: list<string>}|null
   *   The result count and top item IDs, or NULL when not applicable.
   */
  protected function searchThroughDisplay(IndexInterface $index, string $search_id, string $keys, ?Overlay $overlay, int $top, string $langcode, AccountInterface $account): ?array {
    if (!$this->moduleHandler->moduleExists('views') || preg_match('/^views_[a-z0-9_]+:(.+)$/', $search_id, $match) !== 1) {
      return NULL;
    }
    $parts = explode('__', $match[1]);
    $view = NULL;
    for ($i = 1; $i < count($parts); $i++) {
      $candidate = Views::getView(implode('__', array_slice($parts, 0, $i)));
      if ($candidate !== NULL && $candidate->setDisplay(implode('__', array_slice($parts, $i)))) {
        $view = $candidate;
        break;
      }
    }
    if ($view === NULL) {
      return NULL;
    }
    try {
      $identifier = NULL;
      foreach ($view->display_handler->getHandlers('filter') as $filter) {
        if ($filter instanceof SearchApiFulltext && $filter->isExposed() && !empty($filter->options['expose']['identifier'])) {
          $identifier = (string) $filter->options['expose']['identifier'];
          break;
        }
      }
      if ($identifier === NULL) {
        return NULL;
      }
      // Fresh results every time, whatever the display caches.
      $view->display_handler->overrideOption('cache', ['type' => 'none', 'options' => []]);
      $view->setExposedInput([$identifier => $keys]);
      $view->setItemsPerPage($top);
      $view->setCurrentPage(0);
      $view->setOffset(0);
      if (!$view->build() || !$view->query instanceof SearchApiQuery || $view->query->getIndex()->id() !== $index->id()) {
        return NULL;
      }
      $query = $view->query->getSearchApiQuery();
      if ($query === NULL) {
        return NULL;
      }
      $query->addTag(QueryOptions::REPLAY_TAG);
      $query->setOption(QueryOptions::SKIP_LOG, TRUE);
      $query->setOption('search_api_access_account', $account);
      if ($overlay !== NULL) {
        $query->setOption(Overlay::QUERY_OPTION, $overlay->toArray());
      }
      if ($langcode !== '') {
        $query->setOption(QueryOptions::LANGCODE, $langcode);
      }
      $view->execute();
      $results = $view->query->getSearchApiResults();
      return [
        'count' => (int) ($results->getResultCount() ?? count($results->getResultItems())),
        'top' => array_map('strval', array_keys($results->getResultItems())),
      ];
    }
    catch (\Exception $e) {
      $this->logger->notice('A replay could not run through the display %search_id and used the index directly (@class).', [
        '%search_id' => $search_id,
        '@class' => get_class($e),
      ]);
      return NULL;
    }
    finally {
      $view->destroy();
    }
  }

  /**
   * Clamps a configured number into its allowed range.
   */
  private static function clamp(mixed $value, int $min, int $max, int $default): int {
    if (!is_numeric($value)) {
      return $default;
    }
    return max($min, min($max, (int) $value));
  }

}
