<?php

declare(strict_types=1);

namespace Drupal\Tests\search_api_relevance\Unit;

use Drupal\search_api_relevance\Report\TrendBuilder;
use Drupal\Tests\UnitTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;

/**
 * Tests assigning 15-minute buckets to local days.
 */
#[Group('search_api_relevance')]
#[CoversClass(TrendBuilder::class)]
final class TrendBuilderTest extends UnitTestCase {

  /**
   * Builds the day rows for one bucket per 15 minutes between two instants.
   *
   * @return array<string, array<string, float|int>>
   *   Rows keyed by local date.
   */
  private function everyBucket(string $timezone, string $from, string $to): array {
    $tz = new \DateTimeZone($timezone);
    $start = (new \DateTimeImmutable($from, $tz))->getTimestamp();
    $end = (new \DateTimeImmutable($to, $tz))->getTimestamp();
    $buckets = [];
    for ($t = $start - ($start % TrendBuilder::BUCKET); $t <= $end; $t += TrendBuilder::BUCKET) {
      $buckets[$t] = ['searches' => 1];
    }
    return TrendBuilder::daily($buckets, $tz, $start, $end, ['searches']);
  }

  /**
   * Provides time zones and the bucket count of their DST days.
   *
   * @return array<string, array{string, string, int}>
   *   Time zone, local date, expected buckets on that date.
   */
  public static function providerDstDays(): array {
    return [
      'Chicago spring forward (23 h)' => ['America/Chicago', '2026-03-08', 23 * 4],
      'Chicago fall back (25 h)' => ['America/Chicago', '2026-11-01', 25 * 4],
      'London spring forward (23 h)' => ['Europe/London', '2026-03-29', 23 * 4],
      'London fall back (25 h)' => ['Europe/London', '2026-10-25', 25 * 4],
      'Lord Howe half-hour change (23.5 h)' => ['Australia/Lord_Howe', '2026-10-04', 94],
      'Kolkata, no DST, +05:30' => ['Asia/Kolkata', '2026-03-08', 24 * 4],
      'Kathmandu, +05:45' => ['Asia/Kathmandu', '2026-03-08', 24 * 4],
    ];
  }

  /**
   * Days with 23, 23.5 or 25 hours get exactly their own buckets.
   */
  #[DataProvider('providerDstDays')]
  public function testDstDays(string $timezone, string $date, int $expected): void {
    $days = $this->everyBucket($timezone, "$date -2 days 00:00", "$date +2 days 23:59:59");
    $this->assertSame($expected, $days[$date]['searches']);
  }

  /**
   * Every day of the period is present, zero-filled, oldest first.
   */
  public function testZeroFillAndYearBoundary(): void {
    $tz = new \DateTimeZone('Pacific/Auckland');
    $from = (new \DateTimeImmutable('2026-12-30 10:00', $tz))->getTimestamp();
    $to = (new \DateTimeImmutable('2027-01-02 09:00', $tz))->getTimestamp();
    $new_year = (new \DateTimeImmutable('2027-01-01 00:10', $tz))->getTimestamp();
    $days = TrendBuilder::daily([
      $new_year - ($new_year % 900) => ['searches' => 5, 'zero' => 2],
    ], $tz, $from, $to, ['searches', 'zero', 'clicks']);
    $this->assertSame(['2026-12-30', '2026-12-31', '2027-01-01', '2027-01-02'], array_keys($days));
    $this->assertSame(['searches' => 5, 'zero' => 2, 'clicks' => 0], $days['2027-01-01']);
    $this->assertSame(['searches' => 0, 'zero' => 0, 'clicks' => 0], $days['2026-12-31']);
  }

  /**
   * Buckets outside the period and empty periods are handled.
   */
  public function testOutsideAndEmpty(): void {
    $tz = new \DateTimeZone('UTC');
    $this->assertSame([], TrendBuilder::daily([], $tz, 100, 50, ['searches']));
    $days = TrendBuilder::daily([0 => ['searches' => 9]], $tz, 86400 * 10, 86400 * 10 + 10, ['searches']);
    $this->assertSame(['1970-01-11' => ['searches' => 0]], $days);
  }

}
