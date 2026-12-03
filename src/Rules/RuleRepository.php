<?php

declare(strict_types=1);

namespace Drupal\search_api_relevance\Rules;

use Drupal\Core\Cache\CacheBackendInterface;
use Drupal\Core\Cache\CacheTagsInvalidatorInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\search_api_relevance\Entity\RelevanceRuleInterface;
use Drupal\search_api_relevance\Overlay;
use Drupal\search_api_relevance\Text\KeysNormalizer;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Finds the ranking rules that apply to a query.
 */
final class RuleRepository implements CacheTagsInvalidatorInterface {

  /**
   * The cache tag invalidated whenever any rule changes.
   */
  public const CACHE_TAG = 'config:search_api_relevance_rule_list';

  /**
   * Compiled rules already loaded in this request, by index ID.
   *
   * @var array<string, array{rules: array<string, array<string, mixed>>, any: array<string, list<string>>, contains: array<string, list<string>>, max_words: int}>
   */
  private array $loaded = [];

  public function __construct(
    protected EntityTypeManagerInterface $entityTypeManager,
    #[Autowire(service: 'cache.default')]
    protected CacheBackendInterface $cache,
    protected KeysNormalizer $normalizer,
  ) {}

  /**
   * Returns the enabled rules matching a normalized query, lightest first.
   *
   * @param string $index_id
   *   The index ID.
   * @param string $normalized_keys
   *   The query, already normalized.
   * @param \Drupal\search_api_relevance\Overlay|null $overlay
   *   Unsaved rules to evaluate on top of the live ones (replay only).
   *
   * @return list<array<string, mixed>>
   *   Matching rule definitions.
   */
  public function matching(string $index_id, string $normalized_keys, ?Overlay $overlay = NULL): array {
    // Punctuation around words is not part of the question (see
    // KeysNormalizer::foldForMatching()); triggers are folded the same way.
    $normalized_keys = $this->normalizer->foldForMatching($normalized_keys);
    if ($normalized_keys === '') {
      return [];
    }
    $compiled = $this->compiled($index_id);

    // Candidates come from the trigger index, not a scan of every rule: the
    // whole query for any rule, and each run of up to $max_words words for
    // "contains" rules. A query costs a handful of lookups however many
    // rules exist.
    $ids = $compiled['any'][$normalized_keys] ?? [];
    $words = explode(' ', $normalized_keys);
    $count = count($words);
    $max = min($count, (int) $compiled['max_words']);
    for ($length = 1; $length <= $max; $length++) {
      for ($start = 0; $start + $length <= $count; $start++) {
        $gram = implode(' ', array_slice($words, $start, $length));
        foreach ($compiled['contains'][$gram] ?? [] as $id) {
          $ids[] = $id;
        }
      }
    }
    $matching = array_intersect_key($compiled['rules'], array_flip($ids));

    if ($overlay !== NULL && $overlay->hasRules()) {
      $candidates = $overlay->applyRules([]);
      $matching = array_diff_key($matching, $candidates);
      foreach ($candidates as $id => $definition) {
        if ((!isset($definition['status']) || $definition['status']) && $this->matches($definition, $normalized_keys)) {
          $matching[$id] = $definition;
        }
      }
    }
    $matching = array_values($matching);
    usort($matching, static function (array $a, array $b): int {
      $left = [(int) ($a['weight'] ?? 0), (string) ($a['id'] ?? '')];
      $right = [(int) ($b['weight'] ?? 0), (string) ($b['id'] ?? '')];
      return $left <=> $right;
    });
    return $matching;
  }

  /**
   * Whether a rule's triggers match a normalized query.
   *
   * @param array<string, mixed> $definition
   *   The rule definition.
   * @param string $normalized_keys
   *   The normalized query.
   */
  public function matches(array $definition, string $normalized_keys): bool {
    $contains = ($definition['match'] ?? RelevanceRuleInterface::MATCH_EXACT) === RelevanceRuleInterface::MATCH_CONTAINS;
    $normalized_keys = $this->normalizer->foldForMatching($normalized_keys);
    $haystack = ' ' . $normalized_keys . ' ';
    $triggers = $definition['normalized_triggers'] ?? $this->normalizeTriggers((array) ($definition['triggers'] ?? []));
    foreach ($triggers as $trigger) {
      if ($trigger === $normalized_keys) {
        return TRUE;
      }
      // Whole words only: "tv" must not fire inside "tvs" or "hdtv".
      if ($contains && str_contains($haystack, ' ' . $trigger . ' ')) {
        return TRUE;
      }
    }
    return FALSE;
  }

  /**
   * Normalizes trigger queries once, so matching is a string comparison.
   *
   * @param array<mixed> $triggers
   *   Raw triggers.
   *
   * @return list<string>
   *   Normalized, non-empty triggers.
   */
  public function normalizeTriggers(array $triggers): array {
    $normalized = [];
    foreach ($triggers as $trigger) {
      $trigger = $this->normalizer->foldForMatching($this->normalizer->normalizeText(is_scalar($trigger) ? (string) $trigger : ''));
      if ($trigger !== '') {
        $normalized[] = $trigger;
      }
    }
    return $normalized;
  }

  /**
   * {@inheritdoc}
   */
  public function invalidateTags(array $tags): void {
    if (in_array(self::CACHE_TAG, $tags, TRUE)) {
      $this->loaded = [];
    }
  }

  /**
   * Returns the enabled rules of an index with their trigger index.
   *
   * @return array{rules: array<string, array<string, mixed>>, any: array<string, list<string>>, contains: array<string, list<string>>, max_words: int}
   *   - rules: enabled rule definitions keyed by ID;
   *   - any: rule IDs keyed by each normalized trigger (an exact match);
   *   - contains: rule IDs of "contains" rules keyed by trigger;
   *   - max_words: the longest "contains" trigger, in words.
   */
  private function compiled(string $index_id): array {
    if (isset($this->loaded[$index_id])) {
      return $this->loaded[$index_id];
    }
    $cid = 'search_api_relevance:rules:' . $index_id;
    $cached = $this->cache->get($cid);
    if ($cached && is_array($cached->data) && isset($cached->data['rules'], $cached->data['any'], $cached->data['contains'], $cached->data['max_words'])) {
      return $this->loaded[$index_id] = $cached->data;
    }
    $compiled = ['rules' => [], 'any' => [], 'contains' => [], 'max_words' => 0];
    $storage = $this->entityTypeManager->getStorage('search_api_relevance_rule');
    foreach ($storage->loadByProperties(['index' => $index_id, 'status' => TRUE]) as $rule) {
      if (!$rule instanceof RelevanceRuleInterface) {
        continue;
      }
      $id = (string) $rule->id();
      $definition = $rule->toDefinition();
      $definition['normalized_triggers'] = $this->normalizeTriggers($definition['triggers']);
      $compiled['rules'][$id] = $definition;
      foreach ($definition['normalized_triggers'] as $trigger) {
        $compiled['any'][$trigger][] = $id;
        if ($definition['match'] === RelevanceRuleInterface::MATCH_CONTAINS) {
          $compiled['contains'][$trigger][] = $id;
          $compiled['max_words'] = max($compiled['max_words'], substr_count($trigger, ' ') + 1);
        }
      }
    }
    ksort($compiled['rules']);
    $this->cache->set($cid, $compiled, CacheBackendInterface::CACHE_PERMANENT, [self::CACHE_TAG]);
    return $this->loaded[$index_id] = $compiled;
  }

}
