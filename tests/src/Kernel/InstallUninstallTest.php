<?php

declare(strict_types=1);

namespace Drupal\Tests\search_api_relevance\Kernel;

use Drupal\KernelTests\KernelTestBase;
use Drupal\search_api\Entity\Index;
use Drupal\search_api\Entity\Server;
use Drupal\search_api_relevance\Entity\Proposal;
use Drupal\search_api_relevance\Entity\RelevanceRule;
use Drupal\search_api_relevance\Entity\SynonymSet;
use Drupal\search_api_relevance\Hook\RequirementsHooks;
use Drupal\search_api_relevance\Logging\LogEntry;
use Drupal\search_api_relevance\Logging\LogPurger;
use Drupal\search_api_relevance\Logging\LogStorage;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests the status report and that uninstalling leaves nothing behind.
 */
#[Group('search_api_relevance')]
#[CoversClass(RequirementsHooks::class)]
#[RunTestsInSeparateProcesses]
final class InstallUninstallTest extends KernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'entity_test',
    'search_api',
    'search_api_db',
    'search_api_relevance',
    'system',
    'user',
  ];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installSchema('search_api', ['search_api_item']);
    $this->installSchema('user', ['users_data']);
    $this->installSchema('search_api_relevance', ['search_api_relevance_log', 'search_api_relevance_click']);
    $this->installEntitySchema('user');
    $this->installEntitySchema('entity_test_mulrev');
    $this->installEntitySchema('search_api_task');
    $this->installEntitySchema('search_api_relevance_proposal');
    $this->installConfig(['search_api', 'search_api_db', 'search_api_relevance']);
    Server::create([
      'id' => 'acme_server',
      'name' => 'Acme server',
      'backend' => 'search_api_db',
      'backend_config' => [
        'database' => 'default:default',
        'min_chars' => 1,
        'matching' => 'words',
        'phrase' => 'bigram',
      ],
    ])->save();
    $index = Index::create([
      'id' => 'acme_index',
      'name' => 'Acme index',
      'server' => 'acme_server',
      'datasource_settings' => ['entity:entity_test_mulrev' => []],
      'field_settings' => [
        'name' => [
          'label' => 'Name',
          'datasource_id' => 'entity:entity_test_mulrev',
          'property_path' => 'name',
          'type' => 'text',
        ],
      ],
      'tracker_settings' => ['default' => []],
    ]);
    $index->save();
  }

  /**
   * Status report entries reflect misconfiguration.
   */
  public function testRequirements(): void {
    $hooks = $this->container->get(RequirementsHooks::class);
    $requirements = $hooks->runtime();
    $this->assertArrayHasKey('search_api_relevance_logging', $requirements);
    $this->assertArrayNotHasKey('search_api_relevance_redaction', $requirements);
    $this->assertArrayNotHasKey('search_api_relevance_processors', $requirements);
    $this->assertArrayNotHasKey('search_api_relevance_proposals', $requirements);

    $this->config('search_api_relevance.settings')->set('redaction.enabled', FALSE)->save();
    SynonymSet::create([
      'id' => 'tv',
      'label' => 'TV',
      'index' => 'acme_index',
      'type' => 'equivalent',
      'terms' => ['tv', 'television'],
    ])->save();
    $proposal = Proposal::create(['index_id' => 'acme_index', 'type' => 'synonym', 'search_keys' => 'tv']);
    $proposal->setPayload(['type' => 'one_way', 'terms' => ['tv'], 'expansions' => ['television']])->save();
    $this->container->get('state')->set(LogPurger::STATE_KEY, ['complete' => FALSE]);

    $requirements = $hooks->runtime();
    $this->assertSame('warning', strtolower($requirements['search_api_relevance_redaction']['severity']->name));
    $this->assertStringContainsString('Acme index: Synonyms (query time)', (string) $requirements['search_api_relevance_processors']['description']);
    $this->assertStringContainsString('One proposal', (string) $requirements['search_api_relevance_proposals']['value']);
    $this->assertArrayHasKey('search_api_relevance_purge', $requirements);

    // Enabling the processor clears that warning.
    $index = Index::load('acme_index');
    $index->addProcessor($this->container->get('search_api.plugin_helper')->createProcessorPlugin($index, 'search_api_relevance_synonyms'));
    $index->save();
    $this->assertArrayNotHasKey('search_api_relevance_processors', $hooks->runtime());

    $this->config('search_api_relevance.settings')->set('logging.enabled', FALSE)->save();
    $requirements = $hooks->runtime();
    $this->assertSame('info', strtolower($requirements['search_api_relevance_logging']['severity']->name));
  }

  /**
   * The 1.0.1 post update drops compiled synonym and rule maps.
   *
   * Folding changed (invisible marks, punctuation around trigger words), so
   * maps compiled by 1.0.0 must be rebuilt.
   */
  public function testPostUpdateDropsCompiledMaps(): void {
    $cache = $this->container->get('cache.default');
    $cache->set('search_api_relevance:rules:acme_index', ['stale'], tags: ['config:search_api_relevance_rule_list']);
    $cache->set('search_api_relevance:synonyms:acme_index:en', ['stale'], tags: ['config:search_api_relevance_synonym_set_list']);
    require_once dirname(__DIR__, 3) . '/search_api_relevance.post_update.php';
    search_api_relevance_post_update_refold_triggers_and_terms();
    $this->assertFalse($cache->get('search_api_relevance:rules:acme_index'));
    $this->assertFalse($cache->get('search_api_relevance:synonyms:acme_index:en'));
  }

  /**
   * Uninstalling removes tables, state, config and processors.
   */
  public function testUninstall(): void {
    $index = Index::load('acme_index');
    $helper = $this->container->get('search_api.plugin_helper');
    $index->addProcessor($helper->createProcessorPlugin($index, 'search_api_relevance_synonyms'));
    $index->addProcessor($helper->createProcessorPlugin($index, 'search_api_relevance_rules'));
    $index->save();
    SynonymSet::create([
      'id' => 'tv',
      'label' => 'TV',
      'index' => 'acme_index',
      'type' => 'equivalent',
      'terms' => ['tv', 'television'],
    ])->save();
    RelevanceRule::create([
      'id' => 'desk',
      'label' => 'Desk',
      'index' => 'acme_index',
      'triggers' => ['desk'],
      'pins' => ['entity:entity_test_mulrev/1:en'],
    ])->save();
    $proposal = Proposal::create(['index_id' => 'acme_index', 'type' => 'synonym', 'search_keys' => 'tv']);
    $proposal->setPayload(['type' => 'one_way', 'terms' => ['tv'], 'expansions' => ['television']])->save();
    $this->container->get(LogStorage::class)->insertClick('acme_index', 'tv', 1, 1);
    $this->container->get('state')->set(LogPurger::STATE_KEY, ['complete' => TRUE]);
    // The daily limit was reached once, as the status report remembers.
    $this->config('search_api_relevance.settings')->set('logging.max_per_day', 1)->save();
    $this->container->get(LogStorage::class)->insertEntries([
      new LogEntry('acme_index', '', 'desk', 'terms', 'en', 1, 0, 100, 1),
      new LogEntry('acme_index', '', 'lamp', 'terms', 'en', 1, 0, 100, 1),
    ]);
    $this->assertNotNull($this->container->get('state')->get(LogStorage::STATE_CAP));

    // Core refuses to uninstall a module whose content entities still exist;
    // the uninstall page links to deleting them first. Do the same.
    $this->container->get('entity_type.manager')->getStorage('search_api_relevance_proposal')->delete(Proposal::loadMultiple());
    $this->container->get('module_installer')->uninstall(['search_api_relevance']);

    $schema = $this->container->get('database')->schema();
    $this->assertFalse($schema->tableExists('search_api_relevance_log'));
    $this->assertFalse($schema->tableExists('search_api_relevance_click'));
    $this->assertFalse($schema->tableExists('search_api_relevance_proposal'));
    $this->assertNull($this->container->get('state')->get(LogPurger::STATE_KEY));
    $this->assertNull($this->container->get('state')->get(LogStorage::STATE_CAP));
    $this->assertSame([], $this->container->get('config.factory')->listAll('search_api_relevance.'));
    $index = Index::load('acme_index');
    $this->assertNotNull($index, 'The index survives.');
    $this->assertFalse($index->isValidProcessor('search_api_relevance_synonyms'));
    $this->assertFalse($index->isValidProcessor('search_api_relevance_rules'));
  }

}
