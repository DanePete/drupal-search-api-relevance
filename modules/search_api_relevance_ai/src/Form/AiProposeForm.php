<?php

declare(strict_types=1);

namespace Drupal\search_api_relevance_ai\Form;

use Drupal\Core\Batch\BatchBuilder;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Form\FormBase;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\Core\Url;
use Drupal\search_api\IndexInterface;
use Drupal\search_api_relevance_ai\AiSynonymProposer;
use Drupal\search_api_relevance_ai\ProposeOutcome;

/**
 * Sends one query, or the top zero-result queries, to the model.
 *
 * Runs as a batch: each model call can take seconds, and a batch keeps
 * every request short and shows progress.
 */
final class AiProposeForm extends FormBase {

  public function __construct(
    protected AiSynonymProposer $proposer,
    protected EntityTypeManagerInterface $entityTypeManager,
  ) {}

  /**
   * {@inheritdoc}
   */
  public function getFormId(): string {
    return 'search_api_relevance_ai_propose';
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
  public function buildForm(array $form, FormStateInterface $form_state): array {
    $request = $this->getRequest();
    $options = [];
    foreach ($this->entityTypeManager->getStorage('search_api_index')->loadMultiple() as $index) {
      if ($index->status()) {
        $options[(string) $index->id()] = (string) $index->label();
      }
    }
    if ($this->proposer->provider() === NULL) {
      $this->messenger()->addWarning($this->t('No usable AI chat provider is configured. Choose one in the <a href=":url">AI proposal settings</a>.', [
        ':url' => Url::fromRoute('search_api_relevance_ai.settings')->toString(),
      ]));
    }
    $keys = trim((string) $request->query->get('keys', ''));
    $form['index'] = [
      '#type' => 'select',
      '#title' => $this->t('Search index'),
      '#options' => $options,
      '#required' => TRUE,
      '#default_value' => (string) $request->query->get('index', array_key_first($options) ?? ''),
    ];
    $form['keys'] = [
      '#type' => 'textfield',
      '#title' => $this->t('Query'),
      '#maxlength' => 255,
      '#default_value' => $keys,
      '#description' => $this->t('Leave empty to send the most frequent zero-result queries that have no proposal yet.'),
    ];
    $form['limit'] = [
      '#type' => 'number',
      '#title' => $this->t('How many zero-result queries'),
      '#min' => 1,
      '#max' => 50,
      '#default_value' => 5,
      '#states' => [
        'visible' => [':input[name="keys"]' => ['value' => '']],
      ],
    ];
    $form['notice'] = [
      '#type' => 'html_tag',
      '#tag' => 'p',
      '#value' => $this->t('The redacted query text is sent to the AI provider. Suggested terms that find nothing on the index are dropped; the rest become a proposal that still needs a replay and an approval.'),
    ];
    $form['actions'] = ['#type' => 'actions'];
    $form['actions']['submit'] = [
      '#type' => 'submit',
      '#value' => $this->t('Draft proposals'),
      '#button_type' => 'primary',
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
  public function submitForm(array &$form, FormStateInterface $form_state): void {
    $index_id = (string) $form_state->getValue('index');
    $index = $this->entityTypeManager->getStorage('search_api_index')->load($index_id);
    if (!$index instanceof IndexInterface) {
      return;
    }
    $keys = trim((string) $form_state->getValue('keys'));
    $queries = $keys !== ''
      ? [['keys' => $keys, 'langcode' => (string) $this->getRequest()->query->get('langcode', '')]]
      : $this->proposer->candidates($index, max(1, min(50, (int) $form_state->getValue('limit'))));
    if ($queries === []) {
      $this->messenger()->addStatus($this->t('There are no zero-result queries without a proposal.'));
      return;
    }
    $batch = (new BatchBuilder())
      ->setTitle($this->t('Drafting proposals'))
      ->setFinishCallback([static::class, 'batchFinished'])
      ->setProgressMessage($this->t('Asked about @current of @total queries.'));
    foreach ($queries as $query) {
      $batch->addOperation([static::class, 'batchPropose'], [
        $index_id,
        $query['keys'],
        $keys !== '',
        $query['langcode'],
      ]);
    }
    batch_set($batch->toArray());
    $form_state->setRedirect('entity.search_api_relevance_proposal.collection');
  }

  /**
   * Batch operation: drafts one proposal.
   *
   * @param string $index_id
   *   The index ID.
   * @param string $keys
   *   The query.
   * @param bool $force
   *   Whether to ask even if a proposal exists.
   * @param string $langcode
   *   The language the query was searched in.
   * @param array<string, mixed> $context
   *   The batch context.
   */
  public static function batchPropose(string $index_id, string $keys, bool $force, string $langcode, array &$context): void {
    $index = \Drupal::entityTypeManager()->getStorage('search_api_index')->load($index_id);
    if (!$index instanceof IndexInterface) {
      return;
    }
    $outcome = \Drupal::service(AiSynonymProposer::class)->propose($index, $keys, $force, $langcode);
    $context['results'][$outcome->status] = ($context['results'][$outcome->status] ?? 0) + 1;
  }

  /**
   * Batch finished callback.
   *
   * @param bool $success
   *   Whether the batch completed.
   * @param array<string, int> $results
   *   Outcome counts.
   */
  public static function batchFinished(bool $success, array $results): void {
    $messenger = \Drupal::messenger();
    if (!$success) {
      $messenger->addError(new TranslatableMarkup('Drafting stopped before it finished.'));
      return;
    }
    $created = (int) ($results[ProposeOutcome::CREATED] ?? 0);
    $messenger->addStatus(\Drupal::translation()->formatPlural($created, 'Drafted one proposal; review it before anything changes.', 'Drafted @count proposals; review them before anything changes.'));
    $nothing = (int) ($results[ProposeOutcome::NOTHING_VERIFIED] ?? 0) + (int) ($results[ProposeOutcome::UNREADABLE] ?? 0);
    $exists = (int) ($results[ProposeOutcome::EXISTS] ?? 0) + (int) ($results[ProposeOutcome::TRIED] ?? 0);
    $failed = (int) ($results[ProposeOutcome::FAILED] ?? 0);
    if ($nothing + $exists + $failed > 0) {
      $messenger->addWarning(new TranslatableMarkup('No usable suggestion for @nothing queries, @exists already had a proposal or were tried recently, @failed failed.', [
        '@nothing' => $nothing,
        '@exists' => $exists,
        '@failed' => $failed,
      ]));
    }
  }

}
