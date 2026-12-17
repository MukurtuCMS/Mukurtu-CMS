<?php

declare(strict_types=1);

namespace Drupal\mukurtu_import\Plugin\MukurtuImportFieldProcess;

use Drupal\Core\StringTranslation\StringTranslationTrait;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\mukurtu_import\Attribute\MukurtuImportFieldProcess;
use Drupal\Core\Field\FieldDefinitionInterface;

/**
 * Plugin implementation of the mukurtu_import_field_process.
 */
#[MukurtuImportFieldProcess(
  id: 'entity_reference_revisions',
  label: new TranslatableMarkup('Entity Reference Revisions'),
  description: new TranslatableMarkup('Entity Reference Revisions.'),
  field_types: ['entity_reference_revisions'],
  weight: 0,
)]
class EntityReferenceRevisions extends EntityReference {
  use StringTranslationTrait;

  /**
   * {@inheritdoc}
   */
  public function getProcess(FieldDefinitionInterface $field_config, $source, $context = []): array {
    $process = parent::getProcess($field_config, $source, $context);
    $last = end($process);
    $process[] = [
      'plugin' => 'current_entity_revision',
      'entity_type' => $last['entity_type'] ?? NULL,
    ];

    return $process;
  }

  /**
   * {@inheritdoc}
   */
  public static function isApplicable(FieldDefinitionInterface $field_config): bool {
    $refType = $field_config->getSetting('target_type') ?? [];
    return in_array($refType, ['paragraph','community','media','node','protocol','taxonomy_term','user']);
  }

  /**
   * {@inheritdoc}
   */
  public function getFormatDescription(FieldDefinitionInterface $field_config, $field_property = NULL): TranslatableMarkup {
    if ($this->isMultiple($field_config)) {
      return $this->t("IDs or UUIDs of the paragraphs, separated by your selected multi-value delimiter. This replaces the item's paragraphs, so list every paragraph it should keep. A blank cell removes them all. A number always means an existing paragraph. To add a new paragraph in the same import, give it a UUID in the paragraph sheet and list that UUID here.");
    }
    return $this->t("The ID or UUID of the paragraph. This replaces the item's paragraph, and a blank cell removes it. A number always means an existing paragraph. To add a new paragraph in the same import, give it a UUID in the paragraph sheet and list that UUID here.");
  }

}
