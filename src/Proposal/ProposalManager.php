<?php

declare(strict_types=1);

namespace Drupal\search_api_relevance\Proposal;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\Component\Transliteration\TransliterationInterface;
use Drupal\Core\Config\Entity\ConfigEntityInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Session\AccountProxyInterface;
use Drupal\Core\StringTranslation\StringTranslationTrait;
use Drupal\search_api_relevance\Entity\ProposalInterface;
use Drupal\search_api_relevance\Entity\RelevanceRule;
use Drupal\search_api_relevance\Entity\RelevanceRuleInterface;
use Drupal\search_api_relevance\Entity\SynonymSetInterface;
use Drupal\search_api_relevance\Event\ProposalApprovedEvent;
use Drupal\search_api_relevance\Event\SearchApiRelevanceEvents;
use Drupal\search_api_relevance\Overlay;
use Drupal\search_api_relevance\Replay\ReplayRunner;
use Drupal\search_api_relevance\Text\KeysNormalizer;
use Drupal\search_api_relevance\Text\TermList;
use Drupal\search_api_relevance\Tuning\TuningValidator;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;

/**
 * Creates, replays, approves and rejects proposals.
 *
 * The safety rules of the tuning loop live here, not in a form, so Drush,
 * the AI submodule and the UI cannot bypass them:
 * - nothing is applied without a person approving it;
 * - approval needs a replay of exactly the payload being approved;
 * - only pending proposals can be approved or rejected.
 */
final class ProposalManager {

  use StringTranslationTrait;

  public function __construct(
    protected EntityTypeManagerInterface $entityTypeManager,
    protected TuningValidator $validator,
    protected ReplayRunner $replayRunner,
    protected KeysNormalizer $normalizer,
    protected EventDispatcherInterface $eventDispatcher,
    protected AccountProxyInterface $currentUser,
    protected TimeInterface $time,
    #[Autowire(service: 'transliteration')]
    protected TransliterationInterface $transliteration,
    #[Autowire(service: 'logger.channel.search_api_relevance')]
    protected LoggerInterface $logger,
  ) {}

  /**
   * Cleans a payload into the only keys and shapes approval understands.
   *
   * @param string $type
   *   ProposalInterface::TYPE_SYNONYM or ::TYPE_RULE.
   * @param array<string, mixed> $payload
   *   Raw values.
   *
   * @return array<string, mixed>
   *   The cleaned payload.
   */
  public function cleanPayload(string $type, array $payload): array {
    $target = isset($payload['target']) && is_string($payload['target']) && $payload['target'] !== '' ? $payload['target'] : NULL;
    $label = trim((string) ($payload['label'] ?? ''));
    if ($type === ProposalInterface::TYPE_RULE) {
      return [
        'label' => mb_substr($label, 0, 255),
        'target' => $target,
        'match' => ($payload['match'] ?? '') === RelevanceRuleInterface::MATCH_CONTAINS ? RelevanceRuleInterface::MATCH_CONTAINS : RelevanceRuleInterface::MATCH_EXACT,
        'weight' => (int) ($payload['weight'] ?? 0),
        'triggers' => TermList::clean((array) ($payload['triggers'] ?? []), 255),
        'pins' => RelevanceRule::cleanIds((array) ($payload['pins'] ?? [])),
        'hidden' => RelevanceRule::cleanIds((array) ($payload['hidden'] ?? [])),
        'boosts' => RelevanceRule::cleanBoosts((array) ($payload['boosts'] ?? [])),
      ];
    }
    $synonym_type = ($payload['type'] ?? '') === SynonymSetInterface::TYPE_ONE_WAY ? SynonymSetInterface::TYPE_ONE_WAY : SynonymSetInterface::TYPE_EQUIVALENT;
    return [
      'label' => mb_substr($label, 0, 255),
      'target' => $target,
      'language' => is_string($payload['language'] ?? NULL) ? $payload['language'] : '',
      'type' => $synonym_type,
      'terms' => TermList::clean((array) ($payload['terms'] ?? [])),
      'expansions' => $synonym_type === SynonymSetInterface::TYPE_ONE_WAY ? TermList::clean((array) ($payload['expansions'] ?? [])) : [],
    ];
  }

  /**
   * Validates a cleaned payload.
   *
   * @param string $index_id
   *   The index ID.
   * @param string $type
   *   The proposal type.
   * @param array<string, mixed> $payload
   *   The cleaned payload.
   *
   * @return list<\Drupal\Core\StringTranslation\TranslatableMarkup>
   *   Problems, empty when valid.
   */
  public function validate(string $index_id, string $type, array $payload): array {
    if ($type === ProposalInterface::TYPE_RULE) {
      $errors = $this->validator->validateRule($index_id, $payload['match'], $payload['triggers'], $payload['pins'], $payload['boosts'], $payload['hidden']);
      $target_type = 'search_api_relevance_rule';
    }
    else {
      $errors = $this->validator->validateSynonymSet($index_id, $payload['type'], $payload['terms'], $payload['expansions'], $payload['language']);
      $target_type = 'search_api_relevance_synonym_set';
    }
    if ($payload['target'] !== NULL) {
      $existing = $this->entityTypeManager->getStorage($target_type)->load($payload['target']);
      if (!$existing instanceof ConfigEntityInterface || $existing->get('index') !== $index_id) {
        $errors[] = $this->t('The configuration this proposal updates no longer exists on this index.');
      }
    }
    return $errors;
  }

  /**
   * Creates and saves a pending proposal.
   *
   * @param string $index_id
   *   The index ID.
   * @param string $type
   *   The proposal type.
   * @param string $keys
   *   The query the proposal addresses.
   * @param array<string, mixed> $payload
   *   Raw values; they are cleaned and validated.
   * @param string $source
   *   ProposalInterface::SOURCE_MANUAL or ::SOURCE_AI.
   * @param string $rationale
   *   Why the change is proposed.
   *
   * @throws \InvalidArgumentException
   *   When the payload is invalid.
   */
  public function create(string $index_id, string $type, string $keys, array $payload, string $source, string $rationale = ''): ProposalInterface {
    $payload = $this->cleanPayload($type, $payload);
    $errors = $this->validate($index_id, $type, $payload);
    if ($errors !== []) {
      throw new \InvalidArgumentException(implode(' ', array_map('strval', $errors)));
    }
    /** @var \Drupal\search_api_relevance\Entity\ProposalInterface $proposal */
    $proposal = $this->entityTypeManager->getStorage('search_api_relevance_proposal')->create([
      'index_id' => $index_id,
      'type' => $type,
      'search_keys' => $this->normalizeKeys($keys),
      'source' => $source,
      'rationale' => $rationale,
      'state' => ProposalInterface::STATE_PENDING,
    ]);
    $proposal->setPayload($payload);
    $proposal->save();
    return $proposal;
  }

  /**
   * Normalizes a query the way proposals store and compare it.
   *
   * Every way a proposal gets its keys (the API, the form, Drush) goes
   * through this, or a proposal edited by hand would escape the check that
   * stops the same query being proposed twice.
   */
  public function normalizeKeys(string $keys): string {
    return mb_substr($this->normalizer->normalizeText($keys), 0, 255);
  }

  /**
   * Loads a proposal.
   */
  public function load(int $id): ?ProposalInterface {
    $proposal = $this->entityTypeManager->getStorage('search_api_relevance_proposal')->load($id);
    return $proposal instanceof ProposalInterface ? $proposal : NULL;
  }

  /**
   * Finds a pending or rejected proposal for the same query.
   *
   * Used to avoid proposing the same thing twice, including something a
   * reviewer already turned down.
   */
  public function findExisting(string $index_id, string $keys, ?string $source = NULL): ?ProposalInterface {
    $query = $this->entityTypeManager->getStorage('search_api_relevance_proposal')->getQuery()
      ->accessCheck(FALSE)
      ->condition('index_id', $index_id)
      ->condition('search_keys', $this->normalizer->normalizeText($keys))
      ->condition('state', [ProposalInterface::STATE_PENDING, ProposalInterface::STATE_REJECTED], 'IN')
      ->range(0, 1);
    if ($source !== NULL) {
      $query->condition('source', $source);
    }
    $ids = $query->execute();
    if (!$ids) {
      return NULL;
    }
    $proposal = $this->entityTypeManager->getStorage('search_api_relevance_proposal')->load(reset($ids));
    return $proposal instanceof ProposalInterface ? $proposal : NULL;
  }

  /**
   * Builds the overlay that evaluates a proposal without saving it.
   */
  public function overlay(ProposalInterface $proposal): Overlay {
    $payload = $this->cleanPayload($proposal->getProposalType(), $proposal->getPayload());
    $key = $payload['target'] ?? ('proposal_' . ($proposal->id() ?? 'new'));
    if ($proposal->getProposalType() === ProposalInterface::TYPE_RULE) {
      return new Overlay([], [
        $key => [
          'id' => $key,
          'weight' => $payload['weight'],
          'match' => $payload['match'],
          'triggers' => $payload['triggers'],
          'pins' => $payload['pins'],
          'hidden' => $payload['hidden'],
          'boosts' => $payload['boosts'],
          'status' => TRUE,
        ],
      ]);
    }
    return new Overlay([
      $key => [
        'id' => $key,
        'language' => $payload['language'],
        'type' => $payload['type'],
        'terms' => $payload['terms'],
        'expansions' => $payload['expansions'],
        'status' => TRUE,
      ],
    ]);
  }

  /**
   * Replays a proposal and stores the report on it.
   *
   * @param \Drupal\search_api_relevance\Entity\ProposalInterface $proposal
   *   The proposal.
   * @param array{query_limit?: int, time_limit?: int, days?: int, results_compared?: int} $options
   *   Limit overrides.
   *
   * @return array<string, mixed>
   *   The report.
   *
   * @throws \InvalidArgumentException
   *   When the index is gone or disabled.
   */
  public function replay(ProposalInterface $proposal, array $options = []): array {
    $index = $this->validator->loadIndex($proposal->getIndexId());
    if (!$index || !$index->status()) {
      throw new \InvalidArgumentException('The proposal\'s search index does not exist or is disabled.');
    }
    if (($processor = $this->missingProcessor($proposal)) !== NULL) {
      throw new \InvalidArgumentException(sprintf('The index has no "%s" processor, so this change cannot affect any search there. Enable it on the index\'s Processors tab, then replay.', $processor));
    }
    $payload = $this->cleanPayload($proposal->getProposalType(), $proposal->getPayload());
    $priority = ['keys' => $proposal->getSearchKeys(), 'langcode' => (string) ($payload['language'] ?? '')];
    $report = $this->replayRunner->run($index, $this->overlay($proposal), [$priority], $options);
    $report['payload_hash'] = $proposal->getPayloadHash();
    $proposal->setReplay($report)->save();
    return $report;
  }

  /**
   * Returns the processor a proposal needs that its index does not have.
   *
   * Synonym sets and rules act through their processors; on an index
   * without the processor a change has no effect, and a replay of it can
   * only report that nothing changed.
   *
   * @return string|null
   *   The processor's label, or NULL when the index has it (or is gone, which
   *   replay() reports on its own).
   */
  public function missingProcessor(ProposalInterface $proposal): ?string {
    $index = $this->validator->loadIndex($proposal->getIndexId());
    [$id, $label] = $proposal->getProposalType() === ProposalInterface::TYPE_RULE
      ? ['search_api_relevance_rules', 'Ranking rules (pins, boosts, hidden items)']
      : ['search_api_relevance_synonyms', 'Synonyms (query time)'];
    return $index && !$index->isValidProcessor($id) ? $label : NULL;
  }

  /**
   * Applies a proposal: creates or updates its synonym set or rule.
   *
   * @param \Drupal\search_api_relevance\Entity\ProposalInterface $proposal
   *   The proposal.
   * @param string|null $review_token
   *   The token (ProposalInterface::getReviewToken()) of the proposal as the
   *   reviewer saw it. When given, approval is refused if the change or its
   *   replay moved since: a reviewer approves what they looked at, never
   *   what someone replaced it with in the meantime.
   *
   * @throws \LogicException
   *   When the proposal is not pending, its replay is missing or stale, or
   *   it is not the one the reviewer saw.
   * @throws \InvalidArgumentException
   *   When the payload no longer validates.
   */
  public function approve(ProposalInterface $proposal, ?string $review_token = NULL): ConfigEntityInterface {
    if ($proposal->getState() !== ProposalInterface::STATE_PENDING) {
      throw new \LogicException('Only pending proposals can be approved.');
    }
    if (!$proposal->hasCurrentReplay()) {
      throw new \LogicException('Replay this proposal before approving it.');
    }
    if (($processor = $this->missingProcessor($proposal)) !== NULL) {
      throw new \LogicException(sprintf('The index has no "%s" processor, so this change would affect no search there. Enable it on the index\'s Processors tab, then replay.', $processor));
    }
    if (isset($proposal->getReplay()['visible_items']) && (int) $proposal->getReplay()['visible_items'] === 0) {
      throw new \LogicException('The replay audience could see no items on this index, so the replay compared nothing. Choose a role that can see content under Replay in the settings, and replay again.');
    }
    if ($review_token !== NULL && !hash_equals($proposal->getReviewToken(), $review_token)) {
      throw new \LogicException('The proposal changed after it was opened. Reload it, read the change and its replay again, then approve.');
    }
    $type = $proposal->getProposalType();
    $payload = $this->cleanPayload($type, $proposal->getPayload());
    $errors = $this->validate($proposal->getIndexId(), $type, $payload);
    if ($errors !== []) {
      throw new \InvalidArgumentException(implode(' ', array_map('strval', $errors)));
    }

    $entity_type = $type === ProposalInterface::TYPE_RULE ? 'search_api_relevance_rule' : 'search_api_relevance_synonym_set';
    $storage = $this->entityTypeManager->getStorage($entity_type);
    $label = $this->configLabel($proposal, $payload['label']);
    $values = $type === ProposalInterface::TYPE_RULE
      ? [
        'label' => $label,
        'index' => $proposal->getIndexId(),
        'weight' => $payload['weight'],
        'match' => $payload['match'],
        'triggers' => $payload['triggers'],
        'pins' => $payload['pins'],
        'hidden' => $payload['hidden'],
        'boosts' => $payload['boosts'],
      ]
      : [
        'label' => $label,
        'index' => $proposal->getIndexId(),
        'language' => $payload['language'],
        'type' => $payload['type'],
        'terms' => $payload['terms'],
        'expansions' => $payload['expansions'],
      ];

    $entity = $payload['target'] !== NULL ? $storage->load($payload['target']) : NULL;
    if ($entity instanceof ConfigEntityInterface) {
      foreach ($values as $key => $value) {
        $entity->set($key, $value);
      }
      $entity->setStatus(TRUE);
    }
    else {
      $entity = $storage->create(['id' => $this->uniqueId($entity_type, $label), 'status' => TRUE] + $values);
    }
    $entity->save();

    $proposal->setState(ProposalInterface::STATE_APPROVED)
      ->setResultEntityId((string) $entity->id())
      ->setReviewed((int) $this->currentUser->id(), $this->time->getRequestTime())
      ->save();
    $this->logger->notice('Relevance proposal @id was approved and saved %entity on index %index.', [
      '@id' => $proposal->id(),
      '%entity' => $entity->id(),
      '%index' => $proposal->getIndexId(),
    ]);
    /** @var \Drupal\Core\Config\Entity\ConfigEntityInterface $entity */
    $this->eventDispatcher->dispatch(new ProposalApprovedEvent($proposal, $entity), SearchApiRelevanceEvents::PROPOSAL_APPROVED);
    return $entity;
  }

  /**
   * Rejects a pending proposal.
   *
   * @throws \LogicException
   *   When the proposal is not pending.
   */
  public function reject(ProposalInterface $proposal): void {
    if ($proposal->getState() !== ProposalInterface::STATE_PENDING) {
      throw new \LogicException('Only pending proposals can be rejected.');
    }
    $proposal->setState(ProposalInterface::STATE_REJECTED)
      ->setReviewed((int) $this->currentUser->id(), $this->time->getRequestTime())
      ->save();
    $this->logger->notice('Relevance proposal @id was rejected.', ['@id' => $proposal->id()]);
  }

  /**
   * Chooses the label the approved configuration gets.
   *
   * A label an administrator wrote is theirs. One taken from the logged query
   * (an empty label, or an AI draft that copies the query) ends up in
   * exported configuration and in git, and zero-result queries are where
   * order numbers and names concentrate, so a query holding digits or a
   * redaction token gets a neutral label instead.
   */
  private function configLabel(ProposalInterface $proposal, string $label): string {
    $keys = $proposal->getSearchKeys();
    if ($label !== '' && $this->normalizer->normalizeText($label) !== $keys) {
      return $label;
    }
    if (preg_match('/[\p{N}]|\[[a-z]+\]/u', $keys) === 1) {
      return (string) $this->t('Proposal @id', ['@id' => $proposal->id()]);
    }
    return $keys;
  }

  /**
   * Generates an unused machine name from a label.
   */
  private function uniqueId(string $entity_type, string $label): string {
    $base = trim((string) preg_replace('/[^a-z0-9_]+/', '_', mb_strtolower($this->transliteration->transliterate($label, 'en', '_'))), '_');
    $base = $base === '' ? 'proposal' : substr($base, 0, 48);
    $storage = $this->entityTypeManager->getStorage($entity_type);
    $id = $base;
    $suffix = 2;
    while ($storage->load($id) !== NULL) {
      $id = $base . '_' . $suffix++;
    }
    return $id;
  }

}
