<?php

declare(strict_types=1);

namespace Drupal\mukurtu_api\Serializer\Normalizer;

use Drupal\Core\Cache\CacheableMetadata;
use Drupal\Core\Field\FieldDefinitionInterface;
use Drupal\Core\Field\FieldItemListInterface;
use Drupal\Core\Render\RendererInterface;
use Drupal\mukurtu_api\Serializer\NormalizerContext;

/**
 * Normalizes formatted text to the HTML the website shows.
 *
 * Only the filtered HTML is sent. The raw text can hold things the text
 * format's filters remove before display.
 */
final class FormattedTextNormalizer implements FieldNormalizerInterface {

  /**
   * Constructs a FormattedTextNormalizer.
   */
  public function __construct(
    private readonly RendererInterface $renderer,
  ) {}

  /**
   * {@inheritdoc}
   */
  public function applies(FieldDefinitionInterface $definition): bool {
    return in_array($definition->getType(), ['text', 'text_long', 'text_with_summary'], TRUE);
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
      $build = [
        '#type' => 'processed_text',
        '#text' => $item->value,
        '#format' => $item->format,
        '#langcode' => $items->getLangcode(),
      ];
      $html = (string) $this->renderer->renderInIsolation($build);
      $context->cacheability->addCacheableDependency(CacheableMetadata::createFromRenderArray($build));
      if (trim($html) !== '') {
        $values[] = $html;
      }
    }
    return $values;
  }

}
