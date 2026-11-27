<?php

declare(strict_types=1);

namespace Drupal\search_api_relevance_ai;

use Drupal\Component\Serialization\Json;
use Drupal\search_api_relevance\Text\KeysNormalizer;

/**
 * Turns a model's reply into a short, clean list of candidate terms.
 *
 * Models wrap JSON in code fences, add a sentence before it, repeat the
 * query, return far too many terms or the wrong types. Everything that does
 * not fit is dropped rather than guessed at.
 */
final class ResponseParser {

  /**
   * Longest accepted term, in characters.
   */
  public const MAX_TERM_LENGTH = 80;

  /**
   * Longest kept reason, in characters.
   */
  public const MAX_REASON_LENGTH = 300;

  /**
   * Parses a reply.
   *
   * @param string $text
   *   The model's reply.
   * @param string $keys
   *   The query the candidates are for; it is never its own candidate.
   * @param int $max
   *   The most candidates kept.
   *
   * @return list<array{term: string, reason: string}>|null
   *   The candidates, or NULL when the reply holds no usable JSON at all.
   */
  public static function parse(string $text, string $keys, int $max): ?array {
    $start = strpos($text, '{');
    $end = strrpos($text, '}');
    if ($start === FALSE || $end === FALSE || $end < $start) {
      return NULL;
    }
    $decoded = Json::decode(substr($text, $start, $end - $start + 1));
    if (!is_array($decoded) || !isset($decoded['candidates']) || !is_array($decoded['candidates'])) {
      return NULL;
    }
    $normalizer = new KeysNormalizer();
    $query = $normalizer->normalizeText($keys);
    $seen = [$query => TRUE];
    $candidates = [];
    foreach ($decoded['candidates'] as $candidate) {
      if (count($candidates) >= $max) {
        break;
      }
      if (!is_array($candidate) || !isset($candidate['term']) || !is_string($candidate['term'])) {
        continue;
      }
      // Plain words only: no markup, no URLs, no control characters.
      $term = $normalizer->normalizeText(strip_tags($candidate['term']));
      if ($term === '' || mb_strlen($term) > self::MAX_TERM_LENGTH || isset($seen[$term])
        || preg_match('#(?:https?:|www\.|/|[<>{}])#iu', $term)) {
        continue;
      }
      $seen[$term] = TRUE;
      // A reason is the model's words shown to a reviewer: no links, so a
      // prompt-injected reply cannot send the reviewer anywhere.
      $reason = is_string($candidate['reason'] ?? NULL) ? strip_tags($candidate['reason']) : '';
      $reason = preg_replace('#(?:https?://|www\.)\S*#iu', '', $reason) ?? '';
      $reason = trim(preg_replace('/\s+/u', ' ', $reason) ?? '');
      $candidates[] = ['term' => $term, 'reason' => mb_substr($reason, 0, self::MAX_REASON_LENGTH)];
    }
    return $candidates;
  }

}
