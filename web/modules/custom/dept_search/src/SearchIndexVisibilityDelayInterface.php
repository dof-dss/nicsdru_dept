<?php

declare(strict_types=1);

namespace Drupal\dept_search;

use Drupal\search_api\IndexInterface;

/**
 * Waits until newly indexed items should be visible to searches.
 */
interface SearchIndexVisibilityDelayInterface {

  /**
   * Waits for the index backend's configured visibility window.
   */
  public function delay(IndexInterface $index): void;

}
