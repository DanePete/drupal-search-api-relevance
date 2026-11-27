<?php

declare(strict_types=1);

namespace Drupal\search_api_relevance;

use Drupal\Core\Config\Entity\ConfigEntityListBuilder;
use Drupal\Core\Entity\EntityInterface;
use Drupal\search_api_relevance\Entity\RelevanceRuleInterface;

/**
 * Lists ranking rules.
 */
final class RelevanceRuleListBuilder extends ConfigEntityListBuilder {

  /**
   * {@inheritdoc}
   *
   * @return array<string, mixed>
   *   The header cells.
   */
  public function buildHeader(): array {
    return [
      'label' => $this->t('Rule'),
      'index' => $this->t('Index'),
      'triggers' => $this->t('Triggers'),
      'pins' => $this->t('Pinned'),
      'boosts' => $this->t('Boosted'),
      'hidden' => $this->t('Hidden'),
      'status' => $this->t('Status'),
    ] + parent::buildHeader();
  }

  /**
   * {@inheritdoc}
   *
   * @param \Drupal\Core\Entity\EntityInterface $entity
   *   The entity.
   *
   * @return array<string, mixed>
   *   The row cells.
   */
  public function buildRow(EntityInterface $entity): array {
    assert($entity instanceof RelevanceRuleInterface);
    $match = $entity->getMatch() === RelevanceRuleInterface::MATCH_CONTAINS ? $this->t('contains') : $this->t('is exactly');
    return [
      'label' => $entity->label(),
      'index' => $entity->getIndexId(),
      'triggers' => $this->t('Query @match: @triggers', [
        '@match' => $match,
        '@triggers' => SynonymSetListBuilder::summarize($entity->getTriggers()),
      ]),
      'pins' => (string) count($entity->getPins()),
      'boosts' => (string) count($entity->getBoosts()),
      'hidden' => (string) count($entity->getHidden()),
      'status' => $entity->status() ? $this->t('Enabled') : $this->t('Disabled'),
    ] + parent::buildRow($entity);
  }

}
