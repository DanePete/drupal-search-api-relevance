<?php

declare(strict_types=1);

namespace Drupal\Tests\search_api_relevance\Functional;

use Drupal\Component\Serialization\Json;
use Drupal\search_api_relevance\Entity\Proposal;
use Drupal\search_api_relevance\Entity\RelevanceRule;
use Drupal\search_api_relevance\Entity\SynonymSet;
use Drupal\search_api_relevance\Logging\LogStorage;
use Drupal\search_api_relevance\Text\LogKeysPreparer;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests the settings, synonym and rule forms, and the purge form.
 */
#[Group('search_api_relevance')]
#[RunTestsInSeparateProcesses]
final class AdminFormsTest extends RelevanceBrowserTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'entity_test',
    'node',
    'search_api',
    'search_api_relevance',
    'search_api_relevance_test_compat',
    'views',
  ];

  /**
   * {@inheritdoc}
   */
  protected static array $searchModules = ['search_api_relevance_test'];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->drupalLogin($this->drupalCreateUser(['administer search api relevance', 'access content']));
  }

  /**
   * The settings form saves every value and validates patterns and tags.
   */
  public function testSettingsForm(): void {
    $this->drupalGet('admin/config/search/search-api-relevance');
    $this->assertSession()->fieldValueEquals('redaction[patterns][0][replacement]', '[email]');
    // Out of the box, search pages stay cacheable.
    $this->assertSession()->checkboxNotChecked('logging[count_cached]');
    $this->assertSession()->fieldValueEquals('replay[role]', 'anonymous');
    $this->submitForm([
      'logging[sample_rate]' => '40',
      'logging[retention_days]' => '14',
      'logging[max_key_length]' => '64',
      'logging[count_cached]' => TRUE,
      'logging[skip_bots]' => FALSE,
      'logging[indexes][relevance_views_index]' => TRUE,
      'logging[excluded_tags]' => "search_api_autocomplete\nacme_background\n",
      'redaction[patterns][3][label]' => 'Postcodes',
      'redaction[patterns][3][pattern]' => '/\b\d{5}\b/u',
      'redaction[patterns][3][replacement]' => '[postcode]',
      'redaction[patterns][1][pattern]' => '',
      'click_tracking[enabled]' => TRUE,
      'click_tracking[max_per_hour]' => '30',
      'replay[role]' => 'authenticated',
      'replay[query_limit]' => '25',
      'replay[time_limit]' => '10',
      'replay[days]' => '7',
      'replay[results_compared]' => '5',
    ], 'Save configuration');
    $this->assertSession()->pageTextContains('The configuration options have been saved.');
    $config = $this->config('search_api_relevance.settings');
    $this->assertSame(40, $config->get('logging.sample_rate'));
    $this->assertSame(14, $config->get('logging.retention_days'));
    $this->assertSame(64, $config->get('logging.max_key_length'));
    $this->assertTrue($config->get('logging.count_cached'));
    $this->assertFalse($config->get('logging.skip_bots'));
    $this->assertSame(['relevance_views_index'], $config->get('logging.indexes'));
    $this->assertSame(['search_api_autocomplete', 'acme_background'], $config->get('logging.excluded_tags'));
    $this->assertSame([
      '[email]',
      '[phone]',
      '[postcode]',
    ], array_column($config->get('redaction.patterns'), 'replacement'));
    $this->assertSame([TRUE, 30], [
      $config->get('click_tracking.enabled'),
      $config->get('click_tracking.max_per_hour'),
    ]);
    $this->assertSame('authenticated', $config->get('replay.role'));
    $this->assertSame([25, 10, 7, 5], [
      $config->get('replay.query_limit'),
      $config->get('replay.time_limit'),
      $config->get('replay.days'),
      $config->get('replay.results_compared'),
    ]);

    $this->submitForm([
      'redaction[patterns][0][pattern]' => '/(unclosed/',
      'logging[excluded_tags]' => 'bad tag!',
      'logging[sample_rate]' => '0',
    ], 'Save configuration');
    $this->assertSession()->pageTextContains('Pattern 1 does not compile');
    $this->assertSession()->pageTextContains('bad tag! is not a valid query tag.');
    $this->assertSession()->pageTextContains('Sample rate must be higher than or equal to 1.');
    $this->assertSame(40, $this->config('search_api_relevance.settings')->get('logging.sample_rate'));
  }

  /**
   * Synonym sets are added, validated, edited and deleted in the UI.
   */
  public function testSynonymForms(): void {
    $this->drupalGet('admin/config/search/search-api-relevance/synonyms/add');
    $this->submitForm([
      'label' => 'Laptops',
      'id' => 'laptops',
      'index' => 'relevance_views_index',
      'type' => 'one_way',
      'terms' => "laptop\nLaptop\nnotebook computer",
      'expansions' => '',
    ], 'Save');
    $this->assertSession()->pageTextContains('A one-way set needs at least one expansion.');

    $this->submitForm(['expansions' => "notebook\n"], 'Save');
    $this->assertSession()->pageTextContains('Saved the Laptops synonym set.');
    $set = SynonymSet::load('laptops');
    $this->assertSame(['laptop', 'notebook computer'], $set->getTerms());
    $this->assertSame(['notebook'], $set->getExpansions());
    $this->assertSession()->pageTextContains('laptop, notebook computer → notebook');

    // The index without the processor gets a warning.
    $this->drupalGet('admin/config/search/search-api-relevance/synonyms/add');
    $index = \Drupal::entityTypeManager()->getStorage('search_api_index')->load('relevance_test_index');
    $index->removeProcessor('search_api_relevance_synonyms');
    $index->save();
    $this->submitForm([
      'label' => 'Sofas',
      'id' => 'sofas',
      'index' => 'relevance_test_index',
      'type' => 'equivalent',
      'terms' => "sofa\ncouch",
    ], 'Save');
    $this->assertSession()->pageTextContains('does not have the "Synonyms (query time)" processor enabled');

    $this->drupalGet('admin/config/search/search-api-relevance/synonyms/sofas/delete');
    $this->submitForm([], 'Delete');
    $this->assertNull(SynonymSet::load('sofas'));
  }

  /**
   * The rule form asks for the index first, then validates items.
   */
  public function testRuleForm(): void {
    $this->createArticles(['Acme walnut desk', 'Northwind <em>desk</em> lamp']);
    $this->drupalGet('admin/config/search/search-api-relevance/rules/add');
    // Two indexes exist, so the form starts with the index only.
    $this->assertSession()->fieldNotExists('label');
    $this->submitForm(['index' => 'relevance_views_index'], 'Continue');
    $this->assertSession()->fieldExists('label');
    $this->assertSession()->fieldDisabled('index');

    $this->submitForm([
      'label' => 'Desk',
      'id' => 'desk',
      'triggers' => "desk\nDesks",
      'match' => 'contains',
      'pins[0][item_id]' => 'entity:node/999:en',
    ], 'Save');
    $this->assertSession()->pageTextContains('The item entity:node/999:en does not exist in this index.');

    $this->submitForm([
      'pins[0][item_id]' => $this->nodeItemId('Acme walnut desk'),
      'boosts[0][item_id]' => $this->nodeItemId('Northwind <em>desk</em> lamp'),
      'boosts[0][factor]' => '2.5',
    ], 'Save');
    $this->assertSession()->pageTextContains('Saved the Desk rule.');
    $rule = RelevanceRule::load('desk');
    $this->assertSame(['desk', 'Desks'], $rule->getTriggers());
    $this->assertSame('contains', $rule->getMatch());
    $this->assertSame([$this->nodeItemId('Acme walnut desk')], $rule->getPins());
    $this->assertSame([
      ['item_id' => $this->nodeItemId('Northwind <em>desk</em> lamp'), 'factor' => 2.5],
    ], $rule->getBoosts());

    // Editing shows item labels, escaped, and keeps the index fixed.
    $this->drupalGet('admin/config/search/search-api-relevance/rules/desk');
    $this->assertSession()->pageTextContains('Northwind <em>desk</em> lamp');
    $this->assertSession()->responseNotContains('Northwind <em>desk</em> lamp');
    $this->assertSession()->fieldDisabled('index');

    // Factors outside the range are refused.
    $this->submitForm(['boosts[0][factor]' => '500'], 'Save');
    $this->assertSession()->pageTextContains('must be lower than or equal to 100');
  }

  /**
   * The item autocomplete searches the index and escapes labels.
   */
  public function testItemAutocomplete(): void {
    $this->createArticles(['Northwind <script>alert(1)</script> desk', 'Acme walnut desk']);
    $response = $this->drupalGet('admin/config/search/search-api-relevance/item-autocomplete/relevance_views_index', [
      'query' => ['q' => 'desk'],
    ]);
    $suggestions = Json::decode($response);
    $this->assertCount(2, $suggestions);
    $labels = implode(' ', array_column($suggestions, 'label'));
    $this->assertStringNotContainsString('<script>', $labels);
    $this->assertStringContainsString('&lt;script&gt;alert(1)&lt;/script&gt;', $labels);
    $this->assertContains($this->nodeItemId('Acme walnut desk'), array_column($suggestions, 'value'));
    // An exact item ID resolves directly.
    $exact = Json::decode($this->drupalGet('admin/config/search/search-api-relevance/item-autocomplete/relevance_views_index', [
      'query' => ['q' => $this->nodeItemId('Acme walnut desk')],
    ]));
    $this->assertSame([$this->nodeItemId('Acme walnut desk')], array_column($exact, 'value'));
    // The autocomplete's own searches are never logged.
    $this->assertSame([], $this->loggedRows());
  }

  /**
   * A new set or rule without a machine name gets one made from its label.
   *
   * Core fills the name in with JavaScript; a person who presses Save
   * before it has arrived sends it empty.
   */
  public function testMachineNameFallback(): void {
    $this->drupalGet('admin/config/search/search-api-relevance/synonyms/add');
    $this->submitForm([
      'label' => 'Quick Sofas',
      'id' => '',
      'index' => 'relevance_views_index',
      'terms' => "sofa\ncouch",
    ], 'Save');
    $this->assertSession()->pageTextContains('Saved the Quick Sofas synonym set.');
    $this->assertNotNull(SynonymSet::load('quick_sofas'));
    // The same label again does not collide.
    $this->drupalGet('admin/config/search/search-api-relevance/synonyms/add');
    $this->submitForm([
      'label' => 'Quick Sofas',
      'id' => '',
      'index' => 'relevance_views_index',
      'terms' => "settee\nchair",
    ], 'Save');
    $this->assertNotNull(SynonymSet::load('quick_sofas_2'));
  }

  /**
   * The autocomplete never offers titles of content the person cannot open.
   */
  public function testItemAutocompleteChecksAccess(): void {
    $this->createArticles(['Acme walnut desk']);
    $draft = $this->drupalCreateNode(['type' => 'article', 'title' => 'Secret desk plan', 'status' => 0]);
    $draft_id = 'entity:node/' . $draft->id() . ':en';
    $url = 'admin/config/search/search-api-relevance/item-autocomplete/relevance_views_index';

    // A proposer sees published content only.
    $this->drupalLogin($this->drupalCreateUser(['propose search api relevance changes', 'access content']));
    $this->assertSame([], Json::decode($this->drupalGet($url, ['query' => ['q' => $draft_id]])));
    $this->assertNotEmpty(Json::decode($this->drupalGet($url, ['query' => ['q' => $this->nodeItemId('Acme walnut desk')]])));
    // Someone who may see unpublished content sees it.
    $this->drupalLogin($this->drupalCreateUser(['propose search api relevance changes', 'bypass node access']));
    $suggestions = Json::decode($this->drupalGet($url, ['query' => ['q' => $draft_id]]));
    $this->assertSame([$draft_id], array_column($suggestions, 'value'));
    $this->assertStringContainsString('Secret desk plan', $suggestions[0]['label']);
  }

  /**
   * The purge form deletes logged searches of one index or all.
   */
  public function testPurgeForm(): void {
    $this->insertLogRows([
      ['search_keys' => 'desk'],
      ['search_keys' => 'lamp'],
      ['search_keys' => 'sofa', 'index_id' => 'relevance_test_index'],
    ]);
    $this->drupalGet('admin/config/search/search-api-relevance/purge');
    $this->assertSession()->pageTextContains('3 searches are logged in total.');
    $this->submitForm(['index' => 'relevance_views_index'], 'Delete');
    $this->assertSession()->pageTextContains('Deleted 2 logged searches.');
    $this->assertSame(['sofa'], array_column($this->loggedRows(), 'search_keys'));
  }

  /**
   * An erasure request deletes the searches that mention a person.
   *
   * The form runs it as a batch in small chunks; the queries also leave
   * the stored replays of proposals.
   */
  public function testPurgeFormErasesWhatContainsText(): void {
    $this->insertLogRows([
      ['search_keys' => 'jane doe order 48213'],
      ['search_keys' => 'status of jane doe'],
      ['search_keys' => 'desk'],
    ]);
    \Drupal::service(LogStorage::class)->insertClick('relevance_views_index', 'jane doe order 48213', 1, \Drupal::time()->getRequestTime());
    $proposal = Proposal::create(['index_id' => 'relevance_views_index', 'type' => 'synonym', 'search_keys' => 'tv']);
    $proposal->setPayload(['type' => 'one_way', 'terms' => ['tv'], 'expansions' => ['television']]);
    $rows = [['keys' => 'status of jane doe'], ['keys' => 'desk']];
    $proposal->setReplay(['ran' => 1, 'completed' => 1, 'rows' => $rows])->save();

    $this->drupalGet('admin/config/search/search-api-relevance/purge');
    $this->submitForm(['containing' => '  Jane   DOE '], 'Delete');
    $this->assertSession()->pageTextContains('Deleted 2 logged searches.');
    $this->assertSession()->pageTextContains('Removed the queries from 1 proposal replays');
    $this->assertSame(['desk'], array_column($this->loggedRows(), 'search_keys'));
    $this->assertSame(0, \Drupal::service(LogStorage::class)->count(LogStorage::CLICK_TABLE));
    \Drupal::entityTypeManager()->getStorage('search_api_relevance_proposal')->resetCache();
    $this->assertSame([['keys' => 'desk']], Proposal::load($proposal->id())->getReplay()['rows']);
  }

  /**
   * An erasure finds searches whatever dash the request was written with.
   *
   * Logged keys have every dash folded to "-" (so redaction patterns see
   * phone and card numbers); a name pasted from an erasure request with an
   * en dash must still find them.
   */
  public function testPurgeFormMatchesFoldedDashes(): void {
    $stored = \Drupal::service(LogKeysPreparer::class)->prepare("Anne\u{2013}Marie Dupont order");
    $this->assertSame('anne-marie dupont order', $stored);
    $this->insertLogRows([
      ['search_keys' => $stored],
      ['search_keys' => 'desk'],
    ]);
    $this->drupalGet('admin/config/search/search-api-relevance/purge');
    $this->submitForm(['containing' => "Anne\u{2013}Marie Dupont"], 'Delete');
    $this->assertSession()->pageTextContains('Deleted one logged search.');
    $this->assertSame(['desk'], array_column($this->loggedRows(), 'search_keys'));
  }

}
