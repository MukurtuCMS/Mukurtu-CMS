<?php

namespace Drupal\mukurtu_import\Entity;

use Drupal\Core\Config\Entity\ConfigEntityBase;
use Drupal\Core\Entity\Attribute\ConfigEntityType;
use Drupal\Core\Field\FieldDefinitionInterface;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\mukurtu_core\ContainerMembershipFields;
use Drupal\mukurtu_import\MukurtuImportFieldProcessInterface;
use Drupal\mukurtu_import\MukurtuImportFieldProcessPluginManager;
use Drupal\mukurtu_import\MukurtuImportStrategyInterface;
use Drupal\mukurtu_import\Plugin\migrate\destination\ProtocolAwareUserContent;
use Drupal\user\UserInterface;
use Drupal\file\FileInterface;
use League\Csv\Reader;
use Exception;

/**
 * Defines the mukurtu_import_strategy entity type.
 */
#[ConfigEntityType(
  id: 'mukurtu_import_strategy',
  label: new TranslatableMarkup('Import Templates'),
  label_collection: new TranslatableMarkup('Import Templates'),
  label_singular: new TranslatableMarkup('Import Template'),
  label_plural: new TranslatableMarkup('Import Templates'),
  config_prefix: 'mukurtu_import_strategy',
  entity_keys: [
    'id' => 'id',
    'label' => 'label',
    'uuid' => 'uuid',
  ],
  handlers: [
    'access' => 'Drupal\mukurtu_import\MukurtuImportStrategyAccessControlHandler',
    'list_builder' => 'Drupal\mukurtu_import\MukurtuImportStrategyListBuilder',
    'form' => [
      'add' => 'Drupal\mukurtu_import\Form\MukurtuImportStrategyForm',
      'edit' => 'Drupal\mukurtu_import\Form\MukurtuImportStrategyForm',
      'delete' => 'Drupal\Core\Entity\EntityDeleteForm',
    ],
  ],
  links: [
    'collection' => '/admin/import-templates',
    'add-form' => '/admin/import-templates/add',
    'edit-form' => '/admin/import-templates/{mukurtu_import_strategy}',
    'delete-form' => '/admin/import-templates/{mukurtu_import_strategy}/delete',
  ],
  admin_permission: 'administer mukurtu_import_strategy',
  label_count: [
    'singular' => '@count Import Template',
    'plural' => '@count Import Templates',
  ],
  config_export: [
    'id',
    'uid',
    'label',
    'description',
    'target_entity_type_id',
    'target_bundle',
    'mapping',
    'configuration',
  ],
)]
class MukurtuImportStrategy extends ConfigEntityBase implements MukurtuImportStrategyInterface {

  /**
   * The default format for the import.
   */
  const string DEFAULT_FORMAT = 'basic_html';

  /**
   * A paragraph's parent fields, which name the item a paragraph is on.
   */
  const array PARAGRAPH_PARENT_FIELDS = ['parent_id', 'parent_type', 'parent_field_name'];

  /**
   * The mukurtu_import_strategy ID.
   *
   * @var string
   */
  protected $id;

  /**
   * The mukurtu_import_strategy label.
   *
   * @var string
   */
  protected $label;

  /**
   * The mukurtu_import_strategy description.
   *
   * @var string
   */
  protected $description;

  /**
   * The target entity type id.
   *
   * @var string
   */
  protected $target_entity_type_id;

  /**
   * The target bundle.
   *
   * @var string
   */
  protected $target_bundle;
  protected $uid;

  /**
   * [0] => Array
   *  (
   *     [target] => nid
   *     [source] => id
   *  )
   */
  protected $mapping;
  protected $configuration;

  /**
   * {@inheritdoc}
   */
  public function id() {
    return $this->id;
  }

  public function setTargetEntityTypeId($entity_type_id) {
    $this->target_entity_type_id = $entity_type_id;
  }

  public function getTargetEntityTypeId() {
    return $this->target_entity_type_id ?? 'node';
  }

  public function setTargetBundle($bundle) {
    $this->target_bundle = $bundle;
  }

  public function getTargetBundle() {
    return $this->target_bundle ?? NULL;
  }

  /*
  Example:
   0 => array:2 [▼
    "target" => "uuid"
    "source" => "UUID"
  ]
  1 => array:2 [▼
    "target" => "title"
    "source" => "Title"
  ]
   */
  public function getMapping() {
    return $this->mapping ?? [];
  }

  public function setMapping($mapping) {
    $this->mapping = $mapping;
  }

  public function setConfig($key, $value) {
    $this->configuration[$key] = $value;
  }

  public function getConfig($key) {
    return $this->configuration[$key] ?? NULL;
  }

  public function getLabel() {
    return $this->label;
  }

  public function setLabel($label) {
    $this->label = $label;
  }

  /**
   * {@inheritdoc}
   */
  public function save() {
    if (!$this->id()) {
      $this->id = $this->uuidGenerator()->generate();
    }
    if (!$this->uid) {
      $this->uid = \Drupal::currentUser()->id();
    }
    return parent::save();
  }

  public function getOwner() {
    return $this->entityTypeManager()->getStorage('user')->load($this->getOwnerId());
  }

  public function setOwner(UserInterface $account) {
    $this->uid = $account->id();
    return $this;
  }

  public function getOwnerId() {
    return $this->uid ?: 1;
  }

  public function setOwnerId($uid) {
    $this->uid = $uid;
    return $this;
  }

  /**
   * {@inheritdoc}
   */
  public function applies(FileInterface $file): bool {
    $headers = $this->getCSVHeaders($file);
    $mapping = array_column($this->getMapping(), 'source');
    // If there is at least one column of overlap between the headers in the
    // *.csv and the mapping, then we'll assume the file is a match.
    $intersect = array_intersect($mapping, $headers);
    return !empty($intersect);
  }

  protected function getCSVHeaders(FileInterface $file) {
    try {
      $csv = Reader::from($file->getFileUri(), 'r');
    } catch (Exception $e) {
      return [];
    }
    $csv->setHeaderOffset(0);
    return $csv->getHeader();
  }

  protected function getDefinitionId(FileInterface $file) {
    return $this->getOwnerId() . "__" . $file->id() . "__" . $this->getTargetEntityTypeId() . "__" . $this->getTargetBundle();
  }

  protected function getDefinitionLabel(FileInterface $file) {
    return sprintf('%s - %s', $this->label(), $file->getFilename());
  }

  protected function getFieldDefinitions($entity_type_id, $bundle = NULL) {
    if ($bundle) {
      return \Drupal::service('entity_field.manager')->getFieldDefinitions($entity_type_id, $bundle);
    }
    return \Drupal::service('entity_field.manager')->getBaseFieldDefinitions($entity_type_id);
  }

  protected function getProcess(?array $mapping = NULL) {
    $entity_type_id = $this->getTargetEntityTypeId();
    $bundle = $this->getTargetBundle();
    $mapping ??= $this->getMapping();

    // Get the field definitions for the target.
    $field_defs = $this->getFieldDefinitions($entity_type_id, $bundle);

    $manager = \Drupal::service('plugin.manager.mukurtu_import_field_process');
    assert($manager instanceof MukurtuImportFieldProcessPluginManager);

    // This will cause collisions if there are dupes. Do we care?
    $import_process = array_combine(array_column($mapping, 'target'), array_column($mapping, 'source'));

    // Remove ignored mappings. This depends on the above dupe collision behavior.
    if (isset($import_process['-1'])) {
      unset($import_process['-1']);
    }

    // @todo Add process plugins as appropriate for the target field type.
    foreach ($import_process as $target_option => $source) {
      $targets = explode('/', $target_option, 2);
      $target = $targets[0];
      $subtarget = NULL;
      if (count($targets) > 1) {
        [$target, $subtarget] = $targets;
      }

      $field_def = $field_defs[$target] ?? NULL;
      if (!$field_def instanceof FieldDefinitionInterface) {
        // Community/protocol membership isn't a real field on the user
        // entity (see ImportFormTrait::buildTargetOptions()), so these two
        // virtual targets need their process pipeline built by hand instead
        // of through the field-type-keyed MukurtuImportFieldProcess plugins.
        if ($entity_type_id === 'user' && in_array($target, ['communities', 'protocols'], TRUE)) {
          $delimiter = $this->getConfig('multivalue_delimiter') ?? ';';
          $import_process[$target_option] = [
            ['plugin' => 'explode', 'source' => $source, 'delimiter' => $delimiter],
            ['plugin' => 'callback', 'callable' => 'trim'],
            [
              'plugin' => 'mukurtu_group_membership_lookup',
              'entity_type' => $target === 'communities' ? 'community' : 'protocol',
            ],
          ];
        }
        elseif ($entity_type_id === 'user' && $target === 'account_status') {
          $import_process[$target_option] = [
            ['plugin' => 'mukurtu_account_status_lookup', 'source' => $source],
          ];
        }
        continue;
      }

      // Collection/word list membership: pass the cell's values through
      // as written. ProtocolAwareEntityContent resolves them to containers,
      // so its errors can quote the value that didn't match.
      if ($entity_type_id === 'node' && isset(ContainerMembershipFields::FIELDS[$target])) {
        $import_process[$target_option] = [
          [
            'plugin' => 'explode',
            'source' => $source,
            'delimiter' => $this->getConfig('multivalue_delimiter') ?? ';',
            'strict' => FALSE,
          ],
          ['plugin' => 'callback', 'callable' => 'trim'],
        ];
        continue;
      }

      $process_plugin = $manager->getInstance(['field_definition' => $field_def]);
      if (!$process_plugin instanceof MukurtuImportFieldProcessInterface) {
        continue;
      }
      $context = [];
      $context['multivalue_delimiter'] = $this->getConfig('multivalue_delimiter') ?? ';';
      $context['upload_location'] = $this->getConfig('upload_location') ?? NULL;
      $context['default_format'] = $this->getConfig('default_format') ?? self::DEFAULT_FORMAT;
      $context['local_contexts_delimiter'] = $this->getConfig('local_contexts_delimiter') ?? '>';
      if ($subtarget) {
        $context['subfield'] = $subtarget;
      }
      $import_process[$target_option] = $process_plugin->getProcess($field_def, $source, $context);
    }

    return $import_process;
  }

  /**
   * Get the fields that are allowed to be altered for existing entities.
   *
   * @param array|null $mapping
   *   The mapping to use, or NULL for the strategy's full mapping.
   *
   * @return mixed
   */
  protected function getOverwriteProperties(?array $mapping = NULL) {
    $entity_type_id = $this->getTargetEntityTypeId();
    $bundle = $this->getTargetBundle();
    $mapping ??= $this->getMapping();
    $rawTargets = array_column($mapping, 'target');

    // For subfield processes, we only want the field name.
    $targets = array_map(fn($t) => explode('/', $t, 2)[0], $rawTargets);

    // Get the field definitions for the target.
    $fieldDefs = $this->getFieldDefinitions($entity_type_id, $bundle);

    $isTranslationImport = $this->isTranslationImport($targets);

    $writableFields = [];
    foreach ($fieldDefs as $fieldName => $fieldDef) {
      if (in_array($fieldName,['default_langcode'])) {
        continue;
      }

      // Sometimes there are fields that are marked as writable but the migrate
      // system will fail to import if they are specified as overwritable. Here
      // we get around this by only specifying what is absolutely necessary for
      // the given import input.
      if (!$fieldDef->isReadOnly() && in_array($fieldName, $targets)) {
        // A translation-targeting import updates whichever translation a
        // row resolves to. Non-translatable fields share one value across
        // every translation of an entity, so writing one through a
        // translation object would silently overwrite it for every other
        // translation too - core has no guard against this. Excluding
        // them here only affects updates to already-existing entities
        // (Entity::getEntity() only calls updateEntity(), which reads
        // overwrite_properties, when a matching entity already exists;
        // brand-new entities are built via storage->create() with every
        // mapped field, unaffected by this list). See
        // docs/import-translation.md.
        if ($isTranslationImport && !$fieldDef->isTranslatable()) {
          continue;
        }
        $writableFields[] = $fieldName;
      }
    }

    // 'status'/'field_pending' are no longer directly mappable targets for
    // the user entity type (superseded by the virtual 'account_status'
    // target -- see ImportFormTrait::getFieldDefinitions()), so they never
    // appear in $fieldDefs/$targets above. ProtocolAwareUserContent still
    // needs to actually persist them on an existing account whenever
    // 'account_status' is mapped, so whitelist them here too.
    if ($entity_type_id === 'user' && in_array('account_status', $targets, TRUE)) {
      $writableFields[] = 'status';
      $writableFields[] = 'field_pending';
    }

    return $writableFields;
  }

  /**
   * Whether this definition targets translations rather than always the
   * default/original-language entity.
   *
   * Gated on both a column being mapped to the entity type's langcode
   * field AND the target bundle actually supporting content translation -
   * an unmapped or non-translatable-bundle strategy is completely
   * unaffected, byte-identical to before this existed.
   *
   * @param array|null $targets
   *   The mapping's target field names (without subfield suffixes), or
   *   NULL to compute them from the current mapping.
   *
   * @return bool
   *   TRUE if imports using this definition should target translations.
   */
  protected function isTranslationImport(?array $targets = NULL): bool {
    $entity_type_id = $this->getTargetEntityTypeId();
    $bundle = $this->getTargetBundle();
    $entity_type = $this->entityTypeManager()->getDefinition($entity_type_id);
    $langcode_key = $entity_type->getKey('langcode');
    if (!$langcode_key) {
      return FALSE;
    }

    if ($targets === NULL) {
      $targets = array_map(fn($t) => explode('/', $t, 2)[0], array_column($this->getMapping(), 'target'));
    }
    if (!in_array($langcode_key, $targets, TRUE)) {
      return FALSE;
    }

    if (!$bundle) {
      return FALSE;
    }

    // mukurtu_import declares content_translation as a dependency, but Drupal
    // resolves info.yml dependencies only at install time: a site that had
    // mukurtu_import enabled before 4.0.0 added that dependency updates into
    // a state where the module is absent and this service does not exist.
    // mukurtu_import_update_40401() installs it, but the strategy has to
    // survive being asked before that hook runs, and after a site
    // deliberately uninstalls the module. With content_translation gone no
    // bundle can have translation enabled, so FALSE is the correct answer
    // here, not merely a safe one.
    if (!\Drupal::moduleHandler()->moduleExists('content_translation')) {
      return FALSE;
    }

    return \Drupal::service('content_translation.manager')->isEnabled($entity_type_id, $bundle);
  }

  /**
   * Generate a Migrate API definition for a given file.
   *
   * @param \Drupal\file\FileInterface $file
   *   The import input file.
   * @return array
   *   The migration definition array
   */
  public function toDefinition(FileInterface $file, array $lookup_source_ids = []): array {
    $entity_type_id = $this->getTargetEntityTypeId();
    $bundle = $this->getTargetBundle();
    $id_key = $this->entityTypeManager()->getDefinition($entity_type_id)->getKey('id');
    $uuid_key = $this->entityTypeManager()->getDefinition($entity_type_id)->getKey('uuid');

    // A saved template's mapping can reference columns that don't exist in
    // this particular file (e.g. a shipped "all fields" template used with a
    // CSV that only has some of its columns, or a stale template applied
    // without going through "Customize Settings"). Only mappings whose column
    // is actually present are used. Otherwise an absent column still gets a
    // process pipeline, which fails every row for fields such as "created"
    // and clears the field on existing content for the rest, and absent ID
    // columns make the CSV source plugin fail every row instead of falling
    // back to record numbers.
    $headers = $this->getCSVHeaders($file);
    $mapping = array_values(array_filter($this->getMapping(), fn($m) => in_array($m['source'], $headers, TRUE)));
    // A paragraph's parent fields are never set directly: the Paragraphs
    // module sets them when the item the paragraph is on is saved. The
    // destination takes them out of the row and adds the paragraph to that
    // item instead (#2977).
    $process = $this->getProcess($mapping);

    $ids = [];
    // User-configured identifier column has highest priority.
    $identifier_column = $this->getIdentifierColumn();
    if ($identifier_column && in_array($identifier_column, $headers, TRUE)) {
      $ids = [$identifier_column];
    }

    // Entity ID has next priority.
    if (empty($ids) && !empty($process[$id_key])) {
      $ids = array_filter(array_map(fn($v) => $v['target'] == $id_key && in_array($v['source'], $headers, TRUE) ? $v['source'] : NULL, $mapping));
    }

    // UUID has next priority.
    if (empty($ids) && !empty($process[$uuid_key])) {
      $ids = array_filter(array_map(fn ($v) => $v['target'] == $uuid_key && in_array($v['source'], $headers, TRUE) ? $v['source'] : NULL, $mapping));
    }

    // If we have no ID or UUID, use the lookup column (for cross-migration
    // references) or fallback to _record_number.
    if (empty($ids) && !empty($lookup_source_ids)) {
      $ids = array_values($lookup_source_ids);
    }

    if (empty($ids)) {
      $ids[] = '_record_number';
    }
    else {
      // None of the columns above is guaranteed to be unique per row. The
      // identifier/ID/UUID column is legitimately blank for rows that create
      // new content in a combined "add + update" CSV, and a lookup (label)
      // column such as a title is often shared by many rows. Two rows with
      // the same values would otherwise hash to the same migrate ID map key,
      // so the second row would update the first row's entity instead of
      // creating its own. _record_number is unique per row within the file,
      // so append it as a tie-breaker to keep every row's map key distinct.
      // import_migration_lookup searches each sourceid column independently
      // and passes numeric values through untouched, so the extra column does
      // not affect cross-migration lookups by label.
      $ids[] = '_record_number';
    }

    $destination = [
      // User accounts go through the import-specific user destination, which
      // enforces the account safety rules the wizard relies on. Every other
      // entity type uses core's entity:* destination, with the class swapped
      // by mukurtu_import_migrate_destination_info_alter().
      'plugin' => $entity_type_id === 'user' ? ProtocolAwareUserContent::PLUGIN_ID : "entity:$entity_type_id",
      'default_bundle' => $bundle,
      // The destination takes a paragraph's parent columns out of the row,
      // so overwriting them would blank the parent the paragraph has.
      'overwrite_properties' => array_values(array_diff($this->getOverwriteProperties($mapping), $entity_type_id === 'paragraph' ? self::PARAGRAPH_PARENT_FIELDS : [])),
      'validate' => TRUE,
      // Turns on the checks that only apply to CSV imports, not to the site
      // migration, which shares this destination.
      'csv_import' => TRUE,
    ];
    if ($this->isTranslationImport(array_map(fn($t) => explode('/', $t, 2)[0], array_column($mapping, 'target')))) {
      $destination['translations'] = TRUE;
    }

    return [
      'id' => $this->getDefinitionId($file),
      'label' => $this->getDefinitionLabel($file),
      'source' => [
        'plugin' => 'csv',
        'path' => $file->getFileUri(),
        'ids' => $ids,
        'delimiter' => $this->getConfig('delimiter') ?? ',',
        'enclosure' => $this->getConfig('enclosure') ?? '"',
        'escape' => $this->getConfig('escape') ?? '\\',
        'track_changes' => TRUE,
        'create_record_number' => TRUE,
        'record_number_field' => '_record_number',
      ],
      'process' => $process,
      'destination' => $destination,
    ];
  }

  /**
   * {@inheritdoc}
   */
  public function getUnmatchedIdentifierColumns(FileInterface $file): array {
    $headers = $this->getCSVHeaders($file);
    $unmatched = [];

    // Only a user-configured identifier column (set via "Customize
    // Settings") represents a deliberate intent to match existing content.
    // Every shipped template also maps nid/uuid by default for round-trip
    // export/reimport, but that default mapping going unmatched is the
    // normal, expected case for a plain new-content import and isn't worth
    // warning about.
    $identifier_column = $this->getIdentifierColumn();
    if ($identifier_column && !in_array($identifier_column, $headers, TRUE)) {
      $unmatched[] = $identifier_column;
    }

    return array_values(array_unique($unmatched));
  }

  public function mappedFieldsCount(FileInterface $file) {
    $fileHeaders = $this->getCSVHeaders($file);
    $process = $this->getMapping();
    // Compare the import config to the headers.
    $mappingHeaders = array_column($process, 'source');
    $diff = array_diff($fileHeaders, $mappingHeaders);
    $mappedCount = count($fileHeaders) - count($diff);
    return $mappedCount;
  }

  /**
   * {@inheritdoc}
   */
  public function getIdentifierColumn(?FileInterface $file = NULL): ?string {
    $column = $this->getConfig('identifier_column');
    if (empty($column)) {
      return NULL;
    }
    if ($file && !in_array($column, $this->getCSVHeaders($file), TRUE)) {
      return NULL;
    }
    return $column;
  }

  /**
   * {@inheritdoc}
   */
  public function getLabelSourceColumn(?FileInterface $file = NULL): ?string {
    $entity_type_id = $this->getTargetEntityTypeId();
    $label_key = $this->entityTypeManager()
      ->getDefinition($entity_type_id)
      ->getKey('label');

    // Unlike every other importable entity type, 'user' has no 'label'
    // entity key in Drupal core -- User::label() computes the account name
    // dynamically instead of declaring it. The required 'name' (username)
    // field plays the same uniquely-identifying-row role that title/name
    // already play for node/media/taxonomy_term/community/protocol, so
    // treat it as the label key here.
    if (!$label_key && $entity_type_id === 'user') {
      $label_key = 'name';
    }

    if (!$label_key) {
      return NULL;
    }

    $headers = $file ? $this->getCSVHeaders($file) : [];
    foreach ($this->getMapping() as $mapping) {
      if ($mapping['target'] === $label_key) {
        if ($file && !in_array($mapping['source'], $headers, TRUE)) {
          return NULL;
        }
        return $mapping['source'];
      }
    }

    return NULL;
  }

  /**
   * {@inheritdoc}
   */
  public function getMediaSourceColumn(?FileInterface $file = NULL): ?string {
    if ($this->getTargetEntityTypeId() !== 'media') {
      return NULL;
    }

    $bundle = $this->getTargetBundle();
    if (!$bundle) {
      return NULL;
    }

    $media_type = $this->entityTypeManager()
      ->getStorage('media_type')
      ->load($bundle);
    if (!$media_type) {
      return NULL;
    }

    $source_field = $media_type->getSource()->getConfiguration()['source_field'] ?? NULL;
    if (!$source_field) {
      return NULL;
    }

    // Only include the source column for field types whose values fit within
    // the migrate_map sourceid varchar(255) limit. File/image fields store
    // filenames (always short). String fields are allowed if their max_length
    // is <= 255. Fields like text_long (external embeds with iframe codes)
    // are excluded since they have no length limit.
    $field_defs = $this->getFieldDefinitions('media', $bundle);
    $source_field_def = $field_defs[$source_field] ?? NULL;
    if (!$source_field_def) {
      return NULL;
    }
    $field_type = $source_field_def->getType();
    if (!in_array($field_type, ['file', 'image', 'string'])) {
      return NULL;
    }
    // Double check string fields so they won't blow past out 255 char limit.
    if ($field_type === 'string') {
      $max_length = $source_field_def->getSetting('max_length') ?? 255;
      if ($max_length > 255) {
        return NULL;
      }
    }

    $headers = $file ? $this->getCSVHeaders($file) : [];
    foreach ($this->getMapping() as $mapping) {
      $target = $mapping['target'];
      // Match the source field directly or its target_id subfield.
      if ($target === $source_field || $target === $source_field . '/target_id') {
        if ($file && !in_array($mapping['source'], $headers, TRUE)) {
          return NULL;
        }
        return $mapping['source'];
      }
    }

    return NULL;
  }

  /**
   * {@inheritdoc}
   */
  public function getMappedTarget(string $source): ?string {
    $mapping = $this->getMapping();
    foreach ($mapping as $target) {
      if ($target['source'] === $source) {
        return $target['target'];
      }
    }
    return NULL;
  }

}
