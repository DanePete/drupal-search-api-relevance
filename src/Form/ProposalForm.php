<?php

declare(strict_types=1);

namespace Drupal\search_api_relevance\Form;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\Entity\ContentEntityForm;
use Drupal\Core\Entity\EntityInterface;
use Drupal\Core\Entity\EntityRepositoryInterface;
use Drupal\Core\Entity\EntityTypeBundleInfoInterface;
use Drupal\Core\Form\FormStateInterface;
use Drupal\search_api_relevance\Entity\ProposalInterface;
use Drupal\search_api_relevance\Entity\RelevanceRuleInterface;
use Drupal\search_api_relevance\Entity\SynonymSetInterface;
use Drupal\search_api_relevance\Language\QueryLanguageResolver;
use Drupal\search_api_relevance\Tuning\TuningValidator;
use Drupal\search_api_relevance\Proposal\ProposalManager;
use Drupal\search_api_relevance\Text\TermList;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Creates and edits a proposal by hand.
 *
 * Saving never applies anything; it leads to the review page, where the
 * change is replayed and then approved or rejected.
 *
 * @property \Drupal\search_api_relevance\Entity\ProposalInterface $entity
 */
final class ProposalForm extends ContentEntityForm {

  public function __construct(
    EntityRepositoryInterface $entity_repository,
    EntityTypeBundleInfoInterface $entity_type_bundle_info,
    TimeInterface $time,
    protected ProposalManager $proposalManager,
    protected QueryLanguageResolver $languageResolver,
    protected TuningValidator $validator,
  ) {
    parent::__construct($entity_repository, $entity_type_bundle_info, $time);
  }

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container): static {
    return new static(
      $container->get('entity.repository'),
      $container->get('entity_type.bundle.info'),
      $container->get('datetime.time'),
      $container->get(ProposalManager::class),
      $container->get(QueryLanguageResolver::class),
      $container->get(TuningValidator::class),
    );
  }

  /**
   * {@inheritdoc}
   *
   * @param array<string, mixed> $form
   *   The form.
   * @param \Drupal\Core\Form\FormStateInterface $form_state
   *   The form state.
   *
   * @return array<string, mixed>
   *   The form.
   */
  public function form(array $form, FormStateInterface $form_state): array {
    $form = parent::form($form, $form_state);
    $proposal = $this->entity;
    $request = $this->getRequest();
    $is_new = $proposal->isNew();
    $payload = $proposal->getPayload();
    $keys = $is_new ? trim((string) $request->query->get('keys', '')) : $proposal->getSearchKeys();
    $type = $is_new ? (string) $request->query->get('type', ProposalInterface::TYPE_SYNONYM) : $proposal->getProposalType();
    $type = $type === ProposalInterface::TYPE_RULE ? ProposalInterface::TYPE_RULE : ProposalInterface::TYPE_SYNONYM;

    $form['index_id'] = [
      '#type' => 'select',
      '#title' => $this->t('Search index'),
      '#options' => $this->indexOptions(),
      '#required' => TRUE,
      '#default_value' => $is_new ? (string) $request->query->get('index', '') : $proposal->getIndexId(),
      '#disabled' => !$is_new,
    ];
    $form['search_keys'] = [
      '#type' => 'textfield',
      '#title' => $this->t('Query this change addresses'),
      '#required' => TRUE,
      '#maxlength' => 255,
      '#default_value' => $keys,
      '#description' => $this->t('It is replayed first, whatever its rank in the log.'),
    ];
    $form['type'] = [
      '#type' => 'radios',
      '#title' => $this->t('Change'),
      '#options' => [
        ProposalInterface::TYPE_SYNONYM => $this->t('Synonyms'),
        ProposalInterface::TYPE_RULE => $this->t('Ranking rule: pins, boosts, hidden items'),
      ],
      '#default_value' => $type,
      '#disabled' => !$is_new,
    ];
    $form['label'] = [
      '#type' => 'textfield',
      '#title' => $this->t('Label of the resulting configuration'),
      '#maxlength' => 255,
      '#default_value' => $payload['label'] ?? '',
      '#description' => $this->t('Defaults to the query.'),
    ];

    $synonym_visible = ['visible' => [':input[name="type"]' => ['value' => ProposalInterface::TYPE_SYNONYM]]];
    $rule_visible = ['visible' => [':input[name="type"]' => ['value' => ProposalInterface::TYPE_RULE]]];

    $form['synonym'] = [
      '#type' => 'fieldset',
      '#title' => $this->t('Synonyms'),
      '#states' => $synonym_visible,
      '#tree' => TRUE,
    ];
    $default_language = $is_new ? (string) $request->query->get('langcode', '') : (string) ($payload['language'] ?? '');
    $languages = $this->languageResolver->options();
    $form['synonym']['language'] = [
      '#type' => 'select',
      '#title' => $this->t('Language'),
      '#options' => ['' => $this->t('Every language')] + $languages,
      // A query logged on a multilingual site is a word of its language.
      '#default_value' => $this->languageResolver->isMultilingual() && isset($languages[$default_language]) ? $default_language : '',
      '#access' => $this->languageResolver->isMultilingual(),
    ];
    $form['synonym']['type'] = [
      '#type' => 'radios',
      '#title' => $this->t('Type'),
      '#options' => [
        SynonymSetInterface::TYPE_ONE_WAY => $this->t('One-way: the terms also find the expansions'),
        SynonymSetInterface::TYPE_EQUIVALENT => $this->t('Equivalent: every term finds every other term'),
      ],
      '#default_value' => $payload['type'] ?? SynonymSetInterface::TYPE_ONE_WAY,
    ];
    $form['synonym']['terms'] = [
      '#type' => 'textarea',
      '#title' => $this->t('Terms'),
      '#description' => $this->t('One per line.'),
      '#rows' => 3,
      '#default_value' => implode("\n", (array) ($payload['terms'] ?? ($keys !== '' ? [$keys] : []))),
    ];
    $form['synonym']['expansions'] = [
      '#type' => 'textarea',
      '#title' => $this->t('Expansions'),
      '#description' => $this->t('One per line; used by one-way sets.'),
      '#rows' => 3,
      '#default_value' => implode("\n", (array) ($payload['expansions'] ?? [])),
    ];

    $form['rule'] = [
      '#type' => 'fieldset',
      '#title' => $this->t('Ranking rule'),
      '#states' => $rule_visible,
      '#tree' => TRUE,
    ];
    $form['rule']['match'] = [
      '#type' => 'radios',
      '#title' => $this->t('Apply when the query'),
      '#options' => [
        RelevanceRuleInterface::MATCH_EXACT => $this->t('is exactly a trigger'),
        RelevanceRuleInterface::MATCH_CONTAINS => $this->t('contains a trigger as whole words'),
      ],
      '#default_value' => $payload['match'] ?? RelevanceRuleInterface::MATCH_EXACT,
    ];
    $form['rule']['triggers'] = [
      '#type' => 'textarea',
      '#title' => $this->t('Trigger queries'),
      '#description' => $this->t('One per line.'),
      '#rows' => 3,
      '#default_value' => implode("\n", (array) ($payload['triggers'] ?? ($keys !== '' ? [$keys] : []))),
    ];
    $form['rule']['pins'] = [
      '#type' => 'textarea',
      '#title' => $this->t('Pinned items'),
      '#description' => $this->t('One per line, in display order: the page address (for example <code>/node/12</code> or its alias) or the Search API item ID (<code>entity:node/12:en</code>).'),
      '#rows' => 3,
      '#default_value' => implode("\n", (array) ($payload['pins'] ?? [])),
    ];
    $form['rule']['hidden'] = [
      '#type' => 'textarea',
      '#title' => $this->t('Hidden items'),
      '#description' => $this->t('One per line, as a page address or a Search API item ID; never shown for these queries.'),
      '#rows' => 2,
      '#default_value' => implode("\n", (array) ($payload['hidden'] ?? [])),
    ];
    $boost_lines = [];
    foreach ((array) ($payload['boosts'] ?? []) as $boost) {
      $boost_lines[] = $boost['item_id'] . ' | ' . $boost['factor'];
    }
    $form['rule']['boosts'] = [
      '#type' => 'textarea',
      '#title' => $this->t('Boosted items'),
      '#description' => $this->t('One per line as <code>item | multiplier</code>, the item as a page address or a Search API item ID, for example <code>/node/7 | 3</code>.'),
      '#rows' => 3,
      '#default_value' => implode("\n", $boost_lines),
    ];

    $form['rationale'] = [
      '#type' => 'textarea',
      '#title' => $this->t('Why'),
      '#rows' => 3,
      '#default_value' => $proposal->getRationale(),
    ];
    return $form;
  }

  /**
   * {@inheritdoc}
   *
   * @param array<mixed> $form
   *   The form.
   * @param \Drupal\Core\Form\FormStateInterface $form_state
   *   The form state.
   */
  public function validateForm(array &$form, FormStateInterface $form_state): ProposalInterface {
    /** @var \Drupal\search_api_relevance\Entity\ProposalInterface $entity */
    $entity = parent::validateForm($form, $form_state);
    $type = $this->submittedType($form_state);
    $payload = $this->proposalManager->cleanPayload($type, $this->rawPayload($form_state, $type));
    $element = $type === ProposalInterface::TYPE_RULE ? 'rule][triggers' : 'synonym][terms';
    foreach ($this->proposalManager->validate((string) $form_state->getValue('index_id'), $type, $payload) as $error) {
      $form_state->setErrorByName($element, $error);
    }
    $boosts = (string) $form_state->getValue(['rule', 'boosts']);
    if ($type === ProposalInterface::TYPE_RULE && count($payload['boosts']) !== count(TermList::fromText($boosts))) {
      $form_state->setErrorByName('rule][boosts', $this->t('Write each boost as an item, a vertical bar and a multiplier between @min and @max.', [
        '@min' => RelevanceRuleInterface::MIN_FACTOR,
        '@max' => RelevanceRuleInterface::MAX_FACTOR,
      ]));
    }
    return $entity;
  }

  /**
   * {@inheritdoc}
   *
   * @param \Drupal\Core\Entity\EntityInterface $entity
   *   The entity.
   * @param array<string, mixed> $form
   *   The form.
   * @param \Drupal\Core\Form\FormStateInterface $form_state
   *   The form state.
   */
  protected function copyFormValuesToEntity(EntityInterface $entity, array $form, FormStateInterface $form_state): void {
    assert($entity instanceof ProposalInterface);
    $type = $this->submittedType($form_state);
    if ($entity->isNew()) {
      $entity->set('index_id', (string) $form_state->getValue('index_id'));
      $entity->set('type', $type);
      $entity->set('source', ProposalInterface::SOURCE_MANUAL);
      $entity->set('state', ProposalInterface::STATE_PENDING);
    }
    $entity->set('search_keys', $this->proposalManager->normalizeKeys((string) $form_state->getValue('search_keys')));
    $entity->set('rationale', (string) $form_state->getValue('rationale'));
    $payload = $this->proposalManager->cleanPayload($type, $this->rawPayload($form_state, $type));
    $entity->setPayload($payload);
  }

  /**
   * {@inheritdoc}
   *
   * @param array<string, mixed> $form
   *   The form.
   * @param \Drupal\Core\Form\FormStateInterface $form_state
   *   The form state.
   */
  public function save(array $form, FormStateInterface $form_state): int {
    $result = parent::save($form, $form_state);
    $this->messenger()->addStatus($this->t('Saved the proposal. Replay it to see its effect before it can be approved.'));
    $form_state->setRedirectUrl($this->entity->toUrl());
    return $result;
  }

  /**
   * Returns the submitted (or fixed) proposal type.
   */
  private function submittedType(FormStateInterface $form_state): string {
    if (!$this->entity->isNew()) {
      return $this->entity->getProposalType();
    }
    return $form_state->getValue('type') === ProposalInterface::TYPE_RULE ? ProposalInterface::TYPE_RULE : ProposalInterface::TYPE_SYNONYM;
  }

  /**
   * Collects the raw payload values for a type.
   *
   * @return array<string, mixed>
   *   The values, before cleaning.
   */
  private function rawPayload(FormStateInterface $form_state, string $type): array {
    $existing = $this->entity->getPayload();
    $payload = [
      'label' => (string) $form_state->getValue('label'),
      'target' => $existing['target'] ?? NULL,
    ];
    if ($type === ProposalInterface::TYPE_RULE) {
      $boosts = [];
      foreach (TermList::fromText((string) $form_state->getValue(['rule', 'boosts'])) as $line) {
        $parts = array_map('trim', explode('|', $line));
        if (count($parts) === 2) {
          $boosts[] = ['item_id' => $this->itemId($form_state, $parts[0]), 'factor' => $parts[1]];
        }
      }
      $item_ids = fn (string $field): array => array_map(
        fn (string $line): string => $this->itemId($form_state, $line),
        TermList::fromText((string) $form_state->getValue(['rule', $field])),
      );
      return $payload + [
        'match' => (string) $form_state->getValue(['rule', 'match']),
        'triggers' => TermList::fromText((string) $form_state->getValue(['rule', 'triggers'])),
        'pins' => $item_ids('pins'),
        'hidden' => $item_ids('hidden'),
        'boosts' => $boosts,
        'weight' => (int) ($existing['weight'] ?? 0),
      ];
    }
    return $payload + [
      'type' => (string) $form_state->getValue(['synonym', 'type']),
      'language' => (string) $form_state->getValue(['synonym', 'language']),
      'terms' => TermList::fromText((string) $form_state->getValue(['synonym', 'terms'])),
      'expansions' => TermList::fromText((string) $form_state->getValue(['synonym', 'expansions'])),
    ];
  }

  /**
   * Turns a page address into the item ID it stands for.
   *
   * An address the index holds no page of is kept as written, so that
   * validation names it as an item that was not found.
   */
  private function itemId(FormStateInterface $form_state, string $line): string {
    if (!str_starts_with($line, '/') && !preg_match('#^https?://#i', $line)) {
      return $line;
    }
    $index = $this->validator->loadIndex((string) $form_state->getValue('index_id'));
    return ($index ? $this->validator->itemIdFromAddress($index, $line) : NULL) ?? $line;
  }

  /**
   * Returns index labels keyed by ID.
   *
   * @return array<string, string>
   *   The options.
   */
  private function indexOptions(): array {
    $options = [];
    foreach ($this->entityTypeManager->getStorage('search_api_index')->loadMultiple() as $index) {
      $options[(string) $index->id()] = (string) $index->label();
    }
    return $options;
  }

}
