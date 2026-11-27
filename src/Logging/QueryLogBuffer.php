<?php

declare(strict_types=1);

namespace Drupal\search_api_relevance\Logging;

use Drupal\Core\DestructableInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Collects log entries during a request and writes them after the response.
 *
 * Tagged needs_destruction, so destruct() runs on kernel.terminate, which
 * PHP-FPM reaches after the response has been sent: the visitor never waits
 * for the insert. All entries of a request go out in one statement.
 */
class QueryLogBuffer implements DestructableInterface {

  /**
   * Entries flush early past this count, bounding memory in long processes.
   */
  public const MAX_BUFFERED = 200;

  /**
   * Buffered entries, keyed so one search executed twice is logged once.
   *
   * @var array<string, \Drupal\search_api_relevance\Logging\LogEntry>
   */
  protected array $entries = [];

  public function __construct(
    protected LogStorage $storage,
    #[Autowire(service: 'logger.channel.search_api_relevance')]
    protected LoggerInterface $logger,
  ) {}

  /**
   * Buffers an entry.
   *
   * @param \Drupal\search_api_relevance\Logging\LogEntry $entry
   *   The entry.
   */
  public function add(LogEntry $entry): void {
    $key = implode("\0", [$entry->indexId, $entry->searchId, $entry->keys, $entry->langcode, $entry->page]);
    $this->entries[$key] ??= $entry;
    if (count($this->entries) >= self::MAX_BUFFERED) {
      $this->flush();
    }
  }

  /**
   * Returns the buffered entries.
   *
   * @return list<\Drupal\search_api_relevance\Logging\LogEntry>
   *   The entries not yet written.
   */
  public function pending(): array {
    return array_values($this->entries);
  }

  /**
   * Writes buffered entries.
   *
   * @return int
   *   The number of entries written.
   */
  public function flush(): int {
    if ($this->entries === []) {
      return 0;
    }
    $entries = array_values($this->entries);
    $this->entries = [];
    try {
      $this->storage->insertEntries($entries);
    }
    catch (\Exception $e) {
      // The message names the failure only; search keys never reach a log.
      $this->logger->error('@count search log entries could not be written: @class', [
        '@count' => count($entries),
        '@class' => get_class($e),
      ]);
      return 0;
    }
    return count($entries);
  }

  /**
   * {@inheritdoc}
   */
  public function destruct(): void {
    $this->flush();
  }

}
