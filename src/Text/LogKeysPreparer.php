<?php

declare(strict_types=1);

namespace Drupal\search_api_relevance\Text;

use Drupal\Core\Config\ConfigFactoryInterface;

/**
 * Turns raw search text into the form that may be stored.
 *
 * Searches and clicks go through the same steps, so a click can be matched
 * to the logged search it belongs to. The order matters: the text is folded
 * first (NFKC, invisible characters, dashes), because that is what turns a
 * full-width or zero-width-spaced card number into digits a pattern can see;
 * then redacted, lower-cased and cut to the configured length; then
 * redacted once more, so a cut or a late edit can never leave a remainder.
 */
final class LogKeysPreparer {

  public function __construct(
    protected ConfigFactoryInterface $configFactory,
    protected KeysNormalizer $normalizer,
    protected Redactor $redactor,
  ) {}

  /**
   * Prepares raw text for storage.
   *
   * @return string|null
   *   The storable keys, or NULL when nothing may be stored (empty input or
   *   a redaction failure).
   */
  public function prepare(string $raw): ?string {
    if (trim($raw) === '') {
      return NULL;
    }
    return $this->finish($raw);
  }

  /**
   * Folds, redacts, normalizes and truncates text.
   *
   * Safe to call on text that was already prepared: placeholders such as
   * "[email]" match no pattern, and the steps are idempotent.
   *
   * @return string|null
   *   The storable keys, or NULL when nothing is left or a pattern failed.
   */
  public function finish(string $text): ?string {
    $redacted = $this->redactor->redact($this->normalizer->foldForRedaction($text));
    if ($redacted === NULL) {
      return NULL;
    }
    $keys = $this->normalizer->truncate($this->normalizer->normalizeText($redacted), $this->maxLength());
    // A cut can leave the head of something a pattern would have caught
    // whole; run the patterns again on what will be stored.
    $keys = $this->redactor->redact($keys);
    return $keys === NULL || $keys === '' ? NULL : $keys;
  }

  /**
   * Returns the configured maximum stored length, clamped to the schema.
   */
  public function maxLength(): int {
    $value = $this->configFactory->get('search_api_relevance.settings')->get('logging.max_key_length');
    return max(16, min(255, is_numeric($value) ? (int) $value : 128));
  }

}
