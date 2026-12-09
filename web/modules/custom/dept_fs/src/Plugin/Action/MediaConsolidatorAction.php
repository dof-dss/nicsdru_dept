<?php

namespace Drupal\dept_fs\Plugin\Action;

use Drupal\Core\Action\ActionBase;
use Drupal\Core\Action\Attribute\Action;
use Drupal\Core\Messenger\MessengerInterface;
use Drupal\Core\Plugin\ContainerFactoryPluginInterface;
use Drupal\Core\Routing\RedirectDestinationInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\Core\TempStore\PrivateTempStoreFactory;
use Drupal\Core\Url;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpFoundation\RedirectResponse;

/**
 * Action to consolidate duplicate Media items.
 *
 * @phpstan-consistent-constructor
 */
#[Action(
  id: 'media_consolidator_action',
  label: new TranslatableMarkup('Consolidate Media'),
  type: 'media'
)]
class MediaConsolidatorAction extends ActionBase implements ContainerFactoryPluginInterface {

  /**
   * Constructs a MediaConsolidatorAction.
   *
   * @param array<string, mixed> $configuration
   *   The plugin configuration.
   * @param string $plugin_id
   *   The plugin ID.
   * @param mixed $plugin_definition
   *   The plugin definition.
   * @param \Drupal\Core\TempStore\PrivateTempStoreFactory $tempStoreFactory
   *   The private temp store factory.
   * @param \Drupal\Core\Messenger\MessengerInterface $messenger
   *   The messenger service.
   * @param \Drupal\Core\Routing\RedirectDestinationInterface $redirectDestination
   *   The redirect destination service.
   */
  public function __construct(
    array $configuration,
    string $plugin_id,
    mixed $plugin_definition,
    protected PrivateTempStoreFactory $tempStoreFactory,
    MessengerInterface $messenger,
    protected RedirectDestinationInterface $redirectDestination,
  ) {
    parent::__construct($configuration, $plugin_id, $plugin_definition);
    $this->setMessenger($messenger);
  }

  /**
   * {@inheritdoc}
   *
   * @param \Symfony\Component\DependencyInjection\ContainerInterface $container
   *   The service container.
   * @param array<string, mixed> $configuration
   *   The plugin configuration.
   * @param string $plugin_id
   *   The plugin ID.
   * @param mixed $plugin_definition
   *   The plugin definition.
   */
  public static function create(ContainerInterface $container, array $configuration, $plugin_id, $plugin_definition): static {
    return new static(
      $configuration,
      $plugin_id,
      $plugin_definition,
      $container->get('tempstore.private'),
      $container->get('messenger'),
      $container->get('redirect.destination'),
    );
  }

  /**
   * {@inheritdoc}
   *
   * @param \Drupal\media\MediaInterface[] $objects
   *   The media entities to consolidate.
   */
  public function executeMultiple(array $objects): void {
    $entities = [];

    foreach ($objects as $entity) {
      $entities[$entity->id()] = $entity->get('duplicates_checksum')->value;
    }

    // Ensure the selected Media entities all duplicates of the same type.
    if (!$this->areMatchingDuplicates(array_values($entities))) {
      $this->messenger()->addWarning($this->t('The selected Media items are not matching duplicates.'));
    }

    // Store in private temp store so the confirmation form can retrieve them.
    $this->tempStoreFactory
      ->get('media_consolidator')
      ->set('selected_media', array_keys($entities));

    // Get the current page URL as destination for the confirm form cancel button.
    $destination = $this->redirectDestination->get();
    $url = Url::fromRoute('dept_fs.media_consolidator_confirm', [], ['query' => ['destination' => $destination]]);
    $redirect = new RedirectResponse($url->toString());
    $redirect->send();
  }

  /**
   * {@inheritdoc}
   */
  public function execute(mixed $object = NULL): void {
    if ($object !== NULL) {
      $this->executeMultiple([$object]);
    }
  }

  /**
   * {@inheritdoc}
   */
  public function access($object, ?AccountInterface $account = NULL, $return_as_object = FALSE): bool {
    return in_array('administrator', $account->getRoles());
  }

  /**
   * Determine if the supplied checksums match.
   *
   * @param array<int, string|null> $array
   *   List of checksums to check.
   *
   * @return bool
   *   True if all match, else false.
   */
  private function areMatchingDuplicates(array $array): bool {
    return count(array_unique($array)) === 1;
  }

}
