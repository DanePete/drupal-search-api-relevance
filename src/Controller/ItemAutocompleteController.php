<?php

declare(strict_types=1);

namespace Drupal\search_api_relevance\Controller;

use Drupal\Component\Utility\Html;
use Drupal\Core\DependencyInjection\AutowireTrait;
use Drupal\Core\DependencyInjection\ContainerInjectionInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\search_api\IndexInterface;
use Drupal\search_api\SearchApiException;
use Drupal\search_api_relevance\QueryOptions;
use Drupal\search_api_relevance\Tuning\TuningValidator;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;

/**
 * Suggests Search API items to pin or boost, by searching the index itself.
 */
final class ItemAutocompleteController implements ContainerInjectionInterface {

  use AutowireTrait;

  /**
   * Suggestions returned per request.
   */
  public const LIMIT = 10;

  public function __construct(
    protected TuningValidator $validator,
    protected AccountInterface $currentUser,
  ) {}

  /**
   * Returns suggestions for core's autocomplete widget.
   */
  public function autocomplete(Request $request, IndexInterface $search_api_index): JsonResponse {
    $input = trim(mb_substr((string) $request->query->get('q', ''), 0, 128));
    $suggestions = [];
    if ($input !== '' && $search_api_index->status()) {
      // An exact item ID is offered as-is when it resolves.
      if (str_contains($input, '/') && $this->validator->missingItems($search_api_index, [$input]) === []) {
        // Only an item the person could open is offered, with its title: a
        // proposer must not learn the titles of unpublished content.
        $labels = $this->validator->itemLabels($search_api_index, [$input], $this->currentUser);
        if (isset($labels[$input])) {
          $suggestions[] = $this->suggestion($input, $labels[$input]);
        }
      }
      else {
        try {
          $query = $search_api_index->query();
          $query->keys($input);
          $query->range(0, self::LIMIT);
          $query->setSearchId('search_api_relevance:item_autocomplete');
          $query->setOption(QueryOptions::SKIP_LOG, TRUE);
          $query->setOption(QueryOptions::DISABLE_RULES, TRUE);
          $ids = array_map('strval', array_keys($query->execute()->getResultItems()));
          $labels = $this->validator->itemLabels($search_api_index, $ids, $this->currentUser);
          foreach ($ids as $id) {
            if (isset($labels[$id])) {
              $suggestions[] = $this->suggestion($id, $labels[$id]);
            }
          }
        }
        catch (SearchApiException) {
          $suggestions = [];
        }
      }
    }
    $response = new JsonResponse($suggestions);
    $response->headers->set('Cache-Control', 'no-store, private');
    return $response;
  }

  /**
   * Builds one suggestion.
   *
   * Core's autocomplete.js inserts the label as HTML, so it is escaped here:
   * item titles are content, written by editors or imported.
   *
   * @return array{value: string, label: string}
   *   The suggestion.
   */
  protected function suggestion(string $id, string $label): array {
    return [
      'value' => $id,
      'label' => Html::escape($label) . ' <small>(' . Html::escape($id) . ')</small>',
    ];
  }

}
