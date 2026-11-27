<?php

declare(strict_types=1);

namespace Drupal\search_api_relevance;

use Drupal\Core\Cache\CacheableMetadata;
use Drupal\Core\Datetime\DateFormatterInterface;
use Drupal\Core\Entity\EntityInterface;
use Drupal\Core\Entity\EntityListBuilder;
use Drupal\Core\Entity\EntityTypeInterface;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\search_api_relevance\Entity\ProposalInterface;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Lists proposals, newest first.
 */
final class ProposalListBuilder extends EntityListBuilder {

  /**
   * The date formatter.
   */
  protected DateFormatterInterface $dateFormatter;

  /**
   * {@inheritdoc}
   */
  public static function createInstance(ContainerInterface $container, EntityTypeInterface $entity_type): static {
    $instance = new static($entity_type, $container->get('entity_type.manager')->getStorage($entity_type->id()));
    $instance->dateFormatter = $container->get('date.formatter');
    return $instance;
  }

  /**
   * {@inheritdoc}
   *
   * @return array<int|string, int|string>
   *   The entity IDs.
   */
  protected function getEntityIds(): array {
    $query = $this->getStorage()->getQuery()
      ->accessCheck(TRUE)
      ->sort('created', 'DESC')
      ->sort('id', 'DESC');
    if ($this->limit) {
      $query->pager($this->limit);
    }
    return $query->execute();
  }

  /**
   * {@inheritdoc}
   *
   * @return array<string, mixed>
   *   The header cells.
   */
  public function buildHeader(): array {
    return [
      'created' => $this->t('Proposed'),
      'index' => $this->t('Index'),
      'keys' => $this->t('Query'),
      'type' => $this->t('Change'),
      'source' => $this->t('Source'),
      'state' => $this->t('State'),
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
    assert($entity instanceof ProposalInterface);
    return [
      'created' => $this->dateFormatter->format((int) $entity->get('created')->value, 'short'),
      'index' => $entity->getIndexId(),
      'keys' => $entity->getSearchKeys(),
      'type' => $entity->getProposalType() === ProposalInterface::TYPE_RULE ? $this->t('Ranking rule') : $this->t('Synonyms'),
      'source' => $entity->getSource() === ProposalInterface::SOURCE_AI ? $this->t('AI draft') : $this->t('Person'),
      'state' => self::stateLabel($entity->getState()),
    ] + parent::buildRow($entity);
  }

  /**
   * {@inheritdoc}
   *
   * @param \Drupal\Core\Entity\EntityInterface $entity
   *   The entity.
   * @param \Drupal\Core\Cache\CacheableMetadata|null $cacheability
   *   Cacheability of the operations, collected since Drupal 11.3.
   *
   * @return array<string, mixed>
   *   The operations.
   */
  protected function getDefaultOperations(EntityInterface $entity, ?CacheableMetadata $cacheability = NULL): array {
    $operations = parent::getDefaultOperations($entity, $cacheability);
    if ($entity->access('view')) {
      $operations = [
        'review' => [
          'title' => $this->t('Review'),
          'weight' => -10,
          'url' => $entity->toUrl(),
        ],
      ] + $operations;
    }
    return $operations;
  }

  /**
   * Returns a human-readable state.
   */
  public static function stateLabel(string $state): string {
    return (string) match ($state) {
      ProposalInterface::STATE_APPROVED => new TranslatableMarkup('Approved'),
      ProposalInterface::STATE_REJECTED => new TranslatableMarkup('Rejected'),
      default => new TranslatableMarkup('Pending review'),
    };
  }

}
