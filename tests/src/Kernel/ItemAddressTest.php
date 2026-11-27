<?php

declare(strict_types=1);

namespace Drupal\Tests\search_api_relevance\Kernel;

use Drupal\search_api_relevance\Tuning\TuningValidator;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests naming an item by the address of its page.
 */
#[Group('search_api_relevance')]
#[CoversClass(TuningValidator::class)]
#[RunTestsInSeparateProcesses]
final class ItemAddressTest extends RelevanceKernelTestBase {

  /**
   * A page address, path or full URL, resolves to the item it shows.
   */
  public function testAddressResolvesToItem(): void {
    $this->container->get('router.builder')->rebuild();
    $this->addItems([7 => 'Acme anvil']);
    $validator = $this->container->get(TuningValidator::class);

    $this->assertSame($this->itemId(7), $validator->itemIdFromAddress($this->index, '/entity_test_mulrev/manage/7'));
    $this->assertSame($this->itemId(7), $validator->itemIdFromAddress($this->index, 'https://shop.example.test/entity_test_mulrev/manage/7?ref=1#top'), 'The host, query and fragment do not matter.');

    // Nothing the index holds.
    $this->assertNull($validator->itemIdFromAddress($this->index, '/entity_test_mulrev/manage/99'), 'No such entity.');
    $this->assertNull($validator->itemIdFromAddress($this->index, '/user/login'), 'Not an entity page.');
    $this->assertNull($validator->itemIdFromAddress($this->index, '/no/such/page'));
    $this->assertNull($validator->itemIdFromAddress($this->index, 'entity:entity_test_mulrev/7:en'), 'An item ID is not an address.');
  }

}
