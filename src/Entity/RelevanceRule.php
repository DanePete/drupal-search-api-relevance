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
use Drupal\search_api_relevance\Form\RelevanceRuleForm;
use Drupal\search_api_relevance\RelevanceRuleListBuilder;
use Drupal\search_api_relevance\Text\TermList;

/**
 * Defines a ranking rule: pins, boosts and hidden items for matching queries.
 */
#[ConfigEntityType(
  id: 'search_api_relevance_rule',
  label: new TranslatableMarkup('Ranking rule'),
  label_collection: new TranslatableMarkup('Ranking rules'),
  label_singular: new TranslatableMarkup('ranking rule'),
  label_plural: new TranslatableMarkup('ranking rules'),
  config_prefix: 'rule',
  entity_keys: [
    'id' => 'id',
    'label' => 'label',
    'status' => 'status',
    'weight' => 'weight',
  ],
  handlers: [
    'list_builder' => RelevanceRuleListBuilder::class,
    'form' => [
      'add' => RelevanceRuleForm::class,
      'edit' => RelevanceRuleForm::class,
      'delete' => EntityDeleteForm::class,
    ],
    'route_provider' => [
      'html' => AdminHtmlRouteProvider::class,
    ],
  ],
  links: [
    'collection' => '/admin/config/search/search-api-relevance/rules',
    'add-form' => '/admin/config/search/search-api-relevance/rules/add',
    'edit-form' => '/admin/config/search/search-api-relevance/rules/{search_api_relevance_rule}',
    'delete-form' => '/admin/config/search/search-api-relevance/rules/{search_api_relevance_rule}/delete',
  ],
  admin_permission: 'administer search api relevance',
  label_count: [
    'singular' => '@count ranking rule',
    'plural' => '@count ranking rules',
  ],
  config_export: [
    'id',
    'label',
    'index',
    'weight',
    'match',
    'triggers',
    'pins',
    'hidden',
    'boosts',
  ],
)]
class RelevanceRule extends ConfigEntityBase implements RelevanceRuleInterface {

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
   * The weight.
   */
  protected int $weight = 0;

  /**
   * How triggers match.
   */
  protected string $match = self::MATCH_EXACT;

  /**
   * The trigger queries.
   *
   * @var array<int, string>
   */
  protected array $triggers = [];

  /**
   * The pinned item IDs.
   *
   * @var array<int, string>
   */
  protected array $pins = [];

  /**
   * The hidden item IDs.
   *
   * @var array<int, string>
   */
  protected array $hidden = [];

  /**
   * The boosts.
   *
   * @var list<array{item_id: string, factor: float}>
   */
  protected array $boosts = [];

  /**
   * {@inheritdoc}
   */
  public function getIndexId(): string {
    return $this->index;
  }

  /**
   * {@inheritdoc}
   */
  public function getWeight(): int {
    return $this->weight;
  }

  /**
   * {@inheritdoc}
   */
  public function getMatch(): string {
    return $this->match === self::MATCH_CONTAINS ? self::MATCH_CONTAINS : self::MATCH_EXACT;
  }

  /**
   * {@inheritdoc}
   */
  public function getTriggers(): array {
    return array_values($this->triggers);
  }

  /**
   * {@inheritdoc}
   */
  public function getPins(): array {
    return array_values($this->pins);
  }

  /**
   * {@inheritdoc}
   */
  public function getHidden(): array {
    return array_values($this->hidden);
  }

  /**
   * {@inheritdoc}
   */
  public function getBoosts(): array {
    return self::cleanBoosts($this->boosts);
  }

  /**
   * {@inheritdoc}
   */
  public function toDefinition(): array {
    return [
      'id' => (string) $this->id(),
      'weight' => $this->getWeight(),
      'match' => $this->getMatch(),
      'triggers' => $this->getTriggers(),
      'pins' => $this->getPins(),
      'hidden' => $this->getHidden(),
      'boosts' => $this->getBoosts(),
      'status' => $this->status(),
    ];
  }

  /**
   * Validates and normalizes boost entries.
   *
   * @param array<mixed> $boosts
   *   Raw boosts.
   *
   * @return list<array{item_id: string, factor: float}>
   *   Boosts with a non-empty item ID and a factor inside the allowed range;
   *   a later entry for the same item replaces an earlier one.
   */
  public static function cleanBoosts(array $boosts): array {
    $clean = [];
    foreach ($boosts as $boost) {
      if (!is_array($boost) || !isset($boost['item_id'], $boost['factor']) || !is_numeric($boost['factor'])) {
        continue;
      }
      $item_id = trim((string) $boost['item_id']);
      $factor = (float) $boost['factor'];
      if ($item_id === '' || $factor < self::MIN_FACTOR || $factor > self::MAX_FACTOR) {
        continue;
      }
      $clean[$item_id] = ['item_id' => $item_id, 'factor' => $factor];
    }
    return array_values($clean);
  }

  /**
   * Trims item IDs and drops empties and duplicates.
   *
   * @param array<mixed> $ids
   *   Raw item IDs.
   *
   * @return list<string>
   *   Clean IDs in their original order.
   */
  public static function cleanIds(array $ids): array {
    $clean = [];
    foreach ($ids as $id) {
      $id = is_scalar($id) ? trim((string) $id) : '';
      if ($id !== '' && !in_array($id, $clean, TRUE)) {
        $clean[] = $id;
      }
    }
    return $clean;
  }

  /**
   * {@inheritdoc}
   */
  public function preSave(EntityStorageInterface $storage): void {
    parent::preSave($storage);
    $this->triggers = TermList::clean($this->triggers, 255);
    $this->pins = self::cleanIds($this->pins);
    $this->hidden = self::cleanIds($this->hidden);
    $this->boosts = self::cleanBoosts($this->boosts);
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
