<?php

declare(strict_types=1);

namespace Drupal\mukurtu_media\EventSubscriber;

use Drupal\Core\File\Event\MimeTypeMapLoadedEvent;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;

/**
 * Adds MIME types for 3D model files, which core doesn't know or gets wrong.
 *
 * Without them, uploaded models are stored and served as
 * application/octet-stream.
 */
final class ThreeDModelMimeTypeSubscriber implements EventSubscriberInterface {

  /**
   * MIME types keyed by file extension.
   *
   * Core maps stl to a certificate trust list's type. PLY has no registered
   * type, so it stays application/octet-stream.
   */
  public const MIME_TYPES = [
    'glb' => 'model/gltf-binary',
    'stl' => 'model/stl',
  ];

  /**
   * {@inheritdoc}
   */
  public static function getSubscribedEvents(): array {
    return [MimeTypeMapLoadedEvent::class => 'addMimeTypes'];
  }

  /**
   * Adds the 3D model MIME types to the map.
   */
  public function addMimeTypes(MimeTypeMapLoadedEvent $event): void {
    foreach (self::MIME_TYPES as $extension => $mime_type) {
      $event->map->addMapping($mime_type, $extension);
    }
  }

}
