<?php

declare(strict_types=1);

namespace Drupal\search_api_relevance\Entity;

use Drupal\Component\Serialization\Json;
use Drupal\Core\Entity\Attribute\ContentEntityType;
use Drupal\Core\Entity\ContentEntityBase;
use Drupal\Core\Entity\ContentEntityDeleteForm;
use Drupal\Core\Entity\EntityChangedTrait;
use Drupal\Core\Entity\EntityTypeInterface;
use Drupal\Core\Field\BaseFieldDefinition;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\search_api_relevance\Form\ProposalForm;
use Drupal\search_api_relevance\ProposalAccessControlHandler;
use Drupal\search_api_relevance\ProposalListBuilder;

/**
 * Defines the relevance proposal entity.
 */
#[ContentEntityType(
  id: 'search_api_relevance_proposal',
  label: new TranslatableMarkup('Relevance proposal'),
  label_collection: new TranslatableMarkup('Proposals'),
  label_singular: new TranslatableMarkup('relevance proposal'),
  label_plural: new TranslatableMarkup('relevance proposals'),
  entity_keys: [
    'id' => 'id',
    'uuid' => 'uuid',
    'label' => 'search_keys',
  ],
  handlers: [
    'access' => ProposalAccessControlHandler::class,
    'list_builder' => ProposalListBuilder::class,
    'form' => [
      'default' => ProposalForm::class,
      'add' => ProposalForm::class,
      'edit' => ProposalForm::class,
      'delete' => ContentEntityDeleteForm::class,
    ],
  ],
  links: [
    'canonical' => '/admin/config/search/search-api-relevance/proposals/{search_api_relevance_proposal}',
    'edit-form' => '/admin/config/search/search-api-relevance/proposals/{search_api_relevance_proposal}/edit',
    'delete-form' => '/admin/config/search/search-api-relevance/proposals/{search_api_relevance_proposal}/delete',
    'collection' => '/admin/config/search/search-api-relevance/proposals',
  ],
  admin_permission: 'administer search api relevance',
  base_table: 'search_api_relevance_proposal',
  label_count: [
    'singular' => '@count relevance proposal',
    'plural' => '@count relevance proposals',
  ],
)]
class Proposal extends ContentEntityBase implements ProposalInterface {

  use EntityChangedTrait;

  /**
   * {@inheritdoc}
   */
  public static function baseFieldDefinitions(EntityTypeInterface $entity_type): array {
    $fields = parent::baseFieldDefinitions($entity_type);

    $fields['index_id'] = BaseFieldDefinition::create('string')
      ->setLabel(new TranslatableMarkup('Search index'))
      ->setRequired(TRUE)
      ->setSetting('max_length', 50);

    $fields['type'] = BaseFieldDefinition::create('string')
      ->setLabel(new TranslatableMarkup('Change type'))
      ->setRequired(TRUE)
      ->setSetting('max_length', 16)
      ->setDefaultValue(self::TYPE_SYNONYM)
      ->addPropertyConstraints('value', [
        'Choice' => ['choices' => [self::TYPE_SYNONYM, self::TYPE_RULE]],
      ]);

    $fields['search_keys'] = BaseFieldDefinition::create('string')
      ->setLabel(new TranslatableMarkup('Query'))
      ->setDescription(new TranslatableMarkup('The normalized query this change addresses.'))
      ->setRequired(TRUE)
      ->setSetting('max_length', 255);

    $fields['payload'] = BaseFieldDefinition::create('string_long')
      ->setLabel(new TranslatableMarkup('Proposed values'))
      ->setDescription(new TranslatableMarkup('JSON values of the synonym set or rule that approval creates.'))
      ->setRequired(TRUE);

    $fields['rationale'] = BaseFieldDefinition::create('string_long')
      ->setLabel(new TranslatableMarkup('Rationale'));

    $fields['source'] = BaseFieldDefinition::create('string')
      ->setLabel(new TranslatableMarkup('Source'))
      ->setSetting('max_length', 16)
      ->setDefaultValue(self::SOURCE_MANUAL)
      ->addPropertyConstraints('value', [
        'Choice' => ['choices' => [self::SOURCE_MANUAL, self::SOURCE_AI]],
      ]);

    $fields['state'] = BaseFieldDefinition::create('string')
      ->setLabel(new TranslatableMarkup('State'))
      ->setSetting('max_length', 16)
      ->setDefaultValue(self::STATE_PENDING)
      ->addPropertyConstraints('value', [
        'Choice' => ['choices' => [self::STATE_PENDING, self::STATE_APPROVED, self::STATE_REJECTED]],
      ]);

    $fields['replay'] = BaseFieldDefinition::create('string_long')
      ->setLabel(new TranslatableMarkup('Last replay'));

    $fields['result_entity'] = BaseFieldDefinition::create('string')
      ->setLabel(new TranslatableMarkup('Created or updated configuration'))
      ->setSetting('max_length', 128);

    $fields['reviewed_by'] = BaseFieldDefinition::create('entity_reference')
      ->setLabel(new TranslatableMarkup('Reviewed by'))
      ->setDescription(new TranslatableMarkup('Who approved or rejected the proposal; empty when done from Drush or cron.'))
      ->setSetting('target_type', 'user');

    $fields['reviewed'] = BaseFieldDefinition::create('timestamp')
      ->setLabel(new TranslatableMarkup('Reviewed'))
      ->setDescription(new TranslatableMarkup('When the proposal was approved or rejected.'));

    $fields['created'] = BaseFieldDefinition::create('created')
      ->setLabel(new TranslatableMarkup('Created'));

    $fields['changed'] = BaseFieldDefinition::create('changed')
      ->setLabel(new TranslatableMarkup('Changed'));

    return $fields;
  }

  /**
   * {@inheritdoc}
   */
  public function getIndexId(): string {
    return (string) $this->get('index_id')->value;
  }

  /**
   * {@inheritdoc}
   */
  public function getProposalType(): string {
    return $this->get('type')->value === self::TYPE_RULE ? self::TYPE_RULE : self::TYPE_SYNONYM;
  }

  /**
   * {@inheritdoc}
   */
  public function getSearchKeys(): string {
    return (string) $this->get('search_keys')->value;
  }

  /**
   * {@inheritdoc}
   */
  public function getPayload(): array {
    $value = (string) $this->get('payload')->value;
    if ($value === '') {
      return [];
    }
    $decoded = Json::decode($value);
    return is_array($decoded) ? $decoded : [];
  }

  /**
   * {@inheritdoc}
   */
  public function setPayload(array $payload): static {
    $this->set('payload', Json::encode($payload));
    return $this;
  }

  /**
   * {@inheritdoc}
   */
  public function getPayloadHash(): string {
    $payload = $this->getPayload();
    self::sortRecursive($payload);
    return hash('sha256', Json::encode([
      $this->getIndexId(),
      $this->getProposalType(),
      $payload,
    ]));
  }

  /**
   * {@inheritdoc}
   */
  public function getState(): string {
    return (string) ($this->get('state')->value ?? self::STATE_PENDING);
  }

  /**
   * {@inheritdoc}
   */
  public function setState(string $state): static {
    $this->set('state', $state);
    return $this;
  }

  /**
   * {@inheritdoc}
   */
  public function getSource(): string {
    return $this->get('source')->value === self::SOURCE_AI ? self::SOURCE_AI : self::SOURCE_MANUAL;
  }

  /**
   * {@inheritdoc}
   */
  public function getRationale(): string {
    return (string) $this->get('rationale')->value;
  }

  /**
   * {@inheritdoc}
   */
  public function getReplay(): array {
    $value = (string) $this->get('replay')->value;
    if ($value === '') {
      return [];
    }
    $decoded = Json::decode($value);
    return is_array($decoded) ? $decoded : [];
  }

  /**
   * {@inheritdoc}
   */
  public function setReplay(array $replay): static {
    $this->set('replay', Json::encode($replay));
    return $this;
  }

  /**
   * {@inheritdoc}
   */
  public function hasCurrentReplay(): bool {
    $replay = $this->getReplay();
    return isset($replay['payload_hash']) && hash_equals($this->getPayloadHash(), (string) $replay['payload_hash']);
  }

  /**
   * {@inheritdoc}
   */
  public function getResultEntityId(): string {
    return (string) $this->get('result_entity')->value;
  }

  /**
   * {@inheritdoc}
   */
  public function setResultEntityId(string $id): static {
    $this->set('result_entity', $id);
    return $this;
  }

  /**
   * {@inheritdoc}
   */
  public function getReviewToken(): string {
    $replay = $this->getReplay();
    return hash('sha256', implode('|', [
      $this->getPayloadHash(),
      $this->getState(),
      (string) ($replay['payload_hash'] ?? ''),
      (string) ($replay['ran'] ?? ''),
      Json::encode($replay['summary'] ?? []),
    ]));
  }

  /**
   * {@inheritdoc}
   */
  public function scrubReplay(?string $containing = NULL, ?int $before = NULL): bool {
    $replay = $this->getReplay();
    if (empty($replay['rows']) || !is_array($replay['rows'])) {
      return FALSE;
    }
    if ($before !== NULL && (int) ($replay['ran'] ?? 0) >= $before) {
      return FALSE;
    }
    if ($containing === NULL) {
      $replay['rows'] = [];
    }
    else {
      $kept = array_values(array_filter($replay['rows'], static fn (mixed $row): bool => !is_array($row) || !str_contains((string) ($row['keys'] ?? ''), $containing)));
      if (count($kept) === count($replay['rows'])) {
        return FALSE;
      }
      $replay['rows'] = $kept;
    }
    // The review page says why the table is short; the counts stay true.
    $replay['scrubbed'] = TRUE;
    $this->set('replay', Json::encode($replay));
    return TRUE;
  }

  /**
   * {@inheritdoc}
   */
  public function getReviewerId(): int {
    return (int) $this->get('reviewed_by')->target_id;
  }

  /**
   * {@inheritdoc}
   */
  public function getReviewedTime(): int {
    return (int) $this->get('reviewed')->value;
  }

  /**
   * {@inheritdoc}
   */
  public function setReviewed(int $uid, int $time): static {
    $this->set('reviewed_by', $uid > 0 ? $uid : NULL);
    $this->set('reviewed', $time);
    return $this;
  }

  /**
   * Sorts associative arrays by key so equal payloads hash equally.
   *
   * @param array<mixed> $data
   *   The data, sorted in place.
   */
  private static function sortRecursive(array &$data): void {
    if (!array_is_list($data)) {
      ksort($data);
    }
    foreach ($data as &$value) {
      if (is_array($value)) {
        self::sortRecursive($value);
      }
    }
  }

}
