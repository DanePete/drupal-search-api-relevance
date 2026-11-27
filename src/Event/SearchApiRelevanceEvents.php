<?php

declare(strict_types=1);

namespace Drupal\search_api_relevance\Event;

/**
 * Events dispatched by Search API Relevance.
 */
final class SearchApiRelevanceEvents {

  /**
   * Dispatched before a search is added to the log.
   *
   * Subscribers can change the stored keys (for example to add a redaction
   * the patterns cannot express) or skip the entry.
   *
   * @Event
   *
   * @see \Drupal\search_api_relevance\Event\QueryLogEvent
   */
  public const QUERY_LOG = 'search_api_relevance.query_log';

  /**
   * Dispatched after a proposal has been approved and applied.
   *
   * @Event
   *
   * @see \Drupal\search_api_relevance\Event\ProposalApprovedEvent
   */
  public const PROPOSAL_APPROVED = 'search_api_relevance.proposal_approved';

}
