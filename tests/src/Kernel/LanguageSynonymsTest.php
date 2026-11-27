<?php

declare(strict_types=1);

namespace Drupal\Tests\search_api_relevance\Kernel;

use Drupal\language\Entity\ConfigurableLanguage;
use Drupal\search_api\Event\QueryPreExecuteEvent;
use Drupal\search_api\Event\SearchApiEvents;
use Drupal\search_api\Query\QueryInterface;
use Drupal\search_api_relevance\Entity\SynonymSet;
use Drupal\search_api_relevance\Language\QueryLanguageResolver;
use Drupal\search_api_relevance\Overlay;
use Drupal\search_api_relevance\QueryOptions;
use Drupal\search_api_relevance\Replay\ReplayRunner;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests that synonym sets apply to searches in their own language.
 */
#[Group('search_api_relevance')]
#[CoversClass(QueryLanguageResolver::class)]
#[RunTestsInSeparateProcesses]
final class LanguageSynonymsTest extends RelevanceKernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'entity_test',
    'language',
    'search_api',
    'search_api_db',
    'search_api_relevance',
    'search_api_relevance_test',
    'system',
    'user',
  ];

  /**
   * Keys captured after the processors ran, per search.
   *
   * @var list<mixed>
   */
  protected array $captured = [];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    // system.site with its default language, as on a real site; changing the
    // default language below relies on it.
    $this->installConfig(['system', 'language']);
    ConfigurableLanguage::createFromLangcode('fr')->save();
    ConfigurableLanguage::createFromLangcode('ar')->save();
    $this->addItems([1 => 'Acme television stand']);
    foreach ([
      'any' => ['', ['sofa', 'couch']],
      'en' => ['en', ['tv', 'television']],
      'fr' => ['fr', ['télé', 'téléviseur']],
      'ar' => ['ar', ['تلفاز', 'تلفزيون']],
    ] as $id => [$language, $terms]) {
      SynonymSet::create([
        'id' => $id,
        'label' => $id,
        'index' => self::INDEX_ID,
        'language' => $language,
        'type' => 'equivalent',
        'terms' => $terms,
      ])->save();
    }
    $this->container->get('event_dispatcher')->addListener(SearchApiEvents::QUERY_PRE_EXECUTE, function (QueryPreExecuteEvent $event): void {
      $this->captured[] = $event->getQuery()->getKeys();
    });
  }

  /**
   * Runs a search and returns the keys after expansion.
   *
   * @return mixed
   *   The keys as the backend received them.
   */
  protected function expanded(string $keys, ?callable $alter = NULL): mixed {
    $query = $this->query($keys);
    if ($alter) {
      $alter($query);
    }
    $query->execute();
    return array_pop($this->captured);
  }

  /**
   * Each way a search states its language selects that language's sets.
   */
  public function testLanguageSources(): void {
    $french = ['#conjunction' => 'AND', ['#conjunction' => 'OR', 'télé', 'téléviseur']];
    $english = ['#conjunction' => 'AND', ['#conjunction' => 'OR', 'tv', 'television']];

    // The page language decides when the query says nothing (default: en).
    $this->assertSame(['#conjunction' => 'AND', 'télé'], $this->expanded('télé'));
    $this->assertSame($english, $this->expanded('tv'));

    $in_french = static function (QueryInterface $query): void {
      $query->setLanguages(['fr']);
    };
    $this->assertSame($french, $this->expanded('télé', $in_french));
    $this->assertSame(['#conjunction' => 'AND', 'tv'], $this->expanded('tv', $in_french));

    // A Views language filter's record of included languages.
    $views_filter = static function (QueryInterface $query): void {
      $query->setOption('search_api_included_languages', ['fr']);
    };
    $this->assertSame($french, $this->expanded('télé', $views_filter));

    // A condition on the language field.
    $condition = static function (QueryInterface $query): void {
      $query->addCondition('search_api_language', ['fr', 'ar'], 'IN');
    };
    $this->assertSame($french, $this->expanded('télé', $condition));

    // This module's own option, used by replays.
    $option = static function (QueryInterface $query): void {
      $query->setOption(QueryOptions::LANGCODE, 'fr');
    };
    $this->assertSame($french, $this->expanded('télé', $option));

    // Sets for every language apply whatever the language.
    $in_arabic = static function (QueryInterface $query): void {
      $query->setLanguages(['ar']);
    };
    $this->assertSame(['#conjunction' => 'AND', ['#conjunction' => 'OR', 'sofa', 'couch']], $this->expanded('sofa', $in_arabic));
  }

  /**
   * Right-to-left scripts and the page language.
   */
  public function testArabicPage(): void {
    $this->config('system.site')->set('default_langcode', 'ar')->save();
    $this->container->get('language_manager')->reset();
    $this->assertSame([
      '#conjunction' => 'AND',
      ['#conjunction' => 'OR', 'تلفاز', 'تلفزيون'],
    ], $this->expanded('تلفاز'));
    // Logged with the page language, so a replay uses the Arabic sets.
    $this->flushLog();
    $rows = $this->loggedRows();
    $this->assertSame(['تلفاز', 'ar'], [$rows[0]['search_keys'], $rows[0]['langcode']]);
  }

  /**
   * A replay applies the logged query's language and an overlay's language.
   */
  public function testReplayLanguage(): void {
    $this->insertLogRows([
      ['search_keys' => 'télé', 'langcode' => 'fr', 'result_count' => 0],
      ['search_keys' => 'télé', 'langcode' => 'en', 'result_count' => 0],
    ]);
    $overlay = new Overlay([
      'candidate' => [
        'id' => 'candidate',
        'language' => 'fr',
        'type' => 'one_way',
        'terms' => ['télé'],
        'expansions' => ['television'],
        'status' => TRUE,
      ],
    ]);
    $report = $this->container->get(ReplayRunner::class)->run($this->index, $overlay);
    $rows = [];
    foreach ($report['rows'] as $row) {
      $rows[$row['langcode']] = [$row['before']['count'], $row['after']['count']];
    }
    // Only the French search gains the result.
    $this->assertSame(['fr' => [0, 1], 'en' => [0, 0]], $rows);
  }

}
