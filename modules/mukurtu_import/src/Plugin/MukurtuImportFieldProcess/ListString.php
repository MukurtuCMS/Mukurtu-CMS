<?php

namespace Drupal\mukurtu_import\Plugin\MukurtuImportFieldProcess;

use Drupal\mukurtu_import\MukurtuImportFieldProcessPluginBase;
use Drupal\mukurtu_import\Attribute\MukurtuImportFieldProcess;
use Drupal\Core\Field\FieldDefinitionInterface;
use Drupal\Core\StringTranslation\StringTranslationTrait;
use Drupal\Core\StringTranslation\TranslatableMarkup;

/**
 * Plugin implementation of the mukurtu_import_field_process.
 */
#[MukurtuImportFieldProcess(
  id: 'list_string',
  label: new TranslatableMarkup('List String'),
  description: new TranslatableMarkup('List String.'),
  field_types: ['list_string'],
  weight: 0,
)]
class ListString extends MukurtuImportFieldProcessPluginBase {

  use StringTranslationTrait;

  /**
   * {@inheritdoc}
   */
  public function getProcess(FieldDefinitionInterface $field_config, $source, $context = []) {
    $multivalue_delimiter = $context['multivalue_delimiter'] ?? self::MULTIVALUE_DELIMITER;
    $process = [];
    if ($this->isMultiple($field_config)) {
      $process[] = [
        'plugin' => 'explode',
        'delimiter' => $multivalue_delimiter,
        'strict' => FALSE,
      ];
    }
    $process[] = [
      'plugin' => 'ensure_https',
    ];
    $process[] = [
      'plugin' => 'label_lookup',
      'entity_type' => $field_config->getTargetEntityTypeId(),
      'field_name' => $field_config->getName(),
      'bundle' => $field_config->getTargetBundle(),
    ];
    $process[0]['source'] = $source;
    return $process;
  }

  /**
   * {@inheritdoc}
   */
  public function getFormatDescription(FieldDefinitionInterface $field_config, $field_property = NULL) {
    // Some list fields (e.g. the notification preferences on user accounts)
    // get their options from an allowed_values_function instead of the
    // static allowed_values setting, so ask the Options module for them.
    $allowed_values = options_allowed_values($field_config->getFieldStorageDefinition());
    $multiple = $this->isMultiple($field_config);

    if (!$allowed_values) {
      return $multiple
        ? $this->t('No special format, the values are used directly, separated by your selected multi-value delimiter.')
        : $this->t('No special format, the value is used directly.');
    }

    $value = (string) array_key_first($allowed_values);
    return $multiple
      ? $this->t("The value (e.g., '%value') or the label of allowed values, separated by your selected multi-value delimiter.", ['%value' => $value])
      : $this->t("The value (e.g., '%value') or the label of allowed values", ['%value' => $value]);
  }

}
