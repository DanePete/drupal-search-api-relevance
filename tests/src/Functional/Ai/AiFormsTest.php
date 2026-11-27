<?php

declare(strict_types=1);

namespace Drupal\Tests\search_api_relevance\Functional\Ai;

use Drupal\ai\AiProviderPluginManager;
use Drupal\Component\Serialization\Json;
use Drupal\Component\Serialization\Yaml;
use Drupal\search_api_relevance\Entity\Proposal;
use Drupal\search_api_relevance\Entity\ProposalInterface;
use Drupal\search_api_relevance_ai\PromptBuilder;
use Drupal\Tests\search_api_relevance\Functional\RelevanceBrowserTestBase;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RequiresMethod;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests the AI submodule's pages with drupal/ai's echo test provider.
 *
 * Skipped where drupal/ai is not installed: it does not install on Drupal
 * 12 yet.
 */
#[Group('search_api_relevance')]
#[RunTestsInSeparateProcesses]
#[RequiresMethod(AiProviderPluginManager::class, 'getDefaultProviderForOperationType')]
final class AiFormsTest extends RelevanceBrowserTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'ai',
    'ai_test',
    'file',
    'key',
    'node',
    'search_api',
    'search_api_relevance',
    'search_api_relevance_test_compat',
    'search_api_relevance_ai',
    'views',
  ];

  /**
   * Access, settings and drafting from the zero-result report.
   */
  public function testSettingsAndDrafting(): void {
    $this->createArticles(['Acme television stand', 'Acme walnut desk']);
    $this->insertLogRows([
      ['search_keys' => 'tv'],
      ['search_keys' => 'tv'],
    ]);

    foreach ([
      'admin/config/search/search-api-relevance/ai',
      'admin/config/search/search-api-relevance/ai/propose',
    ] as $path) {
      $this->drupalGet($path);
      $this->assertSession()->statusCodeEquals(403);
    }
    // Reports alone do not open the AI pages.
    $this->drupalLogin($this->drupalCreateUser([
      'view search api relevance reports',
      'propose search api relevance changes',
    ]));
    $this->drupalGet('admin/reports/search-api-relevance/zero-results');
    $this->assertSession()->linkNotExists('Ask AI');
    $this->drupalGet('admin/config/search/search-api-relevance/ai/propose');
    $this->assertSession()->statusCodeEquals(403);

    $this->drupalLogin($this->drupalCreateUser([
      'administer search api relevance',
      'view search api relevance reports',
      'use ai for search api relevance proposals',
    ]));
    $this->drupalGet('admin/config/search/search-api-relevance/ai');
    $this->submitForm([
      'provider' => 'echoai__gpt-test',
      'max_candidates' => '5',
      'min_searches' => '2',
      'days' => '30',
      'cron[enabled]' => TRUE,
      'cron[limit]' => '4',
    ], 'Save configuration');
    $config = $this->config('search_api_relevance_ai.settings');
    $this->assertSame(['echoai__gpt-test', TRUE, 4], [
      $config->get('provider'),
      $config->get('cron.enabled'),
      $config->get('cron.limit'),
    ]);

    // The echo provider answers this exact request with this reply.
    $input = \Drupal::service(PromptBuilder::class)->build('tv', 'Relevance content index', 'en', 5);
    \Drupal::entityTypeManager()->getStorage('ai_mock_provider_result')->create([
      'label' => 'tv',
      'operation_type' => 'chat',
      'mock_enabled' => TRUE,
      'sleep_time' => 0,
      'request' => Yaml::encode($input->toArray()),
      'response' => Yaml::encode([
        'normalized' => [
          'role' => 'assistant',
          'text' => Json::encode(['candidates' => [['term' => 'television', 'reason' => 'The full word.']]]),
          'images' => [],
          'tools' => NULL,
          'tool_id' => NULL,
        ],
        'rawOutput' => [],
        'metadata' => [],
      ]),
    ])->save();

    $this->drupalGet('admin/reports/search-api-relevance/zero-results');
    $this->clickLink('Ask AI');
    $this->assertSession()->fieldValueEquals('keys', 'tv');
    $this->assertSession()->pageTextContains('The redacted query text is sent to the AI provider.');
    $this->submitForm([], 'Draft proposals');
    $this->assertSession()->pageTextContains('Drafted one proposal; review it before anything changes.');

    $proposals = Proposal::loadMultiple();
    $this->assertCount(1, $proposals);
    $proposal = reset($proposals);
    $this->assertSame(ProposalInterface::SOURCE_AI, $proposal->getSource());
    $this->assertSame(['television'], $proposal->getPayload()['expansions']);
    $this->drupalGet($proposal->toUrl());
    $this->assertSession()->pageTextContains('drafted by AI, not yet checked by a person');
    $this->assertSession()->pageTextContains('"television" finds 1 result: The full word.');
  }

}
