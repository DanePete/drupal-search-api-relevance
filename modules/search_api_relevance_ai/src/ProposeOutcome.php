<?php

declare(strict_types=1);

namespace Drupal\search_api_relevance_ai;

use Drupal\search_api_relevance\Entity\ProposalInterface;

/**
 * What asking the model for one query led to.
 */
final class ProposeOutcome {

  /**
   * A proposal was created.
   */
  public const CREATED = 'created';

  /**
   * A pending or rejected proposal for this query already exists.
   */
  public const EXISTS = 'exists';

  /**
   * The model suggested nothing that finds results.
   */
  public const NOTHING_VERIFIED = 'nothing_verified';

  /**
   * The model's reply could not be read.
   */
  public const UNREADABLE = 'unreadable';

  /**
   * No provider is configured or the call failed.
   */
  public const FAILED = 'failed';

  /**
   * The same query was already sent recently and led nowhere.
   */
  public const TRIED = 'tried';

  /**
   * Constructs a ProposeOutcome.
   *
   * @param string $status
   *   One of the constants.
   * @param string $keys
   *   The query.
   * @param \Drupal\search_api_relevance\Entity\ProposalInterface|null $proposal
   *   The created or existing proposal.
   * @param array<string, int> $tried
   *   Result counts of every suggested term, keyed by term.
   * @param string $message
   *   A short explanation for failures, without query text.
   * @param bool $called
   *   Whether a request was sent to the provider, which is what costs money.
   */
  public function __construct(
    public readonly string $status,
    public readonly string $keys,
    public readonly ?ProposalInterface $proposal = NULL,
    public readonly array $tried = [],
    public readonly string $message = '',
    public readonly bool $called = FALSE,
  ) {}

}
