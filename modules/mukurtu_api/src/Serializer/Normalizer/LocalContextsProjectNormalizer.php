<?php

declare(strict_types=1);

namespace Drupal\mukurtu_api\Serializer\Normalizer;

use Drupal\Core\Field\FieldDefinitionInterface;
use Drupal\Core\Field\FieldItemListInterface;
use Drupal\mukurtu_api\Serializer\NormalizerContext;
use Drupal\mukurtu_local_contexts\LocalContextsProject;

/**
 * Normalizes Local Contexts projects, with all their labels and notices.
 */
final class LocalContextsProjectNormalizer implements FieldNormalizerInterface {

  /**
   * {@inheritdoc}
   */
  public function applies(FieldDefinitionInterface $definition): bool {
    return $definition->getType() === 'local_contexts_project';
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
      $project = new LocalContextsProject($item->value);
      // Tag projects not fetched yet too, so they appear once they are.
      $context->cacheability->addCacheTags($project->getCacheTags());
      if (!$project->isValid()) {
        continue;
      }
      $labels = array_merge($project->getLabels('tk'), $project->getLabels('bc'));
      $values[] = self::describeProject($project) + [
        'labels' => array_map(fn (array $label) => [
          'name' => $label['name'],
          'text' => $label['text'],
          'svg_url' => $label['svg_url'],
          'img_url' => $label['img_url'],
          'audio_url' => $label['audio_url'],
          'community' => $label['community'] ?? NULL,
          'locale' => $label['locale'],
          'language' => $label['language'],
          'translations' => array_values($label['translations']),
        ], array_values($labels)),
        'notices' => array_map(fn (array $notice) => [
          'name' => $notice['name'],
          'text' => $notice['text'],
          'svg_url' => $notice['svg_url'],
          'img_url' => $notice['img_url'],
          'locale' => $notice['locale'],
          'language' => $notice['language'],
          'translations' => array_values($notice['translations']),
        ], array_values($project->getNotices())),
      ];
    }
    return $values;
  }

  /**
   * Describes a project for the app.
   *
   * @return array|null
   *   The project's title, Hub address and status, or NULL if it isn't known.
   */
  public static function describeProject(LocalContextsProject $project): ?array {
    if (!$project->isValid()) {
      return NULL;
    }
    return [
      'title' => $project->getTitle(),
      'url' => $project->getUrl(),
      'archived' => (bool) $project->isArchived(),
      'not_available' => (bool) $project->isNotAvailable(),
    ];
  }

}
