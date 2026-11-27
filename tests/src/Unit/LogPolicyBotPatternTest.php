<?php

declare(strict_types=1);

namespace Drupal\Tests\search_api_relevance\Unit;

use Drupal\search_api_relevance\Logging\LogPolicy;
use Drupal\Tests\UnitTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;

/**
 * Tests which User-Agent strings count as self-declared crawlers.
 */
#[Group('search_api_relevance')]
#[CoversClass(LogPolicy::class)]
final class LogPolicyBotPatternTest extends UnitTestCase {

  /**
   * Provides agents and whether they are crawlers.
   *
   * @return array<string, array{string, bool}>
   *   Cases.
   */
  public static function providerAgents(): array {
    $phone = 'Mozilla/5.0 (Linux; Android 11; CUBOT X30) AppleWebKit/537.36 Chrome/120.0 Mobile Safari/537.36';
    $desktop = 'Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7) AppleWebKit/605.1.15 Safari/605.1.15';
    return [
      'search engine crawler' => ['Mozilla/5.0 (compatible; Googlebot/2.1; +http://www.example.test/bot.html)', TRUE],
      'bing' => ['Mozilla/5.0 (compatible; bingbot/2.0)', TRUE],
      'bot with a dash' => ['Slackbot-LinkExpanding 1.0', TRUE],
      'the word bot' => ['ExampleCo bot 1.0', TRUE],
      'spider' => ['Example spider/1.2', TRUE],
      'headless browser' => ['Mozilla/5.0 HeadlessChrome/120.0', TRUE],
      'phone whose maker ends in bot' => [$phone, FALSE],
      'ordinary desktop' => [$desktop, FALSE],
    ];
  }

  /**
   * Tests the pattern.
   */
  #[DataProvider('providerAgents')]
  public function testPattern(string $agent, bool $is_crawler): void {
    $this->assertSame($is_crawler, preg_match(LogPolicy::BOT_PATTERN, $agent) === 1);
  }

}
