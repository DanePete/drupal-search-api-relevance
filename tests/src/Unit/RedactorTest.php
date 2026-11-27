<?php

declare(strict_types=1);

namespace Drupal\Tests\search_api_relevance\Unit;

use Drupal\Component\Serialization\Yaml;
use Drupal\search_api_relevance\Text\Redactor;
use Drupal\Tests\UnitTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;

/**
 * Tests the redaction patterns shipped as defaults.
 */
#[Group('search_api_relevance')]
#[CoversClass(Redactor::class)]
final class RedactorTest extends UnitTestCase {

  /**
   * Returns the patterns from the module's default configuration.
   *
   * @return list<array{label: string, pattern: string, replacement: string}>
   *   The patterns.
   */
  private static function defaults(): array {
    $config = Yaml::decode((string) file_get_contents(dirname(__DIR__, 3) . '/config/install/search_api_relevance.settings.yml'));
    return $config['redaction']['patterns'];
  }

  /**
   * Provides text and its redacted form.
   *
   * @return array<string, array{string, string}>
   *   Cases.
   */
  public static function providerDefaults(): array {
    return [
      'email' => ['refund jane.doe@example.test', 'refund [email]'],
      'email upper case' => ['JANE@EXAMPLE.TEST', '[email]'],
      'email without domain dot' => ['ops@localhost', '[email]'],
      'email with plus' => ['a.b+tag@mail.example.test now', '[email] now'],
      'phone dashes' => ['call 555-0100 now', 'call [phone] now'],
      'phone parentheses' => ['(555) 123-4567', '[phone]'],
      'phone international' => ['+44 20 7946 0958', '[phone]'],
      'phone dots' => ['tel +1.555.123.4567', 'tel [phone]'],
      'bare long digits' => ['item 12345678', 'item [phone]'],
      'card spaces' => ['4111 1111 1111 1111', '[card]'],
      'card dashes' => ['4111-1111-1111-1111 visa', '[card] visa'],
      'card plain' => ['4111111111111111', '[card]'],
      'iso date kept' => ['2026-11-25', '2026-11-25'],
      'year kept' => ['model 2024', 'model 2024'],
      'short number kept' => ['order 12345', 'order 12345'],
      'range kept' => ['size 10-20', 'size 10-20'],
      'part number kept' => ['part ABC-1234567', 'part ABC-1234567'],
      'part number with suffix kept' => ['ABC-1234567-B', 'ABC-1234567-B'],
      'letters glued to digits kept' => ['x12345678', 'x12345678'],
      'nothing personal' => ['walnut desk', 'walnut desk'],
      'several at once' => ['jane@example.test 555-0100 4111111111111111', '[email] [phone] [card]'],
    ];
  }

  /**
   * Tests the default patterns.
   */
  #[DataProvider('providerDefaults')]
  public function testDefaultPatterns(string $text, string $expected): void {
    $this->assertSame($expected, Redactor::apply(self::defaults(), $text));
  }

  /**
   * The defaults do not backtrack catastrophically on hostile input.
   */
  public function testDefaultPatternsOnHostileInput(): void {
    $start = microtime(TRUE);
    foreach ([str_repeat('1 ', 5000) . 'x', str_repeat('a.', 20000) . '@', str_repeat('-1', 10000)] as $text) {
      $this->assertIsString(Redactor::apply(self::defaults(), $text));
    }
    $this->assertLessThan(1.0, microtime(TRUE) - $start);
  }

  /**
   * A pattern that fails at runtime makes the whole result NULL.
   */
  public function testFailureIsNull(): void {
    $this->assertNull(Redactor::apply([['pattern' => '/(unclosed/', 'replacement' => '']], 'desk'));
    // Backtrack limit exhaustion is a runtime failure, not a compile error.
    // The JIT ignores the backtrack limit, so it is switched off here.
    $limit = ini_get('pcre.backtrack_limit');
    $jit = ini_get('pcre.jit');
    ini_set('pcre.backtrack_limit', '1000');
    ini_set('pcre.jit', '0');
    try {
      $this->assertNull(Redactor::apply([['pattern' => '/^(\w+\s?)*$/', 'replacement' => 'x']], str_repeat('ab ', 20) . '!'));
    }
    finally {
      ini_set('pcre.backtrack_limit', (string) $limit);
      ini_set('pcre.jit', (string) $jit);
    }
    // Empty patterns are skipped.
    $this->assertSame('desk', Redactor::apply([['pattern' => '', 'replacement' => 'x']], 'desk'));
  }

  /**
   * Validation explains why a pattern is unusable.
   */
  public function testValidatePattern(): void {
    $this->assertNull(Redactor::validatePattern('/\d+/u'));
    $this->assertNotNull(Redactor::validatePattern(''));
    $this->assertNotNull(Redactor::validatePattern('/(unclosed/'));
    $this->assertNotNull(Redactor::validatePattern('no delimiters'));
    $this->assertNotNull(Redactor::validatePattern('/x/e'));
  }

  /**
   * The service reads the configured patterns and the switch.
   */
  public function testService(): void {
    $patterns = [['label' => 'Digits', 'pattern' => '/\d+/', 'replacement' => '#']];
    $on = new Redactor($this->getConfigFactoryStub([
      'search_api_relevance.settings' => ['redaction' => ['enabled' => TRUE, 'patterns' => $patterns]],
    ]));
    $this->assertSame('desk #', $on->redact('desk 42'));
    $off = new Redactor($this->getConfigFactoryStub([
      'search_api_relevance.settings' => ['redaction' => ['enabled' => FALSE, 'patterns' => $patterns]],
    ]));
    $this->assertSame('desk 42', $off->redact('desk 42'));
  }

}
