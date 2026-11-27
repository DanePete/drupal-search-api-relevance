<?php

declare(strict_types=1);

namespace Drupal\Tests\search_api_relevance\Kernel;

use Drupal\search_api_relevance\Entity\Proposal;
use Drupal\search_api_relevance\Entity\ProposalInterface;
use Drupal\search_api_relevance\Entity\RelevanceRule;
use Drupal\search_api_relevance\Entity\SynonymSet;
use Drupal\search_api_relevance\Event\ProposalApprovedEvent;
use Drupal\search_api_relevance\Event\SearchApiRelevanceEvents;
use Drupal\search_api_relevance\Proposal\ProposalManager;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests the propose, replay, approve and reject rules.
 */
#[Group('search_api_relevance')]
#[CoversClass(ProposalManager::class)]
#[CoversClass(Proposal::class)]
#[RunTestsInSeparateProcesses]
final class ProposalWorkflowTest extends RelevanceKernelTestBase {

  /**
   * The proposal manager.
   */
  protected ProposalManager $manager;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->addItems([1 => 'Acme television stand', 2 => 'Acme walnut desk']);
    $this->insertLogRows([['search_keys' => 'tv', 'result_count' => 0]]);
    $this->manager = $this->container->get(ProposalManager::class);
  }

  /**
   * Creates a tv synonym proposal.
   */
  protected function tvProposal(): ProposalInterface {
    return $this->manager->create(self::INDEX_ID, ProposalInterface::TYPE_SYNONYM, '  TV ', [
      'label' => 'TV',
      'type' => 'one_way',
      'terms' => ['tv'],
      'expansions' => ['television', 'Television'],
      'ignored_key' => 'dropped',
    ], ProposalInterface::SOURCE_MANUAL, 'Visitors type tv.');
  }

  /**
   * The full happy path, with the safety checks along the way.
   */
  public function testSynonymProposalLifecycle(): void {
    $proposal = $this->tvProposal();
    $this->assertSame('tv', $proposal->getSearchKeys());
    $this->assertSame(ProposalInterface::STATE_PENDING, $proposal->getState());
    // Unknown keys are dropped and duplicates cleaned.
    $this->assertSame([
      'label' => 'TV',
      'target' => NULL,
      'language' => '',
      'type' => 'one_way',
      'terms' => ['tv'],
      'expansions' => ['television'],
    ], $proposal->getPayload());

    // No replay, no approval.
    try {
      $this->manager->approve($proposal);
      $this->fail('Approval without a replay must fail.');
    }
    catch (\LogicException $e) {
      $this->assertSame('Replay this proposal before approving it.', $e->getMessage());
    }
    $this->assertSame([], SynonymSet::loadMultiple());

    $report = $this->manager->replay($proposal);
    $this->assertSame(1, $report['summary']['gained']);
    $this->assertTrue($proposal->hasCurrentReplay());

    // Editing the payload makes the replay stale.
    $payload = $proposal->getPayload();
    $payload['expansions'][] = 'telly';
    $proposal->setPayload($payload)->save();
    $this->assertFalse($proposal->hasCurrentReplay());
    $this->expectApprovalFailure($proposal);

    $this->manager->replay($proposal);
    $events = [];
    $this->container->get('event_dispatcher')->addListener(SearchApiRelevanceEvents::PROPOSAL_APPROVED, static function (ProposalApprovedEvent $event) use (&$events): void {
      $events[] = $event->getEntity()->id();
    });
    $entity = $this->manager->approve($proposal);
    $this->assertInstanceOf(SynonymSet::class, $entity);
    $this->assertSame('tv', $entity->id());
    $this->assertSame(['tv'], $entity->getTerms());
    $this->assertSame(['television', 'telly'], $entity->getExpansions());
    $this->assertTrue($entity->status());
    $this->assertSame(['tv'], $events);

    $proposal = $this->manager->load((int) $proposal->id());
    $this->assertSame(ProposalInterface::STATE_APPROVED, $proposal->getState());
    $this->assertSame('tv', $proposal->getResultEntityId());
    // The approved synonym is live.
    $this->assertSame([1], $this->search('tv'));

    // Approved proposals cannot be approved or rejected again.
    $this->expectApprovalFailure($proposal);
    $this->expectException(\LogicException::class);
    $this->manager->reject($proposal);
  }

  /**
   * Asserts that approval fails with a LogicException.
   */
  protected function expectApprovalFailure(ProposalInterface $proposal): void {
    try {
      $this->manager->approve($proposal);
      $this->fail('Approval must fail.');
    }
    catch (\LogicException) {
      $this->addToAssertionCount(1);
    }
  }

  /**
   * Invalid payloads never become proposals.
   */
  public function testValidation(): void {
    $cases = [
      [ProposalInterface::TYPE_SYNONYM, ['type' => 'equivalent', 'terms' => ['tv']]],
      [ProposalInterface::TYPE_SYNONYM, ['type' => 'one_way', 'terms' => ['tv'], 'expansions' => []]],
      [ProposalInterface::TYPE_RULE, ['triggers' => ['desk'], 'pins' => [], 'boosts' => []]],
      [ProposalInterface::TYPE_RULE, ['triggers' => [], 'pins' => [$this->itemId(2)]]],
      [ProposalInterface::TYPE_RULE, ['triggers' => ['desk'], 'pins' => [$this->itemId(99)]]],
      [ProposalInterface::TYPE_RULE, ['triggers' => ['desk'], 'pins' => ['entity:node/1:en']]],
      [
        ProposalInterface::TYPE_SYNONYM,
        ['type' => 'one_way', 'terms' => ['tv'], 'expansions' => ['x'], 'target' => 'missing'],
      ],
    ];
    foreach ($cases as $i => [$type, $payload]) {
      try {
        $this->manager->create(self::INDEX_ID, $type, 'desk', $payload, ProposalInterface::SOURCE_MANUAL);
        $this->fail("Case $i must be rejected.");
      }
      catch (\InvalidArgumentException) {
        $this->addToAssertionCount(1);
      }
    }
    try {
      $this->manager->create('no_such_index', ProposalInterface::TYPE_SYNONYM, 'tv', [
        'type' => 'one_way',
        'terms' => ['tv'],
        'expansions' => ['x'],
      ], ProposalInterface::SOURCE_MANUAL);
      $this->fail('An unknown index must be rejected.');
    }
    catch (\InvalidArgumentException $e) {
      $this->assertStringContainsString('existing search index', $e->getMessage());
    }
    $this->assertSame([], Proposal::loadMultiple());
  }

  /**
   * A rule proposal creates a rule; a target updates the existing one.
   */
  public function testRuleProposalAndTarget(): void {
    $proposal = $this->manager->create(self::INDEX_ID, ProposalInterface::TYPE_RULE, 'desk', [
      'triggers' => ['desk'],
      'pins' => [$this->itemId(2)],
      'boosts' => [['item_id' => $this->itemId(1), 'factor' => '2.5']],
    ], ProposalInterface::SOURCE_MANUAL);
    $this->manager->replay($proposal);
    $rule = $this->manager->approve($proposal);
    $this->assertInstanceOf(RelevanceRule::class, $rule);
    $this->assertSame('desk', $rule->id());
    $this->assertSame([$this->itemId(2)], $rule->getPins());
    $this->assertSame([['item_id' => $this->itemId(1), 'factor' => 2.5]], $rule->getBoosts());

    // A second proposal for the same label gets a free machine name.
    $again = $this->manager->create(self::INDEX_ID, ProposalInterface::TYPE_RULE, 'desk', [
      'triggers' => ['desk'],
      'pins' => [$this->itemId(1)],
    ], ProposalInterface::SOURCE_MANUAL);
    $this->manager->replay($again);
    $this->assertSame('desk_2', $this->manager->approve($again)->id());

    // A targeted proposal edits the existing rule and re-enables it.
    $rule->disable()->save();
    $update = $this->manager->create(self::INDEX_ID, ProposalInterface::TYPE_RULE, 'desk', [
      'target' => 'desk',
      'label' => 'Desk',
      'triggers' => ['desk', 'desks'],
      'pins' => [$this->itemId(1)],
    ], ProposalInterface::SOURCE_MANUAL);
    $this->manager->replay($update);
    $updated = $this->manager->approve($update);
    $this->assertSame('desk', $updated->id());
    $updated = RelevanceRule::load('desk');
    $this->assertSame(['desk', 'desks'], $updated->getTriggers());
    $this->assertTrue($updated->status());
    $this->assertCount(2, RelevanceRule::loadMultiple());
  }

  /**
   * Rejected and pending proposals are found again so nobody re-proposes.
   */
  public function testRejectAndFindExisting(): void {
    $proposal = $this->tvProposal();
    $this->assertSame((int) $proposal->id(), (int) $this->manager->findExisting(self::INDEX_ID, 'TV')?->id());
    $this->manager->reject($proposal);
    $this->assertSame(ProposalInterface::STATE_REJECTED, $this->manager->load((int) $proposal->id())->getState());
    $this->assertNotNull($this->manager->findExisting(self::INDEX_ID, 'tv'));
    $this->assertNull($this->manager->findExisting(self::INDEX_ID, 'tv', ProposalInterface::SOURCE_AI));
    $this->assertNull($this->manager->findExisting(self::INDEX_ID, 'desk'));
    $this->expectApprovalFailure($proposal);
  }

  /**
   * The payload hash ignores key order but not values.
   */
  public function testPayloadHash(): void {
    $a = Proposal::create(['index_id' => self::INDEX_ID, 'type' => 'synonym', 'search_keys' => 'tv']);
    $a->setPayload(['type' => 'one_way', 'terms' => ['tv'], 'expansions' => ['television']]);
    $b = Proposal::create(['index_id' => self::INDEX_ID, 'type' => 'synonym', 'search_keys' => 'tv']);
    $b->setPayload(['expansions' => ['television'], 'terms' => ['tv'], 'type' => 'one_way']);
    $this->assertSame($a->getPayloadHash(), $b->getPayloadHash());
    $b->setPayload(['expansions' => ['telly'], 'terms' => ['tv'], 'type' => 'one_way']);
    $this->assertNotSame($a->getPayloadHash(), $b->getPayloadHash());
    $a->setReplay(['payload_hash' => 'forged']);
    $this->assertFalse($a->hasCurrentReplay());
  }

  /**
   * Approval is bound to the change and replay the reviewer was shown.
   *
   * Someone with the propose permission can edit a pending proposal and
   * replay it while an administrator has the review page open; the
   * administrator must not approve what they never saw (finding M5).
   */
  public function testApprovalIsBoundToWhatWasReviewed(): void {
    $proposal = $this->tvProposal();
    $this->manager->replay($proposal);
    $seen = $proposal->getReviewToken();

    // Without a token the service behaves as before.
    // Meanwhile another user edits the change and replays it.
    $payload = $proposal->getPayload();
    $payload['expansions'] = ['television', 'desk'];
    $proposal->setPayload($payload)->save();
    $this->manager->replay($proposal);
    $this->assertNotSame($seen, $proposal->getReviewToken());
    try {
      $this->manager->approve($proposal, $seen);
      $this->fail('Approval must be refused for a change nobody reviewed.');
    }
    catch (\LogicException $e) {
      $this->assertStringContainsString('changed after it was opened', $e->getMessage());
    }
    $this->assertSame([], SynonymSet::loadMultiple());

    // Reading the page again names the new state, and approval goes through.
    $entity = $this->manager->approve($proposal, $proposal->getReviewToken());
    $this->assertInstanceOf(SynonymSet::class, $entity);
    $this->assertSame(['television', 'desk'], $entity->getExpansions());
  }

  /**
   * A new replay changes the token even when the change is the same.
   */
  public function testTokenFollowsTheReplay(): void {
    $proposal = $this->tvProposal();
    $this->manager->replay($proposal);
    $first = $proposal->getReviewToken();
    $replay = $proposal->getReplay();
    $replay['summary']['changed'] = 99;
    $proposal->setReplay($replay)->save();
    $this->assertNotSame($first, $proposal->getReviewToken());
  }

  /**
   * Who approved or rejected a proposal, and when, is recorded on it.
   */
  public function testReviewerIsRecorded(): void {
    $user = $this->container->get('entity_type.manager')->getStorage('user')->create(['name' => 'reviewer']);
    $user->save();
    $this->container->get('current_user')->setAccount($user);
    $now = $this->container->get('datetime.time')->getRequestTime();

    $approved = $this->tvProposal();
    $this->manager->replay($approved);
    $this->manager->approve($approved);
    $approved = $this->manager->load((int) $approved->id());
    $this->assertSame((int) $user->id(), $approved->getReviewerId());
    $this->assertGreaterThanOrEqual($now, $approved->getReviewedTime());

    $rejected = $this->manager->create(self::INDEX_ID, ProposalInterface::TYPE_SYNONYM, 'sofa', [
      'type' => 'one_way',
      'terms' => ['sofa'],
      'expansions' => ['couch'],
    ], ProposalInterface::SOURCE_MANUAL);
    $this->assertSame(0, $rejected->getReviewedTime());
    $this->manager->reject($rejected);
    $rejected = $this->manager->load((int) $rejected->id());
    $this->assertSame((int) $user->id(), $rejected->getReviewerId());
    $this->assertGreaterThan(0, $rejected->getReviewedTime());
  }

  /**
   * Proposals store normalized keys however they were entered.
   */
  public function testKeysAreNormalized(): void {
    $this->assertSame('smart tv', $this->manager->normalizeKeys("  Smart  \u{FF34}\u{FF36} "));
    $proposal = $this->tvProposal();
    $this->assertNotNull($this->manager->findExisting(self::INDEX_ID, 'TV'));
    $this->assertSame($proposal->id(), $this->manager->findExisting(self::INDEX_ID, ' tv ')?->id());
  }

}
