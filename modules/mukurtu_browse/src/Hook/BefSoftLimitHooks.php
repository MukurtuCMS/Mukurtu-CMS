<?php

declare(strict_types=1);

namespace Drupal\mukurtu_browse\Hook;

use Drupal\Core\Hook\Attribute\Hook;

/**
 * Lets Better Exposed Filters' soft limit find checkbox filters.
 *
 * BEF's soft limit script finds each filter by its data-drupal-selector
 * (for example [data-drupal-selector="edit-keywords"] .bef-checkboxes > ul).
 * Core's checkboxes wrapper keeps only the element's id and title, so that
 * attribute never reaches the page and long facet lists are never shortened.
 */
class BefSoftLimitHooks {

  /**
   * Implements hook_preprocess_HOOK() for checkboxes.
   */
  #[Hook('preprocess_checkboxes')]
  public function preprocessCheckboxes(array &$variables): void {
    $element = $variables['element'] ?? [];
    if (($element['#theme'] ?? NULL) !== 'bef_checkboxes') {
      return;
    }
    $selector = $element['#attributes']['data-drupal-selector'] ?? NULL;
    if (is_string($selector) && $selector !== '') {
      $variables['attributes']['data-drupal-selector'] = $selector;
    }
  }

}
