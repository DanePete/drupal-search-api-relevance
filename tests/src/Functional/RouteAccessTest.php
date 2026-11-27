<?php

declare(strict_types=1);

namespace Drupal\Tests\search_api_relevance\Functional;

use Drupal\search_api_relevance\Entity\Proposal;
use Drupal\search_api_relevance\Entity\RelevanceRule;
use Drupal\search_api_relevance\Entity\SynonymSet;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests who may open every page of the module.
 */
#[Group('search_api_relevance')]
#[RunTestsInSeparateProcesses]
final class RouteAccessTest extends RelevanceBrowserTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'dynamic_page_cache',
    'node',
    'search_api',
    'search_api_relevance',
    'search_api_relevance_test_compat',
    'views',
  ];

  /**
   * Every route with the permission set that opens it.
   */
  public function testAccess(): void {
    $this->createArticles(['Acme walnut desk']);
    SynonymSet::create([
      'id' => 'tv',
      'label' => 'TV',
      'index' => 'relevance_views_index',
      'type' => 'equivalent',
      'terms' => ['tv', 'television'],
    ])->save();
    RelevanceRule::create([
      'id' => 'desk',
      'label' => 'Desk',
      'index' => 'relevance_views_index',
      'triggers' => ['desk'],
      'pins' => [$this->nodeItemId('Acme walnut desk')],
    ])->save();
    $proposal = Proposal::create(['index_id' => 'relevance_views_index', 'type' => 'synonym', 'search_keys' => 'tv']);
    $proposal->setPayload(['type' => 'one_way', 'terms' => ['tv'], 'expansions' => ['television']])->save();
    $id = $proposal->id();

    $admin = 'administer search api relevance';
    $reports = 'view search api relevance reports';
    $propose = 'propose search api relevance changes';
    $routes = [
      '/admin/config/search/search-api-relevance' => [$admin],
      '/admin/config/search/search-api-relevance/purge' => [$admin],
      '/admin/config/search/search-api-relevance/synonyms' => [$admin],
      '/admin/config/search/search-api-relevance/synonyms/add' => [$admin],
      '/admin/config/search/search-api-relevance/synonyms/tv' => [$admin],
      '/admin/config/search/search-api-relevance/synonyms/tv/delete' => [$admin],
      '/admin/config/search/search-api-relevance/rules' => [$admin],
      '/admin/config/search/search-api-relevance/rules/add' => [$admin],
      '/admin/config/search/search-api-relevance/rules/desk' => [$admin],
      '/admin/config/search/search-api-relevance/rules/desk/delete' => [$admin],
      '/admin/config/search/search-api-relevance/proposals' => [$admin, $propose],
      '/admin/config/search/search-api-relevance/proposals/add' => [$admin, $propose],
      "/admin/config/search/search-api-relevance/proposals/$id" => [$admin, $propose],
      "/admin/config/search/search-api-relevance/proposals/$id/edit" => [$admin, $propose],
      "/admin/config/search/search-api-relevance/proposals/$id/delete" => [$admin],
      '/admin/config/search/search-api-relevance/item-autocomplete/relevance_views_index' => [$admin, $propose],
      '/admin/reports/search-api-relevance' => [$reports],
      '/admin/reports/search-api-relevance/zero-results' => [$reports],
      '/admin/reports/search-api-relevance/click-through' => [$reports],
      '/admin/reports/search-api-relevance/trends' => [$reports],
    ];
    $accounts = [
      $admin => $this->drupalCreateUser([$admin, 'access administration pages']),
      $reports => $this->drupalCreateUser([$reports]),
      $propose => $this->drupalCreateUser([$propose]),
    ];
    $nobody = $this->drupalCreateUser(['access content']);

    foreach ($routes as $path => $allowed) {
      $this->drupalGet($path);
      $this->assertSession()->statusCodeEquals(403);
    }
    foreach ([$nobody, ...array_values($accounts)] as $account) {
      $this->drupalLogin($account);
      $granted = array_keys(array_filter($accounts, static fn ($candidate): bool => $candidate->id() === $account->id()));
      foreach ($routes as $path => $allowed) {
        $this->drupalGet($path);
        $expected = array_intersect($granted, $allowed) ? 200 : 403;
        $this->assertSession()->statusCodeEquals($expected);
      }
      $this->drupalLogout();
    }

    // An approved proposal can no longer be edited, even by an admin.
    $proposal->setState('approved')->save();
    $this->drupalLogin($accounts[$admin]);
    $this->drupalGet("/admin/config/search/search-api-relevance/proposals/$id/edit");
    $this->assertSession()->statusCodeEquals(403);
    $this->drupalGet("/admin/config/search/search-api-relevance/proposals/$id");
    $this->assertSession()->statusCodeEquals(200);
    $this->assertSession()->buttonNotExists('Approve and apply');

    // Report pages are never cached: they always show the latest numbers.
    $this->drupalLogin($accounts[$reports]);
    $this->drupalGet('/admin/reports/search-api-relevance');
    $this->assertSession()->responseHeaderEquals('X-Drupal-Dynamic-Cache', 'UNCACHEABLE (poor cacheability)');
  }

}
