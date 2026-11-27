<?php

declare(strict_types=1);

namespace Drupal\search_api_relevance\Logging;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\State\StateInterface;
use Drupal\search_api_relevance\Proposal\ReplayScrubber;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Deletes logged searches and clicks past the retention period.
 */
class LogPurger {

  /**
   * The state key holding the outcome of the last purge.
   */
  public const STATE_KEY = 'search_api_relevance.purge';

  /**
   * Seconds one cron run may spend purging.
   */
  public const CRON_BUDGET = 5.0;

  public function __construct(
    protected LogStorage $storage,
    protected ConfigFactoryInterface $configFactory,
    protected TimeInterface $time,
    protected StateInterface $state,
    protected ReplayScrubber $scrubber,
    #[Autowire(service: 'logger.channel.search_api_relevance')]
    protected LoggerInterface $logger,
  ) {}

  /**
   * Purges expired rows within a time budget.
   *
   * A backlog larger than one budget (after retention is shortened, say)
   * is worked off over the following cron runs.
   *
   * @param float $budget
   *   Seconds to spend at most, checked between chunks.
   *
   * @return array{replays: int, searches: int, clicks: int, complete: bool, before: int}
   *   Rows deleted, replays scrubbed, whether everything expired is gone, and
   *   the cut-off.
   */
  public function purge(float $budget = self::CRON_BUDGET): array {
    $days = max(1, (int) ($this->configFactory->get('search_api_relevance.settings')->get('logging.retention_days') ?? 90));
    $before = $this->time->getRequestTime() - $days * 86400;
    $deadline = microtime(TRUE) + max(0.1, $budget);
    $searches = $this->storage->purgeBefore(LogStorage::LOG_TABLE, $before, $deadline);
    $clicks = $this->storage->purgeBefore(LogStorage::CLICK_TABLE, $before, $deadline);
    // The copies of logged queries kept in proposal replays follow the log.
    $replays = $this->scrubber->scrubOlderThan($before);
    $result = [
      'replays' => $replays,
      'searches' => $searches['deleted'],
      'clicks' => $clicks['deleted'],
      'complete' => $searches['complete'] && $clicks['complete'],
      'before' => $before,
    ];
    $this->state->set(self::STATE_KEY, $result + ['time' => $this->time->getRequestTime()]);
    if ($result['searches'] || $result['clicks']) {
      $this->logger->info('Purged @searches logged searches and @clicks clicks older than @days days.', [
        '@searches' => $result['searches'],
        '@clicks' => $result['clicks'],
        '@days' => $days,
      ]);
    }
    return $result;
  }

}
