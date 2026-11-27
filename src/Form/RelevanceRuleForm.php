<?php

declare(strict_types=1);

namespace Drupal\search_api_relevance\Form;

use Drupal\Component\Transliteration\TransliterationInterface;
use Drupal\Core\Entity\EntityForm;
use Drupal\Core\Entity\EntityInterface;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\search_api_relevance\Entity\RelevanceRule;
use Drupal\search_api_relevance\Entity\RelevanceRuleInterface;
use Drupal\search_api_relevance\Text\TermList;
use Drupal\search_api_relevance\Tuning\TuningValidator;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Adds and edits ranking rules.
 *
 * Item fields autocomplete against one index, so a new rule first asks for
 * its index (without JavaScript: the form rebuilds) and keeps it fixed.
 *
 * @property \Drupal\search_api_relevance\Entity\RelevanceRuleInterface $entity
 */
final class RelevanceRuleForm extends EntityForm {

  /**
   * Empty rows offered for new pins and boosts.
   */
  public const BLANK_ROWS = 3;

  use MachineNameFallbackTrait;

  use MachineNameFallbackTrait;

  public function __construct(
    protected TuningValidator $validator,
    #[Autowire(service: 'transliteration')]
    protected TransliterationInterface $transliteration,
  ) {}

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
    $rule = $this->entity;
    $index_id = $this->indexId($form_state);
    $options = $this->indexOptions();

    $form['index'] = [
      '#type' => 'select',
      '#title' => $this->t('Search index'),
      '#options' => $options,
      '#required' => TRUE,
      '#default_value' => $index_id,
      '#disabled' => $index_id !== '',
      '#description' => $index_id !== ''
        ? $this->t('A rule stays on the index its items belong to.')
        : $this->t('Pinned and boosted items are chosen from this index.'),
    ];
    if ($index_id === '') {
      $form['choose_index'] = [
        '#type' => 'submit',
        '#value' => $this->t('Continue'),
        '#submit' => ['::chooseIndex'],
        '#limit_validation_errors' => [['index']],
      ];
      return $form;
    }

    $form['label'] = [
      '#type' => 'textfield',
      '#title' => $this->t('Label'),
      '#maxlength' => 255,
      '#required' => TRUE,
      '#default_value' => $rule->label(),
    ];
    $form['id'] = [
      '#type' => 'machine_name',
      '#default_value' => $rule->id(),
      '#machine_name' => [
        'exists' => [$this, 'exists'],
      ],
      '#required' => FALSE,
      '#disabled' => !$rule->isNew(),
    ];
    $form['triggers'] = [
      '#type' => 'textarea',
      '#title' => $this->t('Trigger queries'),
      '#description' => $this->t('One per line. Matching ignores case, extra spaces and quotation marks.'),
      '#required' => TRUE,
      '#rows' => 4,
      '#default_value' => implode("\n", $rule->getTriggers()),
    ];
    $form['match'] = [
      '#type' => 'radios',
      '#title' => $this->t('Apply when the query'),
      '#options' => [
        RelevanceRuleInterface::MATCH_EXACT => $this->t('is exactly a trigger'),
        RelevanceRuleInterface::MATCH_CONTAINS => $this->t('contains a trigger as whole words'),
      ],
      '#default_value' => $rule->getMatch(),
    ];

    $labels = [];
    $index = $this->validator->loadIndex($index_id);
    if ($index) {
      $labels = $this->validator->itemLabels($index, array_merge($rule->getPins(), array_column($rule->getBoosts(), 'item_id'), $rule->getHidden()), $this->currentUser());
    }
    $autocomplete = [
      '#autocomplete_route_name' => 'search_api_relevance.item_autocomplete',
      '#autocomplete_route_parameters' => ['search_api_index' => $index_id],
    ];

    $form['pins'] = [
      '#type' => 'table',
      '#caption' => $this->t('Pinned items, shown first in this order'),
      '#header' => [$this->t('Item')],
      '#tree' => TRUE,
    ];
    $pins = $rule->getPins();
    for ($i = 0; $i < count($pins) + self::BLANK_ROWS; $i++) {
      $item_id = $pins[$i] ?? '';
      $form['pins'][$i]['item_id'] = [
        '#type' => 'textfield',
        '#title' => $this->t('Pinned item @number', ['@number' => $i + 1]),
        '#title_display' => 'invisible',
        '#maxlength' => 255,
        '#default_value' => $item_id,
        '#description' => $item_id !== '' ? $this->itemDescription($item_id, $labels) : '',
      ] + $autocomplete;
    }

    $form['boosts'] = [
      '#type' => 'table',
      '#caption' => $this->t('Boosted items'),
      '#header' => [$this->t('Item'), $this->t('Score multiplier')],
      '#tree' => TRUE,
    ];
    $boosts = $rule->getBoosts();
    for ($i = 0; $i < count($boosts) + self::BLANK_ROWS; $i++) {
      $boost = $boosts[$i] ?? ['item_id' => '', 'factor' => 2.0];
      $form['boosts'][$i]['item_id'] = [
        '#type' => 'textfield',
        '#title' => $this->t('Boosted item @number', ['@number' => $i + 1]),
        '#title_display' => 'invisible',
        '#maxlength' => 255,
        '#default_value' => $boost['item_id'],
        '#description' => $boost['item_id'] !== '' ? $this->itemDescription($boost['item_id'], $labels) : '',
      ] + $autocomplete;
      $form['boosts'][$i]['factor'] = [
        '#type' => 'number',
        '#title' => $this->t('Multiplier for boosted item @number', ['@number' => $i + 1]),
        '#title_display' => 'invisible',
        '#min' => RelevanceRuleInterface::MIN_FACTOR,
        '#max' => RelevanceRuleInterface::MAX_FACTOR,
        '#step' => 0.01,
        '#default_value' => $boost['factor'],
      ];
    }
    $form['hidden'] = [
      '#type' => 'table',
      '#caption' => $this->t('Hidden items, never shown for these queries'),
      '#header' => [$this->t('Item')],
      '#tree' => TRUE,
    ];
    $hidden = $rule->getHidden();
    for ($i = 0; $i < count($hidden) + self::BLANK_ROWS; $i++) {
      $item_id = $hidden[$i] ?? '';
      $form['hidden'][$i]['item_id'] = [
        '#type' => 'textfield',
        '#title' => $this->t('Hidden item @number', ['@number' => $i + 1]),
        '#title_display' => 'invisible',
        '#maxlength' => 255,
        '#default_value' => $item_id,
        '#description' => $item_id !== '' ? $this->itemDescription($item_id, $labels) : '',
      ] + $autocomplete;
    }
    $form['rows_help'] = [
      '#type' => 'html_tag',
      '#tag' => 'p',
      '#value' => $this->t("Save to get more empty rows. A multiplier above 1 lifts an item, below 1 buries it. Pins and boosts apply only while results are sorted by relevance, and a pinned item is shown only when the search's filters and access checks allow it. Hidden items stay hidden whatever the sort order."),
    ];
    $form['weight'] = [
      '#type' => 'number',
      '#title' => $this->t('Weight'),
      '#description' => $this->t('When several rules match, lighter rules pin first.'),
      '#default_value' => $rule->getWeight(),
    ];
    $form['status'] = [
      '#type' => 'checkbox',
      '#title' => $this->t('Enabled'),
      '#default_value' => $rule->status(),
    ];
    return $form;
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
   *   The actions.
   */
  protected function actions(array $form, FormStateInterface $form_state): array {
    if ($this->indexId($form_state) === '') {
      return [];
    }
    return parent::actions($form, $form_state);
  }

  /**
   * Submit handler: remembers the chosen index and rebuilds the form.
   *
   * @param array<mixed> $form
   *   The form.
   * @param \Drupal\Core\Form\FormStateInterface $form_state
   *   The form state.
   */
  public function chooseIndex(array &$form, FormStateInterface $form_state): void {
    $form_state->set('index', (string) $form_state->getValue('index'));
    $form_state->setRebuild();
  }

  /**
   * {@inheritdoc}
   *
   * @param array<mixed> $form
   *   The form.
   * @param \Drupal\Core\Form\FormStateInterface $form_state
   *   The form state.
   */
  public function validateForm(array &$form, FormStateInterface $form_state): void {
    $this->ensureMachineName($form_state, 'rule');
    parent::validateForm($form, $form_state);
    if ($form_state->getTriggeringElement()['#parents'] === ['choose_index'] || $this->indexId($form_state) === '') {
      return;
    }
    $values = $this->values($form_state);
    foreach ($this->validator->validateRule($this->indexId($form_state), $values['match'], $values['triggers'], $values['pins'], $values['boosts'], $values['hidden']) as $error) {
      $form_state->setErrorByName('triggers', $error);
    }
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
    assert($entity instanceof RelevanceRuleInterface);
    $values = $this->values($form_state);
    $entity->set('label', trim((string) $form_state->getValue('label')));
    if ($entity->isNew()) {
      $entity->set('id', (string) $form_state->getValue('id'));
      $entity->set('index', $this->indexId($form_state));
    }
    $entity->set('match', $values['match']);
    $entity->set('triggers', $values['triggers']);
    $entity->set('pins', $values['pins']);
    $entity->set('boosts', $values['boosts']);
    $entity->set('hidden', $values['hidden']);
    $entity->set('weight', (int) $form_state->getValue('weight'));
    $entity->set('status', (bool) $form_state->getValue('status'));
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
    $this->messenger()->addStatus($this->t('Saved the %label rule.', ['%label' => $this->entity->label()]));
    $index = $this->validator->loadIndex($this->entity->getIndexId());
    if ($index && !$index->isValidProcessor('search_api_relevance_rules')) {
      $this->messenger()->addWarning($this->t('The %index index does not have the "Ranking rules" processor enabled, so this rule has no effect yet.', ['%index' => $index->label()]));
    }
    $form_state->setRedirectUrl($this->entity->toUrl('collection'));
    return $result;
  }

  /**
   * Describes an item under its field.
   *
   * Descriptions are admin-filtered HTML, and item titles are content, so
   * the title goes in as an escaped placeholder.
   *
   * @param string $item_id
   *   The item ID.
   * @param array<string, string> $labels
   *   Known labels keyed by item ID.
   */
  private function itemDescription(string $item_id, array $labels): TranslatableMarkup {
    return isset($labels[$item_id])
      ? $this->t('Item: @label', ['@label' => $labels[$item_id]])
      : $this->t('Not found in the index');
  }

  /**
   * Machine name callback.
   */
  public function exists(string $id): bool {
    return (bool) $this->entityTypeManager->getStorage('search_api_relevance_rule')->load($id);
  }

  /**
   * Returns the index the form works on, or '' while none is chosen.
   */
  private function indexId(FormStateInterface $form_state): string {
    if (!$this->entity->isNew()) {
      return $this->entity->getIndexId();
    }
    $chosen = (string) ($form_state->get('index') ?? '');
    if ($chosen === '') {
      $requested = (string) $this->getRequest()->query->get('index', '');
      $options = $this->indexOptions();
      if (isset($options[$requested])) {
        $chosen = $requested;
      }
      elseif (count($options) === 1) {
        $chosen = (string) array_key_first($options);
      }
    }
    return $chosen;
  }

  /**
   * Reads and cleans the submitted rule values.
   *
   * @return array{match: string, triggers: list<string>, pins: list<string>, boosts: list<array{item_id: string, factor: float}>, hidden: list<string>}
   *   The values.
   */
  private function values(FormStateInterface $form_state): array {
    $pins = [];
    foreach ((array) $form_state->getValue('pins') as $row) {
      $item_id = trim((string) ($row['item_id'] ?? ''));
      if ($item_id !== '' && !in_array($item_id, $pins, TRUE)) {
        $pins[] = $item_id;
      }
    }
    $boosts = [];
    foreach ((array) $form_state->getValue('boosts') as $row) {
      if (trim((string) ($row['item_id'] ?? '')) !== '') {
        $boosts[] = ['item_id' => (string) $row['item_id'], 'factor' => (float) ($row['factor'] ?? 1)];
      }
    }
    return [
      'match' => $form_state->getValue('match') === RelevanceRuleInterface::MATCH_CONTAINS ? RelevanceRuleInterface::MATCH_CONTAINS : RelevanceRuleInterface::MATCH_EXACT,
      'triggers' => TermList::clean(TermList::fromText((string) $form_state->getValue('triggers')), 255),
      'pins' => $pins,
      'boosts' => RelevanceRule::cleanBoosts($boosts),
      'hidden' => RelevanceRule::cleanIds(array_column((array) $form_state->getValue('hidden'), 'item_id')),
    ];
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
