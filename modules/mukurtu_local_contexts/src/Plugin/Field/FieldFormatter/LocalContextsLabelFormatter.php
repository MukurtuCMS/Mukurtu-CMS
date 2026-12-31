<?php

namespace Drupal\mukurtu_local_contexts\Plugin\Field\FieldFormatter;

use Drupal\Core\Cache\CacheableMetadata;
use Drupal\Core\Field\Attribute\FieldFormatter;
use Drupal\Core\Field\FieldItemListInterface;
use Drupal\Core\Field\FormatterBase;
use Drupal\Component\Utility\Html;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\mukurtu_local_contexts\LocalContextsLabel;
use Drupal\mukurtu_local_contexts\LocalContextsNotice;
use Drupal\mukurtu_local_contexts\LocalContextsProject;

/**
 * Plugin implementation of the 'Local Contexts Label and Notice' formatter.
 */
#[FieldFormatter(
  id: 'local_contexts_label_and_notice',
  label: new TranslatableMarkup('Local Contexts Label and Notice'),
  field_types: ['local_contexts_label_and_notice'],
)]
class LocalContextsLabelFormatter extends FormatterBase {
  /**
   * {@inheritdoc}
   */
  public function viewElements(FieldItemListInterface $items, $langcode) {
    $grouped = [];
    $cacheability = new CacheableMetadata();

    foreach ($items as $item) {
      [$project_id, , $third] = explode(':', $item->value);
      // Tag every project, including one whose labels are skipped below, so
      // the item is rendered again when that project's data changes.
      $cacheability->addCacheTags(LocalContextsProject::getCacheTagsFor($project_id));

      if ($third === 'label') {
        $label = new LocalContextsLabel($item->value);
        // A label with no record on this site would render as an empty
        // button with no name, so leave it out.
        if (!$label->isValid()) {
          continue;
        }
        $grouped[$project_id][] = [
          '#theme' => 'local_contexts_label',
          '#name' => $label->name,
          '#text' => $label->default_text,
          '#svg_url' => $label->svg_url,
          '#img_url' => $label->img_url,
          '#audio_url' => $label->audio_url,
          '#community' => $label->community,
          '#locale' => $label->locale,
          '#language' => $label->language,
          '#translations' => $label->translations,
          '#dialog_id' => Html::getUniqueId('lc-label'),
        ];
      }
      elseif ($third === 'notice') {
        $notice = new LocalContextsNotice($item->value);
        if (!$notice->isValid()) {
          continue;
        }
        $grouped[$project_id][] = [
          '#theme' => 'local_contexts_notice',
          '#name' => $notice->name,
          '#text' => $notice->default_text,
          '#svg_url' => $notice->svg_url,
          '#img_url' => $notice->img_url,
          '#locale' => $notice->locale,
          '#language' => $notice->language,
          '#translations' => $notice->translations,
          '#dialog_id' => Html::getUniqueId('lc-notice'),
        ];
      }
    }

    $element = [];
    $delta = 0;
    foreach ($grouped as $project_id => $group_items) {
      $project = new LocalContextsProject($project_id);
      // Labels, notices and the project's status come from the project
      // tables, which a Hub refresh rewrites.
      $cacheability->addCacheTags($project->getCacheTags());
      $project_title = $project->isValid() ? $project->getTitle() : null;
      $project_url = $project->isValid() ? $project->getUrl() : null;
      $not_available = $project->isValid() && $project->isNotAvailable();
      $archived = $project->isValid() && $project->isArchived();
      $last_synced = $project->isValid() ? $project->getUpdated() : null;
      $group_items = array_map(function ($item) use ($project_title, $project_url) {
        $item['#project_title'] = $project_title;
        $item['#project_url'] = $project_url;
        return $item;
      }, $group_items);
      $element[$delta] = [
        '#theme' => 'local_contexts_label_group',
        '#project_title' => $project_title,
        '#project_url' => $project_url,
        '#items' => $group_items,
        '#not_available' => $not_available,
        '#archived' => $archived,
        '#last_synced' => $last_synced,
      ];
      $delta++;
    }

    $cacheability->applyTo($element);
    return $element;
  }

}
