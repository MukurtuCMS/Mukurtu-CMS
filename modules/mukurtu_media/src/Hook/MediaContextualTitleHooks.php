<?php

declare(strict_types=1);

namespace Drupal\mukurtu_media\Hook;

use Drupal\Core\Hook\Attribute\Hook;

/**
 * Names media items' contextual links buttons.
 */
final class MediaContextualTitleHooks {

  /**
   * Implements hook_preprocess_HOOK() for media templates.
   *
   * Core names the contextual links button "Open @title configuration
   * options", taking @title from the first <h2> in the region. Media
   * templates have no heading, so the button was named "Open  configuration
   * options" (WCAG 2.4.6, 4.1.2, #2834). This puts the media item's name on
   * the region for js/media-contextual-title.js to pass to the button. A
   * heading, even a hidden one, would add an entry to every page's outline.
   */
  #[Hook('preprocess_media')]
  public function addContextualTitle(array &$variables): void {
    if (empty($variables['elements']['#contextual_links'])) {
      return;
    }
    $variables['#cache']['contexts'][] = 'user.permissions';
    if (!\Drupal::currentUser()->hasPermission('access contextual links')) {
      return;
    }
    $variables['attributes']['data-mukurtu-contextual-title'] = $variables['media']->label();
    $variables['#attached']['library'][] = 'mukurtu_media/media-contextual-title';
  }

}
