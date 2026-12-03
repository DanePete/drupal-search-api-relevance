<?php

declare(strict_types=1);

namespace Drupal\Tests\search_api_relevance\Kernel\Ai;

use Drupal\ai\AiProviderPluginManager;
use Drupal\ai\Event\PreGenerateResponseEvent;
use Drupal\Component\Serialization\Json;
use Drupal\Component\Serialization\Yaml;
use Drupal\search_api_relevance\Entity\ProposalInterface;
use Drupal\search_api_relevance\Entity\SynonymSet;
use Drupal\search_api_relevance\Logging\LogStorage;
use Drupal\search_api_relevance_ai\AiSynonymProposer;
use Drupal\search_api_relevance_ai\Hook\AiHooks;
use Drupal\search_api_relevance_ai\Plugin\QueueWorker\ProposeQueueWorker;
use Drupal\search_api_relevance_ai\PromptBuilder;
use Drupal\search_api_relevance_ai\ProposeOutcome;
use Drupal\Tests\search_api_relevance\Kernel\RelevanceKernelTestBase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RequiresMethod;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests drafting proposals with drupal/ai's echo test provider.
 *
 * The echo provider answers registered requests with registered replies,
 * so the tests control exactly what the "model" says without any network.
 *
 * Skipped where drupal/ai is not installed: it does not install on Drupal
 * 12 yet.
 */
#[Group('search_api_relevance')]
#[CoversClass(AiSynonymProposer::class)]
#[CoversClass(ProposeQueueWorker::class)]
#[RunTestsInSeparateProcesses]
#[RequiresMethod(AiProviderPluginManager::class, 'getDefaultProviderForOperationType')]
final class AiSynonymProposerTest extends RelevanceKernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'ai',
    'ai_test',
    'entity_test',
    'file',
    'key',
    'search_api',
    'search_api_db',
    'search_api_relevance',
    'search_api_relevance_ai',
    'search_api_relevance_test',
    'system',
    'user',
  ];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installEntitySchema('ai_mock_provider_result');
    $this->installConfig(['search_api_relevance_ai']);
    $this->config('search_api_relevance_ai.settings')->set('provider', 'echoai__gpt-test')->save();
    $this->addItems([
      1 => 'Acme television stand',
      2 => 'Northwind notebook sleeve',
    ]);
  }

  /**
   * Registers what the echo provider answers for a query.
   *
   * @param string $keys
   *   The query the request is built for.
   * @param array<int, array{term: string, reason: string}> $candidates
   *   The candidates the "model" returns.
   */
  protected function mockReply(string $keys, array $candidates): void {
    $input = $this->container->get(PromptBuilder::class)->build($keys, 'Relevance test index', 'en', 5);
    $this->container->get('entity_type.manager')->getStorage('ai_mock_provider_result')->create([
      'label' => 'Reply for ' . $keys,
      'operation_type' => 'chat',
      'mock_enabled' => TRUE,
      'sleep_time' => 0,
      'request' => Yaml::encode($input->toArray()),
      'response' => Yaml::encode([
        'normalized' => [
          'role' => 'assistant',
          'text' => Json::encode(['candidates' => $candidates]),
          'images' => [],
          'tools' => NULL,
          'tool_id' => NULL,
        ],
        'rawOutput' => [],
        'metadata' => [],
      ]),
    ])->save();
  }

  /**
   * Verified terms become a pending proposal; nothing is applied.
   */
  public function testDraftsVerifiedProposal(): void {
    $this->mockReply('tv', [
      ['term' => 'Television', 'reason' => 'The full word.'],
      ['term' => 'flat screen', 'reason' => 'A common phrase.'],
      ['term' => 'tv', 'reason' => 'The query itself.'],
    ]);
    $outcome = $this->container->get(AiSynonymProposer::class)->propose($this->index, 'TV');
    $this->assertSame(ProposeOutcome::CREATED, $outcome->status);
    $this->assertSame(['television' => 1, 'flat screen' => 0], $outcome->tried);

    $proposal = $outcome->proposal;
    $this->assertInstanceOf(ProposalInterface::class, $proposal);
    $this->assertSame(ProposalInterface::SOURCE_AI, $proposal->getSource());
    $this->assertSame(ProposalInterface::STATE_PENDING, $proposal->getState());
    $this->assertSame('tv', $proposal->getSearchKeys());
    $this->assertSame([
      'label' => 'tv',
      'target' => NULL,
      'language' => '',
      'type' => 'one_way',
      'terms' => ['tv'],
      'expansions' => ['television'],
    ], $proposal->getPayload());
    $this->assertStringContainsString('"television" finds 1 result: The full word.', $proposal->getRationale());
    $this->assertStringContainsString('Dropped because they find nothing: flat screen.', $proposal->getRationale());
    $this->assertStringContainsString('echoai (gpt-test)', $proposal->getRationale());

    // Never applied automatically.
    $this->assertSame([], SynonymSet::loadMultiple());
    $this->assertSame([], $this->search('tv'));

    // Asking again finds the pending proposal instead of a new draft.
    $again = $this->container->get(AiSynonymProposer::class)->propose($this->index, 'tv');
    $this->assertSame(ProposeOutcome::EXISTS, $again->status);
    $this->assertSame($proposal->id(), $again->proposal?->id());
  }

  /**
   * A reply that is not the requested JSON creates nothing.
   */
  public function testUnreadableReply(): void {
    // No registered reply: the echo provider answers "Hello world! ...".
    $outcome = $this->container->get(AiSynonymProposer::class)->propose($this->index, 'sofa');
    $this->assertSame(ProposeOutcome::UNREADABLE, $outcome->status);
    $this->assertNull($outcome->proposal);
    $this->assertSame([], $this->container->get('entity_type.manager')->getStorage('search_api_relevance_proposal')->loadMultiple());
  }

  /**
   * Suggestions that find nothing create nothing.
   */
  public function testNothingVerified(): void {
    $this->mockReply('sofa', [
      ['term' => 'couch', 'reason' => 'Synonym.'],
      ['term' => 'settee', 'reason' => 'Synonym.'],
    ]);
    $outcome = $this->container->get(AiSynonymProposer::class)->propose($this->index, 'sofa');
    $this->assertSame(ProposeOutcome::NOTHING_VERIFIED, $outcome->status);
    $this->assertSame(['couch' => 0, 'settee' => 0], $outcome->tried);
    $this->assertSame([], $this->container->get('entity_type.manager')->getStorage('search_api_relevance_proposal')->loadMultiple());
  }

  /**
   * Provider failures and missing providers are reported, not thrown.
   */
  public function testProviderProblems(): void {
    $this->config('search_api_relevance_ai.settings')->set('provider', 'echoai__test_exception')->save();
    $outcome = $this->container->get(AiSynonymProposer::class)->propose($this->index, 'tv');
    $this->assertSame([
      ProposeOutcome::FAILED,
      'The AI provider did not answer.',
    ], [$outcome->status, $outcome->message]);

    $this->config('search_api_relevance_ai.settings')->set('provider', 'no_such_provider__x')->save();
    $this->assertNull($this->container->get(AiSynonymProposer::class)->provider());
    $outcome = $this->container->get(AiSynonymProposer::class)->propose($this->index, 'tv');
    $this->assertSame(ProposeOutcome::FAILED, $outcome->status);

    // Without a choice and without a default chat provider there is nothing,
    // and the status report says so.
    $hooks = $this->container->get(AiHooks::class);
    $this->config('search_api_relevance_ai.settings')->set('provider', '')->save();
    $this->config('ai.settings')->set('default_providers', [])->save();
    $this->assertNull($this->container->get(AiSynonymProposer::class)->provider());
    $this->assertArrayHasKey('search_api_relevance_ai_provider', $hooks->runtimeRequirements());

    // The default chat provider of the AI module is used when none is chosen.
    $this->config('ai.settings')->set('default_providers', [
      'chat' => ['provider_id' => 'echoai', 'model_id' => 'gpt-test'],
    ])->save();
    $provider = $this->container->get(AiSynonymProposer::class)->provider();
    $this->assertNotNull($provider);
    $this->assertSame(['echoai', 'gpt-test'], [$provider['provider_id'], $provider['model']]);
    $this->assertSame([], $hooks->runtimeRequirements());
  }

  /**
   * Personal data is redacted before the query leaves the site.
   */
  public function testRedactedBeforeSending(): void {
    $sent = [];
    $this->container->get('event_dispatcher')->addListener(PreGenerateResponseEvent::EVENT_NAME, static function (PreGenerateResponseEvent $event) use (&$sent): void {
      $sent[] = $event->getInput()->getMessages()[0]->getText();
    });
    $this->container->get(AiSynonymProposer::class)->propose($this->index, 'refund jane.doe@example.test 555-0100');
    $this->assertCount(1, $sent);
    $this->assertStringContainsString('refund [email] [phone]', $sent[0]);
    $this->assertStringNotContainsString('jane', $sent[0]);
    $this->assertStringNotContainsString('555', $sent[0]);
  }

  /**
   * Cron queues frequent zero-result queries; the worker drafts them.
   */
  public function testCandidatesAndCron(): void {
    $this->insertLogRows([
      ['search_keys' => 'tv', 'result_count' => 0],
      ['search_keys' => 'tv', 'result_count' => 0],
      ['search_keys' => 'tv', 'result_count' => 0],
      // Below the two-search minimum.
      ['search_keys' => 'sofa', 'result_count' => 0],
      // Found results later: nothing to fix.
      [
        'search_keys' => 'notebook',
        'result_count' => 0,
        'created' => $this->container->get('datetime.time')->getRequestTime() - 60,
      ],
      [
        'search_keys' => 'notebook',
        'result_count' => 0,
        'created' => $this->container->get('datetime.time')->getRequestTime() - 50,
      ],
      ['search_keys' => 'notebook', 'result_count' => 1],
    ]);
    $proposer = $this->container->get(AiSynonymProposer::class);
    $this->assertSame([['keys' => 'tv', 'langcode' => 'en']], $proposer->candidates($this->index, 10));

    // Off by default.
    $this->container->get('cron')->run();
    $queue = $this->container->get('queue')->get(ProposeQueueWorker::QUEUE);
    $this->assertSame(0, $queue->numberOfItems());

    $this->config('search_api_relevance_ai.settings')->set('cron.enabled', TRUE)->save();
    $this->mockReply('tv', [['term' => 'television', 'reason' => 'The full word.']]);
    // One run queues the query and works the queue off.
    $this->container->get('cron')->run();
    $this->assertSame(0, $queue->numberOfItems());
    $storage = $this->container->get('entity_type.manager')->getStorage('search_api_relevance_proposal');
    $proposals = $storage->loadByProperties(['search_keys' => 'tv']);
    $this->assertCount(1, $proposals);
    $proposal = reset($proposals);
    $this->assertInstanceOf(ProposalInterface::class, $proposal);
    $this->assertSame(['television'], $proposal->getPayload()['expansions']);

    // The next run finds the pending proposal and asks nothing new.
    $this->container->get('cron')->run();
    $this->assertCount(1, $storage->loadMultiple());
  }

  /**
   * Counts the requests that reach the provider while a callback runs.
   *
   * @param callable $work
   *   The work, such as cron runs.
   *
   * @return int
   *   The number of chat requests sent.
   */
  protected function countRequests(callable $work): int {
    $sent = 0;
    $this->container->get('event_dispatcher')->addListener(PreGenerateResponseEvent::EVENT_NAME, static function () use (&$sent): void {
      $sent++;
    });
    $work();
    return $sent;
  }

  /**
   * A query no synonym can fix is sent once, not on every cron run.
   *
   * The review reproduced five requests in five runs for the same query.
   */
  public function testUnfixableQueryIsNotSentAgain(): void {
    $this->insertLogRows([
      ['search_keys' => 'xqzv', 'result_count' => 0],
      ['search_keys' => 'xqzv', 'result_count' => 0],
      ['search_keys' => 'xqzv', 'result_count' => 0],
    ]);
    $this->config('search_api_relevance_ai.settings')->set('cron.enabled', TRUE)->save();
    // The "model" suggests a term that finds nothing.
    $this->mockReply('xqzv', [['term' => 'qzxv', 'reason' => 'A guess.']]);
    $sent = $this->countRequests(function (): void {
      for ($run = 0; $run < 5; $run++) {
        $this->container->get('cron')->run();
      }
    });
    $this->assertSame(1, $sent, 'The same unfixable query was sent to the provider again.');
    $this->assertSame([], $this->container->get('entity_type.manager')->getStorage('search_api_relevance_proposal')->loadMultiple());

    // The attempt is remembered as a hash; no query text is stored.
    $attempts = $this->container->get('keyvalue.expirable')->get(AiSynonymProposer::ATTEMPTS)->getAll();
    $this->assertCount(1, $attempts);
    $this->assertStringNotContainsString('xqzv', (string) json_encode($attempts));

    // Once the period has passed (here: the memory is cleared) it is asked
    // again.
    $this->container->get('keyvalue.expirable')->get(AiSynonymProposer::ATTEMPTS)->deleteAll();
    $this->assertSame(1, $this->countRequests(function (): void {
      $this->container->get('cron')->run();
    }));
  }

  /**
   * Cron stops at the daily limit and the status report says so.
   */
  public function testDailyLimit(): void {
    $rows = [];
    foreach (['aaaa', 'bbbb', 'cccc', 'dddd', 'eeee'] as $keys) {
      $rows[] = ['search_keys' => $keys, 'result_count' => 0];
      $rows[] = ['search_keys' => $keys, 'result_count' => 0];
      $this->mockReply($keys, [['term' => 'nothing here', 'reason' => 'A guess.']]);
    }
    $this->insertLogRows($rows);
    $this->config('search_api_relevance_ai.settings')
      ->set('cron.enabled', TRUE)
      ->set('cron.limit', 5)
      ->set('cron.daily_limit', 2)
      ->save();
    $sent = $this->countRequests(function (): void {
      for ($run = 0; $run < 4; $run++) {
        $this->container->get('cron')->run();
      }
    });
    $this->assertSame(2, $sent, 'Cron sent more requests than the daily limit.');
    $proposer = $this->container->get(AiSynonymProposer::class);
    $this->assertSame(0, $proposer->cronCallsLeft());
    $this->assertArrayHasKey('search_api_relevance_ai_cap', $this->container->get(AiHooks::class)->runtimeRequirements());
    // A manual request is not held back by the cron limit.
    $this->assertSame(1, $this->countRequests(function () use ($proposer): void {
      $proposer->propose($this->index, 'zzzz');
    }));
  }

  /**
   * A query erased from the log after cron queued it is never sent.
   *
   * Queued drafts wait for the next day once the daily limit is reached. An
   * erasure request (or the retention period) deletes the logged searches in
   * the meantime; the queued copy of the query must not still go to the
   * provider and come back as a proposal.
   */
  public function testErasedQueryIsNotSentFromTheQueue(): void {
    $rows = [];
    foreach (['aaaa', 'jane doe'] as $keys) {
      $rows[] = ['search_keys' => $keys, 'result_count' => 0];
      $rows[] = ['search_keys' => $keys, 'result_count' => 0];
      $this->mockReply($keys, [['term' => 'television', 'reason' => 'A guess.']]);
    }
    $this->insertLogRows($rows);
    $this->config('search_api_relevance_ai.settings')->set('cron.enabled', TRUE)->save();
    $sent = [];
    $this->container->get('event_dispatcher')->addListener(PreGenerateResponseEvent::EVENT_NAME, static function (PreGenerateResponseEvent $event) use (&$sent): void {
      $sent[] = $event->getInput()->getMessages()[0]->getText();
    });
    // Cron's first step queues both queries; the worker has not run yet (its
    // time ran out, or the daily limit held the rest back).
    $this->container->get(AiHooks::class)->cron();
    $queue = $this->container->get('queue')->get(ProposeQueueWorker::QUEUE);
    $this->assertSame(2, $queue->numberOfItems());

    // The erasure request arrives before the worker runs.
    $this->container->get(LogStorage::class)->deleteAll(NULL, 'jane doe');
    $this->container->get('cron')->run();

    $this->assertCount(1, $sent);
    $this->assertStringContainsString('aaaa', $sent[0]);
    $this->assertStringNotContainsString('jane', implode(' ', $sent), 'A query erased from the log was sent to the AI provider.');
    $this->assertSame(0, $queue->numberOfItems());
    $this->assertSame([], $this->container->get('entity_type.manager')->getStorage('search_api_relevance_proposal')->loadByProperties(['search_keys' => 'jane doe']));
  }

  /**
   * A suggestion that matches a large share of the index is dropped.
   *
   * A brand name "finds results" on every catalogue; as a synonym it would
   * turn the query into almost everything.
   */
  public function testBroadSuggestionsAreDropped(): void {
    $names = [];
    for ($i = 10; $i < 40; $i++) {
      $names[$i] = 'Acme gadget ' . $i;
    }
    $this->addItems($names);
    $this->mockReply('tv', [
      ['term' => 'acme', 'reason' => 'The brand. Visit https://evil.example/approve now.'],
      ['term' => 'television', 'reason' => 'The full word.'],
    ]);
    $outcome = $this->container->get(AiSynonymProposer::class)->propose($this->index, 'tv');
    $this->assertSame(ProposeOutcome::CREATED, $outcome->status);
    $proposal = $outcome->proposal;
    $this->assertInstanceOf(ProposalInterface::class, $proposal);
    $this->assertSame(['television'], $proposal->getPayload()['expansions']);
    $rationale = $proposal->getRationale();
    $this->assertStringContainsString('Dropped because each matches more than 25% of the', $rationale);
    $this->assertStringContainsString('index: acme.', $rationale);
    $this->assertStringContainsString('not checked', $rationale);
    $this->assertStringNotContainsString('evil.example', $rationale);
  }

}
