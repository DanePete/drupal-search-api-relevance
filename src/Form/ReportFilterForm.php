<?php

declare(strict_types=1);

namespace Drupal\search_api_relevance\Form;

use Drupal\Core\Form\FormBase;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\StringTranslation\TranslatableMarkup;

/**
 * The index and period filter shown above every report.
 *
 * A GET form, so a filtered report has a URL that can be bookmarked and
 * shared, and the pager keeps the filter.
 */
final class ReportFilterForm extends FormBase {

  /**
   * Returns the selectable periods.
   *
   * @return array<int, \Drupal\Core\StringTranslation\TranslatableMarkup>
   *   Labels keyed by number of days.
   */
  public static function periods(): array {
    return [
      1 => new TranslatableMarkup('Last 24 hours'),
      7 => new TranslatableMarkup('Last 7 days'),
      30 => new TranslatableMarkup('Last 30 days'),
      90 => new TranslatableMarkup('Last 90 days'),
      365 => new TranslatableMarkup('Last 365 days'),
    ];
  }

  /**
   * {@inheritdoc}
   */
  public function getFormId(): string {
    return 'search_api_relevance_report_filter';
  }

  /**
   * {@inheritdoc}
   *
   * @param array<string, mixed> $form
   *   The form.
   * @param \Drupal\Core\Form\FormStateInterface $form_state
   *   The form state.
   * @param array<string, string> $index_options
   *   Index labels keyed by ID, '' meaning all indexes.
   * @param array<string, string> $language_options
   *   Language names keyed by code, '' meaning all; empty to hide the filter.
   *
   * @return array<string, mixed>
   *   The form.
   */
  public function buildForm(array $form, FormStateInterface $form_state, array $index_options = [], array $language_options = []): array {
    $request = $this->getRequest();
    // Mirrors the controller: unknown values fall back to the defaults.
    $index = (string) $request->query->get('index', '');
    $days = (int) $request->query->get('days', 30);
    $form['#method'] = 'get';
    $form['#token'] = FALSE;
    $form['#attributes']['class'][] = 'search-api-relevance-report-filter';
    $form['#weight'] = -20;
    $form['#after_build'][] = [static::class, 'removeFormIds'];

    $form['filters'] = [
      '#type' => 'container',
      '#attributes' => ['class' => ['form--inline', 'clearfix']],
    ];
    $form['filters']['index'] = [
      '#type' => 'select',
      '#title' => $this->t('Index'),
      '#options' => $index_options,
      '#default_value' => array_key_exists($index, $index_options) ? $index : '',
    ];
    if ($language_options !== []) {
      $langcode = (string) $request->query->get('langcode', '');
      $form['filters']['langcode'] = [
        '#type' => 'select',
        '#title' => $this->t('Language'),
        '#options' => $language_options,
        '#default_value' => array_key_exists($langcode, $language_options) ? $langcode : '',
      ];
    }
    $form['filters']['days'] = [
      '#type' => 'select',
      '#title' => $this->t('Period'),
      '#options' => self::periods(),
      '#default_value' => array_key_exists($days, self::periods()) ? $days : 30,
    ];
    $form['filters']['actions'] = ['#type' => 'actions'];
    $form['filters']['actions']['submit'] = [
      '#type' => 'submit',
      '#value' => $this->t('Filter'),
      // No "op" parameter in the report URL.
      '#name' => '',
    ];
    return $form;
  }

  /**
   * Drops the form API fields that would clutter a GET URL.
   *
   * @param array<string, mixed> $form
   *   The built form.
   *
   * @return array<string, mixed>
   *   The form without form_build_id and form_id.
   */
  public static function removeFormIds(array $form): array {
    unset($form['form_build_id'], $form['form_id']);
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
    // A GET form: the browser submits the values in the URL.
  }

}
