<?php

declare(strict_types=1);

namespace Drupal\search_api_relevance_ai\Form;

use Drupal\ai\AiProviderPluginManager;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Config\TypedConfigManagerInterface;
use Drupal\Core\Form\ConfigFormBase;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Url;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Configures which model drafts proposals, and how often.
 */
final class AiSettingsForm extends ConfigFormBase {

  public function __construct(
    ConfigFactoryInterface $config_factory,
    TypedConfigManagerInterface $typed_config_manager,
    #[Autowire(service: 'ai.provider')]
    protected AiProviderPluginManager $providerManager,
  ) {
    parent::__construct($config_factory, $typed_config_manager);
  }

  /**
   * {@inheritdoc}
   */
  public function getFormId(): string {
    return 'search_api_relevance_ai_settings';
  }

  /**
   * {@inheritdoc}
   *
   * @return string[]
   *   The configuration names.
   */
  protected function getEditableConfigNames(): array {
    return ['search_api_relevance_ai.settings'];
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
    $config = $this->config('search_api_relevance_ai.settings');
    $options = $this->providerManager->getSimpleProviderModelOptions('chat', FALSE);
    $form['provider'] = [
      '#type' => 'select',
      '#title' => $this->t('Chat model'),
      '#options' => ['' => $this->t('The default chat provider of the AI module')] + $options,
      '#default_value' => (string) $config->get('provider'),
      '#description' => $options === []
        ? $this->t('No chat provider is set up yet. <a href=":url">Configure one in the AI module</a>.', [':url' => Url::fromRoute('ai.admin_providers')->toString()])
        : $this->t('Sent to the provider: the redacted query text, the index name, the site language and the instructions below, never the logged searches of other visitors.'),
    ];
    $form['max_candidates'] = [
      '#type' => 'number',
      '#title' => $this->t('Alternatives asked for per query'),
      '#min' => 1,
      '#max' => 10,
      '#required' => TRUE,
      '#default_value' => (int) $config->get('max_candidates'),
      '#description' => $this->t('Every alternative is searched on the index; only the ones that find something go into the proposal.'),
    ];
    $form['min_searches'] = [
      '#type' => 'number',
      '#title' => $this->t('Ask about a query once it found nothing this many times'),
      '#min' => 1,
      '#max' => 1000,
      '#required' => TRUE,
      '#default_value' => (int) $config->get('min_searches'),
    ];
    $form['days'] = [
      '#type' => 'number',
      '#title' => $this->t('Look at zero-result searches from the last'),
      '#field_suffix' => $this->t('days'),
      '#min' => 1,
      '#max' => 365,
      '#required' => TRUE,
      '#default_value' => (int) $config->get('days'),
    ];
    $form['retry_days'] = [
      '#type' => 'number',
      '#title' => $this->t('Leave a query alone for'),
      '#field_suffix' => $this->t('days'),
      '#min' => 1,
      '#max' => 365,
      '#required' => TRUE,
      '#default_value' => (int) $config->get('retry_days'),
      '#description' => $this->t('A query the model could not help with (no suggestion found anything, or the reply was unreadable) is not sent again for this long. Spam, typos and personal data would otherwise cost money on every run.'),
    ];
    $form['max_match_share'] = [
      '#type' => 'number',
      '#title' => $this->t('Drop suggestions that match more than this share of the index'),
      '#field_suffix' => '%',
      '#min' => 1,
      '#max' => 100,
      '#required' => TRUE,
      '#default_value' => (int) $config->get('max_match_share'),
      '#description' => $this->t('A brand name or a generic word finds results on any catalogue. A suggestion matching a large share of the items would turn the query into almost everything, so it is not offered. Not applied to indexes under 20 items.'),
    ];
    $form['instructions'] = [
      '#type' => 'textarea',
      '#title' => $this->t('Extra instructions for the model'),
      '#rows' => 3,
      '#default_value' => (string) $config->get('instructions'),
      '#description' => $this->t('For example: "This is a hardware store; prefer trade names of products."'),
    ];
    $form['cron'] = [
      '#type' => 'details',
      '#title' => $this->t('Automatic drafting'),
      '#open' => TRUE,
      '#tree' => TRUE,
    ];
    $form['cron']['enabled'] = [
      '#type' => 'checkbox',
      '#title' => $this->t('Draft proposals on cron'),
      '#description' => $this->t('Each cron run sends a few of the most frequent zero-result queries to the model, skipping queries that were tried recently, up to the daily limit below. Drafts are only proposals: nothing changes until a person replays and approves them. Each request costs money.'),
      '#default_value' => (bool) $config->get('cron.enabled'),
    ];
    $form['cron']['limit'] = [
      '#type' => 'number',
      '#title' => $this->t('Queries per cron run, per index'),
      '#min' => 1,
      '#max' => 50,
      '#required' => TRUE,
      '#default_value' => (int) $config->get('cron.limit'),
    ];
    $form['cron']['daily_limit'] = [
      '#type' => 'number',
      '#title' => $this->t('Requests per day'),
      '#min' => 1,
      '#max' => 10000,
      '#required' => TRUE,
      '#default_value' => (int) $config->get('cron.daily_limit'),
      '#description' => $this->t('The most requests cron sends to the provider in one day (UTC). It stops there, and the status report says so.'),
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
    $this->config('search_api_relevance_ai.settings')
      ->set('provider', (string) $form_state->getValue('provider'))
      ->set('max_candidates', (int) $form_state->getValue('max_candidates'))
      ->set('min_searches', (int) $form_state->getValue('min_searches'))
      ->set('days', (int) $form_state->getValue('days'))
      ->set('retry_days', (int) $form_state->getValue('retry_days'))
      ->set('max_match_share', (int) $form_state->getValue('max_match_share'))
      ->set('instructions', (string) $form_state->getValue('instructions'))
      ->set('cron.enabled', (bool) $form_state->getValue(['cron', 'enabled']))
      ->set('cron.limit', (int) $form_state->getValue(['cron', 'limit']))
      ->set('cron.daily_limit', (int) $form_state->getValue(['cron', 'daily_limit']))
      ->save();
    parent::submitForm($form, $form_state);
  }

}
