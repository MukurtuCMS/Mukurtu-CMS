<?php

declare(strict_types=1);

namespace Drupal\mukurtu_api\Serializer\Normalizer;

use Drupal\Core\Field\FieldDefinitionInterface;
use Drupal\Core\Field\FieldItemListInterface;
use Drupal\Core\File\FileUrlGeneratorInterface;
use Drupal\file\FileInterface;
use Drupal\media\MediaInterface;
use Drupal\mukurtu_api\Serializer\NormalizerContext;
use Drupal\mukurtu_content_warnings\MediaContentWarnings;
use Drupal\mukurtu_core\Entity\PeopleInterface;

/**
 * Normalizes media references, with the media's file and content warnings.
 *
 * The app shows content warnings before the media, as the website does, so
 * the warnings are part of each media entry.
 */
final class MediaNormalizer implements FieldNormalizerInterface {

  use ViewableTargetTrait;

  /**
   * Constructs a MediaNormalizer.
   */
  public function __construct(
    private readonly FileUrlGeneratorInterface $fileUrlGenerator,
    private readonly MediaContentWarnings $contentWarnings,
  ) {}

  /**
   * {@inheritdoc}
   */
  public function applies(FieldDefinitionInterface $definition): bool {
    return $definition->getType() === 'entity_reference'
      && $definition->getSetting('target_type') === 'media';
  }

  /**
   * {@inheritdoc}
   */
  public function normalize(FieldItemListInterface $items, array $component, NormalizerContext $context): array {
    // The website shows warnings only in the view modes set for them, and
    // the display decides which view mode its media use.
    $view_mode = $component['settings']['view_mode'] ?? 'default';
    $warn = $this->contentWarnings->appliesToViewMode($view_mode, $context->cacheability);
    $values = [];
    foreach ($items as $item) {
      $media = $this->viewableTarget($item->entity, $context);
      if (!$media instanceof MediaInterface) {
        continue;
      }
      $values[] = [
        'id' => $media->uuid(),
        'bundle' => $media->bundle(),
        'name' => (string) $media->label(),
        'url' => $this->sourceUrl($media, $context),
        'content_warnings' => $warn && $media instanceof PeopleInterface
          ? $this->contentWarnings->getWarnings($media, $context->cacheability)
          : [],
      ];
    }
    return $values;
  }

  /**
   * Gets the address of the media's file, or of its remote source.
   */
  private function sourceUrl(MediaInterface $media, NormalizerContext $context): ?string {
    $source_field = $media->getSource()->getConfiguration()['source_field'] ?? NULL;
    if (!$source_field || !$media->hasField($source_field)) {
      return NULL;
    }
    $target = $media->get($source_field)->entity ?? NULL;
    if ($target instanceof FileInterface) {
      $context->cacheability->addCacheableDependency($target);
      return $this->fileUrlGenerator->generateAbsoluteString($target->getFileUri());
    }
    $value = (string) $media->getSource()->getSourceFieldValue($media);
    return preg_match('#^https?://#i', $value) ? $value : NULL;
  }

}
