<?php

namespace Drupal\Tests\dept_topics\Unit;

use Drupal\book\BookManagerInterface;
use Drupal\content_moderation\ModerationInformationInterface;
use Drupal\Core\Cache\CacheBackendInterface;
use Drupal\Core\Database\Connection;
use Drupal\Core\Entity\EntityDisplayRepository;
use Drupal\Core\Entity\EntityFieldManagerInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\dept_topics\TopicManager;
use Drupal\Tests\UnitTestCase;

/**
 * Tests topic content representation rules.
 *
 * @group dept_topics
 */
class TopicManagerTest extends UnitTestCase {

  /**
   * Tests that book pages are represented by the book's top-level page.
   *
   * @dataProvider listingNodeProvider
   */
  public function testGetTopicListingNodeId(array $book_link, int $expected): void {
    $book_manager = $this->createMock(BookManagerInterface::class);
    $book_manager->expects($this->once())
      ->method('loadBookLink')
      ->with(42, FALSE)
      ->willReturn($book_link);

    $manager = new TopicManager(
      $this->createMock(EntityTypeManagerInterface::class),
      $this->createMock(Connection::class),
      $this->createMock(EntityFieldManagerInterface::class),
      $this->createMock(EntityDisplayRepository::class),
      $book_manager,
      $this->createMock(ModerationInformationInterface::class),
      $this->createMock(CacheBackendInterface::class),
    );

    $this->assertSame($expected, $manager->getTopicListingNodeId(42));
  }

  /**
   * Provides book and non-book page scenarios.
   */
  public static function listingNodeProvider(): array {
    return [
      'non-book page' => [[], 42],
      'book root' => [['nid' => 42, 'bid' => 42, 'pid' => 0], 42],
      'book child' => [['nid' => 42, 'bid' => 10, 'pid' => 10], 10],
    ];
  }

}
