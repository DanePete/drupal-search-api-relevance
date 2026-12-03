<?php

declare(strict_types=1);

namespace Drupal\search_api_relevance\Drush\Commands;

use Consolidation\OutputFormatters\StructuredData\RowsOfFields;
use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\search_api_relevance\Entity\ProposalInterface;
use Drupal\search_api_relevance\Logging\LogPurger;
use Drupal\search_api_relevance\Logging\LogStorage;
use Drupal\search_api_relevance\Proposal\ProposalManager;
use Drupal\search_api_relevance\Proposal\ReplayScrubber;
use Drupal\search_api_relevance\Report\ReportFilter;
use Drupal\search_api_relevance\Report\ReportRepository;
use Drupal\search_api_relevance\Text\KeysNormalizer;
use Drush\Attributes as CLI;
use Drush\Commands\AutowireTrait;
use Drush\Commands\DrushCommands;

/**
 * Drush commands for Search API Relevance.
 */
final class SearchApiRelevanceCommands extends DrushCommands {

  use AutowireTrait;

  public function __construct(
    protected ReportRepository $reports,
    protected LogPurger $purger,
    protected LogStorage $storage,
    protected ProposalManager $proposalManager,
    protected EntityTypeManagerInterface $entityTypeManager,
    protected TimeInterface $time,
    protected ReplayScrubber $scrubber,
    protected KeysNormalizer $normalizer,
  ) {
    parent::__construct();
  }

  /**
   * Lists the most frequent or the zero-result queries.
   *
   * @param array{index: string|null, days: int|string, type: string, limit: int|string, format?: string} $options
   *   The command options.
   */
  #[CLI\Command(name: 'search-api-relevance:report', aliases: ['sar-report'])]
  #[CLI\Option(name: 'index', description: 'Limit to one index ID.')]
  #[CLI\Option(name: 'days', description: 'How many days back to look.')]
  #[CLI\Option(name: 'type', description: 'top (most frequent) or zero (found nothing).')]
  #[CLI\Option(name: 'limit', description: 'Rows to show.')]
  #[CLI\FieldLabels(labels: [
    'keys' => 'Query',
    'searches' => 'Searches',
    'zero' => 'Zero-result searches',
    'avg_results' => 'Average results',
    'last_seen' => 'Last searched',
  ])]
  #[CLI\DefaultTableFields(fields: ['keys', 'searches', 'zero', 'avg_results', 'last_seen'])]
  #[CLI\Usage(name: 'drush search-api-relevance:report --type=zero --days=7', description: 'Queries that found nothing last week.')]
  public function report(array $options = ['index' => NULL, 'days' => 30, 'type' => 'top', 'limit' => 20]): RowsOfFields {
    $filter = ReportFilter::lastDays(max(1, (int) $options['days']), $this->time->getRequestTime(), $options['index'] ?: NULL);
    $limit = max(1, min(1000, (int) $options['limit']));
    $rows = [];
    if ($options['type'] === 'zero') {
      foreach ($this->reports->zeroResultQueries($filter, $limit) as $row) {
        $rows[] = [
          'keys' => $row['keys'],
          'searches' => $row['searches'],
          'zero' => $row['zero'],
          'avg_results' => '',
          'last_seen' => date('Y-m-d H:i', $row['last_seen']),
        ];
      }
    }
    else {
      foreach ($this->reports->topQueries($filter, $limit) as $row) {
        $rows[] = [
          'keys' => $row['keys'],
          'searches' => $row['searches'],
          'zero' => (int) round($row['zero_rate'] * $row['searches']),
          'avg_results' => round($row['avg_results'], 1),
          'last_seen' => date('Y-m-d H:i', $row['last_seen']),
        ];
      }
    }
    return new RowsOfFields(array_map(self::spreadsheetSafe(...), $rows));
  }

  /**
   * Keeps a spreadsheet from running a visitor's query as a formula.
   *
   * Anyone can type anything into a search box, including text that starts
   * with = + - or @, which Excel and friends execute when a CSV export is
   * opened. Such cells get a leading apostrophe, the usual neutralizer, in
   * every output format so the table and the CSV read the same.
   *
   * @param array<string, mixed> $row
   *   A report row.
   *
   * @return array<string, mixed>
   *   The row with text cells made safe.
   */
  public static function spreadsheetSafe(array $row): array {
    foreach ($row as $key => $value) {
      if (is_string($value) && preg_match('/^[\s]*[=+\-@\t\r]/u', $value) === 1) {
        $row[$key] = "'" . $value;
      }
    }
    return $row;
  }

  /**
   * Deletes logged searches past retention, or all of them.
   *
   * @param array{all: bool, index: string|null, containing: string|null} $options
   *   The command options.
   */
  #[CLI\Command(name: 'search-api-relevance:purge', aliases: ['sar-purge'])]
  #[CLI\Option(name: 'all', description: 'Delete every logged search and click, not only expired ones.')]
  #[CLI\Option(name: 'index', description: 'With --all or --containing, limit to one index ID.')]
  #[CLI\Option(name: 'containing', description: 'Delete only searches whose text contains this, wherever they are in the log (for an erasure request). Also removes them from proposal replays and deletes pending or rejected proposals made for them.')]
  #[CLI\Usage(name: 'drush search-api-relevance:purge --containing="jane doe"', description: 'Erase every logged search that mentions a name.')]
  #[CLI\Usage(name: 'drush search-api-relevance:purge', description: 'Delete everything older than the retention period.')]
  #[CLI\Usage(name: 'drush search-api-relevance:purge --all --index=content', description: 'Delete every logged search of one index.')]
  public function purge(array $options = ['all' => FALSE, 'index' => NULL, 'containing' => NULL]): int {
    // Folded the way logged keys are (every dash a hyphen), or a name pasted
    // with an en dash would miss the searches it should erase.
    $containing = $this->normalizer->normalizeText($this->normalizer->foldForRedaction((string) ($options['containing'] ?? '')));
    if ($options['all'] || $containing !== '') {
      $index = $options['index'] ?: NULL;
      $deleted = $this->storage->deleteAll($index, $containing === '' ? NULL : $containing);
      $scrubbed = $this->scrubber->scrub($containing === '' ? NULL : $containing, $index);
      $this->io()->success(dt('Deleted @count logged searches, scrubbed @replays proposal replays and deleted @proposals proposals.', [
        '@count' => $deleted,
        '@replays' => $scrubbed['replays'],
        '@proposals' => $scrubbed['deleted'],
      ]));
      if ($scrubbed['approved'] > 0) {
        $this->io()->warning(dt('@count approved proposals still carry the query as their own; they became configuration, review their synonym sets or rules.', ['@count' => $scrubbed['approved']]));
      }
      return self::EXIT_SUCCESS;
    }
    $total = ['searches' => 0, 'clicks' => 0, 'proposals' => 0];
    // A generous budget per pass; loop until the backlog is gone.
    do {
      $result = $this->purger->purge(60.0);
      $total['searches'] += $result['searches'];
      $total['clicks'] += $result['clicks'];
      $total['proposals'] += $result['proposals'];
    } while (!$result['complete']);
    $this->io()->success(dt('Deleted @searches expired searches, @clicks expired clicks and @proposals expired proposals.', [
      '@searches' => $total['searches'],
      '@clicks' => $total['clicks'],
      '@proposals' => $total['proposals'],
    ]));
    return self::EXIT_SUCCESS;
  }

  /**
   * Lists proposals.
   *
   * @param array{state: string, format?: string} $options
   *   The command options.
   */
  #[CLI\Command(name: 'search-api-relevance:proposals', aliases: ['sar-proposals'])]
  #[CLI\Option(name: 'state', description: 'pending, approved, rejected or all.')]
  #[CLI\FieldLabels(labels: [
    'id' => 'ID',
    'index' => 'Index',
    'keys' => 'Query',
    'type' => 'Change',
    'source' => 'Source',
    'state' => 'State',
    'replayed' => 'Current replay',
    'token' => 'Review token',
  ])]
  public function proposals(array $options = ['state' => 'pending']): RowsOfFields {
    $query = $this->entityTypeManager->getStorage('search_api_relevance_proposal')->getQuery()
      ->accessCheck(FALSE)
      ->sort('created', 'DESC')
      ->range(0, 200);
    if ($options['state'] !== 'all') {
      $query->condition('state', $options['state']);
    }
    $rows = [];
    foreach ($this->entityTypeManager->getStorage('search_api_relevance_proposal')->loadMultiple($query->execute()) as $proposal) {
      if (!$proposal instanceof ProposalInterface) {
        continue;
      }
      $rows[] = [
        'id' => $proposal->id(),
        'index' => $proposal->getIndexId(),
        'keys' => $proposal->getSearchKeys(),
        'type' => $proposal->getProposalType(),
        'source' => $proposal->getSource(),
        'state' => $proposal->getState(),
        'replayed' => $proposal->hasCurrentReplay() ? 'yes' : 'no',
        'token' => substr($proposal->getReviewToken(), 0, 16),
      ];
    }
    return new RowsOfFields(array_map(self::spreadsheetSafe(...), $rows));
  }

  /**
   * Replays a proposal against the live index and stores the report.
   *
   * @param string $id
   *   The proposal ID.
   * @param array{limit: int|string|null, time-limit: int|string|null} $options
   *   The command options.
   */
  #[CLI\Command(name: 'search-api-relevance:replay', aliases: ['sar-replay'])]
  #[CLI\Argument(name: 'id', description: 'The proposal ID.')]
  #[CLI\Option(name: 'limit', description: 'Most queries to replay (1-500).')]
  #[CLI\Option(name: 'time-limit', description: 'Time budget in seconds (1-120).')]
  public function replay(string $id, array $options = ['limit' => NULL, 'time-limit' => NULL]): int {
    $proposal = $this->proposalManager->load((int) $id);
    if (!$proposal) {
      $this->logger()->error(dt('There is no proposal @id.', ['@id' => $id]));
      return self::EXIT_FAILURE;
    }
    $overrides = [];
    if ($options['limit'] !== NULL) {
      $overrides['query_limit'] = (int) $options['limit'];
    }
    if ($options['time-limit'] !== NULL) {
      $overrides['time_limit'] = (int) $options['time-limit'];
    }
    try {
      $report = $this->proposalManager->replay($proposal, $overrides);
    }
    catch (\InvalidArgumentException $e) {
      $this->logger()->error($e->getMessage());
      return self::EXIT_FAILURE;
    }
    $summary = $report['summary'];
    $this->io()->writeln(dt('Replayed @done of @total queries in @seconds s@truncated.', [
      '@done' => $report['completed'],
      '@total' => $report['requested'],
      '@seconds' => $report['elapsed'],
      '@truncated' => $report['truncated'] ? dt(' (stopped at the time budget)') : '',
    ]));
    $this->io()->writeln(dt('Changed: @changed. Gained results: @gained. Lost all results: @lost. More results: @up. Fewer: @down.', [
      '@changed' => $summary['changed'],
      '@gained' => $summary['gained'],
      '@lost' => $summary['lost'],
      '@up' => $summary['count_up'],
      '@down' => $summary['count_down'],
    ]));
    foreach (array_slice($report['rows'], 0, 20) as $row) {
      if ($row['change'] === 'unchanged') {
        continue;
      }
      $this->io()->writeln(sprintf('  %-10s %6d -> %-6d %s', $row['change'], $row['before']['count'], $row['after']['count'], $row['keys']));
    }
    return self::EXIT_SUCCESS;
  }

  /**
   * Approves a replayed proposal and applies it.
   *
   * @param string $id
   *   The proposal ID.
   * @param array{token: string|null} $options
   *   The command options.
   */
  #[CLI\Command(name: 'search-api-relevance:approve', aliases: ['sar-approve'])]
  #[CLI\Argument(name: 'id', description: 'The proposal ID.')]
  #[CLI\Option(name: 'token', description: 'The review token (at least 12 characters) from search-api-relevance:proposals or the replay. Approval is refused when the proposal or its replay is no longer the one that token names.')]
  public function approve(string $id, array $options = ['token' => NULL]): int {
    $proposal = $this->proposalManager->load((int) $id);
    if (!$proposal) {
      $this->logger()->error(dt('There is no proposal @id.', ['@id' => $id]));
      return self::EXIT_FAILURE;
    }
    $token = (string) ($options['token'] ?? '');
    if ($token !== '') {
      if (strlen($token) < 12 || !str_starts_with($proposal->getReviewToken(), $token)) {
        $this->logger()->error(dt('The proposal is not the one that token names; it changed, or the token is too short. Look at it again.'));
        return self::EXIT_FAILURE;
      }
      $token = $proposal->getReviewToken();
    }
    try {
      $entity = $this->proposalManager->approve($proposal, $token === '' ? NULL : $token);
    }
    catch (\LogicException | \InvalidArgumentException $e) {
      $this->logger()->error($e->getMessage());
      return self::EXIT_FAILURE;
    }
    $this->io()->success(dt('Approved; saved @id. Export configuration to keep it.', ['@id' => $entity->id()]));
    return self::EXIT_SUCCESS;
  }

  /**
   * Rejects a pending proposal.
   *
   * @param string $id
   *   The proposal ID.
   */
  #[CLI\Command(name: 'search-api-relevance:reject', aliases: ['sar-reject'])]
  #[CLI\Argument(name: 'id', description: 'The proposal ID.')]
  public function reject(string $id): int {
    $proposal = $this->proposalManager->load((int) $id);
    if (!$proposal) {
      $this->logger()->error(dt('There is no proposal @id.', ['@id' => $id]));
      return self::EXIT_FAILURE;
    }
    try {
      $this->proposalManager->reject($proposal);
    }
    catch (\LogicException $e) {
      $this->logger()->error($e->getMessage());
      return self::EXIT_FAILURE;
    }
    $this->io()->success(dt('Rejected proposal @id.', ['@id' => $id]));
    return self::EXIT_SUCCESS;
  }

}
