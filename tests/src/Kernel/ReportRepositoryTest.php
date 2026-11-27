<?php

declare(strict_types=1);

namespace Drupal\Tests\search_api_relevance\Kernel;

use Drupal\search_api_relevance\Logging\LogStorage;
use Drupal\search_api_relevance\Report\ReportFilter;
use Drupal\search_api_relevance\Report\ReportRepository;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests the report aggregates on known data.
 */
#[Group('search_api_relevance')]
#[CoversClass(ReportRepository::class)]
#[CoversClass(ReportFilter::class)]
#[RunTestsInSeparateProcesses]
final class ReportRepositoryTest extends RelevanceKernelTestBase {

  /**
   * A fixed "now": 2026-11-10 12:00 UTC.
   */
  protected const NOW = 1794312000;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $day = 86400;
    $rows = [];
    // "desk": 4 searches at 100%, results 10, 10, 0, 20.
    foreach ([10, 10, 0, 20] as $i => $count) {
      $rows[] = ['search_keys' => 'desk', 'result_count' => $count, 'created' => self::NOW - $day - $i];
    }
    // "sofa": 2 rows logged at a 25% sample, both empty: an estimated 8.
    $rows[] = ['search_keys' => 'sofa', 'result_count' => 0, 'sample_rate' => 25, 'created' => self::NOW - 2 * $day];
    $rows[] = [
      'search_keys' => 'sofa',
      'result_count' => 0,
      'sample_rate' => 25,
      'created' => self::NOW - 2 * $day + 60,
    ];
    // "lamp": empty once, found results later: recovered.
    $rows[] = ['search_keys' => 'lamp', 'result_count' => 0, 'created' => self::NOW - 3 * $day];
    $rows[] = ['search_keys' => 'lamp', 'result_count' => 4, 'created' => self::NOW - $day];
    // Another index and an old row are filtered out.
    $rows[] = [
      'search_keys' => 'desk',
      'index_id' => 'other_index',
      'result_count' => 0,
      'created' => self::NOW - $day,
    ];
    $rows[] = ['search_keys' => 'chair', 'result_count' => 0, 'created' => self::NOW - 60 * $day];
    $this->insertLogRows($rows);

    $storage = $this->container->get(LogStorage::class);
    foreach ([1, 3, 0] as $position) {
      $storage->insertClick(self::INDEX_ID, 'desk', $position, self::NOW - $day);
    }
  }

  /**
   * Returns a filter over the last 30 days of the test index.
   */
  protected function filter(?string $index = self::INDEX_ID): ReportFilter {
    return ReportFilter::lastDays(30, self::NOW, $index);
  }

  /**
   * Headline numbers.
   */
  public function testSummary(): void {
    $summary = $this->container->get(ReportRepository::class)->summary($this->filter());
    $this->assertSame([
      'searches' => 14,
      'logged' => 8,
      'distinct' => 3,
      'zero' => 10,
      'clicks' => 3,
    ], array_diff_key($summary, ['zero_rate' => TRUE]));
    $this->assertEqualsWithDelta(10 / 14, $summary['zero_rate'], 0.0001);

    $all = $this->container->get(ReportRepository::class)->summary($this->filter(NULL));
    $this->assertSame(15, $all['searches']);
  }

  /**
   * Top queries are ordered by estimated searches.
   */
  public function testTopQueries(): void {
    $repository = $this->container->get(ReportRepository::class);
    $rows = $repository->topQueries($this->filter(), 10);
    $this->assertSame(['sofa', 'desk', 'lamp'], array_column($rows, 'keys'));
    $this->assertSame([8, 4, 2], array_column($rows, 'searches'));
    $this->assertEqualsWithDelta(10.0, $rows[1]['avg_results'], 0.0001);
    $this->assertEqualsWithDelta(0.25, $rows[1]['zero_rate'], 0.0001);
    $this->assertSame(1.0, $rows[0]['zero_rate']);
    $this->assertSame(3, $repository->countQueries($this->filter()));
    // Paging.
    $this->assertSame(['lamp'], array_column($repository->topQueries($this->filter(), 1, 2), 'keys'));
  }

  /**
   * Zero-result queries, with recovered ones flagged.
   */
  public function testZeroResultQueries(): void {
    $repository = $this->container->get(ReportRepository::class);
    $rows = array_column($repository->zeroResultQueries($this->filter(), 10), NULL, 'keys');
    $this->assertSame(['sofa', 'desk', 'lamp'], array_keys($rows));
    $this->assertSame([8, 8, FALSE], [$rows['sofa']['zero'], $rows['sofa']['searches'], $rows['sofa']['recovered']]);
    // The empty desk search was followed by ones that found results.
    $this->assertSame([1, 4, TRUE], [$rows['desk']['zero'], $rows['desk']['searches'], $rows['desk']['recovered']]);
    $this->assertSame([1, 2, TRUE], [$rows['lamp']['zero'], $rows['lamp']['searches'], $rows['lamp']['recovered']]);
    $this->assertSame(3, $repository->countZeroResultQueries($this->filter()));
  }

  /**
   * Click-through joins clicks to searches.
   */
  public function testClickThrough(): void {
    $rows = array_column($this->container->get(ReportRepository::class)->clickThrough($this->filter(), 2, 10), NULL, 'keys');
    $this->assertSame(['sofa', 'lamp', 'desk'], array_keys($rows));
    $this->assertSame([4, 3], [$rows['desk']['searches'], $rows['desk']['clicks']]);
    $this->assertEqualsWithDelta(0.75, $rows['desk']['ctr'], 0.0001);
    // Position 0 means unknown and is left out of the mean.
    $this->assertEqualsWithDelta(2.0, $rows['desk']['mean_position'], 0.0001);
    $this->assertNull($rows['sofa']['mean_position']);
    // The minimum leaves out rarely searched queries.
    $this->assertSame([
      'sofa',
    ], array_column($this->container->get(ReportRepository::class)->clickThrough($this->filter(), 5, 10), 'keys'));
  }

  /**
   * Daily totals in the site time zone.
   */
  public function testTrend(): void {
    $days = $this->container->get(ReportRepository::class)->trend(ReportFilter::lastDays(7, self::NOW, self::INDEX_ID), new \DateTimeZone('America/Chicago'));
    $this->assertCount(8, $days);
    // NOW - 1 day is 2026-11-09 06:00 in Chicago.
    $this->assertSame(['searches' => 5, 'zero' => 1, 'clicks' => 3], $days['2026-11-09']);
    $this->assertSame(['searches' => 8, 'zero' => 8, 'clicks' => 0], $days['2026-11-08']);
    $this->assertSame(['searches' => 1, 'zero' => 1, 'clicks' => 0], $days['2026-11-07']);
    $this->assertSame(['searches' => 0, 'zero' => 0, 'clicks' => 0], $days['2026-11-10']);
  }

  /**
   * The same words in two languages are two queries.
   */
  public function testLanguages(): void {
    $this->insertLogRows([
      ['search_keys' => 'desk', 'langcode' => 'fr', 'result_count' => 0, 'created' => self::NOW - 3600],
      ['search_keys' => 'desk', 'langcode' => 'fr', 'result_count' => 0, 'created' => self::NOW - 3600],
    ]);
    $repository = $this->container->get(ReportRepository::class);
    $rows = $repository->topQueries($this->filter(), 10);
    $this->assertSame([
      ['sofa', 'en', 8],
      ['desk', 'en', 4],
      ['desk', 'fr', 2],
      ['lamp', 'en', 2],
    ], array_map(static fn (array $row): array => [$row['keys'], $row['langcode'], $row['searches']], $rows));
    $this->assertSame(4, $repository->countQueries($this->filter()));
    $this->assertSame(4, $repository->countZeroResultQueries($this->filter()));

    $french = ReportFilter::lastDays(30, self::NOW, self::INDEX_ID, 'fr');
    $this->assertSame(['desk'], array_column($repository->zeroResultQueries($french, 10), 'keys'));
    $this->assertSame([
      'searches' => 2,
      'zero' => 2,
    ], array_intersect_key($repository->summary($french), ['searches' => 1, 'zero' => 1]));
    $this->assertSame(['en', 'fr'], $repository->loggedLanguages());

    // Click-through counts searches per query across languages.
    $desk = array_column($repository->clickThrough($this->filter(), 2, 10), NULL, 'keys')['desk'];
    $this->assertSame([6, 3], [$desk['searches'], $desk['clicks']]);
  }

  /**
   * Replay candidates are the most searched queries in the period.
   */
  public function testReplayQueries(): void {
    $rows = $this->container->get(ReportRepository::class)->replayQueries(self::INDEX_ID, self::NOW - 30 * 86400, self::NOW, 2);
    $shared = ['parse_mode' => 'terms', 'langcode' => 'en', 'search_id' => 'views_page:search__page'];
    $this->assertEquals([
      ['keys' => 'sofa', 'searches' => 8] + $shared,
      ['keys' => 'desk', 'searches' => 4] + $shared,
    ], $rows);
    $this->assertSame(['other_index', self::INDEX_ID], $this->container->get(ReportRepository::class)->loggedIndexes());
  }

  /**
   * Paging through results, or toggling a facet, asks no new question.
   */
  public function testOnlyTheFirstPageCountsAsSearch(): void {
    $paged = ['search_keys' => 'paged', 'index_id' => 'paging_index', 'created' => self::NOW - 3600];
    $this->insertLogRows([
      ['result_count' => 30, 'page' => 0] + $paged,
      ['result_count' => 30, 'page' => 1] + $paged,
      ['result_count' => 30, 'page' => 2] + $paged,
      // Past the last page: no results, but nobody searched for nothing.
      ['result_count' => 0, 'page' => 9] + $paged,
    ]);
    $repository = $this->container->get(ReportRepository::class);
    $filter = $this->filter('paging_index');
    $this->assertSame(1, $repository->summary($filter)['searches']);
    $this->assertSame(1, $repository->summary($filter)['logged']);
    $this->assertSame(1, $repository->topQueries($filter, 10)[0]['searches']);
    $this->assertSame([], $repository->zeroResultQueries($filter, 10));
  }

  /**
   * Queries that differ in accents or case are different queries everywhere.
   *
   * MySQL and MariaDB compare text accent-insensitively by default, which
   * merged "cafe" and "café" into one report row, one click match and one
   * duplicate check, where SQLite and PostgreSQL kept them apart.
   */
  public function testAccentsAreDifferentQueries(): void {
    $this->insertLogRows([
      ['search_keys' => 'cafe', 'index_id' => 'accent_index', 'created' => self::NOW - 3600],
      ['search_keys' => 'café', 'index_id' => 'accent_index', 'created' => self::NOW - 3600],
      ['search_keys' => 'café', 'index_id' => 'accent_index', 'created' => self::NOW - 3600],
      ['search_keys' => 'strasse', 'index_id' => 'accent_index', 'created' => self::NOW - 3600],
      ['search_keys' => 'straße', 'index_id' => 'accent_index', 'created' => self::NOW - 3600],
    ]);
    $repository = $this->container->get(ReportRepository::class);
    $rows = $repository->topQueries($this->filter('accent_index'), 10);
    $searches = array_column($rows, 'searches', 'keys');
    ksort($searches);
    $this->assertSame(['cafe' => 1, 'café' => 2, 'strasse' => 1, 'straße' => 1], $searches);
    $this->assertSame(4, $repository->summary($this->filter('accent_index'))['distinct']);

    $storage = $this->container->get(LogStorage::class);
    $this->assertTrue($storage->hasSearchSince('accent_index', 'café', self::NOW - 86400));
    $this->assertFalse($storage->hasSearchSince('accent_index', 'cafè', self::NOW - 86400));
  }

}
