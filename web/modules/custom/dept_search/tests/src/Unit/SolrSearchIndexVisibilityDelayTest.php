<?php

declare(strict_types=1);

namespace Drupal\Tests\dept_search\Unit;

use Drupal\dept_search\SolrSearchIndexVisibilityDelay;
use Drupal\search_api\IndexInterface;
use Drupal\search_api\ServerInterface;
use Drupal\Tests\UnitTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;

/**
 * Tests calculation of the Solr search visibility delay.
 */
#[CoversClass(SolrSearchIndexVisibilityDelay::class)]
#[Group('dept_search')]
class SolrSearchIndexVisibilityDelayTest extends UnitTestCase {

  /**
   * Tests deriving the delay from the connector's commitWithin setting.
   */
  public function testConfiguredCommitWindow(): void {
    $server = $this->createMock(ServerInterface::class);
    $server->method('getBackendId')->willReturn('search_api_solr');
    $server->method('getBackendConfig')->willReturn([
      'connector_config' => ['commit_within' => 1000],
    ]);

    $index = $this->createMock(IndexInterface::class);
    $index->method('getServerInstanceIfAvailable')->willReturn($server);

    $delay = new SolrSearchIndexVisibilityDelay();
    $this->assertSame(1100, $delay->calculateDelayMilliseconds($index));
  }

  /**
   * Tests that no delay is applied to non-Solr indexes.
   */
  public function testNonSolrIndexHasNoDelay(): void {
    $server = $this->createMock(ServerInterface::class);
    $server->method('getBackendId')->willReturn('search_api_db');

    $index = $this->createMock(IndexInterface::class);
    $index->method('getServerInstanceIfAvailable')->willReturn($server);

    $delay = new SolrSearchIndexVisibilityDelay();
    $this->assertSame(0, $delay->calculateDelayMilliseconds($index));
  }

}
