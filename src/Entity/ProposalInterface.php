<?php

declare(strict_types=1);

namespace Drupal\search_api_relevance\Entity;

use Drupal\Core\Entity\ContentEntityInterface;
use Drupal\Core\Entity\EntityChangedInterface;

/**
 * A suggested tuning change waiting for a person to replay and approve it.
 *
 * Proposals are content, not configuration: they are created at runtime on
 * production (often by a model) and must never ride along in a config
 * export. Approving one creates or updates the real config entity.
 */
interface ProposalInterface extends ContentEntityInterface, EntityChangedInterface {

  public const TYPE_SYNONYM = 'synonym';

  public const TYPE_RULE = 'rule';

  public const STATE_PENDING = 'pending';

  public const STATE_APPROVED = 'approved';

  public const STATE_REJECTED = 'rejected';

  public const SOURCE_MANUAL = 'manual';

  public const SOURCE_AI = 'ai';

  /**
   * Returns the search index ID.
   */
  public function getIndexId(): string;

  /**
   * Returns TYPE_SYNONYM or TYPE_RULE.
   */
  public function getProposalType(): string;

  /**
   * Returns the normalized query this proposal addresses.
   */
  public function getSearchKeys(): string;

  /**
   * Returns the proposed values of the config entity.
   *
   * @return array<string, mixed>
   *   The payload.
   */
  public function getPayload(): array;

  /**
   * Sets the proposed values.
   *
   * @param array<string, mixed> $payload
   *   The payload.
   *
   * @return $this
   */
  public function setPayload(array $payload): static;

  /**
   * Returns a hash identifying exactly what would be approved.
   */
  public function getPayloadHash(): string;

  /**
   * Returns STATE_PENDING, STATE_APPROVED or STATE_REJECTED.
   */
  public function getState(): string;

  /**
   * Sets the state.
   *
   * @return $this
   */
  public function setState(string $state): static;

  /**
   * Returns SOURCE_MANUAL or SOURCE_AI.
   */
  public function getSource(): string;

  /**
   * Returns the reasoning shown to reviewers.
   */
  public function getRationale(): string;

  /**
   * Returns the stored result of the last replay.
   *
   * @return array<string, mixed>
   *   The replay report as an array, or an empty array.
   */
  public function getReplay(): array;

  /**
   * Stores a replay report.
   *
   * @param array<string, mixed> $replay
   *   The report, including the payload hash it was run for.
   *
   * @return $this
   */
  public function setReplay(array $replay): static;

  /**
   * Whether the stored replay was run on the current payload.
   */
  public function hasCurrentReplay(): bool;

  /**
   * Returns the ID of the config entity created on approval.
   */
  public function getResultEntityId(): string;

  /**
   * Sets the ID of the config entity created on approval.
   *
   * @return $this
   */
  public function setResultEntityId(string $id): static;

  /**
   * Returns a token naming the exact change and replay a reviewer was shown.
   *
   * It changes whenever the payload, the replay or its result changes, so
   * an approval that carries the token it was built with can be refused when
   * anything moved in between.
   */
  public function getReviewToken(): string;

  /**
   * Removes the logged query text from the stored replay.
   *
   * Counts and the summary stay; the rows (which hold queries other
   * visitors typed) go.
   *
   * @param string|null $containing
   *   When given, only rows whose query contains this normalized text go,
   *   whatever their age.
   * @param int|null $before
   *   When given, only replays run before this time are scrubbed.
   *
   * @return bool
   *   Whether the replay was changed.
   */
  public function scrubReplay(?string $containing = NULL, ?int $before = NULL): bool;

  /**
   * Returns the ID of the user who approved or rejected it, 0 for none.
   */
  public function getReviewerId(): int;

  /**
   * Returns when it was approved or rejected, 0 while pending.
   */
  public function getReviewedTime(): int;

  /**
   * Records who approved or rejected it, and when.
   */
  public function setReviewed(int $uid, int $time): static;

}
