<?php

declare(strict_types=1);

namespace Drupal\Tests\search_api_relevance\Unit\Ai;

use Drupal\search_api_relevance_ai\ResponseParser;
use Drupal\Tests\UnitTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;

/**
 * Tests reading model replies defensively.
 */
#[Group('search_api_relevance')]
#[CoversClass(ResponseParser::class)]
final class ResponseParserTest extends UnitTestCase {

  /**
   * Provides replies and the terms that survive.
   *
   * @return array<string, array{string, list<string>|null}>
   *   Cases.
   */
  public static function providerReplies(): array {
    $json = '{"candidates":[{"term":"Television","reason":"Same thing."},{"term":"flat screen","reason":"Common phrase."}]}';
    return [
      'plain json' => [$json, ['television', 'flat screen']],
      'code fence' => ["```json\n$json\n```", ['television', 'flat screen']],
      'chatty prefix' => ["Sure! Here you go: $json Hope that helps.", ['television', 'flat screen']],
      'not json' => ['Hello world! Input: tv.', NULL],
      'broken json' => ['{"candidates": [', NULL],
      'wrong shape' => ['{"terms":["a"]}', NULL],
      'candidates not a list' => ['{"candidates":"television"}', NULL],
      'empty list' => ['{"candidates":[]}', []],
      'query itself, duplicates and junk dropped' => [
        '{"candidates":[{"term":"TV","reason":"x"},{"term":"television","reason":"x"},{"term":" Television ","reason":"dup"},{"term":42,"reason":"x"},{"reason":"no term"},"string",{"term":"","reason":"empty"}]}',
        ['television'],
      ],
      'urls and markup dropped' => [
        '{"candidates":[{"term":"https://example.test","reason":"x"},{"term":"www.example.test","reason":"x"},{"term":"<b>bold</b> tv stand","reason":"x"},{"term":"a/b","reason":"x"},{"term":"{x}","reason":"x"}]}',
        ['bold tv stand'],
      ],
      'too long dropped' => [
        '{"candidates":[{"term":"' . str_repeat('x', 81) . '","reason":"x"},{"term":"ok","reason":"x"}]}',
        ['ok'],
      ],
    ];
  }

  /**
   * Tests parse().
   *
   * @param string $reply
   *   The reply.
   * @param list<string>|null $expected
   *   The surviving terms, or NULL for unreadable.
   */
  #[DataProvider('providerReplies')]
  public function testParse(string $reply, ?array $expected): void {
    $result = ResponseParser::parse($reply, 'TV', 5);
    $this->assertSame($expected, $result === NULL ? NULL : array_column($result, 'term'));
  }

  /**
   * The cap and reason cleanup.
   */
  public function testCapAndReasons(): void {
    $candidates = [];
    for ($i = 0; $i < 20; $i++) {
      $candidates[] = ['term' => "term $i", 'reason' => "<script>x</script>  Reason\n$i " . str_repeat('y', 400)];
    }
    $result = ResponseParser::parse(json_encode(['candidates' => $candidates]), 'tv', 3);
    $this->assertCount(3, $result);
    $this->assertSame(ResponseParser::MAX_REASON_LENGTH, mb_strlen($result[0]['reason']));
    $this->assertStringStartsWith('x Reason 0 yyy', $result[0]['reason']);
    $this->assertStringNotContainsString('<', $result[0]['reason']);
  }

}
