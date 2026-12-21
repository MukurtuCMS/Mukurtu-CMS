<?php

declare(strict_types=1);

namespace Drupal\mukurtu_api\Serializer\Normalizer;

use Drupal\Core\Field\FieldDefinitionInterface;
use Drupal\Core\Field\FieldItemListInterface;
use Drupal\mukurtu_api\Serializer\NormalizerContext;

/**
 * Normalizes link fields to an absolute URL and the link text.
 */
final class LinkNormalizer implements FieldNormalizerInterface {

  /**
   * {@inheritdoc}
   */
  public function applies(FieldDefinitionInterface $definition): bool {
    return $definition->getType() === 'link';
  }

  /**
   * {@inheritdoc}
   */
  public function normalize(FieldItemListInterface $items, array $component, NormalizerContext $context): array {
    $values = [];
    /** @var \Drupal\link\LinkItemInterface $item */
    foreach ($items as $item) {
      if ($item->isEmpty()) {
        continue;
      }
      $url = $item->getUrl()->setAbsolute()->toString(TRUE);
      $context->cacheability->addCacheableDependency($url);
      $values[] = [
        'url' => $url->getGeneratedUrl(),
        'title' => $item->title ?: NULL,
      ];
    }
    return $values;
  }

}
