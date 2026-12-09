<?php

declare(strict_types=1);

namespace Drupal\dept_search\EventSubscriber;

use Drupal\Core\Cache\CacheTagsInvalidatorInterface;
use Drupal\Core\Entity\EntityStorageInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\node\NodeInterface;
use Drupal\search_api\Event\ItemsIndexedEvent;
use Drupal\search_api\Event\SearchApiEvents;
use Drupal\search_api\Utility\Utility;
use Drupal\dept_search\SearchIndexVisibilityDelayInterface;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;

/**
 * Invalidates department search result caches after indexing.
 */
class SearchItemsIndexedSubscriber implements EventSubscriberInterface {

  /**
   * Node storage.
   */
  protected EntityStorageInterface $nodeStorage;

  /**
   * Department storage.
   */
  protected EntityStorageInterface $departmentStorage;

  /**
   * Constructs the subscriber.
   */
  public function __construct(
    EntityTypeManagerInterface $entity_type_manager,
    protected CacheTagsInvalidatorInterface $cacheTagsInvalidator,
    protected SearchIndexVisibilityDelayInterface $visibilityDelay,
  ) {
    $this->nodeStorage = $entity_type_manager->getStorage('node');
    $this->departmentStorage = $entity_type_manager->getStorage('department');
  }

  /**
   * {@inheritdoc}
   */
  public static function getSubscribedEvents(): array {
    return [SearchApiEvents::ITEMS_INDEXED => 'onItemsIndexed'];
  }

  /**
   * Invalidates the affected department and index cache tags.
   */
  public function onItemsIndexed(ItemsIndexedEvent $event): void {
    $node_ids = self::extractNodeIds($event->getProcessedIds());
    if (!$node_ids) {
      return;
    }

    $index = $event->getIndex();
    $tags = $this->getCacheTags(
      $this->nodeStorage->loadMultiple($node_ids),
      $index->id(),
    );
    if (!$tags) {
      return;
    }

    // ITEMS_INDEXED precedes Solr's commitWithin visibility. Waiting only when
    // tags exist prevents stale results being re-cached after an early purge.
    $this->visibilityDelay->delay($index);
    $this->cacheTagsInvalidator->invalidateTags($tags);
  }

  /**
   * Extracts unique node IDs from Search API combined item IDs.
   *
   * @return string[]
   *   The node IDs.
   */
  public static function extractNodeIds(array $item_ids): array {
    $node_ids = [];
    foreach ($item_ids as $item_id) {
      if (!is_string($item_id)) {
        continue;
      }

      [$datasource_id, $raw_id] = Utility::splitCombinedId($item_id);
      if ($datasource_id !== 'entity:node') {
        continue;
      }

      [$node_id] = explode(':', $raw_id, 2);
      if ($node_id !== '' && ctype_digit($node_id)) {
        $node_ids[$node_id] = $node_id;
      }
    }

    return array_values($node_ids);
  }

  /**
   * Builds scoped search result cache tags for indexed nodes.
   *
   * @param \Drupal\node\NodeInterface[] $nodes
   *   The indexed nodes.
   * @param string $index_id
   *   The Search API index ID.
   *
   * @return string[]
   *   The cache tags to invalidate.
   */
  public function getCacheTags(array $nodes, string $index_id): array {
    $domain_ids = [];
    foreach ($nodes as $node) {
      if (!$node instanceof NodeInterface) {
        continue;
      }

      if ($this->appliesToAllAffiliates($node)) {
        $domain_ids += array_fill_keys(
          array_keys($this->departmentStorage->loadMultiple()),
          TRUE,
        );
        continue;
      }

      foreach (['field_domain_access', 'field_domain_source'] as $field_name) {
        if (!$node->hasField($field_name) || $node->get($field_name)->isEmpty()) {
          continue;
        }
        foreach ($node->get($field_name)->getValue() as $value) {
          if (!empty($value['target_id'])) {
            $domain_ids[(string) $value['target_id']] = TRUE;
          }
        }
      }
    }

    return array_map(
      static fn (string $domain_id): string => "dept_search_api_list:$domain_id:$index_id",
      array_keys($domain_ids),
    );
  }

  /**
   * Checks whether a node is assigned to all affiliate domains.
   */
  protected function appliesToAllAffiliates(NodeInterface $node): bool {
    $field_name = 'field_domain_all_affiliates';
    if (!$node->hasField($field_name) || $node->get($field_name)->isEmpty()) {
      return FALSE;
    }

    return (bool) ($node->get($field_name)->getValue()[0]['value'] ?? FALSE);
  }

}
