<?php

declare(strict_types=1);

namespace Drupal\search_api_relevance\Text;

use Drupal\Core\Config\ConfigFactoryInterface;

/**
 * Replaces personal data in search keys before they are stored.
 *
 * Visitors paste order confirmations, email addresses and phone numbers into
 * search boxes. Patterns run in configured order against the raw text, and
 * any pattern failure discards the keys entirely: an unredacted entry is
 * worse than a missing one.
 */
final class Redactor {

  public function __construct(
    protected ConfigFactoryInterface $configFactory,
  ) {}

  /**
   * Redacts text with the configured patterns.
   *
   * @return string|null
   *   The redacted text, or NULL when a pattern failed and the text must not
   *   be stored.
   */
  public function redact(string $text): ?string {
    $config = $this->configFactory->get('search_api_relevance.settings');
    if (!$config->get('redaction.enabled')) {
      return $text;
    }
    $patterns = $config->get('redaction.patterns');
    return self::apply(is_array($patterns) ? $patterns : [], $text);
  }

  /**
   * Applies a list of patterns.
   *
   * @param array<int, array{label?: string, pattern?: string, replacement?: string}> $patterns
   *   The patterns, each with 'pattern' and 'replacement'.
   * @param string $text
   *   The text to redact.
   *
   * @return string|null
   *   The redacted text, or NULL if any pattern could not be applied.
   */
  public static function apply(array $patterns, string $text): ?string {
    foreach ($patterns as $definition) {
      $pattern = (string) ($definition['pattern'] ?? '');
      if ($pattern === '') {
        continue;
      }
      $result = self::replace($pattern, (string) ($definition['replacement'] ?? ''), $text);
      if ($result === NULL) {
        return NULL;
      }
      $text = $result;
    }
    return $text;
  }

  /**
   * Checks that a pattern compiles and is safe to run.
   *
   * @return string|null
   *   NULL when the pattern is usable, otherwise a reason it is not.
   */
  public static function validatePattern(string $pattern): ?string {
    if ($pattern === '') {
      return 'The pattern is empty.';
    }
    $message = NULL;
    set_error_handler(static function (int $errno, string $errstr) use (&$message): bool {
      $message = $errstr;
      return TRUE;
    });
    try {
      $result = preg_match($pattern, '');
    }
    finally {
      restore_error_handler();
    }
    if ($result === FALSE) {
      return $message ?? preg_last_error_msg();
    }
    return NULL;
  }

  /**
   * Runs one replacement without letting a compile warning escape.
   */
  private static function replace(string $pattern, string $replacement, string $text): ?string {
    set_error_handler(static fn (): bool => TRUE);
    try {
      $result = preg_replace($pattern, $replacement, $text);
    }
    finally {
      restore_error_handler();
    }
    return is_string($result) ? $result : NULL;
  }

}
