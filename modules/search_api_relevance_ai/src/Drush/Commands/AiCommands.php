<?php

declare(strict_types=1);

namespace Drupal\search_api_relevance_ai\Drush\Commands;

use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\search_api\IndexInterface;
use Drupal\search_api_relevance_ai\AiSynonymProposer;
use Drupal\search_api_relevance_ai\ProposeOutcome;
use Drush\Attributes as CLI;
use Drush\Commands\AutowireTrait;
use Drush\Commands\DrushCommands;

/**
 * Drush commands for Search API Relevance AI.
 */
final class AiCommands extends DrushCommands {

  use AutowireTrait;

  public function __construct(
    protected AiSynonymProposer $proposer,
    protected EntityTypeManagerInterface $entityTypeManager,
  ) {
    parent::__construct();
  }

  /**
   * Drafts synonym proposals for zero-result queries.
   *
   * @param string $index_id
   *   The index ID.
   * @param array{keys: string|null, langcode: string|null, limit: int|string} $options
   *   The command options.
   */
  #[CLI\Command(name: 'search-api-relevance-ai:propose', aliases: ['sar-ai'])]
  #[CLI\Argument(name: 'index_id', description: 'The search index ID.')]
  #[CLI\Option(name: 'keys', description: 'One query to ask about; otherwise the most frequent zero-result queries without a proposal.')]
  #[CLI\Option(name: 'langcode', description: 'With --keys, the language the query is in.')]
  #[CLI\Option(name: 'limit', description: 'How many zero-result queries (1-50).')]
  #[CLI\Usage(name: 'drush search-api-relevance-ai:propose content --limit=3', description: 'Draft proposals for the three most frequent zero-result queries.')]
  public function propose(string $index_id, array $options = ['keys' => NULL, 'langcode' => NULL, 'limit' => 5]): int {
    $index = $this->entityTypeManager->getStorage('search_api_index')->load($index_id);
    if (!$index instanceof IndexInterface || !$index->status()) {
      $this->logger()->error(dt('There is no enabled index @id.', ['@id' => $index_id]));
      return self::EXIT_FAILURE;
    }
    if ($this->proposer->provider() === NULL) {
      $this->logger()->error(dt('No usable AI chat provider is configured.'));
      return self::EXIT_FAILURE;
    }
    $queries = $options['keys']
      ? [['keys' => (string) $options['keys'], 'langcode' => (string) ($options['langcode'] ?? '')]]
      : $this->proposer->candidates($index, max(1, min(50, (int) $options['limit'])));
    $created = 0;
    foreach ($queries as $query) {
      $keys = $query['keys'];
      $outcome = $this->proposer->propose($index, $keys, (bool) $options['keys'], $query['langcode']);
      $line = match ($outcome->status) {
        ProposeOutcome::CREATED => dt('created proposal @id', ['@id' => $outcome->proposal?->id()]),
        ProposeOutcome::EXISTS => dt('already proposed (@id)', ['@id' => $outcome->proposal?->id()]),
        ProposeOutcome::NOTHING_VERIFIED => dt('no suggestion finds anything'),
        ProposeOutcome::UNREADABLE => dt('unreadable reply'),
        ProposeOutcome::TRIED => dt('tried recently, skipped (use --keys to ask again)'),
        default => $outcome->message,
      };
      $this->io()->writeln(sprintf('%s: %s', $outcome->keys !== '' ? $outcome->keys : $keys, $line));
      $created += $outcome->status === ProposeOutcome::CREATED ? 1 : 0;
    }
    $this->io()->success(dt('Drafted @count proposals; review them before anything changes.', ['@count' => $created]));
    return self::EXIT_SUCCESS;
  }

}
