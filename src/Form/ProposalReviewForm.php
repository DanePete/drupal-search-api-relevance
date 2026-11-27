<?php

declare(strict_types=1);

namespace Drupal\search_api_relevance\Form;

use Drupal\Core\Datetime\DateFormatterInterface;
use Drupal\Core\Form\FormBase;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\Core\Url;
use Drupal\search_api_relevance\Entity\ProposalInterface;
use Drupal\search_api_relevance\Entity\SynonymSetInterface;
use Drupal\search_api_relevance\Entity\RelevanceRuleInterface;
use Drupal\search_api_relevance\Language\QueryLanguageResolver;
use Drupal\search_api_relevance\Proposal\ProposalManager;
use Drupal\search_api_relevance\ProposalListBuilder;
use Drupal\search_api_relevance\Replay\ReplayReport;
use Drupal\search_api_relevance\Tuning\TuningValidator;

/**
 * Shows a proposal with its replay, and replays, approves or rejects it.
 */
final class ProposalReviewForm extends FormBase {

  /**
   * Replay rows shown on the page.
   */
  public const ROWS_SHOWN = 50;

  /**
   * The longest a replay started from this page may run, in seconds.
   *
   * Most gateways and CDNs give up on a request after 30 to 60 seconds, and
   * the time budget is only checked between queries, so a longer one would
   * end in a gateway error with the replay half done. Drush has no such
   * limit and honors the configured budget.
   */
  public const REPLAY_SECONDS = 25;

  public function __construct(
    protected ProposalManager $proposalManager,
    protected TuningValidator $validator,
    protected DateFormatterInterface $dateFormatter,
    protected QueryLanguageResolver $languageResolver,
  ) {}

  /**
   * {@inheritdoc}
   */
  public function getFormId(): string {
    return 'search_api_relevance_proposal_review';
  }

  /**
   * {@inheritdoc}
   *
   * @param array<string, mixed> $form
   *   The form.
   * @param \Drupal\Core\Form\FormStateInterface $form_state
   *   The form state.
   * @param \Drupal\search_api_relevance\Entity\ProposalInterface|null $search_api_relevance_proposal
   *   The proposal from the route.
   *
   * @return array<string, mixed>
   *   The form.
   */
  public function buildForm(array $form, FormStateInterface $form_state, ?ProposalInterface $search_api_relevance_proposal = NULL): array {
    if (!$search_api_relevance_proposal) {
      return $form;
    }
    $proposal = $search_api_relevance_proposal;
    $form_state->set('proposal_id', $proposal->id());
    // What the reviewer is shown, named once: approval is refused if the
    // change or its replay is replaced before the button is pressed.
    // In the page itself, not the form state: the form is rebuilt when it is
    // submitted, and a rebuilt token would always match.
    $form['review_token'] = ['#type' => 'hidden', '#default_value' => $proposal->getReviewToken()];
    $form['#cache']['max-age'] = 0;
    $form['#attached']['library'][] = 'search_api_relevance/admin';
    $pending = $proposal->getState() === ProposalInterface::STATE_PENDING;
    $is_admin = $this->currentUser()->hasPermission('administer search api relevance');

    $form['details'] = [
      '#theme' => 'item_list',
      '#title' => $this->t('Proposal'),
      '#items' => [
        $this->t('State: @state', ['@state' => ProposalListBuilder::stateLabel($proposal->getState())]),
        $this->t('Index: @index', ['@index' => $this->validator->loadIndex($proposal->getIndexId())?->label() ?? $proposal->getIndexId()]),
        $this->t('Query: @keys', ['@keys' => $proposal->getSearchKeys()]),
        $this->t('Source: @source', [
          '@source' => $proposal->getSource() === ProposalInterface::SOURCE_AI ? $this->t('drafted by AI, not yet checked by a person') : $this->t('entered by a person'),
        ]),
        $this->t('Proposed: @date', [
          '@date' => $this->dateFormatter->format((int) $proposal->get('created')->value, 'short'),
        ]),
      ],
    ];
    if ($proposal->getReviewedTime() > 0) {
      $reviewer = $proposal->getReviewerId() > 0 ? $proposal->get('reviewed_by')->entity : NULL;
      $form['details']['#items'][] = $this->t('@state by @who on @date', [
        '@state' => ProposalListBuilder::stateLabel($proposal->getState()),
        '@who' => $reviewer instanceof AccountInterface ? $reviewer->getDisplayName() : $this->t('Drush or cron'),
        '@date' => $this->dateFormatter->format($proposal->getReviewedTime(), 'short'),
      ]);
    }
    if ($proposal->getRationale() !== '') {
      $form['rationale'] = [
        '#type' => 'details',
        '#title' => $this->t('Rationale'),
        '#open' => TRUE,
        'text' => ['#plain_text' => $proposal->getRationale()],
      ];
    }
    $form['change'] = [
      '#type' => 'details',
      '#title' => $this->t('Proposed change'),
      '#open' => TRUE,
      'list' => $this->describePayload($proposal),
    ];
    if ($proposal->getResultEntityId() !== '') {
      $form['result'] = [
        '#type' => 'html_tag',
        '#tag' => 'p',
        '#value' => $this->t('Approval saved the configuration %id.', ['%id' => $proposal->getResultEntityId()]),
      ];
    }

    // A change the index cannot apply would replay as "nothing changed".
    $missing = $pending ? $this->proposalManager->missingProcessor($proposal) : NULL;
    if ($missing !== NULL) {
      $index = $this->validator->loadIndex($proposal->getIndexId());
      $form['processor_missing'] = [
        '#type' => 'container',
        '#attributes' => [
          'class' => ['messages', 'messages--warning'],
          'id' => 'search-api-relevance-processor-missing',
        ],
        'text' => [
          '#markup' => $this->t('The %index index does not have the "@processor" processor enabled, so this change cannot affect any search there, and a replay could only show that nothing changed. <a href=":url">Enable it on the index\'s Processors tab</a>, then replay.', [
            '%index' => (string) $index?->label(),
            '@processor' => $missing,
            ':url' => $index ? $index->toUrl('processors')->toString() : '',
          ]),
        ],
      ];
    }

    $form['replay'] = [
      '#type' => 'details',
      '#title' => $this->t('Replay'),
      '#open' => TRUE,
    ] + $this->describeReplay($proposal);

    $form['actions'] = ['#type' => 'actions'];
    if ($pending) {
      $limits = $this->config('search_api_relevance.settings');
      $form['actions']['replay'] = [
        '#type' => 'submit',
        '#value' => $proposal->getReplay() ? $this->t('Replay again') : $this->t('Run replay'),
        '#submit' => ['::replay'],
        '#disabled' => $missing !== NULL,
        '#attributes' => ['aria-describedby' => $missing !== NULL ? 'search-api-relevance-processor-missing search-api-relevance-replay-help' : 'search-api-relevance-replay-help'],
      ];
      $form['actions']['replay_help'] = [
        '#type' => 'html_tag',
        '#tag' => 'p',
        '#value' => $this->t('A replay runs up to @queries logged searches twice on the live index and stops after @seconds seconds at most.', [
          '@queries' => (int) $limits->get('replay.query_limit'),
          '@seconds' => min(self::REPLAY_SECONDS, (int) $limits->get('replay.time_limit')),
        ]),
        '#attributes' => ['id' => 'search-api-relevance-replay-help'],
      ];
      if ($is_admin) {
        $current = $proposal->hasCurrentReplay();
        $form['actions']['approve'] = [
          '#type' => 'submit',
          '#value' => $this->t('Approve and apply'),
          '#button_type' => 'primary',
          '#submit' => ['::approve'],
          '#disabled' => !$current || $missing !== NULL,
          '#attributes' => $current ? [] : ['aria-describedby' => 'search-api-relevance-approve-help'],
        ];
        if (!$current) {
          $form['actions']['approve_help'] = [
            '#type' => 'html_tag',
            '#tag' => 'p',
            '#value' => $this->t('Approval needs a replay of the change as it stands now.'),
            '#attributes' => ['id' => 'search-api-relevance-approve-help'],
          ];
        }
        $form['actions']['reject'] = [
          '#type' => 'submit',
          '#value' => $this->t('Reject'),
          '#submit' => ['::reject'],
        ];
      }
    }
    return $form;
  }

  /**
   * Submit handler: replays the proposal.
   *
   * @param array<mixed> $form
   *   The form.
   * @param \Drupal\Core\Form\FormStateInterface $form_state
   *   The form state.
   */
  public function replay(array &$form, FormStateInterface $form_state): void {
    $proposal = $this->proposal($form_state);
    try {
      $report = $this->proposalManager->replay($proposal, [
        'time_limit' => min(self::REPLAY_SECONDS, (int) $this->config('search_api_relevance.settings')->get('replay.time_limit')),
      ]);
      $this->messenger()->addStatus($this->t('Replayed @done of @total queries in @seconds seconds; @changed changed.', [
        '@done' => $report['completed'],
        '@total' => $report['requested'],
        '@seconds' => $report['elapsed'],
        '@changed' => $report['summary']['changed'],
      ]));
      if (!empty($report['truncated'])) {
        $this->messenger()->addWarning($this->t('The replay stopped at its time budget; the remaining queries were not replayed.'));
      }
    }
    catch (\InvalidArgumentException $e) {
      $this->messenger()->addError($this->t('The replay could not run: @message', ['@message' => $e->getMessage()]));
    }
    $form_state->setRedirectUrl($proposal->toUrl());
  }

  /**
   * Submit handler: approves the proposal.
   *
   * @param array<mixed> $form
   *   The form.
   * @param \Drupal\Core\Form\FormStateInterface $form_state
   *   The form state.
   */
  public function approve(array &$form, FormStateInterface $form_state): void {
    $proposal = $this->proposal($form_state);
    if (!$this->currentUser()->hasPermission('administer search api relevance')) {
      $this->messenger()->addError($this->t('You may not approve proposals.'));
      return;
    }
    try {
      $entity = $this->proposalManager->approve($proposal, (string) $form_state->getValue('review_token'));
      $this->messenger()->addStatus($this->t('Approved. %label is now live.', ['%label' => $entity->label()]));
      $this->messenger()->addStatus($this->t('Approving changed active configuration. Export it, or a later configuration import will remove it.'));
      $form_state->setRedirectUrl($entity->toUrl('edit-form'));
    }
    catch (\LogicException | \InvalidArgumentException $e) {
      $this->messenger()->addError($e->getMessage());
      $form_state->setRedirectUrl($proposal->toUrl());
    }
  }

  /**
   * Submit handler: rejects the proposal.
   *
   * @param array<mixed> $form
   *   The form.
   * @param \Drupal\Core\Form\FormStateInterface $form_state
   *   The form state.
   */
  public function reject(array &$form, FormStateInterface $form_state): void {
    $proposal = $this->proposal($form_state);
    if (!$this->currentUser()->hasPermission('administer search api relevance')) {
      $this->messenger()->addError($this->t('You may not reject proposals.'));
      return;
    }
    try {
      $this->proposalManager->reject($proposal);
      $this->messenger()->addStatus($this->t('Rejected. The same query will not be proposed again automatically.'));
    }
    catch (\LogicException $e) {
      $this->messenger()->addError($e->getMessage());
    }
    $form_state->setRedirectUrl($proposal->toUrl('collection'));
  }

  /**
   * {@inheritdoc}
   *
   * @param array<mixed> $form
   *   The form.
   * @param \Drupal\Core\Form\FormStateInterface $form_state
   *   The form state.
   */
  public function submitForm(array &$form, FormStateInterface $form_state): void {
    // Every button has its own handler.
  }

  /**
   * Reloads the proposal, so a stale form never acts on stale data.
   */
  protected function proposal(FormStateInterface $form_state): ProposalInterface {
    $proposal = $this->proposalManager->load((int) $form_state->get('proposal_id'));
    if (!$proposal) {
      throw new \RuntimeException('The proposal no longer exists.');
    }
    return $proposal;
  }

  /**
   * Describes the proposed values.
   *
   * @return array<string, mixed>
   *   A render array.
   */
  protected function describePayload(ProposalInterface $proposal): array {
    $payload = $this->proposalManager->cleanPayload($proposal->getProposalType(), $proposal->getPayload());
    $items = [];
    if ($payload['target'] !== NULL) {
      $items[] = $this->t('Updates the existing configuration %id', ['%id' => $payload['target']]);
    }
    if ($proposal->getProposalType() === ProposalInterface::TYPE_RULE) {
      $index = $this->validator->loadIndex($proposal->getIndexId());
      $labels = $index ? $this->validator->itemLabels($index, array_merge($payload['pins'], array_column($payload['boosts'], 'item_id'), $payload['hidden']), $this->currentUser()) : [];
      $items[] = $this->t('Applies when the query @match one of: @triggers', [
        '@match' => $payload['match'] === RelevanceRuleInterface::MATCH_CONTAINS ? $this->t('contains') : $this->t('is exactly'),
        '@triggers' => implode('; ', $payload['triggers']),
      ]);
      foreach ($payload['pins'] as $position => $item_id) {
        $items[] = $this->t('Pin at position @position: @label', [
          '@position' => $position + 1,
          '@label' => $this->itemText($item_id, $labels),
        ]);
      }
      foreach ($payload['hidden'] as $item_id) {
        $items[] = $this->t('Hide @label', ['@label' => $this->itemText($item_id, $labels)]);
      }
      foreach ($payload['boosts'] as $boost) {
        $items[] = $this->t('Multiply the score of @label by @factor', [
          '@label' => $this->itemText($boost['item_id'], $labels),
          '@factor' => $boost['factor'],
        ]);
      }
      return ['#theme' => 'item_list', '#items' => $items];
    }
    if ($payload['language'] !== '') {
      $items[] = $this->t('Applies to searches in @language only', [
        '@language' => $this->languageResolver->options()[$payload['language']] ?? $payload['language'],
      ]);
    }
    if ($payload['type'] === SynonymSetInterface::TYPE_ONE_WAY) {
      $items[] = $this->t('A search for @terms also finds @expansions', [
        '@terms' => implode(', ', $payload['terms']),
        '@expansions' => implode(', ', $payload['expansions']),
      ]);
    }
    else {
      $items[] = $this->t('These terms find each other: @terms', ['@terms' => implode(', ', $payload['terms'])]);
    }
    return ['#theme' => 'item_list', '#items' => $items];
  }

  /**
   * Describes the stored replay report.
   *
   * @return array<string, mixed>
   *   Render array children.
   */
  protected function describeReplay(ProposalInterface $proposal): array {
    $report = $proposal->getReplay();
    if ($report === []) {
      return [
        'none' => [
          '#type' => 'html_tag',
          '#tag' => 'p',
          '#value' => $this->t('Not replayed yet. A replay runs the most searched logged queries on the live index with and without this change, as the role set for replays (anonymous unless changed), and compares the results.'),
        ],
      ];
    }
    $build = [];
    if (!$proposal->hasCurrentReplay()) {
      $build['stale'] = [
        '#type' => 'html_tag',
        '#tag' => 'p',
        '#value' => $this->t('The change was edited after this replay; replay it again before approving.'),
        '#attributes' => ['class' => ['messages', 'messages--warning']],
      ];
    }
    $summary = $report['summary'] ?? [];
    $build['stats'] = [
      '#theme' => 'search_api_relevance_stats',
      '#stats' => [
        ['label' => $this->t('Now find results'), 'value' => (int) ($summary['gained'] ?? 0)],
        ['label' => $this->t('Now find nothing'), 'value' => (int) ($summary['lost'] ?? 0)],
        [
          'label' => $this->t('Other changes'),
          'value' => max(0, (int) ($summary['changed'] ?? 0) - (int) ($summary['gained'] ?? 0) - (int) ($summary['lost'] ?? 0)),
        ],
        ['label' => $this->t('Queries replayed'), 'value' => (int) ($report['completed'] ?? 0)],
      ],
    ];
    $build['summary'] = [
      '#theme' => 'item_list',
      '#items' => [
        $this->t('Replayed @done of @total queries in @seconds s on @date', [
          '@done' => (int) ($report['completed'] ?? 0),
          '@total' => (int) ($report['requested'] ?? 0),
          '@seconds' => (float) ($report['elapsed'] ?? 0),
          '@date' => $this->dateFormatter->format((int) ($report['ran'] ?? 0), 'short'),
        ]),
        $this->t('Queries changed: @count', ['@count' => (int) ($summary['changed'] ?? 0)]),
        $this->t('Found nothing before, find results now: @count', ['@count' => (int) ($summary['gained'] ?? 0)]),
        $this->t('Found results before, find nothing now: @count', ['@count' => (int) ($summary['lost'] ?? 0)]),
        $this->t('More results: @up; fewer results: @down; same results reordered: @reordered', [
          '@up' => (int) ($summary['count_up'] ?? 0),
          '@down' => (int) ($summary['count_down'] ?? 0),
          '@reordered' => (int) ($summary['reordered'] ?? 0),
        ]),
        !empty($report['truncated']) ? $this->t('Stopped at the time budget of @seconds s.', [
          '@seconds' => (int) ($report['time_limit'] ?? 0),
        ]) : $this->t('Every selected query was replayed.'),
      ],
    ];

    if (isset($report['visible_items']) && (int) $report['visible_items'] === 0) {
      $build['blind'] = [
        '#type' => 'html_tag',
        '#tag' => 'p',
        '#value' => $this->t('The audience this replay ran as could see no items on the index, so it compared nothing and cannot be approved. Choose a role that can see content under Replay in the <a href=":url">settings</a>, then replay again.', [
          ':url' => Url::fromRoute('search_api_relevance.settings')->toString(),
        ]),
        '#attributes' => ['class' => ['messages', 'messages--error']],
      ];
    }
    // The counts above are aggregates; the table lists what visitors typed,
    // which only people allowed to read the search reports may see.
    if (!$this->currentUser()->hasPermission('view search api relevance reports') && !$this->currentUser()->hasPermission('administer search api relevance')) {
      $build['rows_hidden'] = [
        '#type' => 'html_tag',
        '#tag' => 'p',
        '#value' => $this->t('The replayed queries are listed for people with the "View search relevance reports" permission.'),
      ];
      return $build;
    }
    if (!empty($report['scrubbed'])) {
      $build['scrubbed'] = [
        '#type' => 'html_tag',
        '#tag' => 'p',
        '#value' => $this->t('The query text of this replay was removed after the retention period, or on request. The counts above stay; replay again to see current queries.'),
      ];
    }
    $rows_data = array_slice((array) ($report['rows'] ?? []), 0, self::ROWS_SHOWN);
    $ids = [];
    foreach ($rows_data as $row) {
      $ids = array_merge($ids, (array) ($row['entered'] ?? []), (array) ($row['left'] ?? []));
    }
    $index = $this->validator->loadIndex($proposal->getIndexId());
    $labels = $index && $ids ? $this->validator->itemLabels($index, $ids, $this->currentUser()) : [];

    $rows = [];
    foreach ($rows_data as $row) {
      $langcode = (string) ($row['langcode'] ?? '');
      $rows[] = [
        $langcode !== '' && $this->languageResolver->isMultilingual() ? $row['keys'] . ' (' . $langcode . ')' : (string) $row['keys'],
        (string) (int) $row['searches'],
        (string) (int) $row['before']['count'],
        (string) (int) $row['after']['count'],
        $this->changeLabel((string) $row['change'], (string) ($row['error'] ?? '')),
        implode('; ', array_map(fn (string $id): string => $this->itemText($id, $labels), (array) $row['entered'])),
        implode('; ', array_map(fn (string $id): string => $this->itemText($id, $labels), (array) $row['left'])),
      ];
    }
    $caption = $this->t('Per query, changed queries first (top @top results compared)', [
      '@top' => (int) ($report['results_compared'] ?? 10),
    ]);
    $build['table'] = [
      '#type' => 'container',
      '#attributes' => [
        'class' => ['search-api-relevance-scroll'],
        'tabindex' => '0',
        'role' => 'region',
        'aria-label' => (string) $caption,
      ],
    ];
    $build['table']['table'] = [
      '#type' => 'table',
      '#caption' => $caption,
      '#header' => [
        $this->t('Query'),
        $this->t('Searches'),
        $this->t('Results before'),
        $this->t('Results after'),
        $this->t('Effect'),
        $this->t('New in top results'),
        $this->t('Gone from top results'),
      ],
      '#rows' => $rows,
      '#empty' => $this->t('There were no logged queries to replay.'),
    ];
    return $build;
  }

  /**
   * Returns the words for a replay change category.
   */
  protected function changeLabel(string $change, string $error): \Stringable {
    // Left as markup: the table escapes strings, and this one is already
    // escaped, so casting it would show "&amp;" for every "&".
    return match ($change) {
      ReplayReport::GAINED => $this->t('Now finds results'),
      ReplayReport::LOST => $this->t('Now finds nothing'),
      ReplayReport::CHANGED => $this->t('Results changed'),
      ReplayReport::FAILED => $this->t('Failed: @error', ['@error' => $error]),
      default => $this->t('No change'),
    };
  }

  /**
   * Returns "label (id)" for an item, or the bare ID.
   *
   * @param string $item_id
   *   The item ID.
   * @param array<string, string> $labels
   *   Known labels.
   */
  protected function itemText(string $item_id, array $labels): string {
    return isset($labels[$item_id]) ? $labels[$item_id] . ' (' . $item_id . ')' : $item_id;
  }

}
