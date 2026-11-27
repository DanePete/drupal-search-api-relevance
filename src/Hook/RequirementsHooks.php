<?php

declare(strict_types=1);

namespace Drupal\search_api_relevance\Hook;

use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Extension\Requirement\RequirementSeverity;
use Drupal\Core\Hook\Attribute\Hook;
use Drupal\Core\State\StateInterface;
use Drupal\Core\StringTranslation\StringTranslationTrait;
use Drupal\Core\Url;
use Drupal\search_api_relevance\Entity\ProposalInterface;
use Drupal\search_api_relevance\Logging\LogPurger;
use Drupal\search_api_relevance\Logging\LogStorage;

/**
 * Status report entries for Search API Relevance.
 */
final class RequirementsHooks {

  use StringTranslationTrait;

  public function __construct(
    protected ConfigFactoryInterface $configFactory,
    protected EntityTypeManagerInterface $entityTypeManager,
    protected StateInterface $state,
  ) {}

  /**
   * Implements hook_runtime_requirements().
   *
   * @return array<string, array<string, mixed>>
   *   The requirements.
   */
  #[Hook('runtime_requirements')]
  public function runtime(): array {
    $config = $this->configFactory->get('search_api_relevance.settings');
    $requirements = [];
    $settings_url = Url::fromRoute('search_api_relevance.settings')->toString();

    if (!$config->get('logging.enabled')) {
      $requirements['search_api_relevance_logging'] = [
        'title' => $this->t('Search relevance logging'),
        'value' => $this->t('Off'),
        'severity' => RequirementSeverity::Info,
        'description' => $this->t('No searches are logged, so the reports stay empty. Turn logging on in the <a href=":url">settings</a>.', [':url' => $settings_url]),
      ];
    }
    else {
      $requirements['search_api_relevance_logging'] = [
        'title' => $this->t('Search relevance logging'),
        'value' => $this->t('@rate% of searches, kept @days days', [
          '@rate' => (int) $config->get('logging.sample_rate'),
          '@days' => (int) $config->get('logging.retention_days'),
        ]),
        'severity' => RequirementSeverity::OK,
      ];
      if (!$config->get('redaction.enabled') || !$config->get('redaction.patterns')) {
        $requirements['search_api_relevance_redaction'] = [
          'title' => $this->t('Search relevance redaction'),
          'value' => $this->t('Off'),
          'severity' => RequirementSeverity::Warning,
          'description' => $this->t('Searches are stored as typed. Email addresses, phone numbers and card numbers that visitors paste into the search box are kept until the retention period ends. Turn redaction on in the <a href=":url">settings</a>.', [':url' => $settings_url]),
        ];
      }
      $cap = $this->state->get(LogStorage::STATE_CAP);
      // The day it happened and the day after: that is when the figures are
      // low and someone needs to know why.
      if (is_array($cap) && isset($cap['date']) && $cap['date'] >= gmdate('Y-m-d', time() - 86400)) {
        $requirements['search_api_relevance_cap'] = [
          'title' => $this->t('Search relevance daily limit'),
          'value' => $this->t('Reached on @date', ['@date' => $cap['date']]),
          'severity' => RequirementSeverity::Warning,
          'description' => $this->t('The index %index stored its limit of @cap searches that day (UTC) and did not store the rest, so that day is undercounted. A crawler that does not announce itself is the usual cause. Lower the sample rate, raise the limit in the <a href=":url">settings</a>, or block the crawler.', [
            '%index' => $cap['index'] ?? '',
            '@cap' => (int) ($cap['cap'] ?? 0),
            ':url' => $settings_url,
          ]),
        ];
      }
      $purge = $this->state->get(LogPurger::STATE_KEY);
      if (is_array($purge) && empty($purge['complete'])) {
        $requirements['search_api_relevance_purge'] = [
          'title' => $this->t('Search relevance retention'),
          'value' => $this->t('Purge backlog'),
          'severity' => RequirementSeverity::Warning,
          'description' => $this->t('The last cron run could not delete every expired search within its time budget; later runs continue. If this persists, run <code>drush search-api-relevance:purge</code>.'),
        ];
      }
    }

    $missing = $this->indexesMissingProcessors();
    if ($missing !== []) {
      $requirements['search_api_relevance_processors'] = [
        'title' => $this->t('Search relevance processors'),
        'value' => $this->t('Not enabled where needed'),
        'severity' => RequirementSeverity::Warning,
        'description' => $this->t('Synonym sets or rules exist for indexes that lack the matching processor, so they have no effect: @list. Enable the processors on the Processors tab of each index.', [
          '@list' => implode('; ', $missing),
        ]),
      ];
    }

    $pending = (int) $this->entityTypeManager->getStorage('search_api_relevance_proposal')->getQuery()
      ->accessCheck(FALSE)
      ->condition('state', ProposalInterface::STATE_PENDING)
      ->count()
      ->execute();
    if ($pending > 0) {
      $requirements['search_api_relevance_proposals'] = [
        'title' => $this->t('Search relevance proposals'),
        'value' => $this->formatPlural($pending, 'One proposal waits for review', '@count proposals wait for review'),
        'severity' => RequirementSeverity::Info,
        'description' => $this->t('<a href=":url">Review them</a>; nothing is applied until someone approves it.', [
          ':url' => Url::fromRoute('entity.search_api_relevance_proposal.collection')->toString(),
        ]),
      ];
    }
    return $requirements;
  }

  /**
   * Lists "index: processor" pairs where tuning exists without its processor.
   *
   * @return list<string>
   *   Human-readable entries.
   */
  protected function indexesMissingProcessors(): array {
    $checks = [
      'search_api_relevance_synonyms' => [
        'search_api_relevance_synonym_set',
        (string) $this->t('Synonyms (query time)'),
      ],
      'search_api_relevance_rules' => [
        'search_api_relevance_rule',
        (string) $this->t('Ranking rules (pins, boosts, hidden items)'),
      ],
    ];
    $missing = [];
    // Indexes are few; tuning entities may be many, so they are only counted.
    foreach ($this->entityTypeManager->getStorage('search_api_index')->loadMultiple() as $index) {
      foreach ($checks as $processor => [$entity_type, $label]) {
        if ($index->isValidProcessor($processor)) {
          continue;
        }
        $count = (int) $this->entityTypeManager->getStorage($entity_type)->getQuery()
          ->accessCheck(FALSE)
          ->condition('index', $index->id())
          ->condition('status', TRUE)
          ->count()
          ->execute();
        if ($count > 0) {
          $missing[] = $index->label() . ': ' . $label;
        }
      }
    }
    return $missing;
  }

}
