<?php

declare(strict_types=1);

namespace Drupal\mukurtu_api\Serializer\Normalizer;

use Drupal\Core\Entity\ContentEntityInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Field\FieldDefinitionInterface;
use Drupal\Core\Field\FieldItemListInterface;
use Drupal\mukurtu_api\Serializer\NormalizerContext;
use Drupal\mukurtu_core\Plugin\Field\FieldType\EntityReferenceRoleItem;
use Drupal\user\UserInterface;

/**
 * Normalizes references to terms, items and other entities.
 *
 * Lists only targets the person can view, by UUID and translated name.
 * Accounts are listed by display name alone, never by an ID (Finding 3 in
 * #2786). Media and paragraphs have normalizers of their own.
 */
final class EntityReferenceNormalizer implements FieldNormalizerInterface {

  use ViewableTargetTrait;

  /**
   * Constructs an EntityReferenceNormalizer.
   */
  public function __construct(
    private readonly EntityTypeManagerInterface $entityTypeManager,
  ) {}

  /**
   * {@inheritdoc}
   */
  public function applies(FieldDefinitionInterface $definition): bool {
    return in_array($definition->getType(), ['entity_reference', 'mukurtu_entity_reference_role'], TRUE)
      && !in_array($definition->getSetting('target_type'), ['media', 'paragraph'], TRUE);
  }

  /**
   * {@inheritdoc}
   */
  public function normalize(FieldItemListInterface $items, array $component, NormalizerContext $context): array {
    // The site can hide the roles of some fields; the app hides them too.
    $with_roles = FALSE;
    if ($items->getFieldDefinition()->getType() === 'mukurtu_entity_reference_role') {
      $context->cacheability->addCacheTags(['config:' . EntityReferenceRoleItem::SETTINGS]);
      $with_roles = EntityReferenceRoleItem::rolesEnabled($items->getName());
    }
    $values = [];
    foreach ($items as $item) {
      $target = $this->viewableTarget($item->entity, $context);
      if (!$target) {
        continue;
      }
      $value = $this->describe($target);
      // A role, such as a creator's, is a term of its own. The key is always
      // there for a role field, so a hidden role looks the same as none.
      if ($with_roles) {
        $role = $item->role_target_id
          ? $this->entityTypeManager->getStorage('taxonomy_term')->load($item->role_target_id)
          : NULL;
        $role = $this->viewableTarget($role, $context);
        $value['role'] = $role ? $this->describe($role) : NULL;
      }
      $values[] = $value;
    }
    return $values;
  }

  /**
   * Describes a viewable target.
   */
  private function describe(ContentEntityInterface $target): array {
    if ($target instanceof UserInterface) {
      return ['name' => (string) $target->getDisplayName()];
    }
    return [
      'id' => $target->uuid(),
      'entity_type' => $target->getEntityTypeId(),
      'bundle' => $target->bundle(),
      'name' => (string) $target->label(),
      // A target with no translation in the document's language falls back
      // to another, so each says which language its name is in.
      'langcode' => $target->language()->getId(),
    ];
  }

}
