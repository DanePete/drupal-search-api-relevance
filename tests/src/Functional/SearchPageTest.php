<?php

declare(strict_types=1);

namespace Drupal\Tests\search_api_relevance\Functional;

use Drupal\search_api_relevance\Entity\RelevanceRule;
use Drupal\search_api_relevance\Entity\SynonymSet;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests a real Views search page: logging, caching, synonyms and pins.
 */
#[Group('search_api_relevance')]
#[RunTestsInSeparateProcesses]
final class SearchPageTest extends RelevanceBrowserTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'dynamic_page_cache',
    'node',
    'page_cache',
    'search_api',
    'search_api_relevance',
    'search_api_relevance_test_compat',
    'views',
  ];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->createArticles([
      'Acme television stand',
      'Northwind telly remote',
      'Acme walnut desk',
      'Northwind desk lamp',
      'Acme desk organizer',
      'Northwind standing desk',
    ]);
  }

  /**
   * Out of the box, search pages stay cacheable: logging must not slow them.
   */
  public function testSearchPagesStayCacheableByDefault(): void {
    $this->assertFalse($this->config('search_api_relevance.settings')->get('logging.count_cached'));
    $this->drupalGet('relevance-search', ['query' => ['keys' => 'Desk']]);
    $this->assertSession()->pageTextContains('Found 4 results');
    $this->assertSession()->responseHeaderEquals('X-Drupal-Cache', 'MISS');
    $this->drupalGet('relevance-search', ['query' => ['keys' => 'Desk']]);
    $this->assertSession()->responseHeaderEquals('X-Drupal-Cache', 'HIT');
    // The documented trade-off: the cached repeat is not counted.
    $this->assertCount(1, $this->waitForLoggedRows(1));
  }

  /**
   * With "Count every search" on, every keyword search is counted.
   */
  public function testEverySearchIsCountedWhenAsked(): void {
    $this->config('search_api_relevance.settings')->set('logging.count_cached', TRUE)->save();
    $this->drupalGet('relevance-search', ['query' => ['keys' => 'Desk']]);
    $this->assertSession()->pageTextContains('Found 4 results');
    // Kept out of the page cache, so the repeat runs the search again.
    $this->assertSession()->responseHeaderEquals('X-Drupal-Cache', 'UNCACHEABLE (response policy)');
    $this->drupalGet('relevance-search', ['query' => ['keys' => 'Desk']]);
    $this->assertSession()->responseHeaderEquals('X-Drupal-Cache', 'UNCACHEABLE (response policy)');
    // Dynamic page cache refuses it too (max-age 0 bubbles from the view).
    $this->assertStringStartsWith('UNCACHEABLE', (string) $this->getSession()->getResponseHeader('X-Drupal-Dynamic-Cache'));
    $this->drupalGet('relevance-search', ['query' => ['keys' => 'desk', 'page' => 1]]);
    $this->drupalGet('relevance-search', ['query' => ['keys' => 'sofa']]);
    $this->assertSession()->pageTextContains('Nothing found.');

    $rows = $this->waitForLoggedRows(4);
    $this->assertSame(['desk', 'desk', 'desk', 'sofa'], array_column($rows, 'search_keys'));
    $this->assertSame(['4', '4', '4', '0'], array_map('strval', array_column($rows, 'result_count')));
    $this->assertSame(['0', '0', '1', '0'], array_map('strval', array_column($rows, 'page')));
    $this->assertSame('views_page:relevance_search__page_1', $rows[0]['search_id']);

    // The page without keywords stays cacheable.
    $this->drupalGet('relevance-search');
    $this->drupalGet('relevance-search');
    $this->assertSession()->responseHeaderEquals('X-Drupal-Cache', 'HIT');
    $this->assertCount(4, $this->loggedRows());
  }

  /**
   * Approved synonyms and rules change the live page, not just a replay.
   */
  public function testSynonymsAndPinsOnThePage(): void {
    $this->drupalGet('relevance-search', ['query' => ['keys' => 'tv']]);
    $this->assertSession()->pageTextContains('Nothing found.');

    SynonymSet::create([
      'id' => 'tv',
      'label' => 'TV',
      'index' => 'relevance_views_index',
      'type' => 'equivalent',
      'terms' => ['tv', 'television', 'telly'],
    ])->save();
    $this->drupalGet('relevance-search', ['query' => ['keys' => 'tv']]);
    $this->assertSession()->pageTextContains('Found 2 results');
    $this->assertSession()->pageTextContains('Acme television stand');
    $this->assertSession()->pageTextContains('Northwind telly remote');

    RelevanceRule::create([
      'id' => 'desk',
      'label' => 'Desk',
      'index' => 'relevance_views_index',
      'triggers' => ['desk'],
      'pins' => [$this->nodeItemId('Northwind standing desk'), $this->nodeItemId('Acme television stand')],
    ])->save();
    $this->drupalGet('relevance-search', ['query' => ['keys' => 'desk']]);
    // Five results: four desks plus the pinned stand; three per page.
    $this->assertSession()->pageTextContains('Found 5 results');
    $titles = array_map(static fn ($element): string => trim($element->getText()), $this->getSession()->getPage()->findAll('css', 'article h2'));
    $this->assertSame(['Northwind standing desk', 'Acme television stand'], array_slice($titles, 0, 2));
    $this->assertCount(3, $titles);
    $this->drupalGet('relevance-search', ['query' => ['keys' => 'desk', 'page' => 1]]);
    $second = array_map(static fn ($element): string => trim($element->getText()), $this->getSession()->getPage()->findAll('css', 'article h2'));
    $this->assertCount(2, $second);
    $this->assertEmpty(array_intersect($titles, $second), 'No result repeats across pages.');
  }

  /**
   * Unpublished pinned content never shows.
   */
  public function testUnpublishedPinIsHidden(): void {
    $draft = $this->drupalCreateNode(['type' => 'article', 'title' => 'Secret desk plan', 'status' => 0]);
    $this->index->indexItems();
    RelevanceRule::create([
      'id' => 'desk',
      'label' => 'Desk',
      'index' => 'relevance_views_index',
      'triggers' => ['desk'],
      'pins' => ['entity:node/' . $draft->id() . ':en'],
    ])->save();
    $this->drupalGet('relevance-search', ['query' => ['keys' => 'desk']]);
    $this->assertSession()->pageTextContains('Found 4 results');
    $this->assertSession()->pageTextNotContains('Secret desk plan');
  }

}
