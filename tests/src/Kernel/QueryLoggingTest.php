<?php

declare(strict_types=1);

namespace Drupal\Tests\search_api_relevance\Kernel;

use Drupal\search_api_relevance\Event\QueryLogEvent;
use Drupal\search_api_relevance\Event\SearchApiRelevanceEvents;
use Drupal\search_api_relevance\EventSubscriber\QueryLogSubscriber;
use Drupal\search_api_relevance\Hook\RequirementsHooks;
use Drupal\search_api_relevance\Logging\LogPurger;
use Drupal\search_api_relevance\Logging\LogStorage;
use Drupal\search_api_relevance\Logging\QueryLogBuffer;
use Drupal\search_api_relevance\Logging\Sampler;
use Drupal\search_api_relevance\QueryOptions;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests what is logged, when it is written, and what is never stored.
 */
#[Group('search_api_relevance')]
#[CoversClass(QueryLogSubscriber::class)]
#[CoversClass(QueryLogBuffer::class)]
#[CoversClass(LogStorage::class)]
#[CoversClass(LogPurger::class)]
#[RunTestsInSeparateProcesses]
final class QueryLoggingTest extends RelevanceKernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->addItems([
      1 => 'Acme television stand',
      2 => 'Acme walnut desk',
      3 => 'Northwind desk lamp',
    ]);
  }

  /**
   * A search is buffered, written on flush, and stores only what it should.
   */
  public function testSearchIsLoggedAfterTheResponse(): void {
    $this->search('Desk  LAMP');
    $this->search('desk', 0, 10);

    // Nothing is written while the request is still being answered.
    $this->assertSame([], $this->loggedRows());
    $this->assertCount(2, $this->container->get(QueryLogBuffer::class)->pending());

    $this->assertSame(2, $this->flushLog());
    $rows = $this->loggedRows();
    $this->assertCount(2, $rows);
    $now = $this->container->get('datetime.time')->getRequestTime();
    $this->assertSame([
      'index_id' => self::INDEX_ID,
      'search_id' => '',
      'search_keys' => 'desk lamp',
      'parse_mode' => 'terms',
      'langcode' => 'en',
      'result_count' => '1',
      'zero_results' => '0',
      'page' => '0',
      'sample_rate' => '100',
      'created' => (string) $now,
    ], array_diff_key($rows[0], ['lid' => TRUE]));
    $this->assertSame('desk', $rows[1]['search_keys']);
    $this->assertSame('2', (string) $rows[1]['result_count']);

    // The table has no column that could identify a visitor.
    $columns = array_keys($rows[0]);
    sort($columns);
    $this->assertSame([
      'created',
      'index_id',
      'langcode',
      'lid',
      'page',
      'parse_mode',
      'result_count',
      'sample_rate',
      'search_id',
      'search_keys',
      'zero_results',
    ], $columns);

    // Destruction flushes whatever is left, once.
    $this->search('lamp');
    $this->container->get(QueryLogBuffer::class)->destruct();
    $this->assertCount(3, $this->loggedRows());
    $this->assertSame(0, $this->flushLog());
  }

  /**
   * Zero results, pages and duplicate executions are recorded correctly.
   */
  public function testCountsPagesAndDuplicates(): void {
    $this->search('sofa');
    $this->search('desk', 20, 10);
    // The same search executed twice in one request (a view and a block, say)
    // counts once.
    $this->search('lamp');
    $this->search('lamp');
    $this->flushLog();
    $rows = $this->loggedRows();
    $this->assertCount(3, $rows);
    $this->assertSame(['sofa', '0', '1'], [
      $rows[0]['search_keys'],
      (string) $rows[0]['result_count'],
      (string) $rows[0]['zero_results'],
    ]);
    $this->assertSame('2', (string) $rows[1]['page']);
    $this->assertSame('lamp', $rows[2]['search_keys']);
  }

  /**
   * Personal data is replaced before anything is stored.
   */
  public function testRedaction(): void {
    $this->search('refund jane.doe@example.test order 4111 1111 1111 1111 call (555) 010-0199');
    $this->flushLog();
    $this->assertSame('refund [email] order [card] call [phone]', $this->loggedRows()[0]['search_keys']);
  }

  /**
   * A pattern that cannot run drops the entry instead of storing raw text.
   */
  public function testFailingPatternFailsClosed(): void {
    $this->config('search_api_relevance.settings')->set('redaction.patterns', [
      ['label' => 'Broken', 'pattern' => '/(unclosed/', 'replacement' => 'x'],
    ])->save();
    $this->search('desk');
    $this->flushLog();
    $this->assertSame([], $this->loggedRows());
  }

  /**
   * Redaction can be switched off, which the status report warns about.
   */
  public function testRedactionOff(): void {
    $this->config('search_api_relevance.settings')->set('redaction.enabled', FALSE)->save();
    $this->search('desk jane@example.test');
    $this->flushLog();
    $this->assertSame('desk jane@example.test', $this->loggedRows()[0]['search_keys']);
  }

  /**
   * Long queries are cut to the configured length.
   */
  public function testTruncation(): void {
    $this->config('search_api_relevance.settings')->set('logging.max_key_length', 16)->save();
    $this->search(str_repeat('desk ', 20));
    $this->flushLog();
    $this->assertSame('desk desk desk d', $this->loggedRows()[0]['search_keys']);
  }

  /**
   * Internal, excluded and keyless searches are never logged.
   */
  public function testExclusions(): void {
    $query = $this->query('desk');
    $query->addTag('search_api_autocomplete');
    $query->execute();

    $query = $this->query('desk');
    $query->setOption(QueryOptions::SKIP_LOG, TRUE);
    $query->execute();

    $query = $this->query('desk');
    $query->addTag(QueryOptions::REPLAY_TAG);
    $query->execute();

    $query = $this->query('desk');
    $query->setOption(QueryOptions::INTERNAL, TRUE);
    $query->execute();

    $query = $this->index->query();
    $query->execute();

    $query = $this->query('desk');
    $query->setLanguages([]);
    $query->execute();

    $this->flushLog();
    $this->assertSame([], $this->loggedRows());
  }

  /**
   * Only the configured indexes are logged, and logging can be turned off.
   */
  public function testIndexSelectionAndSwitch(): void {
    $this->config('search_api_relevance.settings')->set('logging.indexes', ['some_other_index'])->save();
    $this->search('desk');
    $this->config('search_api_relevance.settings')->set('logging.indexes', [
      self::INDEX_ID,
    ])->set('logging.enabled', FALSE)->save();
    $this->search('lamp');
    $this->flushLog();
    $this->assertSame([], $this->loggedRows());

    $this->config('search_api_relevance.settings')->set('logging.enabled', TRUE)->save();
    $this->search('lamp');
    $this->flushLog();
    $this->assertCount(1, $this->loggedRows());
  }

  /**
   * By default only keys that came with the request are visitor searches.
   */
  public function testOnlyKeysFromTheRequest(): void {
    $this->config('search_api_relevance.settings')->set('logging.request_keys_only', TRUE)->save();
    $request = $this->container->get('request_stack')->getCurrentRequest();
    $request->query->set('keys', 'Desk  Lamp');
    $request->request->set('filters', ['search' => 'walnut']);
    // As typed in the URL, as posted by an AJAX view, and fixed in code.
    $this->search('desk lamp');
    $this->search('Walnut');
    $this->search('acme');
    $this->flushLog();
    $this->assertSame(['desk lamp', 'walnut'], array_column($this->loggedRows(), 'search_keys'));
  }

  /**
   * Self-declared crawlers are skipped unless that is switched off.
   */
  public function testCrawlersAreSkipped(): void {
    $request = $this->container->get('request_stack')->getCurrentRequest();
    $request->headers->set('User-Agent', 'Mozilla/5.0 (compatible; Examplebot/2.1; +https://example.test/bot)');
    $this->search('desk');
    $this->flushLog();
    $this->assertSame([], $this->loggedRows());

    $this->config('search_api_relevance.settings')->set('logging.skip_bots', FALSE)->save();
    $this->search('lamp');
    $this->flushLog();
    $this->assertCount(1, $this->loggedRows());
  }

  /**
   * Sampling keeps the rate with each row so reports can scale counts.
   */
  public function testSampling(): void {
    $this->config('search_api_relevance.settings')->set('logging.sample_rate', 25)->save();
    $sampler = new class () extends Sampler {

      /**
       * Decisions handed out in order.
       *
       * @var list<bool>
       */
      public array $decisions = [TRUE, FALSE, FALSE, FALSE];

      /**
       * {@inheritdoc}
       */
      public function shouldSample(int $rate): bool {
        return (bool) array_shift($this->decisions);
      }

    };
    $this->container->set(Sampler::class, $sampler);
    // The subscriber holds the sampler, so it is rebuilt from the container.
    $this->container->set(QueryLogSubscriber::class, NULL);
    foreach (['desk', 'lamp', 'stand', 'walnut'] as $keys) {
      $this->search($keys);
    }
    $this->flushLog();
    $rows = $this->loggedRows();
    $this->assertCount(1, $rows);
    $this->assertSame(['desk', '25'], [$rows[0]['search_keys'], (string) $rows[0]['sample_rate']]);
  }

  /**
   * Subscribers can rewrite or veto an entry.
   */
  public function testLogEvent(): void {
    $dispatcher = $this->container->get('event_dispatcher');
    $dispatcher->addListener(SearchApiRelevanceEvents::QUERY_LOG, static function (QueryLogEvent $event): void {
      if (str_contains($event->getKeys(), 'secret')) {
        $event->skip();
      }
      else {
        $event->setKeys(str_replace('acme', '[brand]', $event->getKeys()) . '   ');
      }
    });
    $this->search('secret desk');
    $this->search('Acme desk');
    $this->flushLog();
    $rows = $this->loggedRows();
    $this->assertCount(1, $rows);
    $this->assertSame('[brand] desk', $rows[0]['search_keys']);
  }

  /**
   * Cron deletes rows past retention and leaves the rest.
   */
  public function testPurge(): void {
    $now = $this->container->get('datetime.time')->getRequestTime();
    $this->config('search_api_relevance.settings')->set('logging.retention_days', 30)->save();
    $this->insertLogRows([
      ['search_keys' => 'old', 'created' => $now - 31 * 86400],
      ['search_keys' => 'boundary', 'created' => $now - 30 * 86400],
      ['search_keys' => 'new', 'created' => $now - 3600],
    ]);
    $storage = $this->container->get(LogStorage::class);
    $storage->insertClick(self::INDEX_ID, 'old', 1, $now - 40 * 86400);
    $storage->insertClick(self::INDEX_ID, 'new', 1, $now);

    $this->container->get('cron')->run();

    $this->assertSame(['boundary', 'new'], array_column($this->loggedRows(), 'search_keys'));
    $this->assertSame(1, $storage->count(LogStorage::CLICK_TABLE));
    $state = $this->container->get('state')->get(LogPurger::STATE_KEY);
    $this->assertSame(1, $state['searches']);
    $this->assertSame(1, $state['clicks']);
    $this->assertTrue($state['complete']);
  }

  /**
   * A backlog larger than one chunk is purged across chunks.
   */
  public function testPurgeLargeBacklog(): void {
    $old = $this->container->get('datetime.time')->getRequestTime() - 400 * 86400;
    $rows = [];
    for ($i = 0; $i < LogStorage::PURGE_CHUNK * 2 + 17; $i++) {
      $rows[] = ['search_keys' => 'q' . $i, 'created' => $old];
    }
    $this->insertLogRows($rows);
    $result = $this->container->get(LogPurger::class)->purge(30.0);
    $this->assertSame(LogStorage::PURGE_CHUNK * 2 + 17, $result['searches']);
    $this->assertTrue($result['complete']);
    $this->assertSame(0, $this->container->get(LogStorage::class)->count());
  }

  /**
   * Input a Japanese IME or a copied web page writes is redacted too.
   *
   * Full-width digits, zero-width spaces and soft hyphens only turn into
   * what the patterns look for when the text is folded, so redaction has to
   * run after that, on the way into the log (the review's finding H1).
   */
  public function testRedactionAfterFolding(): void {
    $this->search("order \u{FF14}\u{FF11}\u{FF11}\u{FF11}\u{FF0D}\u{FF11}\u{FF11}\u{FF11}\u{FF11}\u{FF0D}\u{FF11}\u{FF11}\u{FF11}\u{FF11}\u{FF0D}\u{FF11}\u{FF11}\u{FF11}\u{FF11}");
    $this->search("refund jane.doe\u{FF20}example.com");
    $this->search("call 612\u{200B}555\u{200B}0142");
    $this->search("pay 4111\u{00AD}1111\u{00AD}1111\u{00AD}1111");
    $this->flushLog();
    $this->assertSame([
      'order [card]',
      'refund [email]',
      'call [phone]',
      'pay [card]',
    ], array_column($this->loggedRows(), 'search_keys'));
    // Nothing of the digits survives anywhere in the stored rows.
    $this->assertStringNotContainsString('4111', (string) json_encode($this->loggedRows()));
  }

  /**
   * The logged language is the one the search ran in, not the page's.
   */
  public function testLoggedLanguageIsTheSearchLanguage(): void {
    $query = $this->query('desk');
    $query->setLanguages(['fr']);
    $query->execute();
    $this->flushLog();
    $this->assertSame('fr', $this->loggedRows()[0]['langcode']);
  }

  /**
   * An index stops storing searches at its daily limit, and says so.
   *
   * A crawler that does not announce itself writes a row per request, and the
   * reports read the rows (the review's finding M8).
   */
  public function testDailyLimit(): void {
    $this->config('search_api_relevance.settings')->set('logging.max_per_day', 3)->save();
    // One search is already stored today.
    $this->insertLogRows([['search_keys' => 'earlier']]);
    foreach (['desk', 'lamp', 'stand', 'table'] as $keys) {
      $this->search($keys);
    }
    $this->flushLog();
    $this->assertSame(['earlier', 'desk', 'lamp'], array_column($this->loggedRows(), 'search_keys'));
    $cap = $this->container->get('state')->get(LogStorage::STATE_CAP);
    $this->assertSame(self::INDEX_ID, $cap['index']);
    $this->assertSame(3, $cap['cap']);

    // The next flush the same day stores nothing more, and a run of others
    // is not held back.
    $this->search('shelf');
    $this->flushLog();
    $this->assertCount(3, $this->loggedRows());

    // The status report warns, and zero means no limit.
    $this->assertArrayHasKey('search_api_relevance_cap', $this->container->get(RequirementsHooks::class)->runtime());
    $this->config('search_api_relevance.settings')->set('logging.max_per_day', 0)->save();
    $this->search('chair');
    $this->flushLog();
    $this->assertCount(4, $this->loggedRows());
  }

}
