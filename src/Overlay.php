<?php

declare(strict_types=1);

namespace Drupal\search_api_relevance;

use Drupal\search_api\Query\QueryInterface;

/**
 * Unsaved synonym sets and rules evaluated on top of the live ones.
 *
 * Replays run the same query twice, once as the live site would and once
 * with the candidate change. The candidate travels on the query as a plain
 * array option, so nothing is saved and no other request ever sees it.
 */
final class Overlay {

  /**
   * The query option carrying the overlay.
   */
  public const QUERY_OPTION = 'search_api_relevance_overlay';

  /**
   * Constructs an Overlay.
   *
   * @param array<string, array<string, mixed>> $synonymSets
   *   Synonym set definitions keyed by ID; an existing ID replaces the live
   *   set with that ID.
   * @param array<string, array<string, mixed>> $rules
   *   Rule definitions keyed by ID, with the same replacement semantics.
   */
  public function __construct(
    private readonly array $synonymSets = [],
    private readonly array $rules = [],
  ) {}

  /**
   * Reads the overlay from a query, if it carries one.
   */
  public static function fromQuery(QueryInterface $query): ?self {
    $option = $query->getOption(self::QUERY_OPTION);
    if (!is_array($option)) {
      return NULL;
    }
    return new self(
      is_array($option['synonym_sets'] ?? NULL) ? $option['synonym_sets'] : [],
      is_array($option['rules'] ?? NULL) ? $option['rules'] : [],
    );
  }

  /**
   * Returns the overlay as a query option value.
   *
   * @return array{synonym_sets: array<string, array<string, mixed>>, rules: array<string, array<string, mixed>>}
   *   The option value.
   */
  public function toArray(): array {
    return ['synonym_sets' => $this->synonymSets, 'rules' => $this->rules];
  }

  /**
   * Whether the overlay changes any synonym set.
   */
  public function hasSynonymSets(): bool {
    return $this->synonymSets !== [];
  }

  /**
   * Whether the overlay changes any rule.
   */
  public function hasRules(): bool {
    return $this->rules !== [];
  }

  /**
   * Applies the overlay's synonym sets to live definitions.
   *
   * @param array<string, array<string, mixed>> $live
   *   Live definitions keyed by ID.
   *
   * @return array<string, array<string, mixed>>
   *   The definitions with the candidates added or replaced.
   */
  public function applySynonymSets(array $live): array {
    return array_replace($live, $this->synonymSets);
  }

  /**
   * Applies the overlay's rules to live definitions.
   *
   * @param array<string, array<string, mixed>> $live
   *   Live definitions keyed by ID.
   *
   * @return array<string, array<string, mixed>>
   *   The definitions with the candidates added or replaced.
   */
  public function applyRules(array $live): array {
    return array_replace($live, $this->rules);
  }

}
