<?php

declare(strict_types=1);

namespace Drupal\search_api_relevance\Tuning;

use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Entity\EntityInterface;
use Drupal\Core\Entity\Plugin\DataType\EntityAdapter;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Entity\TranslatableInterface;
use Drupal\Core\Path\PathValidatorInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\Core\StringTranslation\StringTranslationTrait;
use Drupal\search_api\IndexInterface;
use Drupal\search_api\SearchApiException;
use Drupal\search_api\Utility\Utility;
use Drupal\search_api_relevance\Entity\RelevanceRuleInterface;
use Drupal\search_api_relevance\Entity\SynonymSetInterface;
use Drupal\search_api_relevance\Language\QueryLanguageResolver;
use Drupal\search_api_relevance\Plugin\search_api\processor\PinsAndBoosts;

/**
 * Validates synonym and rule values, from forms and from proposals alike.
 */
final class TuningValidator {

  use StringTranslationTrait;

  /**
   * Most terms or expansions in one synonym set.
   */
  public const MAX_TERMS = 50;

  /**
   * Most triggers in one rule.
   */
  public const MAX_TRIGGERS = 50;

  /**
   * Most boosts in one rule.
   */
  public const MAX_BOOSTS = 50;

  public function __construct(
    protected EntityTypeManagerInterface $entityTypeManager,
    protected QueryLanguageResolver $languageResolver,
    protected PathValidatorInterface $pathValidator,
    protected ConfigFactoryInterface $configFactory,
  ) {}

  /**
   * Loads an enabled index, or NULL.
   */
  public function loadIndex(string $index_id): ?IndexInterface {
    if ($index_id === '') {
      return NULL;
    }
    $index = $this->entityTypeManager->getStorage('search_api_index')->load($index_id);
    return $index instanceof IndexInterface ? $index : NULL;
  }

  /**
   * Validates synonym set values.
   *
   * @param string $index_id
   *   The index ID.
   * @param string $type
   *   The synonym type.
   * @param list<string> $terms
   *   Cleaned terms.
   * @param list<string> $expansions
   *   Cleaned expansions.
   * @param string $language
   *   A language code of the site, or '' for every language.
   *
   * @return list<\Drupal\Core\StringTranslation\TranslatableMarkup>
   *   Problems, empty when the values are valid.
   */
  public function validateSynonymSet(string $index_id, string $type, array $terms, array $expansions, string $language = ''): array {
    $errors = [];
    if ($language !== '' && !array_key_exists($language, $this->languageResolver->options())) {
      $errors[] = $this->t('Choose a language of this site, or every language.');
    }
    if (!$this->loadIndex($index_id)) {
      $errors[] = $this->t('Choose an existing search index.');
    }
    if (!in_array($type, [SynonymSetInterface::TYPE_EQUIVALENT, SynonymSetInterface::TYPE_ONE_WAY], TRUE)) {
      $errors[] = $this->t('Choose a synonym type.');
    }
    if ($type === SynonymSetInterface::TYPE_EQUIVALENT && count($terms) < 2) {
      $errors[] = $this->t('An equivalent set needs at least two different terms.');
    }
    if ($type === SynonymSetInterface::TYPE_ONE_WAY) {
      if ($terms === []) {
        $errors[] = $this->t('A one-way set needs at least one term that triggers it.');
      }
      if ($expansions === []) {
        $errors[] = $this->t('A one-way set needs at least one expansion.');
      }
    }
    if (count($terms) > self::MAX_TERMS || count($expansions) > self::MAX_TERMS) {
      $errors[] = $this->t('A synonym set can hold at most @max terms and @max expansions.', ['@max' => self::MAX_TERMS]);
    }
    return $errors;
  }

  /**
   * Validates rule values.
   *
   * @param string $index_id
   *   The index ID.
   * @param string $match
   *   The match mode.
   * @param list<string> $triggers
   *   Cleaned triggers.
   * @param list<string> $pins
   *   Pinned item IDs.
   * @param list<array{item_id: string, factor: float}> $boosts
   *   Cleaned boosts.
   * @param list<string> $hidden
   *   Hidden item IDs.
   *
   * @return list<\Drupal\Core\StringTranslation\TranslatableMarkup>
   *   Problems, empty when the values are valid.
   */
  public function validateRule(string $index_id, string $match, array $triggers, array $pins, array $boosts, array $hidden = []): array {
    $errors = [];
    $index = $this->loadIndex($index_id);
    if (!$index) {
      $errors[] = $this->t('Choose an existing search index.');
    }
    if (!in_array($match, [RelevanceRuleInterface::MATCH_EXACT, RelevanceRuleInterface::MATCH_CONTAINS], TRUE)) {
      $errors[] = $this->t('Choose how the triggers match.');
    }
    if ($triggers === []) {
      $errors[] = $this->t('Add at least one trigger query.');
    }
    if (count($triggers) > self::MAX_TRIGGERS) {
      $errors[] = $this->t('A rule can have at most @max triggers.', ['@max' => self::MAX_TRIGGERS]);
    }
    if ($pins === [] && $boosts === [] && $hidden === []) {
      $errors[] = $this->t('Pin, boost or hide at least one item.');
    }
    if (count($hidden) > self::MAX_BOOSTS) {
      $errors[] = $this->t('A rule can hide at most @max items.', ['@max' => self::MAX_BOOSTS]);
    }
    if (count($pins) > PinsAndBoosts::MAX_PINS) {
      $errors[] = $this->t('A rule can pin at most @max items.', ['@max' => PinsAndBoosts::MAX_PINS]);
    }
    if (count($boosts) > self::MAX_BOOSTS) {
      $errors[] = $this->t('A rule can boost at most @max items.', ['@max' => self::MAX_BOOSTS]);
    }
    if ($index && count($pins) <= PinsAndBoosts::MAX_PINS && count($boosts) <= self::MAX_BOOSTS && count($hidden) <= self::MAX_BOOSTS) {
      $ids = array_values(array_unique(array_merge($pins, array_column($boosts, 'item_id'), $hidden)));
      foreach ($this->missingItems($index, $ids) as $missing) {
        $errors[] = $this->t('The item %id does not exist in this index.', ['%id' => $missing]);
      }
    }
    return $errors;
  }

  /**
   * Returns the item IDs that do not resolve to an item of the index.
   *
   * Checked per datasource, so a typo never makes Search API log warnings.
   *
   * @param \Drupal\search_api\IndexInterface $index
   *   The index.
   * @param list<string> $item_ids
   *   Search API item IDs.
   *
   * @return list<string>
   *   The missing IDs.
   */
  public function missingItems(IndexInterface $index, array $item_ids): array {
    $by_datasource = [];
    $missing = [];
    foreach ($item_ids as $item_id) {
      [$datasource_id, $raw_id] = Utility::splitCombinedId($item_id);
      if ($datasource_id === '' || $raw_id === '' || !$index->isValidDatasource($datasource_id)) {
        $missing[] = $item_id;
        continue;
      }
      $by_datasource[$datasource_id][$raw_id] = $item_id;
    }
    foreach ($by_datasource as $datasource_id => $raw_ids) {
      try {
        $loaded = $index->getDatasource($datasource_id)->loadMultiple(array_map('strval', array_keys($raw_ids)));
      }
      catch (SearchApiException) {
        $loaded = [];
      }
      foreach ($raw_ids as $raw_id => $item_id) {
        if (!isset($loaded[$raw_id])) {
          $missing[] = $item_id;
        }
      }
    }
    return $missing;
  }

  /**
   * Returns the item ID of the page at an address, if the index holds it.
   *
   * Lets a person name an item the way they know it: by the address of its
   * page, as a path ("/node/12", an alias) or a full URL. A language prefix
   * in the address picks that translation.
   *
   * @param \Drupal\search_api\IndexInterface $index
   *   The index.
   * @param string $address
   *   The address.
   *
   * @return string|null
   *   The Search API item ID, or NULL when the address is no page of an
   *   entity this index holds.
   */
  public function itemIdFromAddress(IndexInterface $index, string $address): ?string {
    $path = (string) parse_url(trim($address), PHP_URL_PATH);
    if ($path === '' || !str_starts_with($path, '/')) {
      return NULL;
    }
    // A full URL of a site installed in a subdirectory carries its base path.
    $base = rtrim(base_path(), '/');
    if ($base !== '' && str_starts_with($path, $base . '/')) {
      $path = substr($path, strlen($base));
    }
    $url = $this->pathValidator->getUrlIfValidWithoutAccessCheck($path);
    if (!$url || !$url->isRouted() || preg_match('/^entity\.([a-z0-9_]+)\.canonical$/', $url->getRouteName(), $match) !== 1) {
      return NULL;
    }
    $entity_type_id = $match[1];
    $id = $url->getRouteParameters()[$entity_type_id] ?? NULL;
    if (!is_scalar($id) || !$index->isValidDatasource('entity:' . $entity_type_id)) {
      return NULL;
    }
    try {
      $entity = $this->entityTypeManager->getStorage($entity_type_id)->load($id);
    }
    catch (\Exception) {
      return NULL;
    }
    if (!$entity instanceof EntityInterface) {
      return NULL;
    }
    $langcode = $entity->language()->getId();
    // Language prefixes are the Language module's; without it there are none.
    $prefixes = (array) ($this->configFactory->get('language.negotiation')->get('url.prefixes') ?? []);
    $prefixed = array_search(explode('/', ltrim($path, '/'))[0], $prefixes, TRUE);
    if (is_string($prefixed) && $prefixed !== '' && $entity instanceof TranslatableInterface && $entity->hasTranslation($prefixed)) {
      $langcode = $prefixed;
    }
    $item_id = Utility::createCombinedId('entity:' . $entity_type_id, $id . ':' . $langcode);
    return $this->missingItems($index, [$item_id]) === [] ? $item_id : NULL;
  }

  /**
   * Returns display labels for items, keyed by item ID.
   *
   * @param \Drupal\search_api\IndexInterface $index
   *   The index.
   * @param list<string> $item_ids
   *   Search API item IDs; at most 200 are resolved.
   * @param \Drupal\Core\Session\AccountInterface|null $viewer
   *   When given, items this account may not view are left out, so a title
   *   of unpublished or restricted content is not shown to someone who could
   *   not open it.
   *
   * @return array<string, string>
   *   Plain-text labels; unresolvable IDs are left out.
   */
  public function itemLabels(IndexInterface $index, array $item_ids, ?AccountInterface $viewer = NULL): array {
    $item_ids = array_slice(array_values(array_unique($item_ids)), 0, 200);
    $by_datasource = [];
    foreach ($item_ids as $item_id) {
      [$datasource_id, $raw_id] = Utility::splitCombinedId($item_id);
      if ($datasource_id !== '' && $raw_id !== '' && $index->isValidDatasource($datasource_id)) {
        $by_datasource[$datasource_id][$raw_id] = $item_id;
      }
    }
    $labels = [];
    foreach ($by_datasource as $datasource_id => $raw_ids) {
      try {
        $datasource = $index->getDatasource($datasource_id);
        foreach ($datasource->loadMultiple(array_map('strval', array_keys($raw_ids))) as $raw_id => $object) {
          $entity = $object instanceof EntityAdapter ? $object->getValue() : $object;
          if ($viewer !== NULL && $entity instanceof EntityInterface && !$entity->access('view', $viewer)) {
            continue;
          }
          if (isset($raw_ids[$raw_id])) {
            $labels[$raw_ids[$raw_id]] = (string) ($datasource->getItemLabel($object) ?? $raw_ids[$raw_id]);
          }
        }
      }
      catch (SearchApiException) {
        continue;
      }
    }
    return $labels;
  }

}
