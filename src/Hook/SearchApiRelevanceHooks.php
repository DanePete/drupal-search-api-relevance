<?php

declare(strict_types=1);

namespace Drupal\search_api_relevance\Hook;

use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Hook\Attribute\Hook;
use Drupal\Core\Routing\RouteMatchInterface;
use Drupal\Core\StringTranslation\StringTranslationTrait;
use Drupal\Core\Url;
use Drupal\search_api\Plugin\views\filter\SearchApiFulltext;
use Drupal\search_api\Plugin\views\query\SearchApiQuery;
use Drupal\search_api_relevance\Logging\LogPolicy;
use Drupal\search_api_relevance\Logging\LogPurger;
use Drupal\views\ViewExecutable;

/**
 * Hook implementations for Search API Relevance.
 */
final class SearchApiRelevanceHooks {

  use StringTranslationTrait;

  public function __construct(
    protected ConfigFactoryInterface $configFactory,
    protected LogPurger $purger,
    protected LogPolicy $policy,
  ) {}

  /**
   * Implements hook_help().
   */
  #[Hook('help')]
  public function help(string $route_name, RouteMatchInterface $route_match): ?string {
    switch ($route_name) {
      case 'help.page.search_api_relevance':
        $output = '<h2>' . $this->t('About') . '</h2>';
        $output .= '<p>' . $this->t('Search API Relevance shows what visitors search for and which searches fail, and lets you fix them with synonyms, pins and boosts. Every change can be replayed against real logged searches before anyone approves it.') . '</p>';
        $output .= '<h2>' . $this->t('Uses') . '</h2>';
        $output .= '<dl>';
        $output .= '<dt>' . $this->t('Reading the reports') . '</dt>';
        $output .= '<dd>' . $this->t('The <a href=":reports">search relevance reports</a> list the most frequent queries, queries that found nothing, click-through (when click tracking is on) and daily trends.', [
          ':reports' => Url::fromRoute('search_api_relevance.report.top')->toString(),
        ]) . '</dd>';
        $output .= '<dt>' . $this->t('Privacy') . '</dt>';
        $output .= '<dd>' . $this->t('Searches are stored without IP addresses, user IDs or sessions. Email addresses, payment card numbers and phone numbers are replaced before storage by the redaction patterns in the <a href=":settings">settings</a>, and logged searches are deleted after the retention period.', [
          ':settings' => Url::fromRoute('search_api_relevance.settings')->toString(),
        ]) . '</dd>';
        $output .= '<dt>' . $this->t('Synonyms, pins, boosts and hidden items') . '</dt>';
        $output .= '<dd>' . $this->t('Enable the "Synonyms (query time)" and "Ranking rules" processors on an index, then add <a href=":synonyms">synonym sets</a> and <a href=":rules">rules</a>. A rule pins items to the top, boosts or buries others, or hides some, for the queries it matches. Everything applies at query time, without reindexing, on the database backend and Search API Solr.', [
          ':synonyms' => Url::fromRoute('entity.search_api_relevance_synonym_set.collection')->toString(),
          ':rules' => Url::fromRoute('entity.search_api_relevance_rule.collection')->toString(),
        ]) . '</dd>';
        $output .= '<dt>' . $this->t('Proposals and replay') . '</dt>';
        $output .= '<dd>' . $this->t('A <a href=":proposals">proposal</a> is a change waiting for review. A replay runs the most searched logged queries on the live index with and without it and shows which queries gain, lose or change results. Only a replayed proposal can be approved, and nothing is ever applied automatically.', [
          ':proposals' => Url::fromRoute('entity.search_api_relevance_proposal.collection')->toString(),
        ]) . '</dd>';
        $output .= '</dl>';
        return $output;

      case 'search_api_relevance.report.zero':
        return '<p>' . $this->t('Each row is a query that found nothing at least once in the period. Propose a synonym or a pin to fix it; the change is replayed before it can be approved.') . '</p>';

      case 'entity.search_api_relevance_proposal.collection':
        return '<p>' . $this->t('Proposed changes waiting for review. Approving one changes active configuration; export it afterwards, or a configuration import will remove it.') . '</p>';
    }
    return NULL;
  }

  /**
   * Implements hook_theme().
   *
   * @return array<string, array<string, mixed>>
   *   The theme hooks.
   */
  #[Hook('theme')]
  public function theme(): array {
    return [
      'search_api_relevance_stats' => [
        'variables' => ['stats' => [], 'title' => NULL],
      ],
    ];
  }

  /**
   * Implements hook_cron().
   *
   * Purges logged searches past retention, within a few seconds per run.
   */
  #[Hook('cron')]
  public function cron(): void {
    $this->purger->purge(LogPurger::CRON_BUDGET);
  }

  /**
   * Implements hook_preprocess_HOOK() for views_view.
   *
   * Marks the result rows of Search API views so the click script can find
   * them. Everything added depends only on the view's configuration, the
   * page offset and this module's settings, so it is safe in every cache.
   *
   * @param array<string, mixed> $variables
   *   The template variables.
   */
  #[Hook('preprocess_views_view')]
  public function preprocessViewsView(array &$variables): void {
    $view = $variables['view'] ?? NULL;
    if (!$view instanceof ViewExecutable || !$view->getQuery() instanceof SearchApiQuery) {
      return;
    }
    $variables['#cache']['tags'][] = 'config:search_api_relevance.settings';
    $search = $view->getQuery()->getSearchApiQuery();
    if ($search && $this->policy->countsCachedSearches() && $this->policy->applies($search)) {
      // The rendered view must not be cached either, or the next identical
      // search would be answered without running, and go uncounted.
      $variables['#cache']['max-age'] = 0;
    }
    $config = $this->configFactory->get('search_api_relevance.settings');
    $index = $view->getQuery()->getIndex();
    if (!$config->get('click_tracking.enabled') || empty($variables['rows']) || !$this->policy->logsIndex((string) $index->id())) {
      return;
    }
    $parameters = [];
    foreach ($view->filter as $filter) {
      if ($filter instanceof SearchApiFulltext && $filter->isExposed() && !empty($filter->options['expose']['identifier'])) {
        $parameters[] = (string) $filter->options['expose']['identifier'];
      }
    }
    if ($parameters === []) {
      return;
    }
    $offset = max(0, (int) $view->getCurrentPage()) * max(0, (int) $view->getItemsPerPage()) + max(0, (int) $view->getOffset());
    $variables['rows'] = [
      '#type' => 'container',
      '#attributes' => [
        'data-search-api-relevance-results' => (string) $index->id(),
        'data-search-api-relevance-keys' => implode(' ', array_unique($parameters)),
        'data-search-api-relevance-offset' => (string) $offset,
      ],
      'rows' => $variables['rows'],
    ];
    $variables['#attached']['library'][] = 'search_api_relevance/click_tracking';
  }

}
