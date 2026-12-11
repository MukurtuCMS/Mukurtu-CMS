<?php

declare(strict_types=1);

namespace Drupal\mukurtu_protocol\Hook;

use Drupal\Core\Hook\Attribute\Hook;
use Drupal\mukurtu_protocol\CulturalProtocols;

/**
 * Clears the node grants kept for the request when what they depend on changes.
 *
 * An account's grants come from its protocol memberships, blocked community
 * memberships, open protocols and the protocols' communities.
 *
 * @see \Drupal\mukurtu_protocol\CulturalProtocols::getAccountGrantIds()
 */
class GrantCacheResetHooks {

  /**
   * Implements hook_ENTITY_TYPE_insert(), _update() and _delete().
   */
  #[Hook('og_membership_insert')]
  #[Hook('og_membership_update')]
  #[Hook('og_membership_delete')]
  #[Hook('protocol_insert')]
  #[Hook('protocol_update')]
  #[Hook('protocol_delete')]
  #[Hook('community_update')]
  #[Hook('community_delete')]
  public function reset(): void {
    CulturalProtocols::resetAccountGrantIds();
  }

}
