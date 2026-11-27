<?php

declare(strict_types=1);

namespace Drupal\search_api_relevance\Controller;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\Component\Utility\Crypt;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\DependencyInjection\AutowireTrait;
use Drupal\Core\DependencyInjection\ContainerInjectionInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Flood\FloodInterface;
use Drupal\Core\Site\Settings;
use Drupal\search_api\IndexInterface;
use Drupal\search_api_relevance\Logging\LogPolicy;
use Drupal\search_api_relevance\Logging\LogStorage;
use Drupal\search_api_relevance\Text\LogKeysPreparer;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Receives result-click beacons from search pages.
 *
 * The endpoint is public, so everything about it is defensive:
 * - it does nothing unless click tracking is switched on;
 * - bodies over 2 KB are refused before they are parsed;
 * - cross-site posts are refused (Sec-Fetch-Site / Origin);
 * - each client may send max_per_hour beacons, counted by core flood
 *   control under a keyed hash of the address, never the address itself;
 * - keys are redacted and normalized like logged searches, and a click is
 *   kept only when the log holds a search for those keys from the last
 *   day, so the endpoint cannot write arbitrary text into reports;
 * - accepted and dropped clicks get the same 204, so the response never
 *   reveals whether anyone searched for something.
 */
final class ClickController implements ContainerInjectionInterface {

  use AutowireTrait;

  /**
   * Largest accepted request body, in bytes.
   */
  public const MAX_BODY = 2048;

  /**
   * The flood control event name.
   */
  public const FLOOD_EVENT = 'search_api_relevance.click';

  /**
   * How far back a matching logged search may be, in seconds.
   */
  public const MATCH_WINDOW = 86400;

  public function __construct(
    protected ConfigFactoryInterface $configFactory,
    protected EntityTypeManagerInterface $entityTypeManager,
    protected FloodInterface $flood,
    protected LogKeysPreparer $preparer,
    protected LogStorage $storage,
    protected TimeInterface $time,
    protected LogPolicy $policy,
  ) {}

  /**
   * Records one click.
   */
  public function record(Request $request): Response {
    $config = $this->configFactory->get('search_api_relevance.settings');
    if (!$config->get('click_tracking.enabled') || !$config->get('logging.enabled')) {
      return $this->respond(Response::HTTP_NOT_FOUND);
    }
    $length = $request->headers->get('Content-Length');
    if (($length !== NULL && (!ctype_digit($length) || (int) $length > self::MAX_BODY)) || strlen((string) $request->getContent()) > self::MAX_BODY) {
      return $this->respond(Response::HTTP_REQUEST_ENTITY_TOO_LARGE);
    }
    if (!$this->isSameOrigin($request)) {
      return $this->respond(Response::HTTP_FORBIDDEN);
    }

    $identifier = Crypt::hmacBase64((string) $request->getClientIp(), Settings::getHashSalt() . self::FLOOD_EVENT);
    $limit = max(1, (int) ($config->get('click_tracking.max_per_hour') ?? 120));
    if (!$this->flood->isAllowed(self::FLOOD_EVENT, $limit, 3600, $identifier)) {
      return $this->respond(Response::HTTP_TOO_MANY_REQUESTS);
    }
    $this->flood->register(self::FLOOD_EVENT, 3600, $identifier);

    $index_id = $request->request->get('index');
    $raw_keys = $request->request->get('keys');
    $position = $request->request->get('position', '0');
    if (!is_string($index_id) || !preg_match('/^[a-z0-9_]{1,50}$/', $index_id)
      || !is_string($raw_keys) || $raw_keys === '' || mb_strlen($raw_keys) > 512
      || !is_string($position) || !ctype_digit($position) || (int) $position > 1000) {
      return $this->respond(Response::HTTP_BAD_REQUEST);
    }
    $index = $this->entityTypeManager->getStorage('search_api_index')->load($index_id);
    if (!$index instanceof IndexInterface || !$index->status() || !$this->policy->logsIndex($index_id)) {
      return $this->respond(Response::HTTP_BAD_REQUEST);
    }
    $keys = $this->preparer->prepare($raw_keys);
    if ($keys === NULL) {
      return $this->respond(Response::HTTP_NO_CONTENT);
    }

    $now = $this->time->getRequestTime();
    if ($this->storage->hasSearchSince($index_id, $keys, $now - self::MATCH_WINDOW)) {
      $this->storage->insertClick($index_id, $keys, (int) $position, $now);
    }
    return $this->respond(Response::HTTP_NO_CONTENT);
  }

  /**
   * Whether the request comes from a page of this site.
   *
   * Browsers send Sec-Fetch-Site on every fetch and beacon; Origin is the
   * fallback for older ones. A request carrying neither (curl) is accepted:
   * forging the headers is trivial for a script anyway, and the flood limit
   * and log matching are what bound such a client.
   */
  protected function isSameOrigin(Request $request): bool {
    $site = $request->headers->get('Sec-Fetch-Site');
    if ($site !== NULL) {
      return $site === 'same-origin';
    }
    $origin = $request->headers->get('Origin');
    if ($origin !== NULL && $origin !== 'null') {
      return rtrim($origin, '/') === $request->getSchemeAndHttpHost();
    }
    return TRUE;
  }

  /**
   * Builds an empty, uncacheable response.
   */
  protected function respond(int $status): Response {
    $response = new Response('', $status);
    $response->headers->set('Cache-Control', 'no-store, private');
    return $response;
  }

}
