<?php

declare(strict_types=1);

namespace Drupal\dept_search;

use Drupal\search_api\IndexInterface;

/**
 * Delays cache invalidation until a Solr soft commit should be visible.
 */
class SolrSearchIndexVisibilityDelay implements SearchIndexVisibilityDelayInterface {

  /**
   * Small allowance for Solr to complete and expose the soft commit.
   */
  public const int COMMIT_BUFFER_MILLISECONDS = 100;

  /**
   * {@inheritdoc}
   */
  public function delay(IndexInterface $index): void {
    $delay = $this->calculateDelayMilliseconds($index);
    if ($delay > 0) {
      usleep($delay * 1000);
    }
  }

  /**
   * Calculates the delay from the index's Solr connector configuration.
   */
  public function calculateDelayMilliseconds(IndexInterface $index): int {
    $server = $index->getServerInstanceIfAvailable();
    if (!$server || $server->getBackendId() !== 'search_api_solr') {
      return 0;
    }

    $configuration = $server->getBackendConfig();
    $commit_within = (int) ($configuration['connector_config']['commit_within'] ?? 0);

    return $commit_within > 0
      ? $commit_within + self::COMMIT_BUFFER_MILLISECONDS
      : 0;
  }

}
