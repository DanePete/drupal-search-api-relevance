<?php

declare(strict_types=1);

namespace Drupal\Tests\search_api_relevance\Functional;

use Drupal\search_api_relevance\Entity\Proposal;
use Drupal\search_api_relevance\Entity\ProposalInterface;
use Drupal\search_api_relevance\Entity\SynonymSet;
use Drupal\search_api_relevance\Proposal\ProposalManager;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests the reports and the propose, replay, approve loop in the browser.
 */
#[Group('search_api_relevance')]
#[RunTestsInSeparateProcesses]
final class ProposalUiTest extends RelevanceBrowserTestBase {

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->createArticles(['Acme television stand', 'Northwind telly remote', 'Acme walnut desk']);
    $rows = [];
    foreach (['tv' => 5, 'desk' => 3] as $keys => $times) {
      for ($i = 0; $i < $times; $i++) {
        $rows[] = ['search_keys' => $keys, 'result_count' => $keys === 'tv' ? 0 : 1];
      }
    }
    $rows[] = ['search_keys' => '<script>alert(1)</script>', 'result_count' => 0];
    $this->insertLogRows($rows);
  }

  /**
   * From the zero-result report to a live synonym.
   */
  public function testProposeReplayApprove(): void {
    $this->drupalLogin($this->drupalCreateUser([
      'access content',
      'view search api relevance reports',
      'administer search api relevance',
    ]));
    $this->drupalGet('admin/reports/search-api-relevance');
    $this->assertSession()->elementTextEquals('css', '.search-api-relevance-stats__item:nth-child(1) dd', '9');
    $this->assertSession()->elementTextEquals('css', '.search-api-relevance-stats__item:nth-child(3) dd', '6 (66.7%)');
    // Logged text is escaped wherever it is shown.
    $this->assertSession()->responseNotContains('<script>alert(1)</script>');
    $this->assertSession()->pageTextContains('<script>alert(1)</script>');

    $this->drupalGet('admin/reports/search-api-relevance/zero-results');
    $this->assertSession()->pageTextContains('Still finds nothing');
    $this->clickLink('Propose synonyms');
    $this->assertSession()->fieldValueEquals('search_keys', 'tv');
    $this->assertSession()->fieldValueEquals('synonym[terms]', 'tv');
    $this->submitForm([
      'synonym[type]' => 'one_way',
      'synonym[expansions]' => "television\ntelly",
      'rationale' => 'Visitors abbreviate.',
    ], 'Save');
    $this->assertSession()->pageTextContains('Replay it to see its effect before it can be approved.');
    $this->assertSession()->pageTextContains('A search for tv also finds television, telly');
    $this->assertSession()->buttonExists('Approve and apply');
    $this->assertSession()->elementAttributeExists('css', 'input[value="Approve and apply"]', 'disabled');
    $this->assertSession()->pageTextContains('Approval needs a replay of the change as it stands now.');

    $this->submitForm([], 'Run replay');
    $this->assertSession()->pageTextMatches('/Replayed \d+ of \d+ queries/');
    $this->assertSession()->pageTextContains('Found nothing before, find results now: 1');
    $this->assertSession()->pageTextContains('Now finds results');
    $this->assertSession()->pageTextContains('Acme television stand');
    $this->assertSession()->elementAttributeNotExists('css', 'input[value="Approve and apply"]', 'disabled');

    $this->submitForm([], 'Approve and apply');
    $this->assertSession()->pageTextContains('Approved. tv is now live.');
    $this->assertSession()->pageTextContains('Export it, or a later configuration import will remove it.');
    $set = SynonymSet::load('tv');
    $this->assertNotNull($set);
    $this->assertSame(['television', 'telly'], $set->getExpansions());
    $proposal = Proposal::load(1);
    $this->assertSame(ProposalInterface::STATE_APPROVED, $proposal->getState());

    // The live search page now finds both.
    $this->drupalGet('relevance-search', ['query' => ['keys' => 'tv']]);
    $this->assertSession()->pageTextContains('Found 2 results');
  }

  /**
   * Proposers replay but cannot approve; edits make a replay stale.
   */
  public function testProposerCannotApprove(): void {
    $proposer = $this->drupalCreateUser([
      'access content',
      'view search api relevance reports',
      'propose search api relevance changes',
    ]);
    $this->drupalLogin($proposer);
    $this->drupalGet('admin/config/search/search-api-relevance/proposals/add', [
      'query' => ['index' => 'relevance_views_index', 'keys' => 'desk', 'type' => 'rule'],
    ]);
    // Items can be named by their page's address; one the index does not
    // hold is named in the error.
    $this->submitForm([
      'rule[triggers]' => 'desk',
      'rule[pins]' => "/node/" . $this->nodes['Acme television stand'] . "\n/no/such/page",
      'rule[boosts]' => 'not a boost line',
    ], 'Save');
    $this->assertSession()->pageTextContains('Write each boost as an item, a vertical bar');
    $this->assertSession()->pageTextContains('The item /no/such/page does not exist in this index.');
    $this->submitForm([
      'rule[pins]' => 'https://shop.example.test/node/' . $this->nodes['Acme television stand'],
      'rule[boosts]' => '',
    ], 'Save');
    $this->assertSession()->pageTextContains('Pin at position 1: Acme television stand');
    $proposal = Proposal::load(1);
    $this->assertNotNull($proposal);
    $this->assertSame([$this->nodeItemId('Acme television stand')], $proposal->getPayload()['pins'], 'The address is stored as the item ID.');
    $this->submitForm([], 'Run replay');
    $this->assertSession()->pageTextContains('Results changed');
    $this->assertSession()->buttonNotExists('Approve and apply');
    $this->assertSession()->buttonNotExists('Reject');

    // Editing the payload after the replay makes it stale.
    $this->drupalGet('admin/config/search/search-api-relevance/proposals/1/edit');
    $this->submitForm(['rule[triggers]' => "desk\ndesks"], 'Save');
    $this->assertSession()->pageTextContains('The change was edited after this replay');

    // An administrator rejects it.
    $this->drupalLogin($this->drupalCreateUser(['administer search api relevance']));
    $this->drupalGet('admin/config/search/search-api-relevance/proposals/1');
    $this->submitForm([], 'Reject');
    $this->assertSession()->pageTextContains('Rejected.');
    $this->assertSame(ProposalInterface::STATE_REJECTED, Proposal::load(1)->getState());
    $this->assertSession()->pageTextContains('Rejected');
  }

  /**
   * The other reports render real numbers and respect the filter.
   */
  public function testReports(): void {
    $this->drupalLogin($this->drupalCreateUser(['view search api relevance reports']));
    $this->drupalGet('admin/reports/search-api-relevance', [
      'query' => ['index' => 'relevance_views_index', 'days' => 7],
    ]);
    $this->assertSession()->fieldValueEquals('days', '7');
    $cells = array_map(static fn ($cell): string => trim($cell->getText()), $this->getSession()->getPage()->findAll('css', 'table tbody tr:first-child td'));
    $this->assertSame(['tv', '5', '0.0', '100.0%'], array_slice($cells, 0, 4));
    // No operations column without the propose permission.
    $this->drupalGet('admin/reports/search-api-relevance/zero-results');
    $this->assertSession()->linkNotExists('Propose synonyms');
    $this->drupalGet('admin/reports/search-api-relevance/trends');
    $this->assertSession()->pageTextMatches('/Searches per day \(.+\), newest first/');
    $this->drupalGet('admin/reports/search-api-relevance/click-through');
    $this->assertSession()->pageTextContains('Click tracking is off');
    // Unknown filter values fall back to the defaults instead of failing.
    $this->drupalGet('admin/reports/search-api-relevance', ['query' => ['index' => 'nope', 'days' => 9999]]);
    $this->assertSession()->statusCodeEquals(200);
    $this->assertSession()->fieldValueEquals('days', '30');
  }

  /**
   * Drops cached entities, which the browser's requests changed behind us.
   */
  protected function resetStorages(): void {
    \Drupal::entityTypeManager()->getStorage('search_api_relevance_proposal')->resetCache();
    \Drupal::entityTypeManager()->getStorage('search_api_relevance_synonym_set')->resetCache();
  }

  /**
   * Creates and replays a synonym proposal for tv.
   */
  protected function replayedProposal(): ProposalInterface {
    $manager = \Drupal::service(ProposalManager::class);
    $proposal = $manager->create('relevance_views_index', ProposalInterface::TYPE_SYNONYM, 'tv', [
      'type' => 'one_way',
      'terms' => ['tv'],
      'expansions' => ['television'],
    ], ProposalInterface::SOURCE_MANUAL);
    $manager->replay($proposal);
    return $proposal;
  }

  /**
   * An approval from a page opened before the change moved is refused.
   *
   * A proposer can edit and replay a pending proposal while an administrator
   * has its page open; the button must not approve what nobody reviewed.
   */
  public function testStalePageCannotApprove(): void {
    $proposal = $this->replayedProposal();
    $this->drupalLogin($this->drupalCreateUser(['access content', 'administer search api relevance']));
    $this->drupalGet('admin/config/search/search-api-relevance/proposals/' . $proposal->id());
    $this->assertSession()->pageTextContains('A search for tv also finds television');

    // Meanwhile someone else widens the change and replays it.
    $manager = \Drupal::service(ProposalManager::class);
    $other = Proposal::load($proposal->id());
    $other->setPayload($manager->cleanPayload('synonym', [
      'type' => 'one_way',
      'terms' => ['tv'],
      'expansions' => ['television', 'desk'],
    ]))->save();
    $manager->replay($other);

    $this->submitForm([], 'Approve and apply');
    $this->assertSession()->pageTextContains('The proposal changed after it was opened.');
    $this->resetStorages();
    $this->assertNull(SynonymSet::load('tv'));
    $this->assertSame(ProposalInterface::STATE_PENDING, Proposal::load($proposal->id())->getState());

    // Opened again, it shows the new change and approves it.
    $this->drupalGet('admin/config/search/search-api-relevance/proposals/' . $proposal->id());
    $this->assertSession()->pageTextContains('A search for tv also finds television, desk');
    $this->submitForm([], 'Approve and apply');
    $this->assertSession()->pageTextContains('Approved.');
    $this->resetStorages();
    $set = \Drupal::entityTypeManager()->getStorage('search_api_relevance_synonym_set')->load('tv');
    $this->assertInstanceOf(SynonymSet::class, $set);
    $this->assertSame(['television', 'desk'], $set->getExpansions());
    // The review page records who approved it.
    $this->drupalGet('admin/config/search/search-api-relevance/proposals/' . $proposal->id());
    $this->assertSession()->pageTextMatches('/Approved by .+ on /');
  }

  /**
   * The queries of a replay are for people who may read the search reports.
   */
  public function testReplayRowsNeedTheReportsPermission(): void {
    $proposal = $this->replayedProposal();
    $url = 'admin/config/search/search-api-relevance/proposals/' . $proposal->id();
    $this->drupalLogin($this->drupalCreateUser(['propose search api relevance changes', 'access content']));
    $this->drupalGet($url);
    // Counts are fine; the logged queries and what they found are not shown.
    $this->assertSession()->pageTextContains('Found nothing before, find results now: 1');
    $this->assertSession()->pageTextContains('listed for people with the "View search relevance reports" permission');
    $this->assertSession()->elementNotExists('css', 'table');
    $this->assertSession()->pageTextNotContains('Acme television stand');

    $this->drupalLogin($this->drupalCreateUser([
      'propose search api relevance changes',
      'access content',
      'view search api relevance reports',
    ]));
    $this->drupalGet($url);
    $this->assertSession()->elementExists('css', 'table');
    $this->assertSession()->pageTextContains('Acme television stand');
  }

  /**
   * Keys entered or edited by hand are stored normalized.
   *
   * Otherwise an edited proposal escapes the check against proposing the same
   * query twice, and cron proposes it again.
   */
  public function testEditedKeysAreNormalized(): void {
    $proposal = $this->replayedProposal();
    $this->drupalLogin($this->drupalCreateUser(['access content', 'administer search api relevance']));
    $this->drupalGet('admin/config/search/search-api-relevance/proposals/' . $proposal->id() . '/edit');
    $this->submitForm(['search_keys' => '  Smart   TV '], 'Save');
    $this->resetStorages();
    $this->assertSame('smart tv', Proposal::load($proposal->id())->getSearchKeys());
    $this->assertNotNull(\Drupal::service(ProposalManager::class)->findExisting('relevance_views_index', 'SMART tv'));
  }

}
