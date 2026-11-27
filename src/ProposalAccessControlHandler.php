<?php

declare(strict_types=1);

namespace Drupal\search_api_relevance;

use Drupal\Core\Access\AccessResult;
use Drupal\Core\Access\AccessResultInterface;
use Drupal\Core\Entity\EntityAccessControlHandler;
use Drupal\Core\Entity\EntityInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\search_api_relevance\Entity\ProposalInterface;

/**
 * Controls access to relevance proposals.
 *
 * Proposers can create, view and edit pending proposals; only
 * administrators can delete them. Approving is not an entity operation: the
 * review form and ProposalManager require the administer permission.
 */
final class ProposalAccessControlHandler extends EntityAccessControlHandler {

  /**
   * {@inheritdoc}
   */
  protected function checkAccess(EntityInterface $entity, $operation, AccountInterface $account): AccessResultInterface {
    $propose = AccessResult::allowedIfHasPermissions($account, [
      'propose search api relevance changes',
      'administer search api relevance',
    ], 'OR');
    return match ($operation) {
      'view' => $propose,
      'update' => $propose->andIf(AccessResult::allowedIf($entity instanceof ProposalInterface && $entity->getState() === ProposalInterface::STATE_PENDING)->addCacheableDependency($entity)),
      'delete' => AccessResult::allowedIfHasPermission($account, 'administer search api relevance'),
      default => AccessResult::neutral(),
    };
  }

  /**
   * {@inheritdoc}
   *
   * @param \Drupal\Core\Session\AccountInterface $account
   *   The account.
   * @param array<string, mixed> $context
   *   The access context.
   * @param string|null $entity_bundle
   *   The bundle.
   */
  protected function checkCreateAccess(AccountInterface $account, array $context, $entity_bundle = NULL): AccessResultInterface {
    return AccessResult::allowedIfHasPermissions($account, [
      'propose search api relevance changes',
      'administer search api relevance',
    ], 'OR');
  }

}
