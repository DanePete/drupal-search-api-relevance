<?php

declare(strict_types=1);

namespace Drupal\Tests\search_api_relevance\Kernel;

use Drupal\entity_test\EntityTestHelper;
use Drupal\KernelTests\KernelTestBase;
use Drupal\search_api\Entity\Index;
use Drupal\search_api\IndexInterface;
use Drupal\search_api\Query\QueryInterface;
use Drupal\search_api\Utility\Utility;
use Drupal\search_api_relevance\Logging\QueryLogBuffer;

/**
 * Sets up a database-backed index of test entities.
 *
 * The test index searches the 'name' of entity_test_mulrev entities
 * and stores their bundle as the 'type' field, which tests filter on.
 */
abstract class RelevanceKernelTestBase extends KernelTestBase {

  /**
   * The test index ID.
   */
  protected const INDEX_ID = 'relevance_test_index';

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'entity_test',
    'search_api',
    'search_api_db',
    'search_api_relevance',
    'search_api_relevance_test',
    'system',
    'user',
  ];

  /**
   * The test index.
   */
  protected IndexInterface $index;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installSchema('search_api', ['search_api_item']);
    $this->installSchema('search_api_relevance', ['search_api_relevance_log', 'search_api_relevance_click']);
    $this->installEntitySchema('user');
    $this->installEntitySchema('entity_test_mulrev');
    $this->installEntitySchema('search_api_task');
    $this->installEntitySchema('search_api_relevance_proposal');
    $this->installConfig(['search_api', 'search_api_db', 'search_api_relevance', 'search_api_relevance_test']);
    // Kernel tests run searches directly, without a request that carries the
    // keys; QueryLoggingTest covers the request check itself.
    $this->config('search_api_relevance.settings')->set('logging.request_keys_only', FALSE)->save();
    EntityTestHelper::createBundle('article', NULL, 'entity_test_mulrev');
    EntityTestHelper::createBundle('page', NULL, 'entity_test_mulrev');
    $index = Index::load(static::INDEX_ID);
    $this->assertInstanceOf(IndexInterface::class, $index);
    $this->index = $index;
  }

  /**
   * Creates test entities and indexes them.
   *
   * @param array<int, string> $names
   *   Names keyed by entity ID.
   * @param string $bundle
   *   The bundle, stored in the 'type' field.
   */
  protected function addItems(array $names, string $bundle = 'article'): void {
    $storage = $this->container->get('entity_type.manager')->getStorage('entity_test_mulrev');
    foreach ($names as $id => $name) {
      $storage->create(['id' => $id, 'name' => $name, 'type' => $bundle])->save();
    }
    $this->index->indexItems();
  }

  /**
   * Returns the Search API item ID of a test entity.
   */
  protected function itemId(int $id): string {
    return Utility::createCombinedId('entity:entity_test_mulrev', $id . ':en');
  }

  /**
   * Builds a query on the test index.
   *
   * Results are sorted by relevance with the item ID as a tie-breaker, so
   * equal scores still come back in a fixed order.
   */
  protected function query(string $keys, ?int $offset = 0, ?int $limit = NULL): QueryInterface {
    $query = $this->index->query();
    $query->keys($keys);
    $query->sort('search_api_relevance', QueryInterface::SORT_DESC);
    $query->sort('search_api_id', QueryInterface::SORT_ASC);
    if ($offset !== NULL || $limit !== NULL) {
      $query->range($offset, $limit);
    }
    return $query;
  }

  /**
   * Runs a search and returns the entity IDs found, in order.
   *
   * @return list<int>
   *   Entity IDs.
   */
  protected function search(string $keys, ?int $offset = 0, ?int $limit = NULL, ?callable $alter = NULL): array {
    $query = $this->query($keys, $offset, $limit);
    if ($alter) {
      $alter($query);
    }
    return $this->entityIds(array_keys($query->execute()->getResultItems()));
  }

  /**
   * Converts item IDs to entity IDs.
   *
   * @param array<int|string> $item_ids
   *   Search API item IDs.
   *
   * @return list<int>
   *   Entity IDs.
   */
  protected function entityIds(array $item_ids): array {
    return array_values(array_map(static function (int|string $item_id): int {
      [, $raw] = Utility::splitCombinedId((string) $item_id);
      return (int) explode(':', $raw)[0];
    }, $item_ids));
  }

  /**
   * Writes buffered log entries, as kernel.terminate would.
   */
  protected function flushLog(): int {
    return $this->container->get(QueryLogBuffer::class)->flush();
  }

  /**
   * Returns every logged row, oldest first.
   *
   * @phpstan-impure
   *
   * @return list<array<string, mixed>>
   *   The rows.
   */
  protected function loggedRows(): array {
    return array_values(array_map(static fn (object $row): array => (array) $row, $this->container->get('database')
      ->select('search_api_relevance_log', 'l')
      ->fields('l')
      ->orderBy('lid')
      ->execute()
      ->fetchAll()));
  }

  /**
   * Inserts log rows directly.
   *
   * @param list<array<string, mixed>> $rows
   *   Column values; missing columns get test defaults.
   */
  protected function insertLogRows(array $rows): void {
    $insert = $this->container->get('database')->insert('search_api_relevance_log')->fields([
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
      $count = (int) ($row['result_count'] ?? 1);
      $insert->values([
        'index_id' => $row['index_id'] ?? static::INDEX_ID,
        'search_id' => $row['search_id'] ?? 'views_page:search__page',
        'search_keys' => $row['search_keys'],
        'parse_mode' => $row['parse_mode'] ?? 'terms',
        'langcode' => $row['langcode'] ?? 'en',
        'result_count' => $count,
        'zero_results' => $count > 0 ? 0 : 1,
        'page' => $row['page'] ?? 0,
        'sample_rate' => $row['sample_rate'] ?? 100,
        'created' => $row['created'] ?? $this->container->get('datetime.time')->getRequestTime(),
      ]);
    }
    $insert->execute();
  }

}
