<?php

declare(strict_types=1);

namespace Drupal\search_api_relevance_ai\Hook;

use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Extension\Requirement\RequirementSeverity;
use Drupal\Core\Hook\Attribute\Hook;
use Drupal\Core\Queue\QueueFactory;
use Drupal\Core\Routing\RouteMatchInterface;
use Drupal\Core\Session\AccountProxyInterface;
use Drupal\Core\StringTranslation\StringTranslationTrait;
use Drupal\Core\Url;
use Drupal\search_api_relevance\Logging\LogPolicy;
use Drupal\search_api_relevance_ai\AiSynonymProposer;
use Drupal\search_api_relevance_ai\Plugin\QueueWorker\ProposeQueueWorker;

/**
 * Hook implementations for Search API Relevance AI.
 */
final class AiHooks {

  use StringTranslationTrait;

  public function __construct(
    protected ConfigFactoryInterface $configFactory,
    protected EntityTypeManagerInterface $entityTypeManager,
    protected QueueFactory $queueFactory,
    protected AiSynonymProposer $proposer,
    protected AccountProxyInterface $currentUser,
    protected LogPolicy $policy,
  ) {}

  /**
   * Implements hook_help().
   */
  #[Hook('help')]
  public function help(string $route_name, RouteMatchInterface $route_match): ?string {
    if ($route_name !== 'help.page.search_api_relevance_ai') {
      return NULL;
    }
    $output = '<h2>' . $this->t('About') . '</h2>';
    $output .= '<p>' . $this->t('Search API Relevance AI asks a chat model for other words a visitor could have meant when a search found nothing. Every suggested word is searched on the index first; only words that find something go into a synonym proposal, and the proposal waits for a person to replay and approve it. Nothing is applied automatically.') . '</p>';
    $output .= '<h2>' . $this->t('Uses') . '</h2>';
    $output .= '<dl>';
    $output .= '<dt>' . $this->t('Choosing a model') . '</dt>';
    $output .= '<dd>' . $this->t('Any chat provider of the AI module works. Pick one in the <a href=":url">AI proposal settings</a>, or leave it to the default chat provider.', [
      ':url' => Url::fromRoute('search_api_relevance_ai.settings')->toString(),
    ]) . '</dd>';
    $output .= '<dt>' . $this->t('What is sent') . '</dt>';
    $output .= '<dd>' . $this->t('The query, redacted again by the redaction patterns, the index label and the site language. No other visitor data.') . '</dd>';
    $output .= '</dl>';
    return $output;
  }

  /**
   * Implements hook_search_api_relevance_query_operations_alter().
   *
   * @param array<string, array<string, mixed>> $operations
   *   The operations.
   * @param string|null $index_id
   *   The index ID, if known.
   * @param array{keys: string, langcode: string} $context
   *   The query and its language.
   */
  #[Hook('search_api_relevance_query_operations_alter')]
  public function queryOperationsAlter(array &$operations, ?string $index_id, array $context): void {
    if ($index_id === NULL || !$this->currentUser->hasPermission('use ai for search api relevance proposals')) {
      return;
    }
    $operations['ai'] = [
      'title' => $this->t('Ask AI'),
      'url' => Url::fromRoute('search_api_relevance_ai.propose', [], [
        'query' => ['index' => $index_id, 'keys' => $context['keys'], 'langcode' => $context['langcode']],
      ]),
    ];
  }

  /**
   * Implements hook_cron().
   *
   * Only queues work; the queue worker spends at most 30 seconds per run.
   */
  #[Hook('cron')]
  public function cron(): void {
    $config = $this->configFactory->get('search_api_relevance_ai.settings');
    if (!$config->get('cron.enabled') || $this->proposer->provider() === NULL) {
      return;
    }
    $queue = $this->queueFactory->get(ProposeQueueWorker::QUEUE);
    // Do not pile up work when earlier runs have not caught up.
    if ($queue->numberOfItems() > 0) {
      return;
    }
    $limit = max(1, min(50, (int) $config->get('cron.limit')));
    // Never queue more than today's budget allows; the worker checks again.
    $left = $this->proposer->cronCallsLeft();
    foreach ($this->entityTypeManager->getStorage('search_api_index')->loadMultiple() as $index) {
      if ($left <= 0) {
        break;
      }
      if (!$index->status() || !$this->policy->logsIndex((string) $index->id())) {
        continue;
      }
      foreach ($this->proposer->candidates($index, min($limit, $left)) as $candidate) {
        $queue->createItem(['index' => (string) $index->id()] + $candidate);
        $left--;
      }
    }
  }

  /**
   * Implements hook_runtime_requirements().
   *
   * @return array<string, array<string, mixed>>
   *   The requirements.
   */
  #[Hook('runtime_requirements')]
  public function runtimeRequirements(): array {
    $requirements = [];
    $config = $this->configFactory->get('search_api_relevance_ai.settings');
    if ($config->get('cron.enabled') && $this->proposer->cronCallsLeft() <= 0) {
      $requirements['search_api_relevance_ai_cap'] = [
        'title' => $this->t('Search relevance AI'),
        'value' => $this->t('Daily limit reached'),
        'severity' => RequirementSeverity::Warning,
        'description' => $this->t('Cron has sent @count requests to the AI provider today, the daily limit. Drafting resumes tomorrow; raise the limit in the <a href=":url">AI proposal settings</a> if that is too low.', [
          '@count' => $this->proposer->cronCallsToday(),
          ':url' => Url::fromRoute('search_api_relevance_ai.settings')->toString(),
        ]),
      ];
    }
    if ($this->proposer->provider() !== NULL) {
      return $requirements;
    }
    return $requirements + [
      'search_api_relevance_ai_provider' => [
        'title' => $this->t('Search relevance AI'),
        'value' => $this->t('No chat provider'),
        'severity' => RequirementSeverity::Warning,
        'description' => $this->t('No usable AI chat provider is configured, so no proposals can be drafted. Set one up in the <a href=":url">AI proposal settings</a>.', [
          ':url' => Url::fromRoute('search_api_relevance_ai.settings')->toString(),
        ]),
      ],
    ];
  }

}
