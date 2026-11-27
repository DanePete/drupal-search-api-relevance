<?php

declare(strict_types=1);

namespace Drupal\search_api_relevance\Synonym;

/**
 * Rewrites an expanded keys tree as alternatives of the whole query.
 *
 * Search API Solr flattens nested key groups so that an AND between a word
 * and a group is lost: it marks plain words as required but joins the parts
 * of a level with spaces, which Solr reads as OR. "oak (couch OR sofa)"
 * would find everything with oak, couch or sofa. The same backend handles
 * "(oak couch) OR (oak sofa)" correctly, which means the same thing, so for
 * such backends the expansion is rewritten into that form: a list of
 * alternatives (disjunctive normal form), each a plain AND of words,
 * phrases and negated groups.
 *
 * The form grows with the product of the alternatives of each group, so
 * rewrite() refuses a tree whose alternatives would hold more terms than
 * allowed; the caller then expands less.
 *
 * The database backend needs a third shape. It drops every word it has
 * already seen anywhere in the keys, in any branch, so both the nested form
 * and the alternatives lose words ("(cell phone) OR (mobile phone)" becomes
 * "(cell phone) OR mobile"). factored() pulls shared words out of the
 * alternatives, "(cell OR mobile) phone", so no word occurs twice, and
 * refuses a tree it cannot write that way.
 */
final class AlternativeQueries {

  /**
   * Tells whether a keys tree needs rewriting.
   *
   * @param array<int|string, mixed> $keys
   *   Parsed keys.
   *
   * @return bool
   *   TRUE when some AND level holds a group next to another word, phrase
   *   or group: the shape those backends get wrong. Exclusions do not
   *   count; a prohibited clause works at any level.
   */
  public static function needed(array $keys): bool {
    if (!empty($keys['#negation'])) {
      return FALSE;
    }
    $groups = 0;
    $positive = 0;
    foreach (self::children($keys) as $child) {
      if (is_array($child)) {
        if (!empty($child['#negation'])) {
          continue;
        }
        if (self::needed($child)) {
          return TRUE;
        }
        $groups++;
      }
      $positive++;
    }
    return !self::isOr($keys) && $groups > 0 && $positive > 1;
  }

  /**
   * Rewrites keys as an OR of plain AND groups.
   *
   * @param array<int|string, mixed> $keys
   *   Parsed keys, possibly expanded.
   * @param int $max_terms
   *   The most terms (words, phrases and negated groups) all alternatives
   *   together may hold.
   *
   * @return array<int|string, mixed>|null
   *   The rewritten keys, or NULL when they would exceed $max_terms.
   */
  public static function rewrite(array $keys, int $max_terms): ?array {
    $branches = self::branches($keys, max(1, $max_terms));
    if ($branches === NULL) {
      return NULL;
    }
    // Typing a synonym and its term ("couch sofa") yields equal branches.
    $unique = [];
    foreach ($branches as $branch) {
      $unique[serialize($branch)] = $branch;
    }
    $branches = array_values($unique);
    if (count($branches) === 1) {
      return ['#conjunction' => 'AND'] + $branches[0];
    }
    $rewritten = ['#conjunction' => 'OR'];
    foreach ($branches as $branch) {
      $rewritten[] = ['#conjunction' => 'AND'] + $branch;
    }
    return $rewritten;
  }

  /**
   * Lists the alternatives of a node, each a list of terms.
   *
   * @param mixed $node
   *   A key or a group.
   * @param int $max_terms
   *   The most terms all alternatives may hold.
   *
   * @return list<list<mixed>>|null
   *   The alternatives, or NULL when over the limit.
   */
  private static function branches(mixed $node, int $max_terms): ?array {
    if (!is_array($node) || !empty($node['#negation'])) {
      // A word, a phrase or an exclusion stays one term.
      return [[$node]];
    }
    $children = self::children($node);
    if (self::isOr($node)) {
      $branches = [];
      $terms = 0;
      foreach ($children as $child) {
        $child_branches = self::branches($child, $max_terms);
        if ($child_branches === NULL) {
          return NULL;
        }
        foreach ($child_branches as $branch) {
          $terms += count($branch);
          if ($terms > $max_terms) {
            return NULL;
          }
          $branches[] = $branch;
        }
      }
      return $branches;
    }
    $branches = [[]];
    foreach ($children as $child) {
      $child_branches = self::branches($child, $max_terms);
      if ($child_branches === NULL) {
        return NULL;
      }
      $product = [];
      $terms = 0;
      foreach ($branches as $prefix) {
        foreach ($child_branches as $suffix) {
          $branch = array_merge($prefix, $suffix);
          $terms += count($branch);
          if ($terms > $max_terms) {
            return NULL;
          }
          $product[] = $branch;
        }
      }
      $branches = $product;
    }
    return $branches;
  }

  /**
   * Returns the keys and groups of a group, without its properties.
   *
   * @param array<int|string, mixed> $group
   *   The group.
   *
   * @return list<mixed>
   *   The children.
   */
  private static function children(array $group): array {
    $children = [];
    foreach ($group as $key => $value) {
      if (is_string($key) && str_starts_with($key, '#')) {
        continue;
      }
      $children[] = $value;
    }
    return $children;
  }

  /**
   * Tells whether a group is an OR group; Search API defaults to AND.
   *
   * @param array<int|string, mixed> $group
   *   The group.
   */
  private static function isOr(array $group): bool {
    return isset($group['#conjunction']) && strtoupper((string) $group['#conjunction']) === 'OR';
  }

  /**
   * Rewrites keys so that no word occurs twice, keeping their meaning.
   *
   * Works on the alternatives of the whole query: duplicates inside an
   * alternative are removed, an alternative that contains another one is
   * dropped (anything matching the longer one matches the shorter one), and
   * words common to all alternatives are factored out.
   *
   * @param array<int|string, mixed> $keys
   *   Parsed keys, possibly expanded.
   * @param callable(string): list<string> $tokenize
   *   Splits a key the way the backend will before it compares words.
   * @param (callable(string): list<string>)|null $split
   *   Splits a multi-word key into the single words the backend turns it
   *   into, when it does (phrase indexing disabled), so that "cell phone" and
   *   "mobile phone" can share "phone"; NULL when phrases stay whole.
   * @param int $max_terms
   *   The most terms the alternatives may hold.
   *
   * @return array<int|string, mixed>|null
   *   The rewritten keys, or NULL when some word would still occur twice or
   *   the alternatives hold more than $max_terms terms.
   */
  public static function factored(array $keys, callable $tokenize, ?callable $split = NULL, int $max_terms = 10000): ?array {
    $branches = self::branches($keys, max(1, $max_terms));
    if ($branches === NULL) {
      return NULL;
    }
    $sets = [];
    foreach ($branches as $branch) {
      $unique = [];
      foreach ($branch as $term) {
        foreach ($split !== NULL && is_string($term) ? $split($term) : [$term] as $part) {
          $unique[serialize($part)] = $part;
        }
      }
      $sets[] = $unique;
    }
    $tree = self::factor($sets);
    return self::repeatsOnly($tree, $tokenize) ? $tree : NULL;
  }

  /**
   * Tells whether no token occurs more often than it is allowed to.
   *
   * @param array<int|string, mixed> $keys
   *   Parsed keys.
   * @param callable(string): list<string> $tokenize
   *   Splits a key into the tokens a backend compares.
   */
  public static function repeatsOnly(array $keys, callable $tokenize): bool {
    // Strictly once: a word typed twice is dropped the second time by the
    // backend, which is harmless alone but not once synonyms sit between.
    foreach (self::tokenCounts($keys, $tokenize) as $count) {
      if ($count > 1) {
        return FALSE;
      }
    }
    return TRUE;
  }

  /**
   * Counts how often each token occurs in a keys tree.
   *
   * @param array<int|string, mixed> $keys
   *   Parsed keys.
   * @param callable(string): list<string> $tokenize
   *   Splits a key into the tokens a backend compares.
   *
   * @return array<string, int>
   *   Occurrences keyed by token.
   */
  public static function tokenCounts(array $keys, callable $tokenize): array {
    $counts = [];
    foreach (self::children($keys) as $child) {
      $inner = is_array($child) ? self::tokenCounts($child, $tokenize) : array_count_values($tokenize((string) $child));
      foreach ($inner as $token => $count) {
        $counts[$token] = ($counts[$token] ?? 0) + $count;
      }
    }
    return $counts;
  }

  /**
   * Writes alternatives of unique terms as a tree with each term once.
   *
   * @param list<array<string, mixed>> $branches
   *   Alternatives, each term keyed by its serialization.
   *
   * @return array<int|string, mixed>
   *   A keys group.
   */
  private static function factor(array $branches): array {
    $branches = self::withoutImpliedBranches($branches);
    if (count($branches) === 1) {
      return ['#conjunction' => 'AND'] + array_values($branches[0]);
    }
    $common = $branches[0];
    foreach ($branches as $branch) {
      $common = array_intersect_key($common, $branch);
    }
    if ($common !== []) {
      $rest = [];
      foreach ($branches as $branch) {
        $remainder = array_diff_key($branch, $common);
        if ($remainder === []) {
          // One alternative is just the common words: it already covers
          // every other alternative.
          return ['#conjunction' => 'AND'] + array_values($common);
        }
        $rest[] = $remainder;
      }
      $group = ['#conjunction' => 'AND'] + array_values($common);
      $group[] = self::factor($rest);
      return $group;
    }
    $tree = ['#conjunction' => 'OR'];
    foreach ($branches as $branch) {
      $tree[] = count($branch) === 1 ? reset($branch) : ['#conjunction' => 'AND'] + array_values($branch);
    }
    return $tree;
  }

  /**
   * Drops alternatives that hold every term of another alternative.
   *
   * Anything matching "a b" also matches "a", so with both, "a b" adds
   * nothing; of two equal alternatives one is kept.
   *
   * @param list<array<string, mixed>> $branches
   *   Alternatives, each term keyed by its serialization.
   *
   * @return list<array<string, mixed>>
   *   The alternatives that are not implied by another one.
   */
  private static function withoutImpliedBranches(array $branches): array {
    $kept = [];
    foreach ($branches as $i => $branch) {
      $redundant = FALSE;
      foreach ($branches as $j => $other) {
        if ($i !== $j && array_diff_key($other, $branch) === [] && (count($other) < count($branch) || $j < $i)) {
          $redundant = TRUE;
          break;
        }
      }
      if (!$redundant) {
        $kept[] = $branch;
      }
    }
    return $kept;
  }

}
