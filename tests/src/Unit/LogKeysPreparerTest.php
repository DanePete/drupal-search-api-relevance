<?php

declare(strict_types=1);

namespace Drupal\Tests\search_api_relevance\Unit;

use Drupal\Component\Serialization\Yaml;
use Drupal\search_api_relevance\Text\KeysNormalizer;
use Drupal\search_api_relevance\Text\LogKeysPreparer;
use Drupal\search_api_relevance\Text\Redactor;
use Drupal\Tests\UnitTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;

/**
 * Tests that personal data is redacted after folding, not before.
 *
 * The redaction patterns look for ASCII digits, at signs and hyphens. Input
 * typed with a full-width IME, or pasted with zero-width spaces and soft
 * hyphens, only becomes those characters once folded, so folding must come
 * first (the review's finding H1).
 */
#[Group('search_api_relevance')]
#[CoversClass(LogKeysPreparer::class)]
#[CoversClass(KeysNormalizer::class)]
final class LogKeysPreparerTest extends UnitTestCase {

  /**
   * Builds the preparer with the module's default settings.
   */
  private function preparer(int $max_length = 128): LogKeysPreparer {
    $config = Yaml::decode((string) file_get_contents(dirname(__DIR__, 3) . '/config/install/search_api_relevance.settings.yml'));
    $config['logging']['max_key_length'] = $max_length;
    $factory = $this->getConfigFactoryStub(['search_api_relevance.settings' => $config]);
    return new LogKeysPreparer($factory, new KeysNormalizer(), new Redactor($factory));
  }

  /**
   * Provides raw input and the form that may be stored.
   *
   * @return array<string, array{string, string}>
   *   Cases.
   */
  public static function providerRedacted(): array {
    // Full-width forms, as a Japanese or Chinese IME writes them.
    $fw_email = "\u{FF4A}\u{FF41}\u{FF4E}\u{FF45}\u{FF20}\u{FF45}\u{FF58}\u{FF41}\u{FF4D}\u{FF50}"
      . "\u{FF4C}\u{FF45}\u{FF0E}\u{FF43}\u{FF4F}\u{FF4D}";
    $fw_phone = "\u{FF10}\u{FF19}\u{FF10}\u{FF0D}\u{FF11}\u{FF12}\u{FF13}\u{FF14}\u{FF0D}"
      . "\u{FF15}\u{FF16}\u{FF17}\u{FF18}";
    $fw_card = "\u{FF14}\u{FF11}\u{FF11}\u{FF11}\u{FF0D}\u{FF11}\u{FF11}\u{FF11}\u{FF11}\u{FF0D}"
      . "\u{FF11}\u{FF11}\u{FF11}\u{FF11}\u{FF0D}\u{FF11}\u{FF11}\u{FF11}\u{FF11}";
    return [
      'full-width at sign' => ["jane.doe\u{FF20}example.com", '[email]'],
      'full-width email from a Japanese IME' => [$fw_email, '[email]'],
      'small commercial at' => ["jane\u{FE6B}example.com", '[email]'],
      'Devanagari local part' => ["\u{0930}\u{093E}\u{091C}@example.com", '[email]'],
      'mobile with full-width hyphens' => [$fw_phone, '[phone]'],
      'card with full-width digits and hyphens' => [$fw_card, '[card]'],
      'card with zero-width spaces' => ["4111\u{200B}1111\u{200B}1111\u{200B}1111", '[card]'],
      'card with soft hyphens' => ["4111\u{00AD}1111\u{00AD}1111\u{00AD}1111", '[card]'],
      // Invisible characters outside the format category (Cf): the
      // combining grapheme joiner and variation selectors are marks, the
      // Hangul fillers letters, yet each renders as nothing.
      'card with combining grapheme joiners' => ["4111\u{034F}1111\u{034F}1111\u{034F}1111", '[card]'],
      'card with variation selectors' => ["4111\u{FE0F}1111\u{FE00}1111\u{FE0F}1111", '[card]'],
      'phone with Hangul fillers' => ["612\u{3164}555\u{3164}0142", '[phone]'],
      'email with a Mongolian free variation selector' => ["jane\u{180B}@example.com", '[email]'],
      'card with ideographic spaces' => ["4111\u{3000}1111\u{3000}1111\u{3000}1111", '[card]'],
      'card with en dashes' => ["4111\u{2013}1111\u{2013}1111\u{2013}1111", '[card]'],
      'phone with zero-width chunks' => ["612\u{200B}555\u{200B}0142", '[phone]'],
      'German phone with a slash' => ['030/1234567', '[phone]'],
      'phone with spaced dashes' => ['612 - 555 - 0142', '[phone]'],
      'phone in the middle of words' => ['call 612 - 555 - 0142 now', 'call [phone] now'],
      'ASCII control' => ['jane.doe@example.com', '[email]'],
      'ASCII card control' => ['4111 1111 1111 1111', '[card]'],
      'ISO date kept with a slash' => ['2026/11/26', '2026/11/26'],
      'US date kept' => ['11/26/2026', '11/26/2026'],
    ];
  }

  /**
   * Nothing a pattern should catch survives folding.
   */
  #[DataProvider('providerRedacted')]
  public function testRedactsAfterFolding(string $raw, string $expected): void {
    $this->assertSame($expected, $this->preparer()->prepare($raw));
  }

  /**
   * Searches that carry no personal data are only normalized.
   */
  public function testOrdinaryText(): void {
    $this->assertSame('walnut desk', $this->preparer()->prepare("  Walnut \u{FF24}esk "));
    $this->assertNull($this->preparer()->prepare("\u{200B}  "));
  }

  /**
   * An administrator's own case-sensitive pattern still sees the typed case.
   */
  public function testCaseIsKeptForPatterns(): void {
    $factory = $this->getConfigFactoryStub([
      'search_api_relevance.settings' => [
        'logging' => ['max_key_length' => 128],
        'redaction' => [
          'enabled' => TRUE,
          'patterns' => [['pattern' => '/ORD-\d+/', 'replacement' => '[order]']],
        ],
      ],
    ]);
    $preparer = new LogKeysPreparer($factory, new KeysNormalizer(), new Redactor($factory));
    $this->assertSame('where is [order]', $preparer->prepare('Where is ORD-48213'));
  }

  /**
   * The text that is finally stored is redacted too, after the cut.
   */
  public function testRedactsAgainAfterTruncation(): void {
    $factory = $this->getConfigFactoryStub([
      'search_api_relevance.settings' => [
        'logging' => ['max_key_length' => 16],
        // Only matches once the text has been cut to its stored length.
        'redaction' => [
          'enabled' => TRUE,
          'patterns' => [['pattern' => '/^.{16}$/', 'replacement' => '[cut]']],
        ],
      ],
    ]);
    $preparer = new LogKeysPreparer($factory, new KeysNormalizer(), new Redactor($factory));
    $this->assertSame('[cut]', $preparer->prepare('abcdefghij and more words'));
  }

  /**
   * A failing pattern stores nothing.
   */
  public function testFailClosed(): void {
    $factory = $this->getConfigFactoryStub([
      'search_api_relevance.settings' => [
        'logging' => ['max_key_length' => 128],
        'redaction' => [
          'enabled' => TRUE,
          'patterns' => [['pattern' => '/(unclosed/', 'replacement' => '']],
        ],
      ],
    ]);
    $preparer = new LogKeysPreparer($factory, new KeysNormalizer(), new Redactor($factory));
    $this->assertNull($preparer->prepare('walnut desk'));
  }

}
