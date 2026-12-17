<?php

declare(strict_types=1);

namespace Drupal\mukurtu_api\Serializer\Normalizer;

use Drupal\Core\Field\FieldDefinitionInterface;
use Drupal\Core\Field\FieldItemListInterface;
use Drupal\mukurtu_api\Serializer\NormalizerContext;

/**
 * Normalizes map locations to their geometry and center point.
 */
final class GeofieldNormalizer implements FieldNormalizerInterface {

  /**
   * {@inheritdoc}
   */
  public function applies(FieldDefinitionInterface $definition): bool {
    return $definition->getType() === 'geofield';
  }

  /**
   * {@inheritdoc}
   */
  public function normalize(FieldItemListInterface $items, array $component, NormalizerContext $context): array {
    $values = [];
    foreach ($items as $item) {
      if ($item->isEmpty()) {
        continue;
      }
      $values[] = [
        'wkt' => $item->value,
        'geo_type' => $item->geo_type,
        'lat' => $item->lat === NULL ? NULL : (float) $item->lat,
        'lon' => $item->lon === NULL ? NULL : (float) $item->lon,
      ];
    }
    return $values;
  }

}
