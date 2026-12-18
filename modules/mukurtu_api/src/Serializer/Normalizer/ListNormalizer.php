<?php

declare(strict_types=1);

namespace Drupal\mukurtu_api\Serializer\Normalizer;

use Drupal\Core\Cache\CacheableDependencyInterface;
use Drupal\Core\Field\FieldDefinitionInterface;
use Drupal\Core\Field\FieldItemListInterface;
use Drupal\mukurtu_api\Serializer\NormalizerContext;

/**
 * Normalizes list fields to each value and its translated label.
 */
final class ListNormalizer implements FieldNormalizerInterface {

  /**
   * {@inheritdoc}
   */
  public function applies(FieldDefinitionInterface $definition): bool {
    return in_array($definition->getType(), ['list_string', 'list_integer', 'list_float'], TRUE);
  }

  /**
   * {@inheritdoc}
   */
  public function normalize(FieldItemListInterface $items, array $component, NormalizerContext $context): array {
    $storage = $items->getFieldDefinition()->getFieldStorageDefinition();
    if ($storage instanceof CacheableDependencyInterface) {
      $context->cacheability->addCacheableDependency($storage);
    }
    $labels = options_allowed_values($storage, $items->getEntity());
    $values = [];
    foreach ($items as $item) {
      if ($item->isEmpty()) {
        continue;
      }
      $values[] = [
        'value' => $item->value,
        'label' => (string) ($labels[$item->value] ?? $item->value),
      ];
    }
    return $values;
  }

}
