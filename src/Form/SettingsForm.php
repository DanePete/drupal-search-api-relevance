<?php

declare(strict_types=1);

namespace Drupal\search_api_relevance\Form;

use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Config\TypedConfigManagerInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Form\ConfigFormBase;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Url;
use Drupal\search_api_relevance\Text\Redactor;

/**
 * Configures logging, redaction, click tracking and replay limits.
 */
final class SettingsForm extends ConfigFormBase {

  /**
   * Blank pattern rows offered for adding new patterns.
   */
  private const BLANK_PATTERN_ROWS = 2;

  public function __construct(
    ConfigFactoryInterface $config_factory,
    TypedConfigManagerInterface $typed_config_manager,
    protected EntityTypeManagerInterface $entityTypeManager,
  ) {
    parent::__construct($config_factory, $typed_config_manager);
  }

  /**
   * {@inheritdoc}
   */
  public function getFormId(): string {
    return 'search_api_relevance_settings';
  }

  /**
   * {@inheritdoc}
   *
   * @return string[]
   *   The configuration names.
   */
  protected function getEditableConfigNames(): array {
    return ['search_api_relevance.settings'];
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
    $config = $this->config('search_api_relevance.settings');

    $form['logging'] = [
      '#type' => 'details',
      '#title' => $this->t('Query logging'),
      '#open' => TRUE,
      '#tree' => TRUE,
    ];
    $form['logging']['enabled'] = [
      '#type' => 'checkbox',
      '#title' => $this->t('Log searches'),
      '#description' => $this->t('Stores the redacted, normalized keys, the index, the result count, the page and the time. Never IP addresses, user IDs, sessions or cookies. Entries are written after the response is sent.'),
      '#default_value' => (bool) $config->get('logging.enabled'),
    ];
    $index_options = [];
    foreach ($this->entityTypeManager->getStorage('search_api_index')->loadMultiple() as $index) {
      $index_options[(string) $index->id()] = (string) $index->label();
    }
    $form['logging']['indexes'] = [
      '#type' => 'checkboxes',
      '#title' => $this->t('Indexes to log'),
      '#description' => $this->t('Leave all unchecked to log every index.'),
      '#options' => $index_options,
      '#default_value' => array_values(array_filter((array) $config->get('logging.indexes'))),
      '#access' => $index_options !== [],
    ];
    $form['logging']['sample_rate'] = [
      '#type' => 'number',
      '#title' => $this->t('Sample rate'),
      '#field_suffix' => '%',
      '#description' => $this->t('Share of searches that are logged. Reports scale their counts by it, so lowering it on a busy site keeps the numbers meaningful. It cuts what is stored, not what is cached: with "Count every search" on, every keyword page still bypasses the caches.'),
      '#min' => 1,
      '#max' => 100,
      '#required' => TRUE,
      '#default_value' => (int) $config->get('logging.sample_rate'),
    ];
    $form['logging']['retention_days'] = [
      '#type' => 'number',
      '#title' => $this->t('Keep logged searches for'),
      '#field_suffix' => $this->t('days'),
      '#description' => $this->t('Older searches and clicks are deleted on cron.'),
      '#min' => 1,
      '#max' => 3650,
      '#required' => TRUE,
      '#default_value' => (int) $config->get('logging.retention_days'),
    ];
    $form['logging']['max_key_length'] = [
      '#type' => 'number',
      '#title' => $this->t('Longest stored query'),
      '#field_suffix' => $this->t('characters'),
      '#description' => $this->t('Longer queries are cut. Long pasted text is rarely a real search and more often personal data.'),
      '#min' => 16,
      '#max' => 255,
      '#required' => TRUE,
      '#default_value' => (int) $config->get('logging.max_key_length'),
    ];
    $form['logging']['max_per_day'] = [
      '#type' => 'number',
      '#title' => $this->t('Most searches stored per index per day'),
      '#description' => $this->t('A safety valve, 0 for none: a crawler that does not announce itself writes a row per request, and reports read the rows. Once an index reaches it, the rest of that day (UTC) is not stored and the status report says so. Use the sample rate to log less on purpose.'),
      '#min' => 0,
      '#max' => 100000000,
      '#required' => TRUE,
      '#default_value' => (int) $config->get('logging.max_per_day'),
    ];
    $form['logging']['count_cached'] = [
      '#type' => 'checkbox',
      '#title' => $this->t('Count every search, including ones a cache would answer'),
      '#description' => $this->t('Off by default. Turning it on keeps keyword result pages out of the page caches, the Search API results cache and the Views output cache, and sends them with "Cache-Control: private", so Varnish and CDNs stop caching every search page too. Each search then runs on the backend. Leave it off when search pages are cached at the edge: searches a cache answers go uncounted, which is the usual trade-off. Pages without keywords stay cacheable either way.'),
      '#default_value' => (bool) $config->get('logging.count_cached'),
    ];
    $form['logging']['request_keys_only'] = [
      '#type' => 'checkbox',
      '#title' => $this->t('Only log what visitors typed'),
      '#description' => $this->t('A search is logged only when its keywords appear in the request (the URL or the submitted form). Searches with keywords fixed in code or in a view, such as a "related items" block, are left out and stay cacheable.'),
      '#default_value' => (bool) $config->get('logging.request_keys_only'),
    ];
    $form['logging']['skip_bots'] = [
      '#type' => 'checkbox',
      '#title' => $this->t('Skip self-declared crawlers'),
      '#description' => $this->t('Requests whose User-Agent names a crawler (bot, spider, crawl) are not logged. Crawlers replay spam and stale queries from links.'),
      '#default_value' => (bool) $config->get('logging.skip_bots'),
    ];
    $form['logging']['excluded_tags'] = [
      '#type' => 'textarea',
      '#title' => $this->t('Query tags never logged'),
      '#description' => $this->t('One Search API query tag per line. The default skips autocomplete requests, which fire on every keystroke.'),
      '#rows' => 3,
      '#default_value' => implode("\n", (array) $config->get('logging.excluded_tags')),
    ];

    $form['redaction'] = [
      '#type' => 'details',
      '#title' => $this->t('Redaction'),
      '#open' => TRUE,
      '#tree' => TRUE,
    ];
    $form['redaction']['enabled'] = [
      '#type' => 'checkbox',
      '#title' => $this->t('Redact personal data before storing a search'),
      '#description' => $this->t('Patterns run in order on the text after it is folded to plain characters (full-width and zero-width characters, dashes and case are handled first), then once more on what is stored. If any pattern fails to run, the search is not stored at all.'),
      '#default_value' => (bool) $config->get('redaction.enabled'),
    ];
    $form['redaction']['patterns'] = [
      '#type' => 'table',
      '#caption' => $this->t('Redaction patterns'),
      '#header' => [$this->t('Name'), $this->t('PCRE pattern'), $this->t('Replacement')],
    ];
    $patterns = array_values((array) $config->get('redaction.patterns'));
    for ($i = 0; $i < count($patterns) + self::BLANK_PATTERN_ROWS; $i++) {
      $pattern = $patterns[$i] ?? ['label' => '', 'pattern' => '', 'replacement' => ''];
      $form['redaction']['patterns'][$i]['label'] = [
        '#type' => 'textfield',
        '#title' => $this->t('Name of pattern @number', ['@number' => $i + 1]),
        '#title_display' => 'invisible',
        '#size' => 24,
        '#maxlength' => 128,
        '#default_value' => $pattern['label'] ?? '',
      ];
      $form['redaction']['patterns'][$i]['pattern'] = [
        '#type' => 'textfield',
        '#title' => $this->t('Pattern @number', ['@number' => $i + 1]),
        '#title_display' => 'invisible',
        '#size' => 60,
        '#maxlength' => 1024,
        '#default_value' => $pattern['pattern'] ?? '',
      ];
      $form['redaction']['patterns'][$i]['replacement'] = [
        '#type' => 'textfield',
        '#title' => $this->t('Replacement for pattern @number', ['@number' => $i + 1]),
        '#title_display' => 'invisible',
        '#size' => 12,
        '#maxlength' => 64,
        '#default_value' => $pattern['replacement'] ?? '',
      ];
    }
    $form['redaction']['help'] = [
      '#type' => 'html_tag',
      '#tag' => 'p',
      '#value' => $this->t('Patterns include delimiters and flags, for example <code>/\b\d{5}\b/u</code>. Clear a pattern to remove it. The defaults redact email addresses, payment card numbers and phone numbers; the phone pattern also catches any run of 7 to 15 digits, which can include part numbers.'),
    ];

    $form['click_tracking'] = [
      '#type' => 'details',
      '#title' => $this->t('Click tracking'),
      '#open' => (bool) $config->get('click_tracking.enabled'),
      '#tree' => TRUE,
    ];
    $form['click_tracking']['enabled'] = [
      '#type' => 'checkbox',
      '#title' => $this->t('Count clicks on search results'),
      '#description' => $this->t('Adds a small script to Search API views on logged indexes. A click sends only the index, the query and the result position; nothing identifies the visitor. Clicks feed the click-through report.'),
      '#default_value' => (bool) $config->get('click_tracking.enabled'),
    ];
    $form['click_tracking']['max_per_hour'] = [
      '#type' => 'number',
      '#title' => $this->t('Clicks accepted per visitor per hour'),
      '#description' => $this->t('Enforced with core flood control under a keyed hash of the address, so no address is stored.'),
      '#min' => 1,
      '#max' => 10000,
      '#required' => TRUE,
      '#default_value' => (int) $config->get('click_tracking.max_per_hour'),
    ];

    $form['replay'] = [
      '#type' => 'details',
      '#title' => $this->t('Replay limits'),
      '#description' => $this->t('A replay runs logged queries against the live index twice, with and without a proposed change, through the page each query was searched on where there is one (so its filters apply). These limits bound the load it can put on the search backend. The review page runs a replay for at most 25 seconds, whatever the time budget; Drush honors the full budget.'),
      '#open' => FALSE,
      '#tree' => TRUE,
    ];
    $roles = [];
    foreach ($this->entityTypeManager->getStorage('user_role')->loadMultiple() as $role) {
      $roles[(string) $role->id()] = (string) $role->label();
    }
    $form['replay']['role'] = [
      '#type' => 'select',
      '#title' => $this->t('Replay as visitors with the role'),
      '#options' => $roles,
      '#default_value' => (string) ($config->get('replay.role') ?: 'anonymous'),
      '#description' => $this->t('Replays search as a stand-in user with this role, so they show what that audience would find. Use a signed-in role on sites where anonymous visitors cannot see content (intranets, B2B shops, membership sites); a replay whose audience sees no items at all cannot be approved.'),
    ];
    $form['replay']['query_limit'] = [
      '#type' => 'number',
      '#title' => $this->t('Most queries replayed'),
      '#min' => 1,
      '#max' => 500,
      '#required' => TRUE,
      '#default_value' => (int) $config->get('replay.query_limit'),
    ];
    $form['replay']['time_limit'] = [
      '#type' => 'number',
      '#title' => $this->t('Time budget'),
      '#field_suffix' => $this->t('seconds'),
      '#min' => 1,
      '#max' => 120,
      '#required' => TRUE,
      '#default_value' => (int) $config->get('replay.time_limit'),
    ];
    $form['replay']['days'] = [
      '#type' => 'number',
      '#title' => $this->t('Replay queries from the last'),
      '#field_suffix' => $this->t('days'),
      '#min' => 1,
      '#max' => 365,
      '#required' => TRUE,
      '#default_value' => (int) $config->get('replay.days'),
    ];
    $form['replay']['results_compared'] = [
      '#type' => 'number',
      '#title' => $this->t('Top results compared per query'),
      '#min' => 1,
      '#max' => 50,
      '#required' => TRUE,
      '#default_value' => (int) $config->get('replay.results_compared'),
    ];

    $form['purge'] = [
      '#type' => 'link',
      '#title' => $this->t('Delete logged searches'),
      '#url' => Url::fromRoute('search_api_relevance.purge'),
      '#attributes' => ['class' => ['button', 'button--danger']],
      '#weight' => 100,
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
  public function validateForm(array &$form, FormStateInterface $form_state): void {
    parent::validateForm($form, $form_state);
    foreach ((array) $form_state->getValue(['redaction', 'patterns']) as $i => $row) {
      $pattern = trim((string) ($row['pattern'] ?? ''));
      if ($pattern === '') {
        continue;
      }
      $error = Redactor::validatePattern($pattern);
      if ($error !== NULL) {
        $form_state->setErrorByName("redaction][patterns][$i][pattern", $this->t('Pattern @number does not compile: @error', [
          '@number' => $i + 1,
          '@error' => $error,
        ]));
      }
    }
    foreach ($this->tags((string) $form_state->getValue(['logging', 'excluded_tags'])) as $tag) {
      if (!preg_match('/^[A-Za-z0-9_:.\-]+$/', $tag)) {
        $form_state->setErrorByName('logging][excluded_tags', $this->t('%tag is not a valid query tag.', ['%tag' => $tag]));
      }
    }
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
    $patterns = [];
    foreach ((array) $form_state->getValue(['redaction', 'patterns']) as $row) {
      $pattern = trim((string) ($row['pattern'] ?? ''));
      if ($pattern === '') {
        continue;
      }
      $patterns[] = [
        'label' => trim((string) ($row['label'] ?? '')) ?: (string) $this->t('Pattern @number', ['@number' => count($patterns) + 1]),
        'pattern' => $pattern,
        'replacement' => (string) ($row['replacement'] ?? ''),
      ];
    }
    $this->config('search_api_relevance.settings')
      ->set('logging.enabled', (bool) $form_state->getValue(['logging', 'enabled']))
      ->set('logging.indexes', array_values(array_filter((array) $form_state->getValue(['logging', 'indexes']), 'is_string')))
      ->set('logging.sample_rate', (int) $form_state->getValue(['logging', 'sample_rate']))
      ->set('logging.retention_days', (int) $form_state->getValue(['logging', 'retention_days']))
      ->set('logging.max_key_length', (int) $form_state->getValue(['logging', 'max_key_length']))
      ->set('logging.max_per_day', (int) $form_state->getValue(['logging', 'max_per_day']))
      ->set('logging.count_cached', (bool) $form_state->getValue(['logging', 'count_cached']))
      ->set('logging.skip_bots', (bool) $form_state->getValue(['logging', 'skip_bots']))
      ->set('logging.request_keys_only', (bool) $form_state->getValue(['logging', 'request_keys_only']))
      ->set('logging.excluded_tags', $this->tags((string) $form_state->getValue(['logging', 'excluded_tags'])))
      ->set('redaction.enabled', (bool) $form_state->getValue(['redaction', 'enabled']))
      ->set('redaction.patterns', $patterns)
      ->set('click_tracking.enabled', (bool) $form_state->getValue(['click_tracking', 'enabled']))
      ->set('click_tracking.max_per_hour', (int) $form_state->getValue(['click_tracking', 'max_per_hour']))
      ->set('replay.role', (string) $form_state->getValue(['replay', 'role']))
      ->set('replay.query_limit', (int) $form_state->getValue(['replay', 'query_limit']))
      ->set('replay.time_limit', (int) $form_state->getValue(['replay', 'time_limit']))
      ->set('replay.days', (int) $form_state->getValue(['replay', 'days']))
      ->set('replay.results_compared', (int) $form_state->getValue(['replay', 'results_compared']))
      ->save();
    parent::submitForm($form, $form_state);
  }

  /**
   * Splits the excluded tags textarea.
   *
   * @return list<string>
   *   Unique, non-empty tags.
   */
  private function tags(string $text): array {
    $tags = array_filter(array_map('trim', preg_split('/[\r\n]+/', $text) ?: []), static fn (string $tag): bool => $tag !== '');
    return array_values(array_unique($tags));
  }

}
