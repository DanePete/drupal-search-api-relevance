<?php

declare(strict_types=1);

namespace Drupal\search_api_relevance\Entity;

use Drupal\Core\Config\Entity\ConfigEntityBase;
use Drupal\Core\Entity\Attribute\ConfigEntityType;
use Drupal\Core\Entity\EntityDeleteForm;
use Drupal\Core\Entity\EntityStorageInterface;
use Drupal\Core\Entity\Routing\AdminHtmlRouteProvider;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\search_api\Entity\Index;
use Drupal\search_api_relevance\Form\SynonymSetForm;
use Drupal\search_api_relevance\SynonymSetListBuilder;
use Drupal\search_api_relevance\Text\TermList;

/**
 * Defines a synonym set, applied at query time by the synonyms processor.
 */
#[ConfigEntityType(
  id: 'search_api_relevance_synonym_set',
  label: new TranslatableMarkup('Synonym set'),
  label_collection: new TranslatableMarkup('Synonyms'),
  label_singular: new TranslatableMarkup('synonym set'),
  label_plural: new TranslatableMarkup('synonym sets'),
  config_prefix: 'synonym_set',
  entity_keys: [
    'id' => 'id',
    'label' => 'label',
    'status' => 'status',
  ],
  handlers: [
    'list_builder' => SynonymSetListBuilder::class,
    'form' => [
      'add' => SynonymSetForm::class,
      'edit' => SynonymSetForm::class,
      'delete' => EntityDeleteForm::class,
    ],
    'route_provider' => [
      'html' => AdminHtmlRouteProvider::class,
    ],
  ],
  links: [
    'collection' => '/admin/config/search/search-api-relevance/synonyms',
    'add-form' => '/admin/config/search/search-api-relevance/synonyms/add',
    'edit-form' => '/admin/config/search/search-api-relevance/synonyms/{search_api_relevance_synonym_set}',
    'delete-form' => '/admin/config/search/search-api-relevance/synonyms/{search_api_relevance_synonym_set}/delete',
  ],
  admin_permission: 'administer search api relevance',
  label_count: [
    'singular' => '@count synonym set',
    'plural' => '@count synonym sets',
  ],
  config_export: [
    'id',
    'label',
    'index',
    'language',
    'type',
    'terms',
    'expansions',
  ],
)]
class SynonymSet extends ConfigEntityBase implements SynonymSetInterface {

  /**
   * The machine name.
   */
  protected ?string $id = NULL;

  /**
   * The human-readable label.
   */
  protected ?string $label = NULL;

  /**
   * The search index ID.
   */
  protected string $index = '';

  /**
   * The language code the set applies to; empty for every language.
   */
  protected string $language = '';

  /**
   * The synonym type.
   */
  protected string $type = self::TYPE_EQUIVALENT;

  /**
   * The terms.
   *
   * @var array<int, string>
   */
  protected array $terms = [];

  /**
   * The expansions of a one-way set.
   *
   * @var array<int, string>
   */
  protected array $expansions = [];

  /**
   * {@inheritdoc}
   */
  public function getIndexId(): string {
    return $this->index;
  }

  /**
   * {@inheritdoc}
   */
  public function getLanguage(): string {
    return $this->language;
  }

  /**
   * {@inheritdoc}
   */
  public function getSynonymType(): string {
    return $this->type === self::TYPE_ONE_WAY ? self::TYPE_ONE_WAY : self::TYPE_EQUIVALENT;
  }

  /**
   * {@inheritdoc}
   */
  public function getTerms(): array {
    return array_values($this->terms);
  }

  /**
   * {@inheritdoc}
   */
  public function getExpansions(): array {
    return $this->getSynonymType() === self::TYPE_ONE_WAY ? array_values($this->expansions) : [];
  }

  /**
   * {@inheritdoc}
   */
  public function toDefinition(): array {
    return [
      'id' => (string) $this->id(),
      'language' => $this->getLanguage(),
      'type' => $this->getSynonymType(),
      'terms' => $this->getTerms(),
      'expansions' => $this->getExpansions(),
      'status' => $this->status(),
    ];
  }

  /**
   * {@inheritdoc}
   */
  public function preSave(EntityStorageInterface $storage): void {
    parent::preSave($storage);
    $this->terms = TermList::clean($this->terms);
    $this->expansions = $this->getSynonymType() === self::TYPE_ONE_WAY ? TermList::clean($this->expansions) : [];
  }

  /**
   * {@inheritdoc}
   */
  public function calculateDependencies(): static {
    parent::calculateDependencies();
    if ($this->index !== '' && ($index = Index::load($this->index))) {
      $this->addDependency('config', $index->getConfigDependencyName());
    }
    return $this;
  }

}
