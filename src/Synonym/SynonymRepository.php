<?php

declare(strict_types=1);

namespace Drupal\search_api_relevance\Synonym;

use Drupal\Core\Cache\CacheBackendInterface;
use Drupal\Core\Cache\CacheTagsInvalidatorInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\search_api_relevance\Entity\SynonymSetInterface;
use Drupal\search_api_relevance\Overlay;
use Drupal\search_api_relevance\Text\KeysNormalizer;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Provides the compiled synonym map for an index.
 */
final class SynonymRepository implements CacheTagsInvalidatorInterface {

  /**
   * The cache tag invalidated whenever any synonym set changes.
   */
  public const CACHE_TAG = 'config:search_api_relevance_synonym_set_list';

  /**
   * Maps already built in this request, keyed by index ID and languages.
   *
   * @var array<string, \Drupal\search_api_relevance\Synonym\SynonymMap>
   */
  private array $maps = [];

  public function __construct(
    protected EntityTypeManagerInterface $entityTypeManager,
    #[Autowire(service: 'cache.default')]
    protected CacheBackendInterface $cache,
    protected KeysNormalizer $normalizer,
  ) {}

  /**
   * Returns the map for an index and languages, with an optional overlay.
   *
   * @param string $index_id
   *   The index ID.
   * @param list<string> $langcodes
   *   The languages of the search; sets for every language always apply.
   * @param \Drupal\search_api_relevance\Overlay|null $overlay
   *   Unsaved changes to evaluate on top of the live sets (replay only).
   */
  public function getMap(string $index_id, array $langcodes = [], ?Overlay $overlay = NULL): SynonymMap {
    sort($langcodes);
    $applies = static fn (array $definition): bool => ($definition['language'] ?? '') === '' || in_array($definition['language'], $langcodes, TRUE);
    if ($overlay !== NULL && $overlay->hasSynonymSets()) {
      $definitions = array_filter($overlay->applySynonymSets($this->loadDefinitions($index_id)), $applies);
      return SynonymMap::fromDefinitions($definitions, $this->normalizer);
    }
    $key = $index_id . ':' . implode(',', $langcodes);
    if (isset($this->maps[$key])) {
      return $this->maps[$key];
    }
    $cid = 'search_api_relevance:synonyms:' . $key;
    $cached = $this->cache->get($cid);
    if ($cached && is_array($cached->data)) {
      return $this->maps[$key] = SynonymMap::fromArray($cached->data);
    }
    $map = SynonymMap::fromDefinitions(array_filter($this->loadDefinitions($index_id), $applies), $this->normalizer);
    $this->cache->set($cid, $map->toArray(), CacheBackendInterface::CACHE_PERMANENT, [self::CACHE_TAG]);
    return $this->maps[$key] = $map;
  }

  /**
   * {@inheritdoc}
   *
   * Registered as a cache tags invalidator so maps held for the rest of a
   * long-running process (Drush, queue runners, tests) are dropped when a
   * synonym set is saved or deleted.
   */
  public function invalidateTags(array $tags): void {
    if (in_array(self::CACHE_TAG, $tags, TRUE)) {
      $this->maps = [];
    }
  }

  /**
   * Loads the definitions of every set for an index, keyed by ID.
   *
   * @return array<string, array{id: string, language: string, type: string, terms: list<string>, expansions: list<string>, status: bool}>
   *   The definitions, disabled sets included so an overlay can enable one.
   */
  private function loadDefinitions(string $index_id): array {
    $storage = $this->entityTypeManager->getStorage('search_api_relevance_synonym_set');
    $definitions = [];
    foreach ($storage->loadByProperties(['index' => $index_id]) as $set) {
      if ($set instanceof SynonymSetInterface) {
        $definitions[(string) $set->id()] = $set->toDefinition();
      }
    }
    ksort($definitions);
    return $definitions;
  }

}
