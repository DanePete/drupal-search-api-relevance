<?php

declare(strict_types=1);

namespace Drupal\search_api_relevance\Entity;

use Drupal\Core\Config\Entity\ConfigEntityInterface;

/**
 * A group of search terms that should find each other.
 */
interface SynonymSetInterface extends ConfigEntityInterface {

  /**
   * Every term finds every other term in the set.
   */
  public const TYPE_EQUIVALENT = 'equivalent';

  /**
   * The terms find the expansions; the expansions do not find the terms.
   */
  public const TYPE_ONE_WAY = 'one_way';

  /**
   * Returns the ID of the search index the set applies to.
   */
  public function getIndexId(): string;

  /**
   * Returns the language code the set applies to, or '' for every language.
   */
  public function getLanguage(): string;

  /**
   * Returns TYPE_EQUIVALENT or TYPE_ONE_WAY.
   */
  public function getSynonymType(): string;

  /**
   * Returns the terms: all of them, or the triggers of a one-way set.
   *
   * @return list<string>
   *   The terms.
   */
  public function getTerms(): array;

  /**
   * Returns what a one-way set's triggers expand to.
   *
   * @return list<string>
   *   The expansions; empty for equivalent sets.
   */
  public function getExpansions(): array;

  /**
   * Returns the set as the plain array the synonym map is built from.
   *
   * @return array{id: string, language: string, type: string, terms: list<string>, expansions: list<string>, status: bool}
   *   The definition.
   */
  public function toDefinition(): array;

}
