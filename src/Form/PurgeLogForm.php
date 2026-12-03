<?php

declare(strict_types=1);

namespace Drupal\search_api_relevance\Form;

use Drupal\Core\Batch\BatchBuilder;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Form\ConfirmFormBase;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\Core\Url;
use Drupal\search_api_relevance\Logging\LogStorage;
use Drupal\search_api_relevance\Proposal\ReplayScrubber;
use Drupal\search_api_relevance\Text\KeysNormalizer;

/**
 * Deletes logged searches and clicks now: all of them, or only some.
 *
 * For an erasure request ("delete every search containing this name"), or
 * after a redaction pattern was found missing. The queries copied into
 * proposal replays go with them. A filtered delete runs as a batch in small
 * chunks, so a log of tens of millions of rows never holds one long lock or
 * runs past a gateway timeout.
 */
final class PurgeLogForm extends ConfirmFormBase {

  public function __construct(
    protected LogStorage $storage,
    protected EntityTypeManagerInterface $entityTypeManager,
    protected KeysNormalizer $normalizer,
    protected ReplayScrubber $scrubber,
  ) {}

  /**
   * Seconds one batch request spends deleting before it hands back control.
   */
  public const BATCH_SLICE = 4.0;

  /**
   * {@inheritdoc}
   */
  public function getFormId(): string {
    return 'search_api_relevance_purge';
  }

  /**
   * {@inheritdoc}
   */
  public function getQuestion(): TranslatableMarkup {
    return $this->t('Delete logged searches and clicks?');
  }

  /**
   * {@inheritdoc}
   */
  public function getDescription(): TranslatableMarkup {
    return $this->t('Matching searches and clicks are deleted, and so are the copies of those queries in proposal replays and any pending or rejected proposal made for such a query. This cannot be undone. Synonyms, rules and approved proposals are kept; an approved proposal that carries the query as its own is listed afterwards.');
  }

  /**
   * {@inheritdoc}
   */
  public function getConfirmText(): TranslatableMarkup {
    return $this->t('Delete');
  }

  /**
   * {@inheritdoc}
   */
  public function getCancelUrl(): Url {
    return Url::fromRoute('search_api_relevance.settings');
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
    $options = ['' => $this->t('All indexes')];
    foreach ($this->entityTypeManager->getStorage('search_api_index')->loadMultiple() as $index) {
      $options[(string) $index->id()] = (string) $index->label();
    }
    $form['index'] = [
      '#type' => 'select',
      '#title' => $this->t('Delete searches of'),
      '#options' => $options,
      '#default_value' => '',
    ];
    $form['containing'] = [
      '#type' => 'textfield',
      '#title' => $this->t('Only searches containing'),
      '#maxlength' => 255,
      '#description' => $this->t('For an erasure request: a name, an order number or an address. Matches the stored (normalized, lower-case) text anywhere in a query. Leave empty to delete every search of the chosen index.'),
    ];
    $form['count'] = [
      '#type' => 'html_tag',
      '#tag' => 'p',
      '#value' => $this->formatPlural($this->storage->count(), 'One search is logged in total.', '@count searches are logged in total.'),
    ];
    return parent::buildForm($form, $form_state);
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
    $index = (string) $form_state->getValue('index');
    // Folded the way logged keys are (every dash a hyphen), or a name pasted
    // with an en dash would miss the searches it should erase.
    $containing = $this->normalizer->normalizeText($this->normalizer->foldForRedaction((string) $form_state->getValue('containing')));
    $index_id = $index === '' ? NULL : $index;
    $this->logger('search_api_relevance')->notice('Deleting logged searches (@scope@filter).', [
      '@scope' => $index_id ?? 'all indexes',
      '@filter' => $containing === '' ? '' : ', filtered',
    ]);
    if ($index_id === NULL && $containing === '') {
      $deleted = $this->storage->deleteAll();
      $scrubbed = $this->scrubber->scrub();
      self::report($deleted, $scrubbed);
      $form_state->setRedirectUrl($this->getCancelUrl());
      return;
    }
    $batch = (new BatchBuilder())
      ->setTitle($this->t('Deleting logged searches'))
      ->setFinishCallback([static::class, 'batchFinished'])
      ->setProgressMessage($this->t('Deleting, @elapsed elapsed.'))
      ->addOperation([static::class, 'batchDelete'], [LogStorage::CLICK_TABLE, $index_id, $containing])
      ->addOperation([static::class, 'batchDelete'], [LogStorage::LOG_TABLE, $index_id, $containing])
      ->addOperation([static::class, 'batchScrub'], [$index_id, $containing]);
    batch_set($batch->toArray());
    $form_state->setRedirectUrl($this->getCancelUrl());
  }

  /**
   * Batch operation: deletes matching rows for a few seconds at a time.
   *
   * @param string $table
   *   The table.
   * @param string|null $index_id
   *   The index, or NULL for all.
   * @param string $containing
   *   Normalized text, or ''.
   * @param array<string, mixed> $context
   *   The batch context.
   */
  public static function batchDelete(string $table, ?string $index_id, string $containing, array &$context): void {
    $storage = \Drupal::service(LogStorage::class);
    $deadline = microtime(TRUE) + self::BATCH_SLICE;
    do {
      $chunk = $storage->deleteChunk($table, $index_id, $containing === '' ? NULL : $containing);
      if ($table === LogStorage::LOG_TABLE) {
        $context['results']['deleted'] = ($context['results']['deleted'] ?? 0) + $chunk;
      }
    } while ($chunk > 0 && microtime(TRUE) < $deadline);
    // Not finished until a pass finds nothing left to delete.
    $context['finished'] = $chunk === 0 ? 1 : 0.5;
  }

  /**
   * Batch operation: removes the queries from proposal replays and proposals.
   *
   * @param string|null $index_id
   *   The index, or NULL for all.
   * @param string $containing
   *   Normalized text, or ''.
   * @param array<string, mixed> $context
   *   The batch context.
   */
  public static function batchScrub(?string $index_id, string $containing, array &$context): void {
    $context['results']['scrub'] = \Drupal::service(ReplayScrubber::class)->scrub($containing === '' ? NULL : $containing, $index_id);
    $context['finished'] = 1;
  }

  /**
   * Batch finished callback.
   *
   * @param bool $success
   *   Whether the batch completed.
   * @param array<string, mixed> $results
   *   The totals.
   */
  public static function batchFinished(bool $success, array $results): void {
    if (!$success) {
      \Drupal::messenger()->addError(new TranslatableMarkup('Deleting stopped before it finished; run it again to continue.'));
      return;
    }
    $none = ['replays' => 0, 'deleted' => 0, 'approved' => 0];
    self::report((int) ($results['deleted'] ?? 0), $results['scrub'] ?? $none);
  }

  /**
   * Tells the administrator what was deleted.
   *
   * @param int $deleted
   *   Logged searches deleted.
   * @param array{replays: int, deleted: int, approved: int} $scrubbed
   *   What was removed from proposals.
   */
  private static function report(int $deleted, array $scrubbed): void {
    $messenger = \Drupal::messenger();
    $translation = \Drupal::translation();
    $messenger->addStatus($translation->formatPlural($deleted, 'Deleted one logged search.', 'Deleted @count logged searches.'));
    if ($scrubbed['replays'] > 0 || $scrubbed['deleted'] > 0) {
      $messenger->addStatus(new TranslatableMarkup('Removed the queries from @replays proposal replays and deleted @proposals proposals made for them.', [
        '@replays' => $scrubbed['replays'],
        '@proposals' => $scrubbed['deleted'],
      ]));
    }
    if ($scrubbed['approved'] > 0) {
      $messenger->addWarning($translation->formatPlural($scrubbed['approved'], 'One approved proposal still carries the query as its own and became configuration; review its synonym set or rule.', '@count approved proposals still carry the query as their own and became configuration; review their synonym sets or rules.'));
    }
  }

}
