<?php

declare(strict_types=1);

namespace Drupal\dept_core\Cache;

use Drupal\Core\Database\Connection;
use Drupal\Core\DestructableInterface;
use Drupal\fastly\Api;
use Drupal\fastly\CacheTagsHash;
use Drupal\fastly\CacheTagsInvalidator;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * Defers Fastly surrogate key purges until database changes are committed.
 *
 * The contrib Fastly invalidator purges as soon as a cache tag is invalidated.
 * Entity saves invalidate tags from within a database transaction, while core
 * (and Redis) delay their own tag invalidation until that transaction commits.
 * A request reaching origin in between is served the old page by Drupal, which
 * Fastly then re-caches with no further purge to follow. For example, a newly
 * published topic missing from the 'Our responsibilities' homepage block.
 *
 * Tags are collected here and purged in a single batch:
 * - On kernel.response, after the controller (and so the entity save
 *   transaction) has finished, but before the response is sent. The next
 *   request from the same client therefore sees the purged cache.
 * - On destruct, for anything invalidated later in the request (e.g. during
 *   kernel.terminate) and for CLI processes such as Drush and cron.
 *
 * @see \Drupal\Core\Cache\CacheTagsChecksumTrait::invalidateTags()
 * @see \Drupal\dept_core\DeptCoreServiceProvider::alter()
 */
class DeferredFastlyCacheTagsInvalidator extends CacheTagsInvalidator implements DestructableInterface, EventSubscriberInterface {

  /**
   * Maximum number of surrogate keys sent per purge request.
   *
   * Kept below Api::FASTLY_MAX_HEADER_KEY_SIZE, as Api::purgeKeys() returns
   * after purging its first chunk and silently skips the remainder.
   */
  public const int PURGE_BATCH_SIZE = 200;

  /**
   * Cache tags awaiting a Fastly purge, keyed by tag.
   *
   * @var array<string, true>
   */
  protected array $pendingTags = [];

  /**
   * Whether a full purge has been requested.
   *
   * @var bool
   */
  protected bool $purgeAllPending = FALSE;

  /**
   * Constructs a DeferredFastlyCacheTagsInvalidator object.
   *
   * @param \Drupal\fastly\Api $api
   *   The Fastly API service.
   * @param \Drupal\fastly\CacheTagsHash $cache_tags_hash
   *   The Fastly cache tags hash service.
   * @param \Drupal\Core\Database\Connection $database
   *   The database connection, used to detect open transactions.
   */
  public function __construct(Api $api, CacheTagsHash $cache_tags_hash, protected Connection $database) {
    parent::__construct($api, $cache_tags_hash);
  }

  /**
   * {@inheritdoc}
   */
  public static function getSubscribedEvents(): array {
    // Run after all other response subscribers.
    return [KernelEvents::RESPONSE => ['flush', -1024]];
  }

  /**
   * {@inheritdoc}
   */
  public function invalidateTags(array $tags): void {
    // When either an extension (module/theme) is (un)installed, purge
    // everything.
    if (in_array('config:core.extension', $tags, TRUE)) {
      $this->purgeAllPending = TRUE;
      return;
    }
    // Ignore config:fastly.settings.
    if (in_array('config:fastly.settings', $tags, TRUE)) {
      return;
    }

    foreach ($tags as $tag) {
      $this->pendingTags[$tag] = TRUE;
    }
  }

  /**
   * Sends any pending purges to Fastly.
   *
   * Purging is postponed if a transaction is still open, as the changes the
   * tags relate to are not yet visible to other requests.
   */
  public function flush(): void {
    if ($this->database->inTransaction()) {
      return;
    }

    if ($this->purgeAllPending) {
      $this->purgeAllPending = FALSE;
      $this->pendingTags = [];
      $this->api->purgeAll();
      return;
    }

    if (empty($this->pendingTags)) {
      return;
    }

    $tags = array_keys($this->pendingTags);
    $this->pendingTags = [];
    $hashes = $this->cacheTagsHash->cacheTagsToHashes($tags);
    foreach (array_chunk($hashes, self::PURGE_BATCH_SIZE) as $chunk) {
      $this->api->purgeKeys($chunk);
    }
  }

  /**
   * {@inheritdoc}
   */
  public function destruct(): void {
    $this->flush();
  }

}
