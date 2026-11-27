<?php

declare(strict_types=1);

namespace Drupal\search_api_relevance\Controller;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\Controller\ControllerBase;
use Drupal\Core\Datetime\DateFormatterInterface;
use Drupal\Core\Pager\PagerManagerInterface;
use Drupal\Core\Url;
use Drupal\search_api_relevance\Entity\ProposalInterface;
use Drupal\search_api_relevance\Form\ReportFilterForm;
use Drupal\search_api_relevance\Language\QueryLanguageResolver;
use Drupal\search_api_relevance\Report\ReportFilter;
use Drupal\search_api_relevance\Report\ReportRepository;
use Symfony\Component\HttpFoundation\RequestStack;

/**
 * Renders the search relevance reports.
 *
 * Reports read the log on every request and are never cached: they are
 * admin-only and always meant to show the latest numbers.
 */
final class ReportController extends ControllerBase {

  /**
   * Rows per report page.
   */
  public const PER_PAGE = 50;

  /**
   * The index found by onlyIndex(), once looked up.
   *
   * @var array<string, string|null>
   */
  protected array $onlyIndex = [];

  public function __construct(
    protected ReportRepository $reports,
    protected PagerManagerInterface $pagerManager,
    protected DateFormatterInterface $dateFormatter,
    protected TimeInterface $time,
    protected RequestStack $requestStack,
    protected QueryLanguageResolver $languageResolver,
  ) {}

  /**
   * Lists the most frequent queries.
   *
   * @return array<string, mixed>
   *   A render array.
   */
  public function topQueries(): array {
    $filter = $this->filter();
    $total = $this->reports->countQueries($filter);
    $page = $this->pagerManager->createPager($total, self::PER_PAGE)->getCurrentPage();
    $rows = [];
    $languages = $this->languageColumn();
    foreach ($this->reports->topQueries($filter, self::PER_PAGE, $page * self::PER_PAGE) as $row) {
      $rows[] = [
        $row['keys'],
        ...($languages !== NULL ? [$languages[$row['langcode']] ?? $row['langcode']] : []),
        $this->formatNumber($row['searches']),
        $this->formatDecimal($row['avg_results']),
        $this->formatPercent($row['zero_rate']),
        $this->dateFormatter->format($row['last_seen'], 'short'),
      ];
    }
    $build = $this->page($filter);
    $build['table'] = $this->scrollable([
      '#type' => 'table',
      '#caption' => $this->t('Most frequent searches'),
      '#header' => [
        $this->t('Query'),
        ...($languages !== NULL ? [$this->t('Language')] : []),
        $this->t('Searches'),
        $this->t('Average results'),
        $this->t('Zero-result share'),
        $this->t('Last searched'),
      ],
      '#rows' => $rows,
      '#empty' => $this->t('No searches were logged in this period.'),
    ]);
    $build['pager'] = ['#type' => 'pager'];
    return $build;
  }

  /**
   * Lists queries that found nothing.
   *
   * @return array<string, mixed>
   *   A render array.
   */
  public function zeroResults(): array {
    $filter = $this->filter();
    $total = $this->reports->countZeroResultQueries($filter);
    $page = $this->pagerManager->createPager($total, self::PER_PAGE)->getCurrentPage();
    $can_propose = $this->currentUser()->hasPermission('propose search api relevance changes') || $this->currentUser()->hasPermission('administer search api relevance');

    $languages = $this->languageColumn();
    $header = [
      $this->t('Query'),
      ...($languages !== NULL ? [$this->t('Language')] : []),
      $this->t('Zero-result searches'),
      $this->t('All searches'),
      $this->t('Last found nothing'),
      $this->t('Status'),
    ];
    if ($can_propose) {
      $header[] = $this->t('Operations');
    }
    $rows = [];
    foreach ($this->reports->zeroResultQueries($filter, self::PER_PAGE, $page * self::PER_PAGE) as $row) {
      $cells = [
        $row['keys'],
        ...($languages !== NULL ? [$languages[$row['langcode']] ?? $row['langcode']] : []),
        $this->formatNumber($row['zero']),
        $this->formatNumber($row['searches']),
        $this->dateFormatter->format($row['last_zero'], 'short'),
        $row['recovered'] ? $this->t('Found results since') : $this->t('Still finds nothing'),
      ];
      if ($can_propose) {
        $cells[] = ['data' => $this->operations($filter, $row['keys'], $row['langcode'])];
      }
      $rows[] = $cells;
    }

    $build = $this->page($filter);
    $build['help'] = [
      '#type' => 'html_tag',
      '#tag' => 'p',
      '#value' => $this->t('Searches that returned no results. "Found results since" means a later search for the same words did find something, for example after a synonym was approved.'),
      '#weight' => -5,
    ];
    if ($can_propose && $filter->indexId === NULL && $this->onlyIndex() === NULL) {
      $build['index_hint'] = [
        '#type' => 'html_tag',
        '#tag' => 'p',
        '#value' => $this->t('Choose an index above to propose fixes.'),
        '#weight' => -4,
      ];
    }
    $build['table'] = $this->scrollable([
      '#type' => 'table',
      '#caption' => $this->t('Searches that found nothing'),
      '#header' => $header,
      '#rows' => $rows,
      '#empty' => $this->t('No zero-result searches were logged in this period.'),
    ]);
    $build['pager'] = ['#type' => 'pager'];
    return $build;
  }

  /**
   * Lists click-through for the most searched queries.
   *
   * @return array<string, mixed>
   *   A render array.
   */
  public function clickThrough(): array {
    $filter = $this->filter();
    $build = $this->page($filter);
    if (!$this->config('search_api_relevance.settings')->get('click_tracking.enabled')) {
      $build['disabled'] = [
        '#type' => 'html_tag',
        '#tag' => 'p',
        '#value' => $this->t('Click tracking is off, so there is nothing to report. It can be switched on in the <a href=":url">settings</a>.', [
          ':url' => Url::fromRoute('search_api_relevance.settings')->toString(),
        ]),
      ];
    }
    $rows = [];
    foreach ($this->reports->clickThrough($filter, 5, 100) as $row) {
      $rows[] = [
        $row['keys'],
        $this->formatNumber($row['searches']),
        $this->formatNumber($row['clicks']),
        $this->formatPercent($row['ctr']),
        $row['mean_position'] === NULL ? $this->t('n/a') : $this->formatDecimal($row['mean_position']),
      ];
    }
    $build['help'] = [
      '#type' => 'html_tag',
      '#tag' => 'p',
      '#value' => $this->t('The 100 most searched queries with at least five searches, lowest click-through first. A low rate suggests the results did not answer the question.'),
      '#weight' => -5,
    ];
    $build['table'] = $this->scrollable([
      '#type' => 'table',
      '#caption' => $this->t('Click-through by query'),
      '#header' => [
        $this->t('Query'),
        $this->t('Searches'),
        $this->t('Result clicks'),
        $this->t('Click-through'),
        $this->t('Mean clicked position'),
      ],
      '#rows' => $rows,
      '#empty' => $this->t('No query has enough searches in this period.'),
    ]);
    return $build;
  }

  /**
   * Shows daily totals.
   *
   * @return array<string, mixed>
   *   A render array.
   */
  public function trends(): array {
    $filter = $this->filter();
    $timezone = new \DateTimeZone((string) ($this->config('system.date')->get('timezone.default') ?: 'UTC'));
    $rows = [];
    foreach (array_reverse($this->reports->trend($filter, $timezone), TRUE) as $date => $day) {
      $rows[] = [
        $date,
        $this->formatNumber((int) $day['searches']),
        $this->formatNumber((int) $day['zero']),
        $this->formatPercent($day['searches'] > 0 ? $day['zero'] / $day['searches'] : 0.0),
        $this->formatNumber((int) $day['clicks']),
      ];
    }
    $build = $this->page($filter);
    $build['table'] = $this->scrollable([
      '#type' => 'table',
      '#caption' => $this->t('Searches per day (@timezone), newest first', ['@timezone' => $timezone->getName()]),
      '#header' => [
        $this->t('Day'),
        $this->t('Searches'),
        $this->t('Zero-result searches'),
        $this->t('Zero-result share'),
        $this->t('Result clicks'),
      ],
      '#rows' => $rows,
      '#empty' => $this->t('No days in this period.'),
    ]);
    return $build;
  }

  /**
   * Wraps a table in a keyboard-scrollable region for narrow screens.
   *
   * @param array<string, mixed> $table
   *   The table render array.
   *
   * @return array<string, mixed>
   *   The wrapped table.
   */
  protected function scrollable(array $table): array {
    return [
      '#type' => 'container',
      '#attributes' => [
        'class' => ['search-api-relevance-scroll'],
        'tabindex' => '0',
        'role' => 'region',
        'aria-label' => (string) ($table['#caption'] ?? $this->t('Report')),
      ],
      'table' => $table,
    ];
  }

  /**
   * Builds the shared top of every report: filters and headline numbers.
   *
   * @return array<string, mixed>
   *   A render array.
   */
  protected function page(ReportFilter $filter): array {
    $summary = $this->reports->summary($filter);
    $sample_rate = (int) $this->config('search_api_relevance.settings')->get('logging.sample_rate');
    $stats = [
      ['label' => $this->t('Searches'), 'value' => $this->formatNumber($summary['searches'])],
      ['label' => $this->t('Distinct queries'), 'value' => $this->formatNumber($summary['distinct'])],
      [
        'label' => $this->t('Searches that found nothing'),
        'value' => $this->formatNumber($summary['zero']) . ' (' . $this->formatPercent($summary['zero_rate']) . ')',
      ],
      ['label' => $this->t('Result clicks'), 'value' => $this->formatNumber($summary['clicks'])],
    ];
    $build = [
      '#cache' => ['max-age' => 0],
      '#attached' => ['library' => ['search_api_relevance/admin']],
      'filters' => $this->formBuilder()->getForm(ReportFilterForm::class, $this->indexOptions(), $this->languageResolver->isMultilingual() ? $this->languageOptions() : []),
      'summary' => [
        '#theme' => 'search_api_relevance_stats',
        '#title' => $this->t('Summary'),
        '#stats' => $stats,
        '#weight' => -10,
      ],
    ];
    if ($sample_rate < 100) {
      $build['sampling'] = [
        '#type' => 'html_tag',
        '#tag' => 'p',
        '#value' => $this->t('Only @rate% of searches are logged; counts are estimates scaled from that sample.', [
          '@rate' => $sample_rate,
        ]),
        '#weight' => -9,
      ];
    }
    return $build;
  }

  /**
   * Builds the report filter from the query string.
   */
  protected function filter(): ReportFilter {
    $request = $this->requestStack->getCurrentRequest();
    $days = (int) ($request?->query->get('days') ?? 30);
    if (!array_key_exists($days, ReportFilterForm::periods())) {
      $days = 30;
    }
    $index = (string) ($request?->query->get('index') ?? '');
    if (!array_key_exists($index, $this->indexOptions())) {
      $index = '';
    }
    $langcode = (string) ($request?->query->get('langcode') ?? '');
    if (!array_key_exists($langcode, $this->languageOptions())) {
      $langcode = '';
    }
    return ReportFilter::lastDays($days, $this->time->getRequestTime(), $index, $langcode);
  }

  /**
   * Returns the languages a report can be filtered by.
   *
   * @return array<string, string>
   *   Names keyed by language code, with '' for all languages.
   */
  protected function languageOptions(): array {
    $options = ['' => (string) $this->t('All languages')] + $this->languageResolver->options();
    foreach ($this->reports->loggedLanguages() as $langcode) {
      if ($langcode !== '') {
        $options[$langcode] ??= $langcode;
      }
    }
    return $options;
  }

  /**
   * Returns language names for a Language column.
   *
   * NULL on one-language sites, where the column would repeat one word.
   *
   * @return array<string, string>|null
   *   Names keyed by language code.
   */
  protected function languageColumn(): ?array {
    return $this->languageResolver->isMultilingual() ? $this->languageOptions() : NULL;
  }

  /**
   * Returns the indexes a report can be filtered by.
   *
   * @return array<string, string>
   *   Labels keyed by index ID, with '' for all indexes.
   */
  protected function indexOptions(): array {
    $options = ['' => (string) $this->t('All indexes')];
    foreach ($this->entityTypeManager()->getStorage('search_api_index')->loadMultiple() as $index) {
      $options[(string) $index->id()] = (string) $index->label();
    }
    foreach ($this->reports->loggedIndexes() as $id) {
      $options[$id] ??= $id;
    }
    return $options;
  }

  /**
   * Builds the operations for a zero-result query.
   *
   * @return array<string, mixed>
   *   An operations render element.
   */
  protected function operations(ReportFilter $filter, string $keys, string $langcode): array {
    $index_id = $filter->indexId ?? $this->onlyIndex();
    $links = [];
    if ($index_id !== NULL && !$this->isRedacted($keys)) {
      $links['synonym'] = [
        'title' => $this->t('Propose synonyms'),
        'url' => Url::fromRoute('entity.search_api_relevance_proposal.add_form', [], [
          'query' => [
            'index' => $index_id,
            'keys' => $keys,
            'langcode' => $langcode,
            'type' => ProposalInterface::TYPE_SYNONYM,
          ],
        ]),
      ];
      $links['rule'] = [
        'title' => $this->t('Propose pins'),
        'url' => Url::fromRoute('entity.search_api_relevance_proposal.add_form', [], [
          'query' => ['index' => $index_id, 'keys' => $keys, 'type' => ProposalInterface::TYPE_RULE],
        ]),
      ];
    }
    $context = ['keys' => $keys, 'langcode' => $langcode];
    $this->moduleHandler()->alter('search_api_relevance_query_operations', $links, $index_id, $context);
    return ['#type' => 'operations', '#links' => $links];
  }

  /**
   * Returns the index proposals can only be for, when there is one.
   *
   * That is the only index on the site, or else the only index that has
   * logged searches: every row of the reports comes from the logs.
   */
  protected function onlyIndex(): ?string {
    if (!array_key_exists('only', $this->onlyIndex)) {
      $storage = $this->entityTypeManager()->getStorage('search_api_index');
      $ids = array_values($storage->getQuery()->accessCheck(FALSE)->range(0, 2)->execute());
      if (count($ids) !== 1) {
        $ids = $this->reports->loggedIndexes();
        $ids = count($ids) === 1 && $storage->load($ids[0]) !== NULL ? $ids : [];
      }
      $this->onlyIndex['only'] = count($ids) === 1 ? (string) reset($ids) : NULL;
    }
    return $this->onlyIndex['only'];
  }

  /**
   * Whether a logged query holds a redaction placeholder.
   *
   * What the visitor typed there is gone, so no synonym or pin for it could
   * ever match a real search.
   */
  protected function isRedacted(string $keys): bool {
    foreach ((array) $this->config('search_api_relevance.settings')->get('redaction.patterns') as $pattern) {
      $replacement = is_array($pattern) ? (string) ($pattern['replacement'] ?? '') : '';
      if ($replacement !== '' && str_contains($keys, $replacement)) {
        return TRUE;
      }
    }
    return FALSE;
  }

  /**
   * Formats a count in the interface language's conventions.
   */
  protected function formatNumber(int $number): string {
    return $this->format($number, FALSE, 0) ?? number_format($number);
  }

  /**
   * Formats a decimal with one place.
   */
  protected function formatDecimal(float $number): string {
    return $this->format($number, FALSE, 1) ?? number_format($number, 1);
  }

  /**
   * Formats a share between 0 and 1 as a percentage.
   */
  protected function formatPercent(float $share): string {
    return $this->format($share, TRUE, 1) ?? number_format($share * 100, 1) . '%';
  }

  /**
   * Formats with PHP intl when it is installed.
   *
   * Digit grouping, decimal marks and the place of the percent sign differ
   * by locale; without intl the English form is the fallback.
   */
  private function format(int|float $number, bool $percent, int $decimals): ?string {
    // Constants are only read once intl is known to be there.
    if (!class_exists(\NumberFormatter::class)) {
      return NULL;
    }
    $formatter = new \NumberFormatter($this->languageManager()->getCurrentLanguage()->getId(), $percent ? \NumberFormatter::PERCENT : \NumberFormatter::DECIMAL);
    $formatter->setAttribute(\NumberFormatter::MIN_FRACTION_DIGITS, $decimals);
    $formatter->setAttribute(\NumberFormatter::MAX_FRACTION_DIGITS, $decimals);
    $formatted = $formatter->format($number);
    return is_string($formatted) ? $formatted : NULL;
  }

}
