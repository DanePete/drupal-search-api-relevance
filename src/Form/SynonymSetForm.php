<?php

declare(strict_types=1);

namespace Drupal\search_api_relevance\Form;

use Drupal\Component\Transliteration\TransliterationInterface;
use Drupal\Core\Entity\EntityForm;
use Drupal\Core\Entity\EntityInterface;
use Drupal\Core\Form\FormStateInterface;
use Drupal\search_api_relevance\Entity\SynonymSetInterface;
use Drupal\search_api_relevance\Language\QueryLanguageResolver;
use Drupal\search_api_relevance\Text\TermList;
use Drupal\search_api_relevance\Tuning\TuningValidator;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Adds and edits synonym sets.
 *
 * @property \Drupal\search_api_relevance\Entity\SynonymSetInterface $entity
 */
final class SynonymSetForm extends EntityForm {

  use MachineNameFallbackTrait;

  public function __construct(
    protected TuningValidator $validator,
    protected QueryLanguageResolver $languageResolver,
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
    $set = $this->entity;

    $form['label'] = [
      '#type' => 'textfield',
      '#title' => $this->t('Label'),
      '#maxlength' => 255,
      '#required' => TRUE,
      '#default_value' => $set->label(),
    ];
    $form['id'] = [
      '#type' => 'machine_name',
      '#default_value' => $set->id(),
      '#machine_name' => [
        'exists' => [$this, 'exists'],
      ],
      // Not required: the browser fills it in, and the server does when a
      // person presses Save before it has (ensureMachineName()).
      '#required' => FALSE,
      '#disabled' => !$set->isNew(),
    ];
    $form['index'] = [
      '#type' => 'select',
      '#title' => $this->t('Search index'),
      '#options' => $this->indexOptions(),
      '#required' => TRUE,
      '#default_value' => $set->getIndexId() ?: $this->getRequest()->query->get('index'),
      '#description' => $this->t('Synonyms apply only on indexes with the "Synonyms (query time)" processor enabled.'),
    ];
    $form['language'] = [
      '#type' => 'select',
      '#title' => $this->t('Language'),
      '#options' => ['' => $this->t('Every language')] + $this->languageResolver->options(),
      '#default_value' => $set->getLanguage(),
      '#description' => $this->t('Synonyms are words of one language. A set for one language expands only searches in that language: the language of the query, its language filter, or the page.'),
      '#access' => $this->languageResolver->isMultilingual() || $set->getLanguage() !== '',
    ];
    $form['type'] = [
      '#type' => 'radios',
      '#title' => $this->t('Type'),
      '#required' => TRUE,
      '#options' => [
        SynonymSetInterface::TYPE_EQUIVALENT => $this->t('Equivalent: every term finds every other term'),
        SynonymSetInterface::TYPE_ONE_WAY => $this->t('One-way: the terms also find the expansions, not the reverse'),
      ],
      '#default_value' => $set->getSynonymType(),
    ];
    $form['terms'] = [
      '#type' => 'textarea',
      '#title' => $this->t('Terms'),
      '#description' => $this->t('One per line. Matching ignores case. A multi-word term matches those words typed in that order and is searched as a phrase.'),
      '#required' => TRUE,
      '#rows' => 5,
      '#default_value' => implode("\n", $set->getTerms()),
    ];
    $form['expansions'] = [
      '#type' => 'textarea',
      '#title' => $this->t('Expansions'),
      '#description' => $this->t('One per line. Also searched when any of the terms is typed.'),
      '#rows' => 5,
      '#default_value' => implode("\n", $set->getExpansions()),
      '#states' => [
        'visible' => [
          ':input[name="type"]' => ['value' => SynonymSetInterface::TYPE_ONE_WAY],
        ],
      ],
    ];
    $form['status'] = [
      '#type' => 'checkbox',
      '#title' => $this->t('Enabled'),
      '#default_value' => $set->status(),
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
  public function validateForm(array &$form, FormStateInterface $form_state): void {
    $this->ensureMachineName($form_state, 'synonym_set');
    parent::validateForm($form, $form_state);
    $type = (string) $form_state->getValue('type');
    $terms = TermList::clean(TermList::fromText((string) $form_state->getValue('terms')));
    $expansions = $type === SynonymSetInterface::TYPE_ONE_WAY ? TermList::clean(TermList::fromText((string) $form_state->getValue('expansions'))) : [];
    foreach ($this->validator->validateSynonymSet((string) $form_state->getValue('index'), $type, $terms, $expansions, (string) $form_state->getValue('language')) as $error) {
      $form_state->setErrorByName($type === SynonymSetInterface::TYPE_ONE_WAY && $expansions === [] ? 'expansions' : 'terms', $error);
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
    assert($entity instanceof SynonymSetInterface);
    $type = (string) $form_state->getValue('type');
    $entity->set('label', trim((string) $form_state->getValue('label')));
    if ($entity->isNew()) {
      $entity->set('id', (string) $form_state->getValue('id'));
    }
    $entity->set('index', (string) $form_state->getValue('index'));
    $entity->set('type', $type);
    $entity->set('language', (string) $form_state->getValue('language'));
    $entity->set('terms', TermList::clean(TermList::fromText((string) $form_state->getValue('terms'))));
    $entity->set('expansions', $type === SynonymSetInterface::TYPE_ONE_WAY ? TermList::clean(TermList::fromText((string) $form_state->getValue('expansions'))) : []);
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
    $this->messenger()->addStatus($this->t('Saved the %label synonym set.', ['%label' => $this->entity->label()]));
    $index = $this->validator->loadIndex($this->entity->getIndexId());
    if ($index && !$index->isValidProcessor('search_api_relevance_synonyms')) {
      $this->messenger()->addWarning($this->t('The %index index does not have the "Synonyms (query time)" processor enabled, so this set has no effect yet.', ['%index' => $index->label()]));
    }
    $form_state->setRedirectUrl($this->entity->toUrl('collection'));
    return $result;
  }

  /**
   * Machine name callback.
   */
  public function exists(string $id): bool {
    return (bool) $this->entityTypeManager->getStorage('search_api_relevance_synonym_set')->load($id);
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
