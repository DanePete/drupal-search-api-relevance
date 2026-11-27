<?php

declare(strict_types=1);

namespace Drupal\search_api_relevance\Event;

use Drupal\Component\EventDispatcher\Event;
use Drupal\search_api\Query\QueryInterface;

/**
 * Lets modules change or skip a search before it is logged.
 */
final class QueryLogEvent extends Event {

  /**
   * Whether the entry should be dropped.
   */
  private bool $skipped = FALSE;

  public function __construct(
    private readonly QueryInterface $query,
    private string $keys,
  ) {}

  /**
   * Returns the executed query, for context only.
   */
  public function getQuery(): QueryInterface {
    return $this->query;
  }

  /**
   * Returns the keys that will be stored: already redacted and normalized.
   */
  public function getKeys(): string {
    return $this->keys;
  }

  /**
   * Replaces the keys that will be stored.
   *
   * The value is normalized and truncated again after the event, so a
   * subscriber cannot store more than the configured length.
   */
  public function setKeys(string $keys): void {
    $this->keys = $keys;
  }

  /**
   * Drops this entry.
   */
  public function skip(): void {
    $this->skipped = TRUE;
  }

  /**
   * Whether a subscriber dropped this entry.
   */
  public function isSkipped(): bool {
    return $this->skipped;
  }

}
