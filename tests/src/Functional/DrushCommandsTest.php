<?php

declare(strict_types=1);

namespace Drupal\Tests\search_api_relevance\Functional;

use Drupal\Component\Serialization\Json;
use Drupal\search_api_relevance\Entity\Proposal;
use Drupal\search_api_relevance\Entity\ProposalInterface;
use Drupal\search_api_relevance\Entity\SynonymSet;
use Drush\TestTraits\DrushTestTrait;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests the Drush commands against an installed site.
 */
#[Group('search_api_relevance')]
#[RunTestsInSeparateProcesses]
final class DrushCommandsTest extends RelevanceBrowserTestBase {

  use DrushTestTrait;

  /**
   * Report, proposals, replay, approve, reject and purge.
   */
  public function testCommands(): void {
    $this->createArticles(['Acme television stand', 'Acme walnut desk']);
    $old = \Drupal::time()->getRequestTime() - 400 * 86400;
    $this->insertLogRows([
      ['search_keys' => 'tv'],
      ['search_keys' => 'tv'],
      ['search_keys' => 'desk', 'result_count' => 1],
      ['search_keys' => 'ancient', 'created' => $old],
    ]);

    $this->drush('search-api-relevance:report', [], ['type' => 'zero', 'format' => 'json']);
    $rows = Json::decode($this->getOutput());
    $this->assertSame(['tv'], array_column($rows, 'keys'));
    $this->assertSame(2, $rows[0]['zero']);

    $this->drush('search-api-relevance:report', [], ['format' => 'json', 'limit' => 1]);
    $this->assertSame(['tv'], array_column(Json::decode($this->getOutput()), 'keys'));

    $proposal = Proposal::create(['index_id' => 'relevance_views_index', 'type' => 'synonym', 'search_keys' => 'tv']);
    $proposal->setPayload(['label' => 'TV', 'type' => 'one_way', 'terms' => ['tv'], 'expansions' => ['television']])->save();
    $id = (string) $proposal->id();

    $this->drush('search-api-relevance:proposals', [], ['format' => 'json']);
    $listed = Json::decode($this->getOutput());
    $this->assertSame([$id], array_map('strval', array_column($listed, 'id')));
    $this->assertSame('no', $listed[0]['replayed']);

    // Approval without a replay fails with a non-zero exit code.
    $this->drush('search-api-relevance:approve', [$id], [], NULL, NULL, 1);
    $this->assertStringContainsString('Replay this proposal before approving it.', $this->getErrorOutput());

    $this->drush('search-api-relevance:replay', [$id], ['limit' => 10, 'time-limit' => 30]);
    $this->assertStringContainsString('Gained results: 1.', $this->getOutput());
    $this->assertStringContainsString('gained', $this->getOutput());

    // A token that does not name this proposal is refused; the right one,
    // from the list, approves it.
    $this->drush('search-api-relevance:approve', [$id], ['token' => 'deadbeefdeadbeef'], NULL, NULL, 1);
    $this->assertStringContainsString('not the one that token names', $this->getErrorOutput());
    \Drupal::entityTypeManager()->getStorage('search_api_relevance_proposal')->resetCache();
    $this->drush('search-api-relevance:proposals', [], ['format' => 'json']);
    $token = Json::decode($this->getOutput())[0]['token'];
    $this->assertSame(16, strlen($token));
    $this->drush('search-api-relevance:approve', [$id], ['token' => $token]);
    \Drupal::entityTypeManager()->getStorage('search_api_relevance_synonym_set')->resetCache();
    $this->assertNotNull(SynonymSet::load('tv'));
    \Drupal::entityTypeManager()->getStorage('search_api_relevance_proposal')->resetCache();
    $this->assertSame(ProposalInterface::STATE_APPROVED, Proposal::load($id)->getState());

    // Rejecting an approved proposal fails.
    $this->drush('search-api-relevance:reject', [$id], [], NULL, NULL, 1);

    // Spreadsheets run text that starts with = + - or @ as a formula.
    $this->insertLogRows([['search_keys' => '=1+1'], ['search_keys' => '=1+1']]);
    $this->drush('search-api-relevance:report', [], ['type' => 'zero', 'format' => 'json']);
    $this->assertContains("'=1+1", array_column(Json::decode($this->getOutput()), 'keys'));

    // An erasure request deletes what mentions a name, nothing else.
    $this->insertLogRows([['search_keys' => 'jane doe order 4821'], ['search_keys' => 'jane doe']]);
    $this->drush('search-api-relevance:purge', [], ['containing' => 'Jane  Doe']);
    $this->assertStringContainsString('Deleted 2 logged searches', $this->getOutput() . $this->getErrorOutput());
    $this->assertNotContains('jane doe', array_column($this->loggedRows(), 'search_keys'));

    // Purge removes only the expired row; --all removes the rest.
    $this->drush('search-api-relevance:purge');
    $this->assertCount(5, $this->loggedRows());
    $this->drush('search-api-relevance:purge', [], ['all' => NULL, 'index' => 'relevance_views_index']);
    $this->assertCount(0, $this->loggedRows());
  }

}
