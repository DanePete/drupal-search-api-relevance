<?php

declare(strict_types=1);

namespace Drupal\search_api_relevance_ai\Plugin\QueueWorker;

use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Plugin\ContainerFactoryPluginInterface;
use Drupal\Core\Queue\Attribute\QueueWorker;
use Drupal\Core\Queue\QueueWorkerBase;
use Drupal\Core\Queue\SuspendQueueException;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\search_api\IndexInterface;
use Drupal\search_api_relevance_ai\AiSynonymProposer;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Drafts proposals queued on cron, a few seconds of model time per run.
 */
#[QueueWorker(
  id: self::QUEUE,
  title: new TranslatableMarkup('Search relevance AI proposals'),
  cron: ['time' => 30],
)]
final class ProposeQueueWorker extends QueueWorkerBase implements ContainerFactoryPluginInterface {

  /**
   * The queue name.
   */
  public const QUEUE = 'search_api_relevance_ai_propose';

  /**
   * Constructs a ProposeQueueWorker.
   *
   * @param array<string, mixed> $configuration
   *   The plugin configuration.
   * @param string $plugin_id
   *   The plugin ID.
   * @param mixed $plugin_definition
   *   The plugin definition.
   * @param \Drupal\search_api_relevance_ai\AiSynonymProposer $proposer
   *   The proposer.
   * @param \Drupal\Core\Entity\EntityTypeManagerInterface $entityTypeManager
   *   The entity type manager.
   */
  public function __construct(
    array $configuration,
    $plugin_id,
    $plugin_definition,
    protected AiSynonymProposer $proposer,
    protected EntityTypeManagerInterface $entityTypeManager,
  ) {
    parent::__construct($configuration, $plugin_id, $plugin_definition);
  }

  /**
   * {@inheritdoc}
   *
   * @param \Symfony\Component\DependencyInjection\ContainerInterface $container
   *   The container.
   * @param array<string, mixed> $configuration
   *   The plugin configuration.
   * @param string $plugin_id
   *   The plugin ID.
   * @param mixed $plugin_definition
   *   The plugin definition.
   */
  public static function create(ContainerInterface $container, array $configuration, $plugin_id, $plugin_definition): static {
    return new static(
      $configuration,
      $plugin_id,
      $plugin_definition,
      $container->get(AiSynonymProposer::class),
      $container->get('entity_type.manager'),
    );
  }

  /**
   * {@inheritdoc}
   */
  public function processItem($data): void {
    if (!is_array($data) || !isset($data['index'], $data['keys'])) {
      return;
    }
    // Paid requests are capped per day; the queued items wait for tomorrow.
    if ($this->proposer->cronCallsLeft() <= 0) {
      throw new SuspendQueueException('The daily limit of AI requests from cron is reached.');
    }
    $index = $this->entityTypeManager->getStorage('search_api_index')->load((string) $data['index']);
    if ($index instanceof IndexInterface && $index->status()) {
      $outcome = $this->proposer->propose($index, (string) $data['keys'], FALSE, (string) ($data['langcode'] ?? ''));
      if ($outcome->called) {
        $this->proposer->countCronCall();
      }
    }
  }

}
