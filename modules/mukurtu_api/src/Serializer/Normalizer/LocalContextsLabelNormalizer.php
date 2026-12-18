<?php

declare(strict_types=1);

namespace Drupal\mukurtu_api\Serializer\Normalizer;

use Drupal\Core\Field\FieldDefinitionInterface;
use Drupal\Core\Field\FieldItemListInterface;
use Drupal\mukurtu_api\Serializer\NormalizerContext;
use Drupal\mukurtu_local_contexts\LocalContextsLabel;
use Drupal\mukurtu_local_contexts\LocalContextsNotice;
use Drupal\mukurtu_local_contexts\LocalContextsProject;

/**
 * Normalizes the Local Contexts labels and notices chosen for an item.
 */
final class LocalContextsLabelNormalizer implements FieldNormalizerInterface {

  /**
   * {@inheritdoc}
   */
  public function applies(FieldDefinitionInterface $definition): bool {
    return $definition->getType() === 'local_contexts_label_and_notice';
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
      [$project_id, , $kind] = explode(':', $item->value) + [NULL, NULL, NULL];
      $project = new LocalContextsProject($project_id);
      // A Hub refresh rewrites the project tables these come from.
      $context->cacheability->addCacheTags($project->getCacheTags());
      if ($kind === 'label') {
        $label = new LocalContextsLabel($item->value);
        $value = [
          'kind' => 'label',
          'name' => $label->name,
          'text' => $label->default_text,
          'svg_url' => $label->svg_url,
          'img_url' => $label->img_url,
          'audio_url' => $label->audio_url,
          'community' => $label->community,
          'locale' => $label->locale,
          'language' => $label->language,
          'translations' => array_values((array) $label->translations),
        ];
      }
      elseif ($kind === 'notice') {
        $notice = new LocalContextsNotice($item->value);
        $value = [
          'kind' => 'notice',
          'name' => $notice->name,
          'text' => $notice->default_text,
          'svg_url' => $notice->svg_url,
          'img_url' => $notice->img_url,
          'locale' => $notice->locale,
          'language' => $notice->language,
          'translations' => array_values((array) $notice->translations),
        ];
      }
      else {
        continue;
      }
      if ((string) $value['name'] === '') {
        // Not fetched from the Hub yet, so the website shows nothing either.
        continue;
      }
      $value['project'] = LocalContextsProjectNormalizer::describeProject($project);
      $values[] = $value;
    }
    return $values;
  }

}
