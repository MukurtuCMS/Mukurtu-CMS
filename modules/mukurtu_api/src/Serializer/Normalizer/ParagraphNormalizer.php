<?php

declare(strict_types=1);

namespace Drupal\mukurtu_api\Serializer\Normalizer;

use Drupal\Core\Field\FieldDefinitionInterface;
use Drupal\Core\Field\FieldItemListInterface;
use Drupal\mukurtu_api\Serializer\NormalizerContext;

/**
 * Normalizes paragraphs, such as knowledge keepers, to their own fields.
 *
 * A paragraph's fields follow its default display and pass through the same
 * normalizers as an item's.
 */
final class ParagraphNormalizer implements FieldNormalizerInterface {

  use ViewableTargetTrait;

  /**
   * {@inheritdoc}
   */
  public function applies(FieldDefinitionInterface $definition): bool {
    return in_array($definition->getType(), ['entity_reference', 'entity_reference_revisions'], TRUE)
      && $definition->getSetting('target_type') === 'paragraph';
  }

  /**
   * {@inheritdoc}
   */
  public function normalize(FieldItemListInterface $items, array $component, NormalizerContext $context): array {
    $values = [];
    foreach ($items as $item) {
      $paragraph = $this->viewableTarget($item->entity, $context);
      if (!$paragraph) {
        continue;
      }
      $values[] = [
        'id' => $paragraph->uuid(),
        'bundle' => $paragraph->bundle(),
        'langcode' => $paragraph->language()->getId(),
        'fields' => $context->serializer->fields($paragraph, 'default', $context),
      ];
    }
    return $values;
  }

}
