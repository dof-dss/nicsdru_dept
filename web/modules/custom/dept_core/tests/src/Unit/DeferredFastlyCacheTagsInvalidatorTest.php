<?php

declare(strict_types=1);

namespace Drupal\Tests\dept_core\Unit;

use Drupal\Core\Database\Connection;
use Drupal\dept_core\Cache\DeferredFastlyCacheTagsInvalidator;
use Drupal\fastly\Api;
use Drupal\fastly\CacheTagsHash;
use Drupal\Tests\UnitTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\MockObject\MockObject;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * Tests the deferred Fastly cache tags invalidator.
 */
#[CoversClass(DeferredFastlyCacheTagsInvalidator::class)]
#[Group('dept_core')]
class DeferredFastlyCacheTagsInvalidatorTest extends UnitTestCase {

  /**
   * The mocked Fastly API.
   */
  protected Api&MockObject $api;

  /**
   * The mocked database connection.
   */
  protected Connection&MockObject $database;

  /**
   * Whether the mocked connection reports an open transaction.
   */
  protected bool $inTransaction = FALSE;

  /**
   * The invalidator under test.
   */
  protected DeferredFastlyCacheTagsInvalidator $invalidator;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->api = $this->createMock(Api::class);

    $hash = $this->createMock(CacheTagsHash::class);
    $hash->method('cacheTagsToHashes')
      ->willReturnCallback(static fn (array $tags): array => array_map(static fn ($tag) => 'h:' . $tag, $tags));

    $this->database = $this->createMock(Connection::class);
    $this->database->method('inTransaction')
      ->willReturnCallback(fn (): bool => $this->inTransaction);

    $this->invalidator = new DeferredFastlyCacheTagsInvalidator($this->api, $hash, $this->database);
  }

  /**
   * Tests the invalidator flushes late in the response event.
   */
  public function testSubscribedEvents(): void {
    $events = DeferredFastlyCacheTagsInvalidator::getSubscribedEvents();
    $this->assertSame(['flush', -1024], $events[KernelEvents::RESPONSE]);
  }

  /**
   * Tests that tags are only purged on flush, de-duplicated, and only once.
   */
  public function testPurgeIsDeferredUntilFlush(): void {
    $this->api->expects($this->once())
      ->method('purgeKeys')
      ->with(['h:handy_cache_tags:node:topic', 'h:node:1', 'h:node_list']);

    $this->invalidator->invalidateTags(['handy_cache_tags:node:topic', 'node:1']);
    $this->invalidator->invalidateTags(['node:1', 'node_list']);
    $this->invalidator->flush();

    // Nothing left to purge on destruct.
    $this->invalidator->destruct();
  }

  /**
   * Tests that purging waits while a transaction is open.
   */
  public function testFlushIsPostponedDuringTransaction(): void {
    $this->api->expects($this->once())
      ->method('purgeKeys')
      ->with(['h:node:1']);

    $this->inTransaction = TRUE;
    $this->invalidator->invalidateTags(['node:1']);
    $this->invalidator->flush();

    $this->inTransaction = FALSE;
    $this->invalidator->destruct();
  }

  /**
   * Tests that tags invalidated after the response flush are purged later.
   */
  public function testDestructPurgesLateInvalidations(): void {
    $calls = [];
    $this->api->expects($this->exactly(2))
      ->method('purgeKeys')
      ->willReturnCallback(function (array $keys) use (&$calls): bool {
        $calls[] = $keys;
        return TRUE;
      });

    $this->invalidator->invalidateTags(['node:1']);
    $this->invalidator->flush();
    $this->invalidator->invalidateTags(['node:2']);
    $this->invalidator->destruct();

    $this->assertSame([['h:node:1'], ['h:node:2']], $calls);
  }

  /**
   * Tests that large batches are split below the Fastly API chunk limit.
   */
  public function testLargeBatchesAreChunked(): void {
    $sizes = [];
    $this->api->expects($this->exactly(3))
      ->method('purgeKeys')
      ->willReturnCallback(function (array $keys) use (&$sizes): bool {
        $sizes[] = count($keys);
        return TRUE;
      });

    $tags = array_map(static fn (int $i): string => 'node:' . $i, range(1, 450));
    $this->invalidator->invalidateTags($tags);
    $this->invalidator->flush();

    $this->assertSame([200, 200, 50], $sizes);
  }

  /**
   * Tests that nothing is purged when no tags were invalidated.
   */
  public function testNoPurgeWithoutTags(): void {
    $this->api->expects($this->never())->method('purgeKeys');
    $this->api->expects($this->never())->method('purgeAll');
    $this->invalidator->invalidateTags(['config:fastly.settings']);
    $this->invalidator->flush();
    $this->invalidator->destruct();
  }

  /**
   * Tests that extension changes trigger a single full purge.
   */
  public function testExtensionChangePurgesAll(): void {
    $this->api->expects($this->once())->method('purgeAll');
    $this->api->expects($this->never())->method('purgeKeys');
    $this->invalidator->invalidateTags(['node:1']);
    $this->invalidator->invalidateTags(['config:core.extension']);
    $this->invalidator->flush();
    $this->invalidator->destruct();
  }

}
