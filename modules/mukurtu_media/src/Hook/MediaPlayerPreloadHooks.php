<?php

declare(strict_types=1);

namespace Drupal\mukurtu_media\Hook;

use Drupal\Core\Hook\Attribute\Hook;
use Drupal\Core\Template\Attribute;

/**
 * Keeps audio players from downloading before someone presses play.
 *
 * Without a preload attribute, browsers fetch at least the file's metadata
 * for every player on the page, and some fetch much more. Item pages render
 * each audio file twice (the carousel and its hidden lightbox copy), and
 * browse and dictionary listings render many players at once.
 */
final class MediaPlayerPreloadHooks {

  /**
   * Implements hook_preprocess_HOOK() for file-audio.html.twig.
   */
  #[Hook('preprocess_file_audio')]
  public function preprocessFileAudio(array &$variables): void {
    if (!$variables['attributes'] instanceof Attribute) {
      $variables['attributes'] = new Attribute($variables['attributes'] ?? []);
    }
    if (!$variables['attributes']->hasAttribute('preload')) {
      $variables['attributes']->setAttribute('preload', 'none');
    }
  }

}
