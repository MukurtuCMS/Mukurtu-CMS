<?php

declare(strict_types=1);

namespace Drupal\mukurtu_api\Serializer\Normalizer;

use Drupal\Core\Field\FieldDefinitionInterface;
use Drupal\Core\Field\FieldItemListInterface;
use Drupal\mukurtu_api\Serializer\NormalizerContext;

/**
 * Normalizes plain text and number fields to their values.
 */
final class PlainValueNormalizer implements FieldNormalizerInterface {

  /**
   * Field types whose main property is shown as is.
   */
  const TYPES = ['string', 'string_long', 'integer', 'decimal', 'float'];

  /**
   * {@inheritdoc}
   */
  public function applies(FieldDefinitionInterface $definition): bool {
    return in_array($definition->getType(), self::TYPES, TRUE);
  }

  /**
   * {@inheritdoc}
   */
  public function normalize(FieldItemListInterface $items, array $component, NormalizerContext $context): array {
    $values = [];
    foreach ($items as $item) {
      if (!$item->isEmpty()) {
        $values[] = $item->value;
      }
    }
    return $values;
  }

}
