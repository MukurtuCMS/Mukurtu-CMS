<?php

declare(strict_types=1);

namespace Drupal\mukurtu_api_test\Hook;

use Drupal\Core\Access\AccessResult;
use Drupal\Core\Access\AccessResultInterface;
use Drupal\Core\Field\FieldDefinitionInterface;
use Drupal\Core\Field\FieldItemListInterface;
use Drupal\Core\Hook\Attribute\Hook;
use Drupal\Core\Session\AccountInterface;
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

  /**
   * Implements hook_entity_field_access().
   *
   * Hides the fields a test lists in state, to stand in for a site that
   * restricts them.
   */
  #[Hook('entity_field_access')]
  public function entityFieldAccess(string $operation, FieldDefinitionInterface $field_definition, AccountInterface $account, ?FieldItemListInterface $items = NULL): AccessResultInterface {
    $hidden = \Drupal::state()->get('mukurtu_api_test.hidden_fields', []);
    return AccessResult::forbiddenIf($operation === 'view' && in_array($field_definition->getName(), $hidden, TRUE));
  }

}
