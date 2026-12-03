<?php

/**
 * @file
 * Post update functions for Search API Relevance.
 *
 * Post updates stay procedural: core 11.4 discovers them from this file only.
 */

declare(strict_types=1);

/**
 * Rebuilds the compiled synonym and rule maps for the new matching rules.
 *
 * Invisible marks (variation selectors, Hangul fillers) are now dropped when
 * text is folded, and rule triggers ignore the punctuation around words. The
 * compiled maps in the cache were built the old way.
 */
function search_api_relevance_post_update_refold_triggers_and_terms(): void {
  \Drupal::service('cache_tags.invalidator')->invalidateTags([
    'config:search_api_relevance_synonym_set_list',
    'config:search_api_relevance_rule_list',
  ]);
}
