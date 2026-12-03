<?php

declare(strict_types=1);

namespace Drupal\Tests\search_api_relevance\Kernel;

use Drupal\search_api_relevance\Entity\ProposalInterface;
use Drupal\search_api_relevance\Logging\LogPurger;
use Drupal\search_api_relevance\Logging\LogStorage;
use Drupal\search_api_relevance\Proposal\ProposalManager;
use Drupal\search_api_relevance\Proposal\ReplayScrubber;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests that retention and erasure reach the copies of logged queries.
 *
 * A replay stores up to 500 logged queries on its proposal, and proposals are
 * kept after approval, so purging only the log leaves visitors' queries
 * behind (the review's findings M3 and M4).
 */
#[Group('search_api_relevance')]
#[CoversClass(ReplayScrubber::class)]
#[CoversClass(LogPurger::class)]
#[CoversClass(LogStorage::class)]
#[CoversClass(ProposalManager::class)]
#[RunTestsInSeparateProcesses]
final class RetentionAndErasureTest extends RelevanceKernelTestBase {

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
    $this->manager = $this->container->get(ProposalManager::class);
  }

  /**
   * Creates a tv proposal with a stored replay holding logged queries.
   *
   * @param string $keys
   *   The query the proposal is for.
   * @param int $ran
   *   When the replay ran.
   * @param list<string> $logged
   *   Logged queries in the replay.
   */
  protected function proposalWithReplay(string $keys, int $ran, array $logged): ProposalInterface {
    $proposal = $this->manager->create(self::INDEX_ID, ProposalInterface::TYPE_SYNONYM, $keys, [
      'type' => 'one_way',
      'terms' => [$keys],
      'expansions' => ['flat screen'],
    ], ProposalInterface::SOURCE_MANUAL);
    $rows = [];
    foreach ($logged as $query) {
      $rows[] = [
        'keys' => $query,
        'langcode' => 'en',
        'searches' => 3,
        'before' => ['count' => 0, 'top' => []],
        'after' => ['count' => 0, 'top' => []],
        'entered' => [],
        'left' => [],
        'change' => 'unchanged',
      ];
    }
    $proposal->setReplay([
      'ran' => $ran,
      'completed' => count($rows),
      'summary' => ['changed' => 0],
      'rows' => $rows,
      'payload_hash' => $proposal->getPayloadHash(),
    ])->save();
    return $proposal;
  }

  /**
   * Returns the keys held in a proposal's stored replay.
   *
   * @return list<string>
   *   The queries.
   */
  protected function replayKeys(int $id): array {
    $proposal = $this->manager->load($id);
    $this->assertInstanceOf(ProposalInterface::class, $proposal);
    return array_column($proposal->getReplay()['rows'] ?? [], 'keys');
  }

  /**
   * Purging the log scrubs replays older than the retention period.
   */
  public function testPurgeScrubsOldReplays(): void {
    $now = $this->container->get('datetime.time')->getRequestTime();
    $this->config('search_api_relevance.settings')->set('logging.retention_days', 1)->save();
    $this->insertLogRows([['search_keys' => 'jane doe order 48213', 'created' => $now - 5 * 86400]]);
    $old = $this->proposalWithReplay('tv', $now - 5 * 86400, ['jane doe order 48213']);
    $recent = $this->proposalWithReplay('telly', $now - 3600, ['desk']);

    $result = $this->container->get(LogPurger::class)->purge(30.0);
    $this->assertSame(1, $result['searches']);
    $this->assertSame(1, $result['replays']);

    $this->assertSame([], $this->replayKeys((int) $old->id()), 'The old replay still holds a purged query.');
    $this->assertSame(['desk'], $this->replayKeys((int) $recent->id()));
    // Counts and the summary stay; the page says why the table is short.
    $replay = $this->manager->load((int) $old->id())?->getReplay();
    $this->assertSame(1, $replay['completed']);
    $this->assertTrue($replay['scrubbed']);
    // The replay still names the payload, so approval is not affected.
    $this->assertTrue($this->manager->load((int) $old->id())?->hasCurrentReplay());
  }

  /**
   * Pending and rejected proposals do not outlive the log's retention.
   *
   * A proposal carries the query a visitor typed, and an AI draft the model's
   * words about it. Once the log no longer holds that query and the proposal
   * is older than the retention period, it is deleted on the same cron pass.
   * Approved proposals became configuration and stay.
   */
  public function testPurgeDeletesExpiredProposals(): void {
    $now = $this->container->get('datetime.time')->getRequestTime();
    $old = $now - 5 * 86400;
    $this->config('search_api_relevance.settings')->set('logging.retention_days', 1)->save();
    $this->insertLogRows([
      ['search_keys' => 'jane doe order 48213', 'created' => $old],
      ['search_keys' => 'desk', 'created' => $now - 3600],
    ]);
    $proposal = function (string $keys, int $created, string $state = ProposalInterface::STATE_PENDING): ProposalInterface {
      $proposal = $this->proposalWithReplay($keys, $created, [$keys]);
      $proposal->set('created', $created)->setState($state)->save();
      return $proposal;
    };
    $expired_pending = $proposal('jane doe order 48213', $old);
    $expired_rejected = $proposal('acme order 77', $old, ProposalInterface::STATE_REJECTED);
    // Still searched within the retention period: the log holds it anyway.
    $still_searched = $proposal('desk', $old);
    // Too new to have outlived anything.
    $fresh = $proposal('northwind lamp', $now - 3600);
    $approved = $proposal('acme sofa', $old, ProposalInterface::STATE_APPROVED);

    $result = $this->container->get(LogPurger::class)->purge(30.0);
    $this->assertSame(2, $result['proposals']);
    $this->assertNull($this->manager->load((int) $expired_pending->id()), 'A pending proposal outlived the retention period.');
    $this->assertNull($this->manager->load((int) $expired_rejected->id()), 'A rejected proposal outlived the retention period.');
    $this->assertNotNull($this->manager->load((int) $still_searched->id()));
    $this->assertNotNull($this->manager->load((int) $fresh->id()));
    $this->assertNotNull($this->manager->load((int) $approved->id()));
  }

  /**
   * Scrubbing visits every proposal over several runs, however many.
   */
  public function testScrubbingIsChunked(): void {
    $now = $this->container->get('datetime.time')->getRequestTime();
    $total = ReplayScrubber::CHUNK + 5;
    for ($i = 0; $i < $total; $i++) {
      $this->proposalWithReplay('q' . $i, $now - 9 * 86400, ['someone typed this']);
    }
    $scrubber = $this->container->get(ReplayScrubber::class);
    $first = $scrubber->scrubOlderThan($now - 86400);
    $this->assertSame(ReplayScrubber::CHUNK, $first);
    $second = $scrubber->scrubOlderThan($now - 86400);
    $this->assertSame(5, $second);
    $this->assertSame(0, $scrubber->scrubOlderThan($now - 86400));
  }

  /**
   * Erasing one person's searches reaches the log, clicks and proposals.
   */
  public function testTargetedErasure(): void {
    $now = $this->container->get('datetime.time')->getRequestTime();
    $this->insertLogRows([
      ['search_keys' => 'jane doe order 48213'],
      ['search_keys' => 'order status jane doe'],
      ['search_keys' => 'desk'],
      ['search_keys' => 'jane doe order 48213', 'index_id' => 'other_index'],
    ]);
    $storage = $this->container->get(LogStorage::class);
    $storage->insertClick(self::INDEX_ID, 'jane doe order 48213', 1, $now);
    $storage->insertClick(self::INDEX_ID, 'desk', 1, $now);

    $about_her = $this->proposalWithReplay('jane doe order 48213', $now, ['desk', 'jane doe order 48213']);
    $elsewhere = $this->proposalWithReplay('tv', $now, ['desk', 'order status jane doe']);
    $clean = $this->proposalWithReplay('telly', $now, ['desk']);

    $deleted = $storage->deleteAll(self::INDEX_ID, 'jane doe');
    $this->assertSame(2, $deleted);
    $this->assertSame(['desk', 'jane doe order 48213'], array_column($this->loggedRows(), 'search_keys'));
    $this->assertSame(1, $storage->count(LogStorage::CLICK_TABLE));

    $result = $this->container->get(ReplayScrubber::class)->scrub('jane doe', self::INDEX_ID);
    // The proposal made for that query is gone; the others lose its rows.
    $this->assertSame(['replays' => 1, 'deleted' => 1, 'approved' => 0], $result);
    $this->assertNull($this->manager->load((int) $about_her->id()));
    $this->assertSame(['desk'], $this->replayKeys((int) $elsewhere->id()));
    $this->assertSame(['desk'], $this->replayKeys((int) $clean->id()));
  }

  /**
   * An approved proposal that carries the query is reported, not deleted.
   */
  public function testApprovedProposalIsReported(): void {
    $proposal = $this->proposalWithReplay('jane doe', $this->container->get('datetime.time')->getRequestTime(), ['jane doe']);
    $this->manager->approve($proposal);
    $result = $this->container->get(ReplayScrubber::class)->scrub('jane doe');
    $this->assertSame(1, $result['approved']);
    $this->assertSame(0, $result['deleted']);
    $this->assertNotNull($this->manager->load((int) $proposal->id()));
    $this->assertSame([], $this->replayKeys((int) $proposal->id()));
  }

  /**
   * Erasure works in chunks, never one unbounded statement.
   */
  public function testChunkedDelete(): void {
    $rows = [];
    for ($i = 0; $i < 25; $i++) {
      $rows[] = ['search_keys' => 'jane doe ' . $i];
    }
    $rows[] = ['search_keys' => 'desk'];
    $this->insertLogRows($rows);
    $storage = $this->container->get(LogStorage::class);
    $this->assertSame(10, $storage->deleteChunk(LogStorage::LOG_TABLE, NULL, 'jane doe', 10));
    $this->assertSame(16, $storage->count());
    $this->assertSame(10, $storage->deleteChunk(LogStorage::LOG_TABLE, NULL, 'jane doe', 10));
    $this->assertSame(5, $storage->deleteChunk(LogStorage::LOG_TABLE, NULL, 'jane doe', 10));
    $this->assertSame(0, $storage->deleteChunk(LogStorage::LOG_TABLE, NULL, 'jane doe', 10));
    $this->assertSame(['desk'], array_column($this->loggedRows(), 'search_keys'));
    // A wildcard typed into the box is text, not a pattern.
    $this->assertSame(0, $storage->deleteChunk(LogStorage::LOG_TABLE, NULL, '%', 10));
    $this->assertSame(1, $storage->count());
  }

  /**
   * Deleting everything empties both tables and the replays.
   */
  public function testDeleteEverything(): void {
    $now = $this->container->get('datetime.time')->getRequestTime();
    $this->insertLogRows([['search_keys' => 'desk'], ['search_keys' => 'lamp']]);
    $storage = $this->container->get(LogStorage::class);
    $storage->insertClick(self::INDEX_ID, 'desk', 1, $now);
    $proposal = $this->proposalWithReplay('tv', $now, ['desk']);
    $this->assertSame(2, $storage->deleteAll());
    $this->container->get(ReplayScrubber::class)->scrub();
    $this->assertSame(0, $storage->count());
    $this->assertSame(0, $storage->count(LogStorage::CLICK_TABLE));
    $this->assertSame([], $this->replayKeys((int) $proposal->id()));
  }

  /**
   * A label taken from the query never carries digits or redaction tokens.
   */
  public function testApprovalLabelsAreNeutral(): void {
    $now = $this->container->get('datetime.time')->getRequestTime();
    $proposal = $this->proposalWithReplay('order 48213', $now, []);
    $entity = $this->manager->approve($proposal);
    $this->assertSame('Proposal ' . $proposal->id(), $entity->label());
    $this->assertSame('proposal_' . $proposal->id(), $entity->id());

    $plain = $this->proposalWithReplay('television', $now, []);
    $this->assertSame('television', $this->manager->approve($plain)->label());

    // A label an administrator chose is theirs.
    $chosen = $this->manager->create(self::INDEX_ID, ProposalInterface::TYPE_SYNONYM, 'tv 2', [
      'label' => 'Seating 2026',
      'type' => 'one_way',
      'terms' => ['tv 2'],
      'expansions' => ['television'],
    ], ProposalInterface::SOURCE_MANUAL);
    $this->manager->replay($chosen);
    $this->assertSame('Seating 2026', $this->manager->approve($chosen)->label());
  }

}
