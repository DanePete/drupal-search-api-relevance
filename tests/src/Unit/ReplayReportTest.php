<?php

declare(strict_types=1);

namespace Drupal\Tests\search_api_relevance\Unit;

use Drupal\search_api_relevance\Replay\ReplayReport;
use Drupal\Tests\UnitTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;

/**
 * Tests replay comparisons and summaries.
 */
#[Group('search_api_relevance')]
#[CoversClass(ReplayReport::class)]
final class ReplayReportTest extends UnitTestCase {

  /**
   * Each change category is recognized.
   */
  public function testCompare(): void {
    $query = ['keys' => 'tv', 'parse_mode' => 'terms', 'searches' => 10];
    $gained = ReplayReport::compare($query, ['count' => 0, 'top' => []], ['count' => 2, 'top' => ['a', 'b']]);
    $this->assertSame([ReplayReport::GAINED, ['a', 'b'], []], [$gained['change'], $gained['entered'], $gained['left']]);

    $lost = ReplayReport::compare($query, ['count' => 3, 'top' => ['a']], ['count' => 0, 'top' => []]);
    $this->assertSame([ReplayReport::LOST, [], ['a']], [$lost['change'], $lost['entered'], $lost['left']]);

    $reordered = ReplayReport::compare($query, [
      'count' => 2,
      'top' => ['a', 'b'],
    ], ['count' => 2, 'top' => ['b', 'a']]);
    $this->assertSame([ReplayReport::CHANGED, TRUE], [$reordered['change'], $reordered['reordered']]);

    $same = ReplayReport::compare($query, ['count' => 2, 'top' => ['a', 'b']], ['count' => 2, 'top' => ['a', 'b']]);
    $this->assertSame(ReplayReport::UNCHANGED, $same['change']);

    $failed = ReplayReport::failed($query, str_repeat('x', 400));
    $this->assertSame([ReplayReport::FAILED, 255], [$failed['change'], mb_strlen($failed['error'])]);
  }

  /**
   * The summary counts and the row order favour what matters most.
   */
  public function testBuild(): void {
    $row = static fn (string $keys, int $searches, int $before, int $after): array => ReplayReport::compare(
      ['keys' => $keys, 'parse_mode' => 'terms', 'searches' => $searches],
      ['count' => $before, 'top' => $before ? ['x'] : []],
      ['count' => $after, 'top' => $after ? ['x'] : []],
    );
    $report = ReplayReport::build('acme', [
      $row('same', 100, 5, 5),
      $row('more', 50, 5, 9),
      $row('gained', 3, 0, 4),
      $row('lost', 1, 4, 0),
      $row('gained big', 30, 0, 2),
      ReplayReport::failed(['keys' => 'broken', 'parse_mode' => 'terms', 'searches' => 7], 'boom'),
    ], ['ran' => 1, 'truncated' => FALSE]);
    $this->assertSame([
      'changed' => 4,
      'gained' => 2,
      'lost' => 1,
      'count_up' => 3,
      'count_down' => 1,
      'reordered' => 0,
    ], $report['summary']);
    $this->assertSame([
      'lost',
      'gained big',
      'gained',
      'more',
      'broken',
      'same',
    ], array_column($report['rows'], 'keys'));
    $this->assertSame([6, 'acme', 1, FALSE], [
      $report['completed'],
      $report['index'],
      $report['ran'],
      $report['truncated'],
    ]);
  }

}
