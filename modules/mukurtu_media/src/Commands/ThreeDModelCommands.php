<?php

declare(strict_types=1);

namespace Drupal\mukurtu_media\Commands;

use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\mukurtu_media\Entity\ThreeDModel;
use Drupal\mukurtu_media\ModelConversion\ThreeDModelConversion;
use Drupal\mukurtu_media\ModelViewer;
use Drush\Attributes as CLI;
use Drush\Commands\DrushCommands;

/**
 * Drush commands for 3D Model media.
 */
class ThreeDModelCommands extends DrushCommands {

  public function __construct(
    protected EntityTypeManagerInterface $entityTypeManager,
    protected ThreeDModelConversion $conversion,
  ) {
    parent::__construct();
  }

  /**
   * Converts every 3D model that needs it, now.
   *
   * Models are normally converted after they're saved, or on cron. This is
   * for models saved before that, or after fixing what stopped one: files
   * that couldn't be converted before are tried again.
   */
  #[CLI\Command(name: 'mukurtu:3d-model-convert')]
  #[CLI\Help(description: 'Convert PLY and STL 3D models to GLB for viewing.')]
  public function convert(): void {
    $storage = $this->entityTypeManager->getStorage('media');
    $ids = $storage->getQuery()->accessCheck(FALSE)->condition('bundle', '3d_model')->execute();
    $this->conversion->resetStatus();
    $converted = $failed = 0;
    foreach ($ids as $id) {
      $before = $this->unconverted((int) $id);
      if (!$before) {
        continue;
      }
      $this->conversion->convert((int) $id);
      $after = $this->unconverted((int) $id);
      $converted += $before - $after;
      $failed += $after;
      $storage->resetCache([$id]);
    }
    $this->logger()->success(dt('Converted @count 3D models. @failed could not be converted; see the log.', [
      '@count' => $converted,
      '@failed' => $failed,
    ]));
  }

  /**
   * Counts a 3D model's translations whose model still needs converting.
   */
  protected function unconverted(int $id): int {
    $media = $this->entityTypeManager->getStorage('media')->loadUnchanged($id);
    if (!$media instanceof ThreeDModel) {
      return 0;
    }
    $count = 0;
    foreach ($media->getTranslationLanguages() as $langcode => $language) {
      $translation = $media->getTranslation($langcode);
      $source = $translation->get('field_media_3d_model')->entity;
      if ($source && $translation->get(ThreeDModel::CONVERTED_FIELD)->isEmpty() && ModelViewer::convertedFormat($source->getFileUri())) {
        $count++;
      }
    }
    return $count;
  }

}
