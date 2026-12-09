<?php

namespace Drupal\dept_fs\Plugin\MediaDuplicatesChecksum;

use Drupal\Core\File\FileSystemInterface;
use Drupal\Core\Logger\LoggerChannelTrait;
use Drupal\file\FileInterface;
use Drupal\media\Entity\Media;
use Drupal\media_duplicates\Plugin\MediaDuplicatesChecksumBase;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Golang file checksum processor.
 *
 * @MediaDuplicatesChecksum(
 *   id = "gofileprocessor",
 *   label = @Translation("Go File Processor"),
 *   media_types = {"file", "image", "audio_file", "video_file"},
 * )
 *
 * @phpstan-consistent-constructor
 */
class GoFileProcessor extends MediaDuplicatesChecksumBase {

  use LoggerChannelTrait;

  /**
   * Constructs a GoFileProcessor.
   *
   * @param array<string, mixed> $configuration
   *   The plugin configuration.
   * @param string $plugin_id
   *   The plugin ID.
   * @param mixed $plugin_definition
   *   The plugin definition.
   * @param \Drupal\Core\File\FileSystemInterface $fileSystem
   *   The file system service.
   */
  public function __construct(
    array $configuration,
    string $plugin_id,
    mixed $plugin_definition,
    protected FileSystemInterface $fileSystem,
  ) {
    parent::__construct($configuration, $plugin_id, $plugin_definition);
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
  public static function create(ContainerInterface $container, array $configuration, $plugin_id, $plugin_definition) {
    return new static(
      $configuration,
      $plugin_id,
      $plugin_definition,
      $container->get('file_system'),
    );
  }

  /**
   * {@inheritdoc}
   */
  public function getChecksum(Media $media) {
    $source_field = $media->getSource()->getConfiguration()['source_field'];
    $file = $media->get($source_field)->entity;
    return ($file instanceof FileInterface) ? $this->goHash($file->getFileUri()) : NULL;
  }

  /**
   * Create a hash for a given file URI.
   *
   * @param string $fileUri
   *   The URI of the file to hash.
   *
   * @return string|null
   *   The hash of the file or NULL.
   */
  protected function goHash($fileUri) {
    $absolute_path = $this->fileSystem->realpath($fileUri);
    $output = NULL;
    $result = NULL;

    exec('dof-dss-filehash ' . escapeshellarg($absolute_path), $output, $result);

    if ($result == 0 && !empty($output)) {
      return $output[0];
    }
    else {
      return NULL;
    }
  }

  /**
   * {@inheritdoc}
   */
  public function getChecksumData(Media $media) {
    // This is not used for this implementation as getChecksum() is overridden.
    return '';
  }

}
