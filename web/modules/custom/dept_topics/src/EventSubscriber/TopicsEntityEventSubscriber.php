<?php

declare(strict_types=1);

namespace Drupal\dept_topics\EventSubscriber;

use Drupal\Core\Cache\Cache;
use Drupal\Core\Entity\ContentEntityInterface;
use Drupal\Core\Entity\EntityInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Routing\RouteMatchInterface;
use Drupal\dept_topics\TopicManager;
use Drupal\dept_topics\UiMessages;
use Drupal\entity_events\EntityEventType;
use Drupal\entity_events\Event\EntityEvent;
use Drupal\node\NodeInterface;
use Drupal\scheduled_transitions\Entity\ScheduledTransitionInterface;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;

/**
 * Entity event subscriber for processing topic entities.
 */
final class TopicsEntityEventSubscriber implements EventSubscriberInterface {

  /**
   * Constructs a TopicsEntityEventSubscriber object.
   */
  public function __construct(
    private readonly TopicManager $topicManager,
    private readonly EntityTypeManagerInterface $entityTypeManager,
    private readonly RouteMatchInterface $routeMatch,
  ) {}

  /**
   * Entity insert and update event handler.
   */
  public function onEntityInsertOrUpdate(EntityEvent $event): void {
    /** @var \Drupal\Core\Entity\ContentEntityInterface $entity */
    $entity = $event->getEntity();

    if (!$this->isTopic($entity)) {
      return;
    }

    // Save child order to all Topic revisions (only if the order has changed).
    $ordered_nids = array_column($entity->get('field_topic_content')->getValue(), 'target_id');
    $this->topicManager->reorderChildren($entity, $ordered_nids);
    $this->topicManager->reconcileTopicListings([(int) $entity->id()]);

    // Resolves an issue that prevented the 'Topics' field from including a
    // newly created topic when adding child content via the moderation sidebar.
    $domain_source = $entity->get('field_domain_source')->getValue();
    $dept_id = $domain_source[0]['target_id'];
    Cache::invalidateTags(['topics_field:' . $dept_id]);
    Cache::invalidateTags([$dept_id . '_topics']);

    if ($entity->bundle() === 'topic') {
      Cache::invalidateTags(['handy_cache_tags:node:topic']);
    }

  }

  /**
   * Entity update event handler.
   */
  public function onEntityUpdate(EntityEvent $event): void {
    /** @var \Drupal\Core\Entity\ContentEntityInterface $entity */
    $entity = $event->getEntity();

    if (!$this->isTopic($entity) || !$entity->isDefaultRevision()) {
      return;
    }

    if (!$entity->isPublished() || $entity->get('field_banner_image_thin')->isEmpty()) {
      return;
    }

    $original = $entity->original ?? NULL;
    // Clear child caches if the published thin banner has changed.
    $banner_changed = !$original
      || $original->get('field_banner_image_thin')->target_id
      !== $entity->get('field_banner_image_thin')->target_id;

    if ($banner_changed || !$original->isPublished()) {
      $this->invalidateChildCaches($entity);
    }
  }

  /**
   * Scheduled transition update event handler.
   */
  public function onScheduledTransitionUpdate(EntityEvent $event): void {
    $transition = $event->getEntity();

    if (!$transition instanceof ScheduledTransitionInterface) {
      return;
    }

    if (!$transition->isProcessed() || $transition->getState() !== 'published') {
      return;
    }

    $entity = $transition->getEntity();
    if (!$entity instanceof NodeInterface || !$this->isTopic($entity)) {
      return;
    }

    // Load the current default revision to reflect the transition.
    $topic = $this->entityTypeManager->getStorage('node')->loadUnchanged($entity->id());
    if (!$topic instanceof NodeInterface || !$topic->isPublished() || $topic->get('field_banner_image_thin')->isEmpty()) {
      return;
    }

    $this->invalidateChildCaches($topic);
  }

  /**
   * Entity delete event handler.
   */
  public function onEntityDelete(EntityEvent $event): void {
    /** @var \Drupal\Core\Entity\ContentEntityInterface $entity */
    $entity = $event->getEntity();

    if (!$this->isTopic($entity)) {
      return;
    }

    // Prevent deletion of topics if it has any active child content.
    // Adding this in addition to the frontend warning to provide coverage
    // when using the CLI (drush) etc.
    if ($this->topicManager->topicHasActiveChildren($entity)) {
      throw new \Exception(UiMessages::deleteBlockedActiveChildren($entity->bundle(), $entity->label())->render());
    }

    // Ensure the deleted topic is removed from the department topics cache
    // and the topics widget.
    $dept_id = $entity->get('field_domain_source')->target_id;
    Cache::invalidateTags(['topics_field:' . $dept_id, $dept_id . '_topics']);
  }

  /**
   * {@inheritdoc}
   */
  public static function getSubscribedEvents(): array {
    return [
      EntityEventType::INSERT => ['onEntityInsertOrUpdate'],
      EntityEventType::UPDATE => [
        ['onEntityInsertOrUpdate'],
        ['onEntityUpdate'],
        ['onScheduledTransitionUpdate'],
      ],
      EntityEventType::DELETE => ['onEntityDelete', 100],
    ];
  }

  /**
   * Invalidate the cache for all child content of a topic.
   *
   * @param \Drupal\node\NodeInterface $topic
   *   The topic or subtopic node.
   */
  protected function invalidateChildCaches(NodeInterface $topic): void {
    $children = $this->topicManager->getTopicChildren($topic, FALSE);
    $cache_tags = array_map(static fn ($nid): string => 'node:' . $nid, array_keys($children));
    Cache::invalidateTags($cache_tags);
  }

  /**
   * Determine if an entity is a valid Topic type based on bundle ID.
   *
   * @param \Drupal\Core\Entity\ContentEntityInterface $entity
   *   The entity to check.
   *
   * @return bool
   *   True if valid topic bundle, otherwise false.
   */
  protected function isTopic(EntityInterface $entity): bool {
    return $entity instanceof ContentEntityInterface && in_array($entity->bundle(), ['topic', 'subtopic']);
  }

}
