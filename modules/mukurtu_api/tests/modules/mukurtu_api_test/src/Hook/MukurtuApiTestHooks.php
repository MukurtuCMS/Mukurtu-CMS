<?php

declare(strict_types=1);

namespace Drupal\mukurtu_api_test\Hook;

use Drupal\Core\Hook\Attribute\Hook;
use Drupal\mukurtu_api_test\Entity\PeopleTestMedia;

/**
 * Hooks for the Mukurtu API tests.
 */
class MukurtuApiTestHooks {

  /**
   * Implements hook_entity_bundle_info_alter().
   */
  #[Hook('entity_bundle_info_alter')]
  public function entityBundleInfoAlter(array &$bundles): void {
    if (isset($bundles['media']['document'])) {
      $bundles['media']['document']['class'] = PeopleTestMedia::class;
    }
  }

}
