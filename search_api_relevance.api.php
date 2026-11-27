<?php

/**
 * @file
 * Hooks and events provided by Search API Relevance.
 *
 * Events (subscribe with a Symfony event subscriber):
 * - \Drupal\search_api_relevance\Event\SearchApiRelevanceEvents::QUERY_LOG
 *   (\Drupal\search_api_relevance\Event\QueryLogEvent): before a search is
 *   added to the log. Change the stored keys, for example to apply a
 *   redaction a regular expression cannot express, or skip the entry.
 * - \Drupal\search_api_relevance\Event\SearchApiRelevanceEvents::PROPOSAL_APPROVED
 *   (\Drupal\search_api_relevance\Event\ProposalApprovedEvent): after an
 *   approved proposal saved its synonym set or rule, for example to export
 *   configuration or notify a channel.
 *
 * Query options and tags (set them on your own Search API queries):
 * - \Drupal\search_api_relevance\QueryOptions::SKIP_LOG: keep a query out of
 *   the analytics.
 * - \Drupal\search_api_relevance\QueryOptions::DISABLE_SYNONYMS and
 *   ::DISABLE_RULES: switch tuning off for one query.
 * - \Drupal\search_api_relevance\QueryOptions::LANGCODE: the language whose
 *   synonym sets apply, for a query that neither sets its languages nor
 *   filters on the language field.
 * - \Drupal\search_api_relevance\QueryOptions::REPLAY_TAG (a query tag) and
 *   the search ID \Drupal\search_api_relevance\Replay\ReplayRunner::SEARCH_ID:
 *   carried by the searches a proposal replay runs on the index. A replay
 *   run through a Views display keeps that display's own search ID and carries
 *   the tag. Other modules that count searches (analytics, rate limiting,
 *   Solr query logs read by humans) should skip queries with the tag, or a
 *   replay of 500 queries counts as 1,000 visitor searches.
 */

declare(strict_types=1);

/**
 * @addtogroup hooks
 * @{
 */

/**
 * Alters the operations offered for a query in the zero-result report.
 *
 * @param array<string, array<string, mixed>> $operations
 *   Operation links, each with 'title' and 'url' (a \Drupal\Core\Url), as
 *   used by the 'operations' render element.
 * @param string|null $index_id
 *   The index the report is filtered to, or the only index; NULL when the
 *   report spans several indexes.
 * @param array{keys: string, langcode: string} $context
 *   The redacted, normalized query and the language it was searched in.
 */
function hook_search_api_relevance_query_operations_alter(array &$operations, ?string $index_id, array $context): void {
  if ($index_id !== NULL) {
    $operations['acme_ticket'] = [
      'title' => t('Open a content ticket'),
      'url' => \Drupal\Core\Url::fromUri('https://tickets.example.test/new', ['query' => ['q' => $context['keys']]]),
    ];
  }
}

/**
 * @} End of "addtogroup hooks".
 */
