<?php

declare(strict_types=1);

namespace Drupal\search_api_relevance\Event;

use Drupal\Component\EventDispatcher\Event;
use Drupal\Core\Config\Entity\ConfigEntityInterface;
use Drupal\search_api_relevance\Entity\ProposalInterface;

/**
 * Fired after an approved proposal created or updated its config entity.
 *
 * A typical subscriber exports the new configuration or notifies a channel,
 * since an approval on production changes active config.
 */
final class ProposalApprovedEvent extends Event {

  public function __construct(
    private readonly ProposalInterface $proposal,
    private readonly ConfigEntityInterface $entity,
  ) {}

  /**
   * Returns the approved proposal.
   */
  public function getProposal(): ProposalInterface {
    return $this->proposal;
  }

  /**
   * Returns the synonym set or rule that approval saved.
   */
  public function getEntity(): ConfigEntityInterface {
    return $this->entity;
  }

}
