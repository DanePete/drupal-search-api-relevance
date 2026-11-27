<?php

declare(strict_types=1);

namespace Drupal\Tests\search_api_relevance\Functional;

use Drupal\search_api_relevance\Logging\LogStorage;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Psr\Http\Message\ResponseInterface;

/**
 * Tests the hardening of the public click endpoint.
 */
#[Group('search_api_relevance')]
#[RunTestsInSeparateProcesses]
final class ClickEndpointTest extends RelevanceBrowserTestBase {

  /**
   * Posts a click beacon.
   *
   * @param array<string, string> $fields
   *   Form fields.
   * @param array<string, string> $headers
   *   Extra headers.
   * @param string|null $body
   *   A raw body, sent instead of the fields.
   */
  protected function postClick(array $fields, array $headers = [], ?string $body = NULL): ResponseInterface {
    $options = [
      'http_errors' => FALSE,
      'headers' => $headers + ['Sec-Fetch-Site' => 'same-origin'],
    ];
    if ($body !== NULL) {
      $options['body'] = $body;
      $options['headers']['Content-Type'] = 'application/x-www-form-urlencoded';
    }
    else {
      $options['form_params'] = $fields;
    }
    return $this->getHttpClient()->request('POST', $this->buildUrl('/search-api-relevance/click'), $options);
  }

  /**
   * Counts recorded clicks.
   */
  protected function clicks(): int {
    return (int) \Drupal::database()->select(LogStorage::CLICK_TABLE)->countQuery()->execute()->fetchField();
  }

  /**
   * Every guard, then the accepted click.
   */
  public function testEndpoint(): void {
    $valid = ['index' => 'relevance_views_index', 'keys' => 'Walnut  Desk', 'position' => '2'];
    $this->insertLogRows([['search_keys' => 'walnut desk', 'result_count' => 3]]);

    // Off by default.
    $this->assertSame(404, $this->postClick($valid)->getStatusCode());

    $this->config('search_api_relevance.settings')->set('click_tracking.enabled', TRUE)->set('click_tracking.max_per_hour', 6)->save();

    // Only POST.
    $get = $this->getHttpClient()->request('GET', $this->buildUrl('/search-api-relevance/click'), [
      'http_errors' => FALSE,
    ]);
    $this->assertSame(405, $get->getStatusCode());

    // Cross-site posts.
    $this->assertSame(403, $this->postClick($valid, ['Sec-Fetch-Site' => 'cross-site'])->getStatusCode());
    // Oversized bodies.
    $this->assertSame(413, $this->postClick([], [], 'keys=' . str_repeat('x', 3000))->getStatusCode());
    // Malformed fields.
    $this->assertSame(400, $this->postClick(['index' => 'Bad Index!'] + $valid)->getStatusCode());
    $this->assertSame(400, $this->postClick(['position' => '-1'] + $valid)->getStatusCode());
    $this->assertSame(400, $this->postClick(['index' => 'no_such_index'] + $valid)->getStatusCode());
    $this->assertSame(0, $this->clicks());

    // A click for a search the log never saw is dropped, with the same 204.
    $response = $this->postClick(['keys' => 'nobody searched this'] + $valid);
    $this->assertSame(204, $response->getStatusCode());
    $this->assertStringContainsString('no-store', $response->getHeaderLine('Cache-Control'));
    $this->assertSame(0, $this->clicks());

    // The real thing.
    $this->assertSame(204, $this->postClick($valid)->getStatusCode());
    $row = \Drupal::database()->select(LogStorage::CLICK_TABLE, 'c')->fields('c')->execute()->fetchAssoc();
    $this->assertSame(['relevance_views_index', 'walnut desk', '2'], [
      $row['index_id'],
      $row['search_keys'],
      (string) $row['position'],
    ]);
    $this->assertSame(['cid', 'created', 'index_id', 'position', 'search_keys'], $this->sortedKeys($row));

    // Six beacons per hour were allowed; the guarded ones count too.
    $statuses = [];
    for ($i = 0; $i < 3; $i++) {
      $statuses[] = $this->postClick($valid)->getStatusCode();
    }
    $this->assertSame([204, 429, 429], $statuses);
    $this->assertSame(2, $this->clicks());

    // The flood table holds a keyed hash, never the address.
    $identifiers = \Drupal::database()->select('flood', 'f')->fields('f', ['identifier'])->execute()->fetchCol();
    $this->assertNotEmpty($identifiers);
    foreach ($identifiers as $identifier) {
      $this->assertDoesNotMatchRegularExpression('/^[0-9.:a-f]+$/i', $identifier);
    }
  }

  /**
   * Returns the sorted keys of a row.
   *
   * @param array<string, mixed> $row
   *   The row.
   *
   * @return list<string>
   *   The keys.
   */
  protected function sortedKeys(array $row): array {
    $keys = array_keys($row);
    sort($keys);
    return $keys;
  }

}
