<?php

declare(strict_types=1);

namespace Drupal\search_api_relevance\EventSubscriber;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\Cache\RefinableCacheableDependencyInterface;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\PageCache\ResponsePolicy\KillSwitch;
use Drupal\search_api\Event\ProcessingResultsEvent;
use Drupal\search_api\Event\SearchApiEvents;
use Drupal\search_api\Query\QueryInterface;
use Drupal\search_api_relevance\Event\QueryLogEvent;
use Drupal\search_api_relevance\Event\SearchApiRelevanceEvents;
use Drupal\search_api_relevance\Language\QueryLanguageResolver;
use Drupal\search_api_relevance\Logging\LogEntry;
use Drupal\search_api_relevance\Logging\LogPolicy;
use Drupal\search_api_relevance\Logging\QueryLogBuffer;
use Drupal\search_api_relevance\Logging\Sampler;
use Drupal\search_api_relevance\QueryOptions;
use Drupal\search_api_relevance\Text\KeysNormalizer;
use Drupal\search_api_relevance\Text\LogKeysPreparer;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;

/**
 * Logs executed searches.
 *
 * Only cheap in-memory work happens here; the insert waits for
 * QueryLogBuffer::destruct(), after the response has been sent.
 */
final class QueryLogSubscriber implements EventSubscriberInterface {

  public function __construct(
    protected ConfigFactoryInterface $configFactory,
    protected KeysNormalizer $normalizer,
    protected LogKeysPreparer $preparer,
    protected Sampler $sampler,
    protected QueryLogBuffer $buffer,
    protected TimeInterface $time,
    protected EventDispatcherInterface $eventDispatcher,
    protected LogPolicy $policy,
    protected KillSwitch $killSwitch,
    protected QueryLanguageResolver $languageResolver,
  ) {}

  /**
   * {@inheritdoc}
   */
  public static function getSubscribedEvents(): array {
    // Late, so the logged count includes pins and other result alterations.
    return [SearchApiEvents::PROCESSING_RESULTS => ['onProcessingResults', -100]];
  }

  /**
   * Buffers a log entry for a finished search.
   */
  public function onProcessingResults(ProcessingResultsEvent $event): void {
    $results = $event->getResults();
    $query = $results->getQuery();
    // Backends report the count as they get it; the database backend hands
    // over a numeric string.
    $count = $results->getResultCount();
    $entry = $this->buildEntry($query, is_numeric($count) ? (int) $count : NULL, count($results->getResultItems()));
    if ($entry !== NULL) {
      $this->buffer->add($entry);
    }
  }

  /**
   * Builds the entry for a query, or NULL when it must not be logged.
   *
   * @param \Drupal\search_api\Query\QueryInterface $query
   *   The executed query.
   * @param int|null $result_count
   *   The reported result count, NULL when the count was skipped.
   * @param int $returned
   *   The number of items actually returned.
   */
  public function buildEntry(QueryInterface $query, ?int $result_count, int $returned): ?LogEntry {
    if (!$this->policy->applies($query)) {
      return NULL;
    }
    if ($this->policy->countsCachedSearches()) {
      // A page served from a cache never runs the search, so it would never
      // be counted; popular queries would look rare. Keyword result pages
      // therefore bypass the page caches and the Search API results cache.
      $this->killSwitch->trigger();
      if ($query instanceof RefinableCacheableDependencyInterface) {
        $query->mergeCacheMaxAge(0);
      }
    }
    $config = $this->configFactory->get('search_api_relevance.settings');
    $index_id = (string) $query->getIndex()->id();
    $raw = $this->normalizer->flatten($query->getOriginalKeys());
    $sample_rate = max(1, min(100, (int) ($config->get('logging.sample_rate') ?? 100)));
    if (!$this->sampler->shouldSample($sample_rate)) {
      return NULL;
    }
    $keys = $this->preparer->prepare($raw);
    if ($keys === NULL) {
      return NULL;
    }

    $log_event = new QueryLogEvent($query, $keys);
    $this->eventDispatcher->dispatch($log_event, SearchApiRelevanceEvents::QUERY_LOG);
    if ($log_event->isSkipped()) {
      return NULL;
    }
    $keys = $this->preparer->finish($log_event->getKeys());
    if ($keys === NULL) {
      return NULL;
    }

    $offset = max(0, (int) ($query->getOption('offset') ?? 0));
    $limit = (int) ($query->getOption('limit') ?? 0);
    $plan = $query->getOption(QueryOptions::PLAN);
    if (is_array($plan) && !empty($plan['active']) && isset($plan['requested'])) {
      // Pins changed the backend range; log the page the visitor asked for.
      $offset = (int) $plan['requested']['offset'];
      $limit = (int) ($plan['requested']['limit'] ?? 0);
    }
    $page = $limit > 0 ? intdiv($offset, $limit) : 0;

    return new LogEntry(
      indexId: $index_id,
      searchId: mb_substr((string) $query->getSearchId(FALSE), 0, 128),
      keys: $keys,
      parseMode: (string) $query->getParseMode()->getPluginId(),
      // The language the search ran in (its filter or option), which is the
      // one whose synonym sets applied, not necessarily the page's.
      langcode: $this->languageResolver->languages($query)[0],
      resultCount: $result_count ?? $returned,
      page: $page,
      sampleRate: $sample_rate,
      created: $this->time->getRequestTime(),
    );
  }

}
