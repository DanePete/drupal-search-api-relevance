<?php

declare(strict_types=1);

namespace Drupal\Tests\search_api_relevance\Unit;

use Drupal\search_api_relevance\Rules\RankingPlan;
use Drupal\Tests\UnitTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;

/**
 * Tests the page arithmetic of pins and boosts against a reference model.
 */
#[Group('search_api_relevance')]
#[CoversClass(RankingPlan::class)]
final class RankingPlanTest extends UnitTestCase {

  /**
   * Every page of every combination matches the reference ranking.
   *
   * The reference builds the whole final list (pins, then the natural list
   * with its first $window entries re-ranked) and slices the page out of it.
   * The plan must produce the same page while asking the backend only for a
   * range of the natural list.
   */
  public function testPagesMatchReference(): void {
    $natural_count = 23;
    $natural = [];
    for ($i = 0; $i < $natural_count; $i++) {
      $natural[] = ['id' => 'n' . $i, 'score' => (float) (100 - $i)];
    }
    $factors = ['n7' => 50.0, 'n2' => 0.01, 'n15' => 3.0];
    $pins_list = ['p0', 'p1', 'p2', 'p3', 'p4'];
    $checked = 0;

    foreach ([0, 1, 3, 5] as $pin_count) {
      $pins = array_slice($pins_list, 0, $pin_count);
      foreach ([TRUE, FALSE] as $rerank) {
        foreach ([1, 4, 10, 50] as $window) {
          $reference = array_merge(
            $pins,
            array_column($rerank ? RankingPlan::rerank($natural, $factors, $window) : $natural, 'id'),
          );
          foreach ([1, 2, 3, 7, 30] as $limit) {
            for ($offset = 0; $offset <= count($reference) + 2; $offset++) {
              $plan = RankingPlan::plan($offset, $limit, $pin_count, $rerank, $window);
              // Simulate the backend returning the requested natural range.
              $fetched = array_slice($natural, $plan['fetch_offset'], $plan['fetch_limit']);
              if ($plan['rerank']) {
                $this->assertSame(0, $plan['fetch_offset']);
                $fetched = RankingPlan::rerank($fetched, $factors, $window);
              }
              $page = array_merge(
                array_slice($pins, $plan['pin_start'], $plan['pin_length']),
                array_column(array_slice($fetched, $plan['natural_start'], $plan['natural_length']), 'id'),
              );
              $this->assertSame(array_slice($reference, $offset, $limit), $page, "pins=$pin_count rerank=" . ($rerank ? 1 : 0) . " window=$window offset=$offset limit=$limit");
              $checked++;
            }
          }
        }
      }
    }
    $this->assertGreaterThan(3000, $checked);
  }

  /**
   * Without a page size every result is returned in the right order.
   */
  public function testUnlimited(): void {
    $plan = RankingPlan::plan(0, NULL, 2, TRUE, 5);
    $this->assertSame([
      'pin_start' => 0,
      'pin_length' => 2,
      'fetch_offset' => 0,
      'fetch_limit' => NULL,
      'rerank' => TRUE,
      'natural_start' => 0,
      'natural_length' => NULL,
    ], $plan);
    $plan = RankingPlan::plan(3, NULL, 2, FALSE, 5);
    $this->assertSame(1, $plan['fetch_offset']);
    $this->assertNull($plan['fetch_limit']);
    $this->assertSame(0, $plan['pin_length']);
  }

  /**
   * A page made entirely of pins asks the backend for nothing.
   */
  public function testPageOfPinsOnly(): void {
    $plan = RankingPlan::plan(0, 3, 5, FALSE, 50);
    $this->assertSame([0, 3, 0, 0], [
      $plan['pin_start'],
      $plan['pin_length'],
      $plan['fetch_offset'],
      $plan['fetch_limit'],
    ]);
  }

  /**
   * Re-ranking is stable and only moves the window.
   */
  public function testRerank(): void {
    $results = [
      ['id' => 'a', 'score' => 3.0],
      ['id' => 'b', 'score' => 3.0],
      ['id' => 'c', 'score' => 2.0],
      ['id' => 'd', 'score' => 1.0],
    ];
    $this->assertSame($results, RankingPlan::rerank($results, [], 4));
    $this->assertSame(['d', 'a', 'b', 'c'], array_column(RankingPlan::rerank($results, ['d' => 10.0], 4), 'id'));
    // The burying factor drops 'a' below 'c'; 'd' is outside the window.
    $this->assertSame(['b', 'c', 'a', 'd'], array_column(RankingPlan::rerank($results, [
      'a' => 0.5,
      'd' => 10.0,
    ], 3), 'id'));
    $this->assertSame(30.0, RankingPlan::rerank($results, ['a' => 10.0], 4)[0]['score']);
    $this->assertSame([], RankingPlan::rerank([], ['a' => 2.0], 10));
  }

}
