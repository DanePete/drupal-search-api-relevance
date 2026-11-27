<?php

declare(strict_types=1);

namespace Drupal\search_api_relevance\Logging;

use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\search_api\Query\QueryInterface;
use Drupal\search_api_relevance\QueryOptions;
use Drupal\search_api_relevance\Text\KeysNormalizer;
use Symfony\Component\HttpFoundation\RequestStack;

/**
 * Decides which searches belong in the log.
 *
 * Shared by the log subscriber and the Views integration, so both agree on
 * which result pages are kept out of caches.
 */
class LogPolicy {

  /**
   * User-Agent fragments of crawlers that announce themselves.
   *
   * Crawlers follow search links and replay spam queries; counting them
   * buries real visitors' questions. Bots that pretend to be browsers are
   * not caught by this and are not meant to be. A bare "bot" suffix is not
   * enough: a phone maker's name ends in it ("CUBOT X30"), so the word must
   * stand alone or be followed by a version slash or a dash.
   */
  public const BOT_PATTERN = '/\bbot\b|[a-z]bot[\/\-]|crawl|spider|slurp|scrap|facebookexternalhit|bingpreview|headlesschrome|lighthouse|python-requests|curl\/|wget/i';

  public function __construct(
    protected ConfigFactoryInterface $configFactory,
    protected KeysNormalizer $normalizer,
    protected RequestStack $requestStack,
  ) {}

  /**
   * Whether a query is a visitor search that should be counted.
   *
   * Sampling is decided later; this is about what the search is, not
   * whether this particular one is kept.
   */
  public function applies(QueryInterface $query): bool {
    $config = $this->configFactory->get('search_api_relevance.settings');
    // A query restricted to no languages is answered empty without running.
    if (!$config->get('logging.enabled') || $query->wasAborted() || $query->getLanguages() === []) {
      return FALSE;
    }
    if (QueryOptions::isInternal($query) || $query->getOption(QueryOptions::SKIP_LOG) || $query->hasTag(QueryOptions::REPLAY_TAG)) {
      return FALSE;
    }
    foreach ((array) $config->get('logging.excluded_tags') as $tag) {
      if (is_string($tag) && $tag !== '' && $query->hasTag($tag)) {
        return FALSE;
      }
    }
    if (!$this->logsIndex((string) $query->getIndex()->id())) {
      return FALSE;
    }
    // Searches without keys are browsing, not searching.
    $keys = $this->normalizer->normalize($query->getOriginalKeys());
    if ($keys === '') {
      return FALSE;
    }
    // Keys fixed in code or in a view's configuration (a "related items"
    // block, say) are not a visitor's question, and counting them would
    // also keep every page showing them out of the page cache.
    if ($config->get('logging.request_keys_only') && !$this->keysFromRequest($keys)) {
      return FALSE;
    }
    return !($config->get('logging.skip_bots') && $this->isCrawler());
  }

  /**
   * Whether normalized keys appear in the current request.
   *
   * Looks at the query string, the POST body (AJAX views) and the route's
   * raw path parameters (search pages with keys in the path), one level of
   * nesting deep.
   */
  public function keysFromRequest(string $normalized_keys): bool {
    $request = $this->requestStack->getCurrentRequest();
    if (!$request) {
      return FALSE;
    }
    $raw_variables = $request->attributes->get('_raw_variables');
    $sources = [
      $request->query->all(),
      $request->request->all(),
      is_object($raw_variables) && method_exists($raw_variables, 'all') ? $raw_variables->all() : [],
    ];
    foreach ($sources as $values) {
      foreach ($values as $value) {
        foreach (is_array($value) ? $value : [$value] as $candidate) {
          if (is_scalar($candidate) && $this->normalizer->normalizeText((string) $candidate) === $normalized_keys) {
            return TRUE;
          }
        }
      }
    }
    return FALSE;
  }

  /**
   * Whether searches on an index are logged at all.
   */
  public function logsIndex(string $index_id): bool {
    $config = $this->configFactory->get('search_api_relevance.settings');
    if (!$config->get('logging.enabled')) {
      return FALSE;
    }
    $indexes = array_filter((array) $config->get('logging.indexes'));
    return $indexes === [] || in_array($index_id, $indexes, TRUE);
  }

  /**
   * Whether keyword result pages must stay out of caches.
   */
  public function countsCachedSearches(): bool {
    $config = $this->configFactory->get('search_api_relevance.settings');
    return (bool) $config->get('logging.enabled') && (bool) $config->get('logging.count_cached');
  }

  /**
   * Whether the current request comes from a self-declared crawler.
   */
  public function isCrawler(): bool {
    $agent = (string) $this->requestStack->getCurrentRequest()?->headers->get('User-Agent', '');
    return $agent !== '' && preg_match(self::BOT_PATTERN, $agent) === 1;
  }

}
