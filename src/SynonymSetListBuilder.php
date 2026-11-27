<?php

declare(strict_types=1);

namespace Drupal\search_api_relevance;

use Drupal\Core\Config\Entity\ConfigEntityListBuilder;
use Drupal\Core\Entity\EntityInterface;
use Drupal\search_api_relevance\Entity\SynonymSetInterface;

/**
 * Lists synonym sets.
 */
final class SynonymSetListBuilder extends ConfigEntityListBuilder {

  /**
   * {@inheritdoc}
   *
   * @return array<string, mixed>
   *   The header cells.
   */
  public function buildHeader(): array {
    return [
      'label' => $this->t('Synonym set'),
      'index' => $this->t('Index'),
      'type' => $this->t('Type'),
      'terms' => $this->t('Terms'),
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
    assert($entity instanceof SynonymSetInterface);
    $terms = $entity->getTerms();
    if ($entity->getSynonymType() === SynonymSetInterface::TYPE_ONE_WAY) {
      $summary = $this->t('@terms → @expansions', [
        '@terms' => self::summarize($terms),
        '@expansions' => self::summarize($entity->getExpansions()),
      ]);
      $type = $this->t('One-way');
    }
    else {
      $summary = self::summarize($terms);
      $type = $this->t('Equivalent');
    }
    if ($entity->getLanguage() !== '') {
      $summary = $this->t('@summary (@language)', ['@summary' => $summary, '@language' => $entity->getLanguage()]);
    }
    return [
      'label' => $entity->label(),
      'index' => $entity->getIndexId(),
      'type' => $type,
      'terms' => $summary,
      'status' => $entity->status() ? $this->t('Enabled') : $this->t('Disabled'),
    ] + parent::buildRow($entity);
  }

  /**
   * Joins the first few terms of a list.
   *
   * @param list<string> $terms
   *   The terms.
   */
  public static function summarize(array $terms): string {
    $shown = array_slice($terms, 0, 5);
    $more = count($terms) - count($shown);
    return implode(', ', $shown) . ($more > 0 ? ' (+' . $more . ')' : '');
  }

}
