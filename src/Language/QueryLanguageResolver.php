<?php

declare(strict_types=1);

namespace Drupal\search_api_relevance\Language;

use Drupal\Core\Language\LanguageInterface;
use Drupal\Core\Language\LanguageManagerInterface;
use Drupal\search_api\Query\ConditionGroupInterface;
use Drupal\search_api\Query\QueryInterface;
use Drupal\search_api_relevance\QueryOptions;

/**
 * Works out which language a search is in.
 *
 * Synonyms are words of one language, so a set marked French must expand
 * French searches only. The language comes from, in order: this module's
 * own query option (replays), the query's languages, the languages a Views
 * language filter recorded, a condition on search_api_language, and finally
 * the page's content language.
 */
final class QueryLanguageResolver {

  public function __construct(
    protected LanguageManagerInterface $languageManager,
  ) {}

  /**
   * Returns the language codes a query searches in.
   *
   * @return list<string>
   *   Language codes, never empty.
   */
  public function languages(QueryInterface $query): array {
    $option = $query->getOption(QueryOptions::LANGCODE);
    if (is_string($option) && $option !== '') {
      return [$option];
    }
    $languages = $query->getLanguages();
    if (is_array($languages) && $languages !== []) {
      return self::clean($languages);
    }
    $included = $query->getOption('search_api_included_languages');
    if (is_array($included) && $included !== []) {
      return self::clean($included);
    }
    $from_conditions = [];
    $this->collectLanguageConditions($query->getConditionGroup(), $from_conditions, 0);
    if ($from_conditions !== []) {
      return self::clean($from_conditions);
    }
    return [$this->current()];
  }

  /**
   * Returns the content language of the current request.
   */
  public function current(): string {
    return $this->languageManager->getCurrentLanguage(LanguageInterface::TYPE_CONTENT)->getId();
  }

  /**
   * Whether the site has more than one language.
   */
  public function isMultilingual(): bool {
    return $this->languageManager->isMultilingual();
  }

  /**
   * Returns the site's languages as options.
   *
   * @return array<string, string>
   *   Language names keyed by code.
   */
  public function options(): array {
    $options = [];
    foreach ($this->languageManager->getLanguages() as $language) {
      $options[$language->getId()] = $language->getName();
    }
    return $options;
  }

  /**
   * Collects values of positive conditions on the language field.
   *
   * @param \Drupal\search_api\Query\ConditionGroupInterface $group
   *   The condition group.
   * @param list<string> $languages
   *   Collected language codes.
   * @param int $depth
   *   The nesting depth; groups are rarely deeper than a few levels.
   */
  private function collectLanguageConditions(ConditionGroupInterface $group, array &$languages, int $depth): void {
    if ($depth > 8 || $group->getConjunction() !== 'AND') {
      return;
    }
    foreach ($group->getConditions() as $condition) {
      if ($condition instanceof ConditionGroupInterface) {
        $this->collectLanguageConditions($condition, $languages, $depth + 1);
      }
      elseif ($condition->getField() === 'search_api_language') {
        $value = $condition->getValue();
        if ($condition->getOperator() === '=' && is_string($value)) {
          $languages[] = $value;
        }
        elseif ($condition->getOperator() === 'IN' && is_array($value)) {
          foreach ($value as $item) {
            if (is_string($item)) {
              $languages[] = $item;
            }
          }
        }
      }
    }
  }

  /**
   * Keeps unique, non-empty string codes.
   *
   * @param array<mixed> $codes
   *   Raw codes.
   *
   * @return list<string>
   *   Clean codes.
   */
  private static function clean(array $codes): array {
    $clean = [];
    foreach ($codes as $code) {
      if (is_string($code) && $code !== '' && !in_array($code, $clean, TRUE)) {
        $clean[] = $code;
      }
    }
    return $clean === [] ? [LanguageInterface::LANGCODE_NOT_SPECIFIED] : $clean;
  }

}
