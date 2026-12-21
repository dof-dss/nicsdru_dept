<?php

declare(strict_types=1);

namespace Drupal\dept_core;

use Drupal\Core\DependencyInjection\ContainerBuilder;
use Drupal\Core\DependencyInjection\ServiceProviderBase;
use Drupal\dept_core\Cache\DeferredFastlyCacheTagsInvalidator;
use Symfony\Component\DependencyInjection\Reference;

/**
 * Alters container services for the Departmental sites.
 */
class DeptCoreServiceProvider extends ServiceProviderBase {

  /**
   * {@inheritdoc}
   */
  public function alter(ContainerBuilder $container): void {
    // Fastly is only enabled on production (config split), so only swap the
    // invalidator when the service exists.
    if ($container->hasDefinition('fastly.cache_tags.invalidator')) {
      $container->getDefinition('fastly.cache_tags.invalidator')
        ->setClass(DeferredFastlyCacheTagsInvalidator::class)
        ->addArgument(new Reference('database'))
        ->addTag('event_subscriber')
        ->addTag('needs_destruction', ['priority' => -100]);
    }
  }

}
