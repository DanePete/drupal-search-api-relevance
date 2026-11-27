<?php

declare(strict_types=1);

namespace Drupal\Tests\search_api_relevance\FunctionalJavascript;

use Drupal\FunctionalJavascriptTests\WebDriverTestBase;
use Drupal\search_api\Entity\Index;
use Drupal\search_api_relevance\Logging\LogStorage;
use Drupal\Tests\search_api_relevance\Traits\SearchModulesTrait;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests the result click beacon and the item autocomplete in a browser.
 */
#[Group('search_api_relevance')]
#[RunTestsInSeparateProcesses]
final class ClickTrackingTest extends WebDriverTestBase {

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
    $this->installSearchModules();
    $this->drupalCreateContentType(['type' => 'article', 'name' => 'Article']);
    foreach (['Acme walnut desk', 'Northwind desk lamp', 'Acme desk organizer', 'Northwind <em>desk</em> stand'] as $title) {
      $this->nodes[$title] = (int) $this->drupalCreateNode(['type' => 'article', 'title' => $title])->id();
    }
    Index::load('relevance_views_index')->indexItems();
    // The test browser is headless Chrome, which the crawler filter skips.
    $this->config('search_api_relevance.settings')
      ->set('click_tracking.enabled', TRUE)
      ->set('logging.skip_bots', FALSE)
      ->save();
  }

  /**
   * Waits until the click table holds a number of rows.
   *
   * Polls the database, the only place the beacon's effect is visible;
   * there is no fixed delay.
   */
  protected function waitForClicks(int $expected): void {
    $deadline = microtime(TRUE) + 10;
    do {
      $count = (int) \Drupal::database()->select(LogStorage::CLICK_TABLE)->countQuery()->execute()->fetchField();
      if ($count >= $expected) {
        $this->assertSame($expected, $count);
        return;
      }
      usleep(50000);
    } while (microtime(TRUE) < $deadline);
    $this->fail("Expected $expected recorded clicks, found $count.");
  }

  /**
   * Returns the recorded clicks.
   *
   * @return list<array<string, mixed>>
   *   The rows.
   */
  protected function clickRows(): array {
    return array_values(array_map(static fn (object $row): array => (array) $row, \Drupal::database()->select(LogStorage::CLICK_TABLE, 'c')->fields('c')->orderBy('cid')->execute()->fetchAll()));
  }

  /**
   * Mouse, keyboard and middle clicks on results are counted.
   */
  public function testClicksAreCounted(): void {
    $this->drupalGet('relevance-search', ['query' => ['keys' => 'Desk']]);
    $session = $this->assertSession();
    $container = $session->elementExists('css', '[data-search-api-relevance-results="relevance_views_index"]');
    $this->assertSame('keys', $container->getAttribute('data-search-api-relevance-keys'));
    $this->assertSame('0', $container->getAttribute('data-search-api-relevance-offset'));
    $links = $container->findAll('css', 'article h2 a');
    $this->assertCount(3, $links);

    // Middle click: opens a tab in real browsers, so the page stays.
    $this->getSession()->executeScript("document.querySelectorAll('[data-search-api-relevance-results] .views-row > article h2 a')[2].dispatchEvent(new MouseEvent('auxclick', {bubbles: true, button: 1}));");
    $this->waitForClicks(1);
    $this->assertSame(['relevance_views_index', 'desk', '3'], $this->clickSummary(0));

    // A right click (button 2) is not a visit.
    $this->getSession()->executeScript("document.querySelectorAll('[data-search-api-relevance-results] .views-row > article h2 a')[0].dispatchEvent(new MouseEvent('auxclick', {bubbles: true, button: 2}));");

    // A real click navigates away; the beacon still arrives. Keyboard
    // activation of a link fires this same click event.
    $links[1]->click();
    $this->waitForClicks(2);
    $this->assertSame(['relevance_views_index', 'desk', '2'], $this->clickSummary(1));

    // The second page offsets positions by the page size.
    $this->drupalGet('relevance-search', ['query' => ['keys' => 'desk', 'page' => 1]]);
    $this->assertSession()->elementAttributeContains('css', '[data-search-api-relevance-results]', 'data-search-api-relevance-offset', '3');
    $this->getSession()->getPage()->find('css', '[data-search-api-relevance-results] .views-row > article h2 a')->click();
    $this->waitForClicks(3);
    $this->assertSame(['relevance_views_index', 'desk', '4'], $this->clickSummary(2));
  }

  /**
   * A result with several links is one result, however many links it has.
   *
   * Real teasers carry a title, an author and tag links; the position is the
   * row, so clicking any of them reports the same place, and page two
   * continues in rows (the review's finding M9).
   */
  public function testPositionIsTheRowNotTheLink(): void {
    $this->drupalGet('relevance-search', ['query' => ['keys' => 'desk']]);
    // Give every result more links, each with its own target.
    $this->getSession()->executeScript("document.querySelectorAll('[data-search-api-relevance-results] .views-row > article').forEach((article, i) => { article.insertAdjacentHTML('beforeend', '<a href=\"/author-' + i + '\">author</a><a href=\"/tag-' + i + '\">tag</a>'); });");
    // The tag link of the third result sits after six other links.
    $this->getSession()->executeScript("document.querySelectorAll('[data-search-api-relevance-results] .views-row > article')[2].querySelector('a[href=\"/tag-2\"]').dispatchEvent(new MouseEvent('auxclick', {bubbles: true, button: 1}));");
    $this->waitForClicks(1);
    $this->assertSame(['relevance_views_index', 'desk', '3'], $this->clickSummary(0));
    // The author link of the second result.
    $this->getSession()->executeScript("document.querySelectorAll('[data-search-api-relevance-results] .views-row > article')[1].querySelector('a[href=\"/author-1\"]').dispatchEvent(new MouseEvent('auxclick', {bubbles: true, button: 1}));");
    $this->waitForClicks(2);
    $this->assertSame(['relevance_views_index', 'desk', '2'], $this->clickSummary(1));

    // Page two: the first row is result four, wherever its links are.
    $this->drupalGet('relevance-search', ['query' => ['keys' => 'desk', 'page' => 1]]);
    $this->getSession()->executeScript("document.querySelectorAll('[data-search-api-relevance-results] .views-row > article').forEach((article, i) => { article.insertAdjacentHTML('beforeend', '<a href=\"/author-' + i + '\">author</a>'); });");
    $this->getSession()->executeScript("document.querySelector('[data-search-api-relevance-results] .views-row > article a[href=\"/author-0\"]').dispatchEvent(new MouseEvent('auxclick', {bubbles: true, button: 1}));");
    $this->waitForClicks(3);
    $this->assertSame(['relevance_views_index', 'desk', '4'], $this->clickSummary(2));
  }

  /**
   * Returns index, keys and position of a recorded click.
   *
   * @return list<string>
   *   The values.
   */
  protected function clickSummary(int $delta): array {
    $row = $this->clickRows()[$delta];
    return [(string) $row['index_id'], (string) $row['search_keys'], (string) $row['position']];
  }

  /**
   * Without tracking, the page carries no marker and no script.
   */
  public function testNothingWhenDisabled(): void {
    $this->config('search_api_relevance.settings')->set('click_tracking.enabled', FALSE)->save();
    $this->drupalGet('relevance-search', ['query' => ['keys' => 'desk']]);
    $this->assertSession()->elementNotExists('css', '[data-search-api-relevance-results]');
    $this->assertFalse((bool) $this->getSession()->evaluateScript('typeof Drupal !== "undefined" && typeof Drupal.behaviors.searchApiRelevanceClickTracking !== "undefined"'));
  }

  /**
   * The pin field suggests items by searching the index, labels escaped.
   */
  public function testItemAutocomplete(): void {
    $this->drupalLogin($this->drupalCreateUser(['administer search api relevance', 'access content']));
    $this->drupalGet('admin/config/search/search-api-relevance/rules/add');
    $field = $this->assertSession()->fieldExists('pins[0][item_id]');
    $field->setValue('stand');
    $this->getSession()->getDriver()->keyDown($field->getXpath(), ' ');
    $this->assertSession()->waitOnAutocomplete();
    $item = $this->assertSession()->waitForElementVisible('css', '.ui-autocomplete li a');
    $this->assertNotNull($item);
    // The title is shown as text, not interpreted as markup.
    $this->assertStringContainsString('Northwind <em>desk</em> stand', $item->getText());
    $this->assertSession()->elementNotExists('css', '.ui-autocomplete li em');
    $item->click();
    $this->assertSame('entity:node/' . $this->nodes['Northwind <em>desk</em> stand'] . ':en', $field->getValue());
  }

}
