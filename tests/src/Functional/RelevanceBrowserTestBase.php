<?php

declare(strict_types=1);

namespace Drupal\Tests\search_api_relevance\Functional;

use Drupal\search_api\Entity\Index;
use Drupal\search_api\IndexInterface;
use Drupal\Tests\BrowserTestBase;
use Drupal\Tests\search_api_relevance\Traits\SearchModulesTrait;

/**
 * Sets up a node search page on a database index.
 */
abstract class RelevanceBrowserTestBase extends BrowserTestBase {

  use SearchModulesTrait;

  /**
   * {@inheritdoc}
   */
  protected $defaultTheme = 'stark';

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'node',
    'search_api',
    'search_api_relevance',
    'search_api_relevance_test_compat',
    'views',
  ];

  /**
   * Modules depending on Search API Database, installed after the site.
   *
   * @var list<string>
   *
   * @see \Drupal\Tests\search_api_relevance\Traits\SearchModulesTrait
   */
  protected static array $searchModules = [];

  /**
   * The content index.
   */
  protected IndexInterface $index;

  /**
   * Node IDs keyed by title.
   *
   * @var array<string, int>
   */
  protected array $nodes = [];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installSearchModules(static::$searchModules);
    $this->drupalCreateContentType(['type' => 'article', 'name' => 'Article']);
    $index = Index::load('relevance_views_index');
    $this->assertInstanceOf(IndexInterface::class, $index);
    $this->index = $index;
  }

  /**
   * Creates published articles; the index indexes them immediately.
   *
   * @param list<string> $titles
   *   The titles.
   */
  protected function createArticles(array $titles): void {
    foreach ($titles as $title) {
      $node = $this->drupalCreateNode(['type' => 'article', 'title' => $title, 'status' => 1]);
      $this->nodes[$title] = (int) $node->id();
    }
    // Index anything still pending (index_directly indexes at the end of the
    // request, which a test process may never reach).
    $this->index->indexItems();
  }

  /**
   * Returns the Search API item ID of a node.
   */
  protected function nodeItemId(string $title): string {
    return 'entity:node/' . $this->nodes[$title] . ':en';
  }

  /**
   * Returns all logged rows.
   *
   * @phpstan-impure
   *
   * @return list<array<string, mixed>>
   *   The rows, oldest first.
   */
  protected function loggedRows(): array {
    return array_values(array_map(static fn (object $row): array => (array) $row, \Drupal::database()
      ->select('search_api_relevance_log', 'l')
      ->fields('l')
      ->orderBy('lid')
      ->execute()
      ->fetchAll()));
  }

  /**
   * Returns the logged rows once there are at least $count of them.
   *
   * Searches are written on kernel.terminate, after the response has gone
   * out, so the row of the request just made can land a moment after the
   * test continues. Polls the condition instead of sleeping a fixed time.
   *
   * @phpstan-impure
   *
   * @return list<array<string, mixed>>
   *   The rows, oldest first; fewer than $count if the wait timed out.
   */
  protected function waitForLoggedRows(int $count, float $timeout = 10.0): array {
    $deadline = microtime(TRUE) + $timeout;
    do {
      $rows = $this->loggedRows();
      if (count($rows) >= $count) {
        break;
      }
      usleep(50000);
    } while (microtime(TRUE) < $deadline);
    return $rows;
  }

  /**
   * Inserts log rows directly.
   *
   * @param list<array<string, mixed>> $rows
   *   Rows with at least search_keys.
   */
  protected function insertLogRows(array $rows): void {
    $insert = \Drupal::database()->insert('search_api_relevance_log')->fields([
      'index_id',
      'search_id',
      'search_keys',
      'parse_mode',
      'langcode',
      'result_count',
      'zero_results',
      'page',
      'sample_rate',
      'created',
    ]);
    foreach ($rows as $row) {
      $count = (int) ($row['result_count'] ?? 0);
      $insert->values([
        'index_id' => $row['index_id'] ?? 'relevance_views_index',
        'search_id' => 'views_page:relevance_search__page_1',
        'search_keys' => $row['search_keys'],
        'parse_mode' => 'terms',
        'langcode' => $row['langcode'] ?? 'en',
        'result_count' => $count,
        'zero_results' => $count > 0 ? 0 : 1,
        'page' => 0,
        'sample_rate' => 100,
        'created' => $row['created'] ?? \Drupal::time()->getRequestTime(),
      ]);
    }
    $insert->execute();
  }

}
