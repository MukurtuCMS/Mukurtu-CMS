<?php

declare(strict_types=1);

namespace Drupal\mukurtu_browse\Hook;

use Drupal\Core\Hook\Attribute\Hook;

/**
 * Lets Better Exposed Filters' soft limit find checkbox and radio filters.
 *
 * BEF's soft limit script finds each filter by its data-drupal-selector
 * (for example [data-drupal-selector="edit-keywords"] .bef-checkboxes > ul).
 * Core's checkboxes and radios wrappers keep only the element's id and title,
 * so that attribute never reaches the page and long facet lists are never
 * shortened.
 */
class BefSoftLimitHooks {

  /**
   * Implements hook_preprocess_HOOK() for checkboxes.
   */
  #[Hook('preprocess_checkboxes')]
  public function preprocessCheckboxes(array &$variables): void {
    $this->restoreSelector($variables, 'bef_checkboxes');
  }

  /**
   * Implements hook_preprocess_HOOK() for radios.
   */
  #[Hook('preprocess_radios')]
  public function preprocessRadios(array &$variables): void {
    $this->restoreSelector($variables, 'bef_radios');
  }

  /**
   * Copies the element's data-drupal-selector onto a BEF-themed wrapper.
   *
   * @param array $variables
   *   The preprocess variables.
   * @param string $bef_theme
   *   The BEF theme hook the element must use.
   */
  protected function restoreSelector(array &$variables, string $bef_theme): void {
    $element = $variables['element'] ?? [];
    if (($element['#theme'] ?? NULL) !== $bef_theme) {
      return;
    }
    $selector = $element['#attributes']['data-drupal-selector'] ?? NULL;
    if (is_string($selector) && $selector !== '') {
      $variables['attributes']['data-drupal-selector'] = $selector;
    }
  }

}
