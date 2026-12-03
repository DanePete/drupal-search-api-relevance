<?php

declare(strict_types=1);

namespace Drupal\Tests\search_api_relevance\FunctionalJavascript;

use Drupal\FunctionalJavascriptTests\WebDriverTestBase;
use Drupal\search_api\Entity\Index;
use Drupal\search_api_relevance\Entity\Proposal;
use Drupal\search_api_relevance\Entity\RelevanceRule;
use Drupal\search_api_relevance\Entity\SynonymSet;
use Drupal\Tests\search_api_relevance\Traits\SearchModulesTrait;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Drives the admin forms the way a person does: type, then Save at once.
 *
 * A person who types in the last field and presses Save has not waited for
 * anything. Core disables a field while its AJAX request runs, and a disabled
 * field is left out of the submission, so a field with #ajax would silently
 * lose the value typed last; the machine name is filled in by a request too.
 * None of these tests waits for an AJAX request between the last edit and
 * Save. They wait for conditions (text on the page, an element shown by
 * #states), never for a fixed time, and assert what was saved.
 */
#[Group('search_api_relevance')]
#[RunTestsInSeparateProcesses]
final class FormsAtSpeedTest extends WebDriverTestBase {

  use SearchModulesTrait;

  /**
   * {@inheritdoc}
   */
  protected $defaultTheme = 'stark';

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
    // Two indexes exist, so the rule form first asks which one.
    $this->installSearchModules(['search_api_relevance_test']);
    $this->drupalCreateContentType(['type' => 'article', 'name' => 'Article']);
    foreach (['Acme walnut desk', 'Northwind desk lamp'] as $title) {
      $this->nodes[$title] = (int) $this->drupalCreateNode(['type' => 'article', 'title' => $title])->id();
    }
    Index::load('relevance_views_index')->indexItems();
    $this->drupalLogin($this->drupalCreateUser([
      'access content',
      'administer search api relevance',
      'propose search api relevance changes',
      'view search api relevance reports',
    ]));
  }

  /**
   * Returns the Search API ID of an item.
   */
  protected function itemId(string $title): string {
    return 'entity:node/' . $this->nodes[$title] . ':en';
  }

  /**
   * Opens the collapsed sections of the settings form that are closed.
   */
  protected function openSections(): void {
    $page = $this->getSession()->getPage();
    foreach (['replay', 'click-tracking'] as $section) {
      $details = $page->find('css', "details#edit-$section");
      if ($details && !$details->find('css', 'input, select')->isVisible()) {
        $details->find('css', 'summary')->click();
      }
    }
  }

  /**
   * Waits for text and asserts it showed up.
   */
  protected function assertText(string $text): void {
    $this->assertTrue($this->assertSession()->waitForText($text), "Expected the text \"$text\" on the page.");
  }

  /**
   * Loads a synonym set the browser saved, failing when it is missing.
   */
  protected function synonymSet(string $id): SynonymSet {
    $set = $this->waitForSaved(fn () => SynonymSet::load($id));
    $this->assertInstanceOf(SynonymSet::class, $set, "The synonym set $id was saved.");
    return $set;
  }

  /**
   * Loads a ranking rule the browser saved, failing when it is missing.
   */
  protected function rule(string $id): RelevanceRule {
    $rule = $this->waitForSaved(fn () => RelevanceRule::load($id));
    $this->assertInstanceOf(RelevanceRule::class, $rule, "The rule $id was saved.");
    return $rule;
  }

  /**
   * Loads what the browser saved, waiting until the test process sees it.
   *
   * The page says "Saved" once the browser's request has committed, but on
   * SQLite (write-ahead log) this process can still read from an older
   * snapshot for a moment. This waits on the condition, not for a fixed
   * time; an entity that was never saved still fails after the timeout.
   *
   * @param callable(): mixed $load
   *   Loads the entity, returning NULL while it is missing.
   */
  protected function waitForSaved(callable $load): mixed {
    $entity = NULL;
    $this->getSession()->getPage()->waitFor(10, function () use ($load, &$entity) {
      $this->reset();
      $entity = $load();
      return $entity !== NULL;
    });
    return $entity;
  }

  /**
   * Clears the entity caches the browser's requests changed.
   */
  protected function reset(): void {
    \Drupal::configFactory()->reset();
    foreach (['search_api_relevance_synonym_set', 'search_api_relevance_rule', 'search_api_relevance_proposal'] as $type) {
      \Drupal::entityTypeManager()->getStorage($type)->resetCache();
    }
  }

  /**
   * An equivalent set: label, terms, Save, with the machine name not ready.
   */
  public function testEquivalentSynonymSet(): void {
    $this->drupalGet('admin/config/search/search-api-relevance/synonyms/add');
    $page = $this->getSession()->getPage();
    $page->fillField('label', 'Quick television');
    $page->selectFieldOption('index', 'relevance_views_index');
    $page->fillField('terms', "tv\ntelly");
    $page->pressButton('Save');
    $this->assertText('Saved the Quick television synonym set.');
    $this->reset();
    $set = $this->synonymSet('quick_television');
    $this->assertSame('equivalent', $set->getSynonymType());
    $this->assertSame(['tv', 'telly'], $set->getTerms());
  }

  /**
   * A one-way set: the expansions appear when the type is chosen.
   */
  public function testOneWaySynonymSet(): void {
    $this->drupalGet('admin/config/search/search-api-relevance/synonyms/add');
    $page = $this->getSession()->getPage();
    $page->fillField('label', 'One way');
    $page->selectFieldOption('index', 'relevance_views_index');
    $page->fillField('terms', 'tv');
    $page->selectFieldOption('type', 'one_way');
    // #states shows the field: a condition, not a request.
    $expansions = $this->assertSession()->waitForElementVisible('css', 'textarea[name="expansions"]');
    $this->assertNotNull($expansions);
    $expansions->setValue('television');
    $page->pressButton('Save');
    $this->assertText('Saved the One way synonym set.');
    $this->reset();
    $set = $this->synonymSet('one_way');
    $this->assertSame('one_way', $set->getSynonymType());
    $this->assertSame(['tv'], $set->getTerms());
    $this->assertSame(['television'], $set->getExpansions());
  }

  /**
   * Every error path, then a fix saved at once.
   */
  public function testSynonymSetErrorsThenSave(): void {
    $this->drupalGet('admin/config/search/search-api-relevance/synonyms/add');
    $page = $this->getSession()->getPage();
    $page->fillField('label', 'Broken');
    $page->selectFieldOption('index', 'relevance_views_index');
    $page->fillField('terms', 'tv');
    $page->selectFieldOption('type', 'one_way');
    $this->assertSession()->waitForElementVisible('css', 'textarea[name="expansions"]');
    // A one-way set needs an expansion.
    $page->pressButton('Save');
    $this->assertText('A one-way set needs at least one expansion.');
    $this->reset();
    $this->assertNull(SynonymSet::load('broken'));

    // The form comes back with what was typed; fix it and save at once.
    $expansions = $this->assertSession()->waitForElementVisible('css', 'textarea[name="expansions"]');
    $this->assertNotNull($expansions);
    $expansions->setValue("television\ntelly");
    $page->pressButton('Save');
    $this->assertText('Saved the Broken synonym set.');
    $this->reset();
    $this->assertSame(['television', 'telly'], $this->synonymSet('broken')->getExpansions());

    // Another set; its machine name is made from its label.
    $this->drupalGet('admin/config/search/search-api-relevance/synonyms/add');
    $page = $this->getSession()->getPage();
    $page->fillField('label', 'Broken two');
    $page->selectFieldOption('index', 'relevance_views_index');
    $page->fillField('terms', "sofa\ncouch");
    $page->pressButton('Save');
    $this->assertText('Saved the Broken two synonym set.');
    $this->synonymSet('broken_two');

    // Editing: change the last field and save at once.
    $this->drupalGet('admin/config/search/search-api-relevance/synonyms/broken_two');
    $page = $this->getSession()->getPage();
    $page->fillField('terms', "sofa\ncouch\nsettee");
    $page->pressButton('Save');
    $this->assertText('Saved the Broken two synonym set.');
    $this->reset();
    $this->assertSame(['sofa', 'couch', 'settee'], $this->synonymSet('broken_two')->getTerms());
  }

  /**
   * A ranking rule with a pin, a boost and a hidden item.
   */
  public function testRankingRule(): void {
    $this->drupalGet('admin/config/search/search-api-relevance/rules/add');
    $page = $this->getSession()->getPage();
    // Two indexes exist, so the first step chooses one.
    $page->selectFieldOption('index', 'relevance_views_index');
    $page->pressButton('Continue');
    $this->assertNotNull($this->assertSession()->waitForField('label'));
    $page = $this->getSession()->getPage();
    $page->fillField('label', 'Quick desk');
    $page->fillField('triggers', "desk\ndesks");
    $page->selectFieldOption('match', 'contains');
    $page->fillField('pins[0][item_id]', $this->itemId('Acme walnut desk'));
    $page->fillField('boosts[0][item_id]', $this->itemId('Northwind desk lamp'));
    $page->fillField('boosts[0][factor]', '2.5');
    $page->fillField('weight', '3');
    $page->pressButton('Save');
    $this->assertText('Saved the Quick desk rule.');
    $this->reset();
    $rule = $this->rule('quick_desk');
    $this->assertSame(['desk', 'desks'], $rule->getTriggers());
    $this->assertSame('contains', $rule->getMatch());
    $this->assertSame([$this->itemId('Acme walnut desk')], $rule->getPins());
    $this->assertSame([['item_id' => $this->itemId('Northwind desk lamp'), 'factor' => 2.5]], $rule->getBoosts());
    $this->assertSame(3, $rule->getWeight());
  }

  /**
   * Hidden items and every error path of the rule form.
   */
  public function testRankingRuleErrorsThenSave(): void {
    $this->drupalGet('admin/config/search/search-api-relevance/rules/add');
    $page = $this->getSession()->getPage();
    $page->selectFieldOption('index', 'relevance_views_index');
    $page->pressButton('Continue');
    $this->assertNotNull($this->assertSession()->waitForField('label'));
    $page = $this->getSession()->getPage();
    $page->fillField('label', 'Errors');
    $page->fillField('triggers', 'lamp');
    $page->fillField('pins[0][item_id]', 'entity:node/999:en');
    $page->fillField('boosts[0][item_id]', $this->itemId('Northwind desk lamp'));
    $page->fillField('boosts[0][factor]', '2');
    $page->pressButton('Save');
    $this->assertText('does not exist in this index');
    $this->reset();
    $this->assertNull(RelevanceRule::load('errors'));

    // Fix it and save at once; hide an item too.
    $page = $this->getSession()->getPage();
    $page->fillField('pins[0][item_id]', '');
    $page->fillField('boosts[0][factor]', '0.5');
    $page->fillField('hidden[0][item_id]', $this->itemId('Acme walnut desk'));
    $page->pressButton('Save');
    $this->assertText('Saved the Errors rule.');
    $this->reset();
    $rule = $this->rule('errors');
    $this->assertSame([], $rule->getPins());
    $this->assertSame([$this->itemId('Acme walnut desk')], $rule->getHidden());
    $this->assertSame([['item_id' => $this->itemId('Northwind desk lamp'), 'factor' => 0.5]], $rule->getBoosts());
  }

  /**
   * A synonym proposal: type the query and the terms, Save at once.
   */
  public function testSynonymProposal(): void {
    $this->drupalGet('admin/config/search/search-api-relevance/proposals/add');
    $page = $this->getSession()->getPage();
    $page->selectFieldOption('index_id', 'relevance_views_index');
    $page->fillField('search_keys', 'tv');
    $page->selectFieldOption('type', 'synonym');
    $page->selectFieldOption('synonym[type]', 'one_way');
    $expansions = $this->assertSession()->waitForElementVisible('css', 'textarea[name="synonym[expansions]"]');
    $this->assertNotNull($expansions);
    $page->fillField('synonym[terms]', 'tv');
    $expansions->setValue('television');
    $page->pressButton('Save');
    $this->assertText('Saved the proposal.');
    $this->reset();
    $proposals = Proposal::loadMultiple();
    $this->assertCount(1, $proposals);
    $proposal = array_values($proposals)[0];
    $this->assertSame('tv', $proposal->getSearchKeys());
    $this->assertSame(['television'], $proposal->getPayload()['expansions']);
    $this->assertSame('pending', $proposal->getState());
  }

  /**
   * A rule proposal, with an error path first.
   */
  public function testRuleProposal(): void {
    $this->drupalGet('admin/config/search/search-api-relevance/proposals/add');
    $page = $this->getSession()->getPage();
    $page->selectFieldOption('index_id', 'relevance_views_index');
    $page->fillField('search_keys', 'desk');
    $page->selectFieldOption('type', 'rule');
    $triggers = $this->assertSession()->waitForElementVisible('css', 'textarea[name="rule[triggers]"]');
    $this->assertNotNull($triggers);
    $triggers->setValue('desk');
    $page->fillField('rule[boosts]', 'not a boost line');
    $page->pressButton('Save');
    $this->assertText('Write each boost as an item, a vertical bar');
    $this->reset();
    $this->assertSame([], Proposal::loadMultiple());

    $page = $this->getSession()->getPage();
    $page->fillField('rule[boosts]', $this->itemId('Northwind desk lamp') . '|2');
    $page->fillField('rule[pins]', $this->itemId('Acme walnut desk'));
    $page->pressButton('Save');
    $this->assertText('Saved the proposal.');
    $this->reset();
    $proposals = \Drupal::entityTypeManager()->getStorage('search_api_relevance_proposal')->loadMultiple();
    $proposal = array_values($proposals)[0];
    $this->assertInstanceOf(Proposal::class, $proposal);
    $payload = $proposal->getPayload();
    $this->assertSame([$this->itemId('Acme walnut desk')], $payload['pins']);
    $this->assertSame(['desk'], $payload['triggers']);
  }

  /**
   * Settings: change a field in every section and Save at once.
   */
  public function testSettingsForm(): void {
    $this->drupalGet('admin/config/search/search-api-relevance');
    $page = $this->getSession()->getPage();
    // The sections a person has to open first.
    $this->openSections();
    $page->fillField('logging[sample_rate]', '55');
    $page->fillField('logging[retention_days]', '21');
    $page->checkField('logging[count_cached]');
    $page->fillField('logging[excluded_tags]', "search_api_autocomplete\nacme_job");
    $page->fillField('redaction[patterns][3][label]', 'Postcodes');
    $page->fillField('redaction[patterns][3][pattern]', '/\b\d{5}\b/u');
    $page->fillField('redaction[patterns][3][replacement]', '[postcode]');
    $page->selectFieldOption('replay[role]', 'anonymous');
    $page->fillField('replay[time_limit]', '15');
    // The very last field, then Save with nothing in between.
    $page->fillField('replay[results_compared]', '7');
    $page->pressButton('Save configuration');
    $this->assertText('The configuration options have been saved.');
    \Drupal::configFactory()->reset('search_api_relevance.settings');
    $config = $this->config('search_api_relevance.settings');
    $this->assertSame([55, 21, TRUE, 15, 7], [
      $config->get('logging.sample_rate'),
      $config->get('logging.retention_days'),
      $config->get('logging.count_cached'),
      $config->get('replay.time_limit'),
      $config->get('replay.results_compared'),
    ]);
    $this->assertSame(['search_api_autocomplete', 'acme_job'], $config->get('logging.excluded_tags'));
    $this->assertSame('[postcode]', $config->get('redaction.patterns.3.replacement'));

    // An invalid pattern is refused with the form intact; fix, save at once.
    $page = $this->getSession()->getPage();
    $page->fillField('redaction[patterns][0][pattern]', '/(unclosed/');
    $page->pressButton('Save configuration');
    $this->assertText('does not compile');
    $page = $this->getSession()->getPage();
    $this->openSections();
    $page->fillField('redaction[patterns][0][pattern]', '/[a-z]+@[a-z.]+/');
    $page->fillField('logging[max_key_length]', '77');
    $page->pressButton('Save configuration');
    $this->assertText('The configuration options have been saved.');
    \Drupal::configFactory()->reset('search_api_relevance.settings');
    $this->assertSame(77, $this->config('search_api_relevance.settings')->get('logging.max_key_length'));
  }

  /**
   * The erase form: type the text and press Delete at once.
   */
  public function testEraseForm(): void {
    \Drupal::database()->insert('search_api_relevance_log')->fields([
      'index_id' => 'relevance_views_index',
      'search_id' => 'views_page:relevance_search__page_1',
      'search_keys' => 'order of jane doe',
      'parse_mode' => 'terms',
      'langcode' => 'en',
      'result_count' => 0,
      'zero_results' => 1,
      'page' => 0,
      'sample_rate' => 100,
      'created' => \Drupal::time()->getRequestTime(),
    ])->execute();
    $this->drupalGet('admin/config/search/search-api-relevance/purge');
    $page = $this->getSession()->getPage();
    $page->fillField('containing', 'Jane Doe');
    $page->pressButton('Delete');
    $this->assertText('Deleted one logged search.');
    $this->assertSame(0, (int) \Drupal::database()->select('search_api_relevance_log')->countQuery()->execute()->fetchField());
  }

}
