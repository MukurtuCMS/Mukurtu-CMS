<?php

declare(strict_types=1);

namespace Drupal\mukurtu_api\Hook;

use Drupal\Core\Entity\EntityTypeInterface;
use Drupal\Core\Field\BaseFieldDefinition;
use Drupal\Core\Hook\Attribute\Hook;
use Drupal\Core\StringTranslation\StringTranslationTrait;
use Drupal\mukurtu_api\Device\Devices;
use Drupal\simple_oauth\Entity\Oauth2TokenInterface;

/**
 * Links app tokens to the devices they were issued to.
 */
final class DeviceHooks {

  use StringTranslationTrait;

  /**
   * Constructs the hook implementations.
   */
  public function __construct(
    private readonly Devices $devices,
  ) {}

  /**
   * Implements hook_entity_base_field_info().
   */
  #[Hook('entity_base_field_info')]
  public function entityBaseFieldInfo(EntityTypeInterface $entity_type): array {
    if ($entity_type->id() !== 'oauth2_token') {
      return [];
    }
    return [
      Devices::FIELD => BaseFieldDefinition::create('string')
        ->setLabel($this->t('Device'))
        ->setDescription($this->t('The Mukurtu Mobile device the token was issued to.'))
        ->setSetting('max_length', 36),
    ];
  }

  /**
   * Implements hook_ENTITY_TYPE_presave() for oauth2_token.
   */
  #[Hook('oauth2_token_presave')]
  public function tokenPresave(Oauth2TokenInterface $token): void {
    if ($token->isNew()) {
      $this->devices->tokenCreated($token);
    }
    elseif ($token->isRevoked() && !$token->getOriginal()?->isRevoked()) {
      $this->devices->tokenRevoked($token);
    }
  }

  /**
   * Implements hook_cron().
   */
  #[Hook('cron')]
  public function cron(): void {
    $this->devices->purge();
  }

}
