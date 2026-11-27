<?php

declare(strict_types=1);

namespace Drupal\search_api_relevance\Plugin\search_api\processor;

use Drupal\Core\Cache\RefinableCacheableDependencyInterface;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Plugin\PluginFormInterface;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\search_api\Attribute\SearchApiProcessor;
use Drupal\search_api\Plugin\PluginFormTrait;
use Drupal\search_api\Processor\ProcessorPluginBase;
use Drupal\search_api\Query\QueryInterface;
use Drupal\search_api_relevance\Language\QueryLanguageResolver;
use Drupal\search_api_relevance\Overlay;
use Drupal\search_api_relevance\QueryOptions;
use Drupal\search_api_relevance\Synonym\AlternativeQueries;
use Drupal\search_api_relevance\Synonym\SolrClauseCounter;
use Drupal\search_api_relevance\Synonym\SynonymExpander;
use Drupal\search_api_relevance\Synonym\SynonymRepository;
use Drupal\search_api_relevance\Text\KeysNormalizer;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Expands search keys with this index's synonym sets at query time.
 *
 * Runs before every other query preprocessor (weight -50) so the added
 * alternatives are tokenized, lower-cased and stemmed exactly like the
 * typed keys, and nothing needs to be reindexed when synonyms change.
 *
 * Backends read nested keys differently, so the expansion takes the form the
 * index's backend gets right: nested groups by default, alternatives of the
 * whole query on Search API Solr (see AlternativeQueries).
 */
#[SearchApiProcessor(
  id: 'search_api_relevance_synonyms',
  label: new TranslatableMarkup('Synonyms (query time)'),
  description: new TranslatableMarkup('Expands search keys with the synonym sets defined for this index. Works on the database backend and Search API Solr (not in its EDisMax parse mode) and needs no reindexing.'),
  stages: [
    'preprocess_query' => -50,
  ],
)]
class QuerySynonyms extends ProcessorPluginBase implements PluginFormInterface {

  use PluginFormTrait;

  /**
   * The largest configurable expansion budget.
   */
  public const MAX_EXPANSIONS_LIMIT = 100;

  /**
   * Query form: alternatives on Search API Solr backends, nested elsewhere.
   */
  public const FORM_AUTO = 'auto';

  /**
   * Query form: each matched term becomes an OR group inside the query.
   */
  public const FORM_NESTED = 'nested';

  /**
   * Query form: the whole query becomes a list of alternatives.
   */
  public const FORM_ALTERNATIVES = 'alternatives';

  /**
   * The default most Solr clauses an expanded query may hold.
   *
   * Solr refuses a query past 1,024 nested clauses. The count is taken from
   * the keys as Search API Solr will write them (SolrClauseCounter), per
   * field and language, so the margin only has to cover what that count does
   * not see: boosts and the filters the backend adds.
   */
  public const DEFAULT_MAX_CLAUSES = 640;

  /**
   * The smallest and largest configurable clause budgets.
   */
  public const MIN_CLAUSES = 16;
  public const MAX_CLAUSES_LIMIT = 4096;

  /**
   * The synonym repository.
   */
  protected SynonymRepository $synonymRepository;

  /**
   * The keys normalizer.
   */
  protected KeysNormalizer $keysNormalizer;

  /**
   * The query language resolver.
   */
  protected QueryLanguageResolver $languageResolver;

  /**
   * {@inheritdoc}
   *
   * @param \Symfony\Component\DependencyInjection\ContainerInterface $container
   *   The service container.
   * @param array<string, mixed> $configuration
   *   The plugin configuration.
   * @param string $plugin_id
   *   The plugin ID.
   * @param mixed $plugin_definition
   *   The plugin definition.
   */
  public static function create(ContainerInterface $container, array $configuration, $plugin_id, $plugin_definition): static {
    $processor = parent::create($container, $configuration, $plugin_id, $plugin_definition);
    $processor->synonymRepository = $container->get(SynonymRepository::class);
    $processor->keysNormalizer = $container->get(KeysNormalizer::class);
    $processor->languageResolver = $container->get(QueryLanguageResolver::class);
    return $processor;
  }

  /**
   * {@inheritdoc}
   *
   * @return array<string, mixed>
   *   The default configuration.
   */
  public function defaultConfiguration(): array {
    return [
      'max_expansions' => 20,
      'query_form' => self::FORM_AUTO,
      'max_clauses' => self::DEFAULT_MAX_CLAUSES,
    ];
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
   *   The configuration form.
   */
  public function buildConfigurationForm(array $form, FormStateInterface $form_state): array {
    $form['max_expansions'] = [
      '#type' => 'number',
      '#title' => $this->t('Maximum alternatives per query'),
      '#description' => $this->t('Caps how many synonym terms one search can gain, so a long synonym list never turns a search into hundreds of clauses.'),
      '#min' => 1,
      '#max' => self::MAX_EXPANSIONS_LIMIT,
      '#required' => TRUE,
      '#default_value' => $this->configuration['max_expansions'],
    ];
    $form['max_clauses'] = [
      '#type' => 'number',
      '#title' => $this->t('Most Solr clauses per query'),
      '#description' => $this->t('Only for Search API Solr. Solr refuses a query with more than 1,024 clauses, and every term is written once per field and language, so a long query with many synonyms can reach that at far fewer terms. Synonyms are added only while the query stays under this number; the default leaves room for what the backend adds itself.'),
      '#min' => self::MIN_CLAUSES,
      '#max' => self::MAX_CLAUSES_LIMIT,
      '#required' => TRUE,
      '#default_value' => $this->configuration['max_clauses'] ?? self::DEFAULT_MAX_CLAUSES,
    ];
    $form['query_form'] = [
      '#type' => 'radios',
      '#title' => $this->t('Query form'),
      '#options' => [
        self::FORM_AUTO => $this->t('Automatic'),
        self::FORM_NESTED => $this->t('Nested groups'),
        self::FORM_ALTERNATIVES => $this->t('Alternatives of the whole query'),
      ],
      self::FORM_AUTO => [
        '#description' => $this->t('Alternatives on Search API Solr servers, words factored out of the alternatives on the database backend ("(cell OR mobile) phone"), nested groups on every other backend.'),
      ],
      self::FORM_NESTED => [
        '#description' => $this->t('"oak (couch OR sofa)". Compact; right for Elasticsearch and OpenSearch backends. The database backend drops words that occur twice in a query, so a synonym that shares a word with the query can find too much there; Automatic avoids that.'),
      ],
      self::FORM_ALTERNATIVES => [
        '#description' => $this->t('"(oak couch) OR (oak sofa)". For backends that lose the AND between a word and a group, as Search API Solr does. Grows with each expanded word, so fewer synonyms may be added to long queries. Not for the database backend, which drops words repeated anywhere in a query.'),
      ],
      '#default_value' => $this->configuration['query_form'] ?? self::FORM_AUTO,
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
  public function validateConfigurationForm(array &$form, FormStateInterface $form_state): void {
    // The database backend removes a word that occurs a second time anywhere
    // in the keys, so "(oak couch) OR (oak sofa)" would become
    // "(oak couch) OR sofa" there.
    if ($form_state->getValue('query_form') === self::FORM_ALTERNATIVES && $this->index->getServerInstanceIfAvailable()?->getBackendId() === 'search_api_db') {
      $form_state->setErrorByName('query_form', $this->t('The database backend removes words repeated anywhere in a query, so alternatives of the whole query would find wrong results there. Use the automatic or nested form.'));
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
  public function submitConfigurationForm(array &$form, FormStateInterface $form_state): void {
    $form_value = (string) $form_state->getValue('query_form');
    $this->setConfiguration([
      'max_clauses' => max(self::MIN_CLAUSES, min(self::MAX_CLAUSES_LIMIT, (int) ($form_state->getValue('max_clauses') ?? self::DEFAULT_MAX_CLAUSES))),
      'max_expansions' => (int) $form_state->getValue('max_expansions'),
      'query_form' => in_array($form_value, [self::FORM_NESTED, self::FORM_ALTERNATIVES], TRUE) ? $form_value : self::FORM_AUTO,
    ] + $this->configuration);
  }

  /**
   * {@inheritdoc}
   *
   * @param array<string, mixed>|null $old_settings
   *   The previous settings.
   * @param array<string, mixed>|null $new_settings
   *   The new settings.
   */
  public function requiresReindexing(?array $old_settings = NULL, ?array $new_settings = NULL): bool {
    return FALSE;
  }

  /**
   * {@inheritdoc}
   */
  public function preprocessSearchQuery(QueryInterface $query): void {
    if ($query->getOption(QueryOptions::DISABLE_SYNONYMS)) {
      return;
    }
    if ($query instanceof RefinableCacheableDependencyInterface) {
      $query->addCacheTags([SynonymRepository::CACHE_TAG]);
    }
    $keys = &$query->getKeys();
    if (!is_array($keys)) {
      return;
    }
    // Search API Solr's "Multiple words with EDisMax" mode cannot carry
    // alternatives: it refuses any nested group, and the flat list it does
    // accept reaches Solr as "({!edismax ...}"a" "b")", where the nested
    // parser reads only the first key and the rest fall to the default field
    // (checked against SolrCloud 9.11). A synonym there would silently find
    // less than the visitor asked for, so the keys are searched as typed.
    if ((string) $query->getParseMode()->getPluginId() === 'edismax' && SolrClauseCounter::isSolr($this->index)) {
      return;
    }
    $map = $this->synonymRepository->getMap((string) $this->index->id(), $this->languageResolver->languages($query), Overlay::fromQuery($query));
    if ($map->isEmpty()) {
      return;
    }
    $max = max(1, min(self::MAX_EXPANSIONS_LIMIT, (int) ($this->configuration['max_expansions'] ?? 20)));
    $expander = new SynonymExpander($this->keysNormalizer);
    $original = $keys;
    $result = $expander->expand($original, $map, $max);
    if ($result['added'] === 0) {
      return;
    }
    $shape = $this->shaper($query, $original);
    // The most synonyms the backend can take: all of them if the shape
    // holds, otherwise the largest number that does (more synonyms never
    // make a query smaller, so a halving search finds it).
    $final = $shape($result['keys']);
    if ($final !== NULL) {
      $keys = $final;
      return;
    }
    $low = 0;
    $high = $result['added'] - 1;
    $best = NULL;
    while ($low < $high) {
      $middle = intdiv($low + $high + 1, 2);
      $candidate = $shape($expander->expand($original, $map, $middle)['keys']);
      if ($candidate !== NULL) {
        $low = $middle;
        $best = $candidate;
      }
      else {
        $high = $middle - 1;
      }
    }
    // Nothing fits: search for the keys as typed.
    if ($best !== NULL) {
      $keys = $best;
    }
  }

  /**
   * Returns the function that puts expanded keys in the backend's shape.
   *
   * The function returns the keys the backend reads correctly, or NULL when
   * these keys cannot be written in a shape it takes (a query too large for
   * Solr, a word the database backend would drop, a nested group EDisMax
   * refuses), which makes the caller expand less.
   *
   * @param \Drupal\search_api\Query\QueryInterface $query
   *   The query.
   * @param array<int|string, mixed> $original
   *   The keys as typed.
   *
   * @return callable(array<int|string, mixed>): (array<int|string, mixed>|null)
   *   The shaper.
   */
  protected function shaper(QueryInterface $query, array $original): callable {
    $max_clauses = max(self::MIN_CLAUSES, min(self::MAX_CLAUSES_LIMIT, (int) ($this->configuration['max_clauses'] ?? self::DEFAULT_MAX_CLAUSES)));
    $parse_mode = (string) $query->getParseMode()->getPluginId();
    $names = SolrClauseCounter::fieldNames($query);

    if ($names !== NULL) {
      $options = $this->termModifiers();
      return function (array $keys) use ($names, $parse_mode, $max_clauses, $options): ?array {
        if ($this->usesAlternatives() && AlternativeQueries::needed($keys)) {
          $keys = AlternativeQueries::rewrite($keys, $max_clauses);
          if ($keys === NULL) {
            return NULL;
          }
        }
        $clauses = SolrClauseCounter::count($keys, $names, $parse_mode, $options);
        return $clauses !== NULL && $clauses <= $max_clauses ? $keys : NULL;
      };
    }

    if ($this->usesFactoring()) {
      $tokenize = $this->databaseTokenizer();
      // The nested form is kept whenever the backend reads it right; it only
      // changes where a word would be dropped.
      $split = $this->databaseSplitter();
      return static fn (array $keys): ?array => AlternativeQueries::repeatsOnly($keys, $tokenize)
        ? $keys
        : AlternativeQueries::factored($keys, $tokenize, $split);
    }

    // Any other backend gets the nested form, or the alternatives when the
    // administrator forced them; the term count bounds their size.
    return fn (array $keys): ?array => $this->usesAlternatives() && AlternativeQueries::needed($keys)
      ? AlternativeQueries::rewrite($keys, $max_clauses)
      : $keys;
  }

  /**
   * Reads Search API Solr's term modifiers for an index.
   *
   * @return array<string, mixed>
   *   The modifiers, empty when they cannot be read.
   */
  protected function termModifiers(): array {
    $utility = 'Drupal\search_api_solr\Utility\Utility';
    if (!class_exists($utility)) {
      return [];
    }
    $settings = $utility::getIndexSolrSettings($this->index);
    return is_array($settings['term_modifiers'] ?? NULL) ? $settings['term_modifiers'] : [];
  }

  /**
   * Returns the function that splits a key the way the database backend does.
   *
   * With phrase indexing on "bigram" a phrase is compared as pairs of
   * neighboring words; otherwise as single words.
   *
   * @return callable(string): list<string>
   *   The tokenizer.
   */
  protected function databaseTokenizer(): callable {
    $config = $this->index->getServerInstanceIfAvailable()?->getBackendConfig() ?? [];
    $bigram = ($config['phrase'] ?? '') === 'bigram';
    $normalizer = $this->keysNormalizer;
    return static function (string $key) use ($bigram, $normalizer): array {
      $words = array_values(array_filter(preg_split('/[^\p{L}\p{N}]+/u', $normalizer->normalizeText($key)) ?: [], static fn (string $word): bool => $word !== ''));
      if (!$bigram || count($words) < 2) {
        return $words;
      }
      $pairs = [];
      for ($i = 0; $i < count($words) - 1; $i++) {
        $pairs[] = $words[$i] . ' ' . $words[$i + 1];
      }
      return $pairs;
    };
  }

  /**
   * Returns the function that splits a phrase into words, if the backend does.
   *
   * The backend splits phrases only with phrase indexing disabled; NULL means
   * it keeps them whole.
   *
   * @return (callable(string): list<string>)|null
   *   The splitter.
   */
  protected function databaseSplitter(): ?callable {
    $config = $this->index->getServerInstanceIfAvailable()?->getBackendConfig() ?? [];
    if (($config['phrase'] ?? '') === 'bigram') {
      return NULL;
    }
    return $this->databaseTokenizer();
  }

  /**
   * Tells whether the database backend's duplicate rule applies here.
   *
   * It does for the automatic form on Search API Database, which removes any
   * word it has already seen in the keys.
   */
  protected function usesFactoring(): bool {
    if (($this->configuration['query_form'] ?? self::FORM_AUTO) !== self::FORM_AUTO) {
      return FALSE;
    }
    return $this->index->getServerInstanceIfAvailable()?->getBackendId() === 'search_api_db';
  }

  /**
   * Tells whether this index's queries are rewritten as alternatives.
   */
  protected function usesAlternatives(): bool {
    $form = $this->configuration['query_form'] ?? self::FORM_AUTO;
    if ($form !== self::FORM_AUTO) {
      return $form === self::FORM_ALTERNATIVES;
    }
    // A string, so the module does not depend on Search API Solr; this
    // also covers backends extending it.
    return is_a($this->index->getServerInstanceIfAvailable()?->getBackend(), 'Drupal\search_api_solr\SolrBackendInterface');
  }

}
