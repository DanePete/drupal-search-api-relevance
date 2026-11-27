<?php

declare(strict_types=1);

namespace Drupal\search_api_relevance\Entity;

use Drupal\Core\Config\Entity\ConfigEntityInterface;

/**
 * Pins, boosts and hidden items applied when a query matches a trigger.
 */
interface RelevanceRuleInterface extends ConfigEntityInterface {

  /**
   * The whole normalized query must equal a trigger.
   */
  public const MATCH_EXACT = 'exact';

  /**
   * The normalized query must contain a trigger as whole words.
   */
  public const MATCH_CONTAINS = 'contains';

  /**
   * The largest boost factor accepted.
   */
  public const MAX_FACTOR = 100.0;

  /**
   * The smallest boost factor accepted; below 1 buries an item.
   */
  public const MIN_FACTOR = 0.01;

  /**
   * Returns the ID of the search index the rule applies to.
   */
  public function getIndexId(): string;

  /**
   * Returns the rule's weight; lighter rules pin first.
   */
  public function getWeight(): int;

  /**
   * Returns MATCH_EXACT or MATCH_CONTAINS.
   */
  public function getMatch(): string;

  /**
   * Returns the trigger queries.
   *
   * @return list<string>
   *   The triggers, as entered.
   */
  public function getTriggers(): array;

  /**
   * Returns the pinned Search API item IDs in display order.
   *
   * @return list<string>
   *   The item IDs.
   */
  public function getPins(): array;

  /**
   * Returns the item IDs never shown for matching queries.
   *
   * @return list<string>
   *   The item IDs.
   */
  public function getHidden(): array;

  /**
   * Returns the boosts.
   *
   * @return list<array{item_id: string, factor: float}>
   *   The boosts.
   */
  public function getBoosts(): array;

  /**
   * Returns the rule as the plain array the matcher works on.
   *
   * @return array{id: string, weight: int, match: string, triggers: list<string>, pins: list<string>, hidden: list<string>, boosts: list<array{item_id: string, factor: float}>, status: bool}
   *   The definition.
   */
  public function toDefinition(): array;

}
