<?php

declare(strict_types=1);

namespace Drupal\mukurtu_api\Serializer\Normalizer;

use Drupal\Core\Field\FieldDefinitionInterface;
use Drupal\Core\Field\FieldItemListInterface;
use Drupal\mukurtu_api\Serializer\NormalizerContext;

/**
 * Normalizes original dates, which may have only a year or a month.
 *
 * The parts are sent separately so the app can format the date for the
 * person's language, as the website's formatter does.
 */
final class OriginalDateNormalizer implements FieldNormalizerInterface {

  /**
   * {@inheritdoc}
   */
  public function applies(FieldDefinitionInterface $definition): bool {
    return $definition->getType() === 'original_date';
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
        'date' => $item->date,
        'year' => $item->year ? (int) $item->year : NULL,
        'month' => $item->month ? (int) $item->month : NULL,
        'day' => $item->day ? (int) $item->day : NULL,
      ];
    }
    return $values;
  }

}
