<?php

declare(strict_types=1);

namespace Drupal\search_api_relevance\Proposal;

use Drupal\Core\Entity\EntityStorageInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\State\StateInterface;
use Drupal\search_api_relevance\Entity\ProposalInterface;
use Drupal\search_api_relevance\Logging\LogStorage;

/**
 * Removes logged query text from the replays stored on proposals.
 *
 * A replay lists up to 500 queries visitors typed, and a proposal is kept
 * after approval or rejection. Without this, the retention period would
 * apply to the log but not to the copies of it, and an erasure request would
 * leave the person's query behind in the proposals.
 */
final class ReplayScrubber {

  /**
   * Proposals looked at per call of scrubOlderThan().
   */
  public const CHUNK = 100;

  /**
   * The state key holding the last proposal ID scrubOlderThan() reached.
   */
  public const CURSOR = 'search_api_relevance.scrub_cursor';

  public function __construct(
    protected EntityTypeManagerInterface $entityTypeManager,
    protected StateInterface $state,
    protected LogStorage $logStorage,
  ) {}

  /**
   * Scrubs replays run before a time, one chunk of proposals at a time.
   *
   * Called on every purge, so the whole set is covered over a few cron runs
   * however many proposals there are.
   *
   * @param int $before
   *   Replays run before this timestamp lose their rows.
   *
   * @return int
   *   The number of replays scrubbed.
   */
  public function scrubOlderThan(int $before): int {
    return $this->walk($before, FALSE)['replays'];
  }

  /**
   * Applies the retention period to one chunk of proposals.
   *
   * Replays run before the cut-off lose their rows, as scrubOlderThan() does.
   * A pending or rejected proposal goes entirely once it is older than the
   * cut-off and the log holds no search for its query since then: its query
   * is a visitor's words (and an AI draft's rationale the model's words about
   * them), and it must not outlive the log it came from. A proposal whose
   * query is still being searched stays, since the log holds the same text.
   * Approved proposals became configuration and stay.
   *
   * @param int $before
   *   The retention cut-off.
   *
   * @return array{replays: int, deleted: int}
   *   Replays scrubbed and proposals deleted.
   */
  public function expire(int $before): array {
    return $this->walk($before, TRUE);
  }

  /**
   * Walks one chunk of proposals from the cursor.
   *
   * @return array{replays: int, deleted: int}
   *   Replays scrubbed and proposals deleted.
   */
  private function walk(int $before, bool $delete_expired): array {
    $storage = $this->storage();
    $cursor = (int) $this->state->get(self::CURSOR, 0);
    $ids = $storage->getQuery()
      ->accessCheck(FALSE)
      ->condition('id', $cursor, '>')
      ->sort('id')
      ->range(0, self::CHUNK)
      ->execute();
    // Wrap around once the end is reached.
    $this->state->set(self::CURSOR, count($ids) < self::CHUNK ? 0 : (int) max($ids));
    $result = ['replays' => 0, 'deleted' => 0];
    $expired = [];
    foreach ($storage->loadMultiple($ids) as $proposal) {
      if (!$proposal instanceof ProposalInterface) {
        continue;
      }
      if ($delete_expired && $this->isExpired($proposal, $before)) {
        $expired[] = $proposal;
        continue;
      }
      if ($proposal->scrubReplay(NULL, $before)) {
        $proposal->save();
        $result['replays']++;
      }
    }
    if ($expired !== []) {
      $storage->delete($expired);
      $result['deleted'] = count($expired);
    }
    return $result;
  }

  /**
   * Whether a proposal has outlived the retention period.
   */
  private function isExpired(ProposalInterface $proposal, int $before): bool {
    if ($proposal->getState() === ProposalInterface::STATE_APPROVED) {
      return FALSE;
    }
    if ((int) $proposal->get('created')->value >= $before) {
      return FALSE;
    }
    return !$this->logStorage->hasSearchSince($proposal->getIndexId(), $proposal->getSearchKeys(), $before);
  }

  /**
   * Erases what a search left in proposals.
   *
   * @param string|null $containing
   *   Normalized text; replay rows holding it are removed and pending or
   *   rejected proposals made for such a query are deleted. NULL erases every
   *   replay row.
   * @param string|null $index_id
   *   Limit to the proposals of one index.
   *
   * @return array{replays: int, deleted: int, approved: int}
   *   Replays scrubbed, proposals deleted, and approved proposals that still
   *   carry the query as their own (they became configuration; an
   *   administrator decides about those).
   */
  public function scrub(?string $containing = NULL, ?string $index_id = NULL): array {
    $storage = $this->storage();
    $result = ['replays' => 0, 'deleted' => 0, 'approved' => 0];
    $last = 0;
    do {
      $query = $storage->getQuery()->accessCheck(FALSE)->condition('id', $last, '>')->sort('id')->range(0, self::CHUNK);
      if ($index_id !== NULL) {
        $query->condition('index_id', $index_id);
      }
      $ids = $query->execute();
      $delete = [];
      foreach ($storage->loadMultiple($ids) as $proposal) {
        if (!$proposal instanceof ProposalInterface) {
          continue;
        }
        $last = max($last, (int) $proposal->id());
        $own = $containing !== NULL && str_contains($proposal->getSearchKeys(), $containing);
        if ($own && $proposal->getState() !== ProposalInterface::STATE_APPROVED) {
          $delete[] = $proposal;
          continue;
        }
        if ($own) {
          $result['approved']++;
        }
        if ($proposal->scrubReplay($containing)) {
          $proposal->save();
          $result['replays']++;
        }
      }
      if ($delete !== []) {
        $storage->delete($delete);
        $result['deleted'] += count($delete);
      }
    } while (count($ids) >= self::CHUNK);
    return $result;
  }

  /**
   * Returns the proposal storage.
   */
  private function storage(): EntityStorageInterface {
    return $this->entityTypeManager->getStorage('search_api_relevance_proposal');
  }

}
