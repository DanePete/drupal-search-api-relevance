<?php

declare(strict_types=1);

namespace Drupal\search_api_relevance\Text;

/**
 * Turns search keys into one comparable string.
 *
 * Search API hands keys around either as the raw user string or as a parsed
 * tree ('#conjunction', nested groups, '#negation'). Logging, rule triggers
 * and synonym lookups all need the same canonical form, otherwise "TV",
 * " tv " and the full-width "ｔｖ" would count as three different queries.
 */
final class KeysNormalizer {

  /**
   * How deep a parsed keys tree is walked before the rest is ignored.
   *
   * Parse modes never nest this deep; the limit only protects against
   * pathological arrays built by custom code.
   */
  private const MAX_DEPTH = 16;

  /**
   * Opening marks stripped from the start of a word for trigger matching.
   *
   * Inverted question and exclamation marks, opening brackets and quotation
   * marks (the double ones are already gone after normalizeText()).
   */
  private const LEADING_PUNCTUATION = '/^[\x{00BF}\x{00A1}(\[{\x{2018}\x{2039}\x{300C}\x{300E}\x{FF08}\']+/u';

  /**
   * Closing marks stripped from the end of a word for trigger matching.
   *
   * Full stops, commas, colons, semicolons, question and exclamation marks,
   * ellipses, closing brackets and quotation marks, including their CJK and
   * Arabic forms.
   */
  private const TRAILING_PUNCTUATION = '/[.,;:!?\x{2026})\]}\x{2019}\x{203A}\x{3001}\x{3002}\x{300D}\x{300F}\x{FF09}\x{060C}\x{061B}\x{061F}\x{06D4}\']+$/u';

  /**
   * Flattens keys into the text a visitor would have typed.
   *
   * @param mixed $keys
   *   A string, a scalar, NULL or a parsed keys array.
   *
   * @return string
   *   The flattened text, not yet normalized.
   */
  public function flatten(mixed $keys): string {
    if ($keys === NULL || is_bool($keys)) {
      return '';
    }
    if (is_scalar($keys)) {
      return (string) $keys;
    }
    if (is_array($keys)) {
      return trim($this->flattenArray($keys, 0));
    }
    return '';
  }

  /**
   * Normalizes keys of any shape into the canonical comparable form.
   *
   * @param mixed $keys
   *   A string, a scalar, NULL or a parsed keys array.
   *
   * @return string
   *   Lower-cased, NFKC-normalized text with single spaces, or ''.
   */
  public function normalize(mixed $keys): string {
    return $this->normalizeText($this->flatten($keys));
  }

  /**
   * Normalizes one string.
   *
   * NFKC folds compatibility characters (full-width Latin, ligatures) so
   * input from mobile keyboards and IMEs matches what admins type.
   */
  public function normalizeText(string $text): string {
    return mb_strtolower($this->foldText($text), 'UTF-8');
  }

  /**
   * Folds text into the characters it will be compared as, keeping its case.
   *
   * This is the form redaction patterns must see: full-width digits, at
   * signs and hyphens are ASCII again and invisible characters are gone,
   * so "４１１１－１１１１" and "4111<ZWSP>1111" cannot slip past a pattern
   * that looks for plain digits. Case is kept because an administrator's
   * own pattern may be written for the text as typed.
   */
  public function foldText(string $text): string {
    if ($text === '') {
      return '';
    }
    $text = mb_scrub($text, 'UTF-8');
    if (class_exists(\Normalizer::class)) {
      $normalized = \Normalizer::normalize($text, \Normalizer::FORM_KC);
      if (is_string($normalized)) {
        $text = $normalized;
      }
    }
    // Control characters become separators; invisible format characters
    // (soft hyphens, zero-width spaces) are dropped so they cannot split or
    // disguise a word.
    $text = preg_replace('/\p{Cc}+/u', ' ', $text) ?? '';
    $text = preg_replace('/\p{Cf}+/u', '', $text) ?? '';
    // The rest of Unicode's default-ignorable code points render as nothing
    // too but are marks or letters, not format characters: the combining
    // grapheme joiner, variation selectors, Hangul fillers (NFKC turns
    // U+3164 into U+1160) and their kin. Between digits they would hide a
    // card or phone number from every pattern.
    $text = preg_replace('/[\x{034F}\x{115F}\x{1160}\x{17B4}\x{17B5}\x{180B}-\x{180F}\x{3164}\x{FE00}-\x{FE0F}\x{FFA0}\x{1BCA0}-\x{1BCA3}\x{1D173}-\x{1D17A}\x{E0000}-\x{E0FFF}]+/u', '', $text) ?? '';
    // Quotation marks only group words for the parser; '"cell phone"' and
    // 'cell phone' are the same question for analytics and rule matching.
    $text = preg_replace('/["\x{201C}\x{201D}\x{201E}\x{00AB}\x{00BB}]+/u', ' ', $text) ?? '';
    $text = preg_replace('/\s+/u', ' ', $text) ?? '';
    return trim($text);
  }

  /**
   * Strips the punctuation around each word, for rule trigger matching only.
   *
   * Backends' tokenizers drop sentence punctuation, so "tv?", "tv." and
   * "(tv)" find what "tv" finds, and a rule for "tv" must fire for them too.
   * Only marks that end or open a sentence, a clause or a bracket go; a
   * leading dot, "#", "+", "&", "-" and "/" are kept, and so is anything
   * inside a word, so c++, c#, .net, at&t and 3.5 still match exactly. Logged
   * text never goes through this: it is what the visitor typed.
   *
   * @param string $normalized
   *   Text already normalized with normalizeText().
   */
  public function foldForMatching(string $normalized): string {
    if ($normalized === '') {
      return '';
    }
    $words = [];
    foreach (explode(' ', $normalized) as $word) {
      $word = preg_replace(self::LEADING_PUNCTUATION, '', $word) ?? $word;
      $word = preg_replace(self::TRAILING_PUNCTUATION, '', $word) ?? $word;
      if ($word !== '') {
        $words[] = $word;
      }
    }
    return implode(' ', $words);
  }

  /**
   * Folds text for redaction: foldText() with every dash written as '-'.
   *
   * En and em dashes, the Unicode hyphen and the minus sign are what phones
   * and cards are written with on many keyboards; patterns only know '-'.
   */
  public function foldForRedaction(string $text): string {
    return preg_replace('/[\p{Pd}\x{2212}]+/u', '-', $this->foldText($text)) ?? '';
  }

  /**
   * Cuts a normalized string to a maximum number of characters.
   */
  public function truncate(string $text, int $max_length): string {
    if ($max_length < 1) {
      return '';
    }
    if (mb_strlen($text, 'UTF-8') <= $max_length) {
      return $text;
    }
    return rtrim(mb_substr($text, 0, $max_length, 'UTF-8'));
  }

  /**
   * Splits a normalized string into words.
   *
   * @return list<string>
   *   The words, in order.
   */
  public function words(string $normalized): array {
    if ($normalized === '') {
      return [];
    }
    return explode(' ', $normalized);
  }

  /**
   * Walks a parsed keys array.
   *
   * @param array<int|string, mixed> $keys
   *   The keys array.
   * @param int $depth
   *   The current depth.
   */
  private function flattenArray(array $keys, int $depth): string {
    if ($depth > self::MAX_DEPTH) {
      return '';
    }
    $parts = [];
    foreach ($keys as $key => $value) {
      // Properties such as '#conjunction' are not words.
      if (is_string($key) && str_starts_with($key, '#')) {
        continue;
      }
      if (is_array($value)) {
        $part = $this->flattenArray($value, $depth + 1);
        if ($part !== '' && !empty($value['#negation'])) {
          $part = '-' . $part;
        }
      }
      elseif (is_scalar($value)) {
        $part = (string) $value;
      }
      else {
        continue;
      }
      if ($part !== '') {
        $parts[] = $part;
      }
    }
    return implode(' ', $parts);
  }

}
