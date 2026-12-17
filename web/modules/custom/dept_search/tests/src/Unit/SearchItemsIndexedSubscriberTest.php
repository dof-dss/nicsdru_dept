<?php

declare(strict_types=1);

namespace Drupal\Tests\dept_search\Unit;

use Drupal\Core\Cache\CacheTagsInvalidatorInterface;
use Drupal\Core\Entity\EntityStorageInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Field\FieldItemListInterface;
use Drupal\dept_search\EventSubscriber\SearchItemsIndexedSubscriber;
use Drupal\dept_search\SearchIndexVisibilityDelayInterface;
use Drupal\node\NodeInterface;
use Drupal\search_api\Event\ItemsIndexedEvent;
use Drupal\search_api\Event\SearchApiEvents;
use Drupal\search_api\IndexInterface;
use Drupal\Tests\UnitTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\MockObject\MockObject;

/**
 * Tests department search cache invalidation after indexing.
 */
#[CoversClass(SearchItemsIndexedSubscriber::class)]
#[Group('dept_search')]
class SearchItemsIndexedSubscriberTest extends UnitTestCase {

  /**
   * Entity type manager.
   */
  protected EntityTypeManagerInterface&MockObject $entityTypeManager;

  /**
   * Cache tag invalidator.
   */
  protected CacheTagsInvalidatorInterface&MockObject $cacheTagsInvalidator;

  /**
   * Search visibility delay.
   */
  protected SearchIndexVisibilityDelayInterface&MockObject $visibilityDelay;

  /**
   * Subscriber under test.
   */
  protected SearchItemsIndexedSubscriber $subscriber;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();

    $node_storage = $this->createMock(EntityStorageInterface::class);
    $department_storage = $this->createMock(EntityStorageInterface::class);
    $this->entityTypeManager = $this->createMock(EntityTypeManagerInterface::class);
    $this->entityTypeManager->method('getStorage')
      ->willReturnMap([
        ['node', $node_storage],
        ['department', $department_storage],
      ]);

    $this->cacheTagsInvalidator = $this->createMock(CacheTagsInvalidatorInterface::class);
    $this->visibilityDelay = $this->createMock(SearchIndexVisibilityDelayInterface::class);
    $this->subscriber = new SearchItemsIndexedSubscriber(
      $this->entityTypeManager,
      $this->cacheTagsInvalidator,
      $this->visibilityDelay,
    );
  }

  /**
   * Tests supported event registration.
   */
  public function testSubscribedEvents(): void {
    $this->assertSame(
      'onItemsIndexed',
      SearchItemsIndexedSubscriber::getSubscribedEvents()[SearchApiEvents::ITEMS_INDEXED],
    );
  }

  /**
   * Tests safe extraction of node IDs from Search API combined IDs.
   */
  public function testExtractNodeIds(): void {
    $item_ids = [
      'entity:node/12:en',
      'entity:node/12:cy',
      'entity:node/34:en',
      'entity:user/56:en',
      'entity:node/not-a-number:en',
      'entity:node/',
      78,
    ];

    $this->assertSame(
      ['12', '34'],
      SearchItemsIndexedSubscriber::extractNodeIds($item_ids),
    );
  }

  /**
   * Tests event handling, domain fields, tag format, and delayed invalidation.
   */
  public function testItemsIndexedEventDelaysThenInvalidatesTags(): void {
    /** @var \Drupal\Core\Entity\EntityStorageInterface&\PHPUnit\Framework\MockObject\MockObject $node_storage */
    $node_storage = $this->entityTypeManager->getStorage('node');
    $node = $this->createNode([
      'field_domain_access' => [
        ['target_id' => 'finance'],
        ['target_id' => 'economy'],
      ],
      'field_domain_source' => [
        ['target_id' => 'finance'],
        ['target_id' => 'nigov'],
      ],
    ]);
    $node_storage->expects($this->once())
      ->method('loadMultiple')
      ->with(['12'])
      ->willReturn([12 => $node]);

    $index = $this->createMock(IndexInterface::class);
    $index->method('id')->willReturn('publications_index');

    $order = [];
    $this->visibilityDelay->expects($this->once())
      ->method('delay')
      ->with($index)
      ->willReturnCallback(static function () use (&$order): void {
        $order[] = 'delay';
      });
    $this->cacheTagsInvalidator->expects($this->once())
      ->method('invalidateTags')
      ->with([
        'dept_search_api_list:finance:publications_index',
        'dept_search_api_list:economy:publications_index',
        'dept_search_api_list:nigov:publications_index',
      ])
      ->willReturnCallback(static function () use (&$order): void {
        $order[] = 'invalidate';
      });

    $this->subscriber->onItemsIndexed(new ItemsIndexedEvent(
      $index,
      ['entity:node/12:en', 'entity:user/2:en'],
    ));

    $this->assertSame(['delay', 'invalidate'], $order);
  }

  /**
   * Tests that all-affiliates content invalidates every department.
   */
  public function testAllAffiliatesGeneratesTagsForEveryDepartment(): void {
    /** @var \Drupal\Core\Entity\EntityStorageInterface&\PHPUnit\Framework\MockObject\MockObject $department_storage */
    $department_storage = $this->entityTypeManager->getStorage('department');
    $node = $this->createNode([
      'field_domain_all_affiliates' => [['value' => 1]],
      'field_domain_access' => [['target_id' => 'finance']],
    ]);
    $department_storage->expects($this->once())
      ->method('loadMultiple')
      ->willReturn([
        'finance' => new \stdClass(),
        'economy' => new \stdClass(),
      ]);

    $this->assertSame([
      'dept_search_api_list:finance:news_index',
      'dept_search_api_list:economy:news_index',
    ], $this->subscriber->getCacheTags([$node], 'news_index'));
  }

  /**
   * Tests that irrelevant indexed items do not load, delay, or invalidate.
   */
  public function testNoRelevantItemsDoesNothing(): void {
    /** @var \Drupal\Core\Entity\EntityStorageInterface&\PHPUnit\Framework\MockObject\MockObject $node_storage */
    $node_storage = $this->entityTypeManager->getStorage('node');
    $node_storage->expects($this->never())->method('loadMultiple');
    $this->visibilityDelay->expects($this->never())->method('delay');
    $this->cacheTagsInvalidator->expects($this->never())->method('invalidateTags');

    $index = $this->createMock(IndexInterface::class);
    $this->subscriber->onItemsIndexed(new ItemsIndexedEvent(
      $index,
      ['entity:user/2:en'],
    ));
  }

  /**
   * Tests that nodes without affected domains do not delay invalidation.
   */
  public function testNodeWithoutDomainsDoesNothing(): void {
    /** @var \Drupal\Core\Entity\EntityStorageInterface&\PHPUnit\Framework\MockObject\MockObject $node_storage */
    $node_storage = $this->entityTypeManager->getStorage('node');
    $node = $this->createNode([]);
    $node_storage->expects($this->once())
      ->method('loadMultiple')
      ->with(['12'])
      ->willReturn([12 => $node]);
    $this->visibilityDelay->expects($this->never())->method('delay');
    $this->cacheTagsInvalidator->expects($this->never())->method('invalidateTags');

    $index = $this->createMock(IndexInterface::class);
    $index->method('id')->willReturn('publications_index');
    $this->subscriber->onItemsIndexed(new ItemsIndexedEvent(
      $index,
      ['entity:node/12:en'],
    ));
  }

  /**
   * Creates a node mock with the supplied field values.
   *
   * @param array<string, array<int, array<string, mixed>>> $values
   *   Values keyed by field name.
   */
  protected function createNode(array $values): NodeInterface&MockObject {
    $fields = [];
    foreach ($values as $field_name => $field_values) {
      $field = $this->createMock(FieldItemListInterface::class);
      $field->method('isEmpty')->willReturn($field_values === []);
      $field->method('getValue')->willReturn($field_values);
      $fields[$field_name] = $field;
    }

    $node = $this->createMock(NodeInterface::class);
    $node->method('hasField')
      ->willReturnCallback(static fn (string $field_name): bool => isset($fields[$field_name]));
    $node->method('get')
      ->willReturnCallback(static fn (string $field_name): FieldItemListInterface => $fields[$field_name]);

    return $node;
  }

}
