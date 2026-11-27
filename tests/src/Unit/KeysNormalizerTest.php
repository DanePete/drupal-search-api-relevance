<?php

declare(strict_types=1);

namespace Drupal\Tests\search_api_relevance\Unit;

use Drupal\search_api_relevance\Text\KeysNormalizer;
use Drupal\search_api_relevance\Text\TermList;
use Drupal\Tests\UnitTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;

/**
 * Tests key normalization and term list cleaning.
 */
#[Group('search_api_relevance')]
#[CoversClass(KeysNormalizer::class)]
#[CoversClass(TermList::class)]
final class KeysNormalizerTest extends UnitTestCase {

  /**
   * Provides raw keys and their normalized form.
   *
   * @return array<string, array{mixed, string}>
   *   Cases.
   */
  public static function providerNormalize(): array {
    return [
      'plain' => ['TV Stand', 'tv stand'],
      'whitespace' => ["  tv \t\n  stand  ", 'tv stand'],
      'quotes' => ['"cell phone" case', 'cell phone case'],
      'curly quotes' => ["\u{201C}cell phone\u{201D}", 'cell phone'],
      'full-width latin' => ["\u{FF34}\u{FF36}", 'tv'],
      'ligature' => ["\u{FB01}lter", 'filter'],
      'soft hyphen' => ["walnut\u{00AD}desk", 'walnutdesk'],
      'zero-width space' => ["desk\u{200B}lamp", 'desklamp'],
      'control characters' => ["desk\x00lamp\x07", 'desk lamp'],
      'unicode case' => ['ÖLFILTER Ärger', 'ölfilter ärger'],
      'invalid utf-8' => ["desk\xC3\x28", 'desk?('],
      'null' => [NULL, ''],
      'bool' => [TRUE, ''],
      'integer' => [12345, '12345'],
      'empty' => ['', ''],
      'parsed keys' => [['#conjunction' => 'AND', 'Cell', 'Phone'], 'cell phone'],
      'parsed negation' => [
        ['#conjunction' => 'AND', 'desk', ['#negation' => TRUE, '#conjunction' => 'AND', 'lamp']],
        'desk -lamp',
      ],
      'nested groups' => [['#conjunction' => 'OR', ['#conjunction' => 'AND', 'a', 'b'], 'c'], 'a b c'],
    ];
  }

  /**
   * Tests normalize().
   */
  #[DataProvider('providerNormalize')]
  public function testNormalize(mixed $keys, string $expected): void {
    $this->assertSame($expected, (new KeysNormalizer())->normalize($keys));
  }

  /**
   * Pathological nesting is cut off instead of recursing without end.
   */
  public function testDeepNesting(): void {
    $keys = 'bottom';
    for ($i = 0; $i < 50; $i++) {
      $keys = ['#conjunction' => 'AND', $keys];
    }
    $this->assertSame('', (new KeysNormalizer())->normalize($keys));
    $shallow = ['#conjunction' => 'AND', ['#conjunction' => 'AND', 'top']];
    $this->assertSame('top', (new KeysNormalizer())->normalize($shallow));
  }

  /**
   * Truncation counts characters, not bytes.
   */
  public function testTruncate(): void {
    $normalizer = new KeysNormalizer();
    $this->assertSame('ölfi', $normalizer->truncate('ölfilter', 4));
    $this->assertSame('desk', $normalizer->truncate('desk lamp', 5));
    $this->assertSame('short', $normalizer->truncate('short', 100));
    $this->assertSame('', $normalizer->truncate('anything', 0));
  }

  /**
   * Term lists are trimmed, de-duplicated by normalized form, kept in order.
   */
  public function testTermList(): void {
    $this->assertSame(['TV', 'Television set'], TermList::clean([
      ' TV ',
      'tv',
      '',
      NULL,
      ['x'],
      'Television  set',
      'television set',
    ]));
    $this->assertSame(['ok'], TermList::clean(['ok', str_repeat('x', 129)]));
    $this->assertSame(['a, b', 'c'], TermList::fromText("a, b\r\n\n c \n"));
  }

}
