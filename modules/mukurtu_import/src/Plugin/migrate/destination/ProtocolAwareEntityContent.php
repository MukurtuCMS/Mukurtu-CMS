<?php

declare(strict_types=1);

namespace Drupal\mukurtu_import\Plugin\migrate\destination;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\Component\Uuid\Uuid;
use Drupal\Core\Access\AccessResult;
use Drupal\Core\Entity\EntityChangedInterface;
use Drupal\Core\Entity\EntityFieldManagerInterface;
use Drupal\Core\Entity\EntityInterface;
use Drupal\Core\Entity\EntityStorageInterface;
use Drupal\Core\Entity\EntityTypeBundleInfoInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Field\FieldDefinitionInterface;
use Drupal\Core\Field\FieldTypePluginManagerInterface;
use Drupal\Core\Session\AccountProxyInterface;
use Drupal\Core\Session\AccountSwitcherInterface;
use Drupal\Core\StringTranslation\StringTranslationTrait;
use Drupal\migrate\Plugin\migrate\destination\EntityContentBase;
use Drupal\mukurtu_core\ContainerMembershipFields;
use Drupal\mukurtu_core\Plugin\Field\FieldType\EntityReferenceRoleItem;
use Drupal\mukurtu_import\Entity\MukurtuImportStrategy;
use Drupal\mukurtu_import\ImportMessageTrait;
use Drupal\mukurtu_import\ParagraphImportAccess;
use Drupal\mukurtu_import\ParagraphParentAttacher;
use Drupal\paragraphs\ParagraphInterface;
use Drupal\mukurtu_protocol\CulturalProtocolControlledInterface;
use Drupal\mukurtu_protocol\CulturalProtocols;
use Drupal\migrate\Plugin\MigrationInterface;
use Drupal\media\MediaInterface;
use Drupal\migrate\Row;
use Drupal\migrate\MigrateException;
use Drupal\migrate\Plugin\MigrateIdMapInterface;
use Drupal\Core\Entity\ContentEntityInterface;
use Drupal\Core\Entity\RevisionLogInterface;
use Drupal\Core\Entity\FieldableEntityInterface;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\Validator\ConstraintViolationInterface;

/**
 * Provides a protocol-aware entity content migrate destination plugin.
 *
 * EntityContentBase does account switching to ensure the user can modify every
 * item in the migration, while ProtocolAwareEntityContent specifically does not
 * do that because we want the import to run as the current user, even if that
 * causes a failure. Generally speaking, import should respect entity access in
 * the same way as the rest of Drupal/Mukurtu CMS.
 *
 * This class is used in place of EntityContentBase and the relevant child
 * classes.
 *
 * @see mukurtu_import_migrate_destination_info_alter().
 */
class ProtocolAwareEntityContent extends EntityContentBase {

  use ImportMessageTrait;
  use StringTranslationTrait;

  /**
   * The current user.
   *
   * @var \Drupal\Core\Session\AccountProxyInterface
   */
  protected AccountProxyInterface $currentUser;

  /**
   * The entity type manager.
   *
   * @var \Drupal\Core\Entity\EntityTypeManagerInterface
   */
  protected EntityTypeManagerInterface $entityTypeManager;

  /**
   * The time service.
   *
   * @var \Drupal\Component\Datetime\TimeInterface
   */
  protected TimeInterface $time;

  /**
   * Per-row created/updated details accumulated since the last drain.
   *
   * Each row also records an outcome (new/updated/unchanged) for the
   * results tables; see determineOutcome().
   *
   * Drained by getAndClearRowResults() so ImportBatchExecutable can log
   * true entity-level created/updated status (see import()) instead of
   * relying on migrate's own ID-map bookkeeping, which tracks whether this
   * migration has seen the source row before, not whether the destination
   * entity itself pre-existed.
   *
   * @var array
   */
  protected array $rowResults = [];

  /**
   * Each reference-with-role field's values before this row changed them.
   *
   * Captured in updateEntity() for existing entities, so roles can be kept
   * for people a name-only import still lists. Reset for every row.
   *
   * @var array<string, array>
   */
  protected array $roleFieldOriginals = [];

  /**
   * Constructs a ProtocolAwareEntityContent.
   *
   * @param array $configuration
   *   A configuration array containing information about the plugin instance.
   * @param string $plugin_id
   *   The plugin ID for the plugin instance.
   * @param mixed $plugin_definition
   *   The plugin implementation definition.
   * @param \Drupal\migrate\Plugin\MigrationInterface $migration
   *   The migration entity.
   * @param \Drupal\Core\Entity\EntityStorageInterface $storage
   *   The storage for this entity type.
   * @param array $bundles
   *   The list of bundles this entity type has.
   * @param \Drupal\Core\Entity\EntityFieldManagerInterface $entity_field_manager
   *   The entity field manager.
   * @param \Drupal\Core\Field\FieldTypePluginManagerInterface $field_type_manager
   *   The field type plugin manager service.
   * @param \Drupal\Core\Session\AccountProxyInterface $current_user
   *   The current user.
   * @param \Drupal\Core\Entity\EntityTypeManagerInterface $entity_type_manager
   *   The entity type manager.
   * @param \Drupal\Component\Datetime\TimeInterface $time
   *   The time service.
   * @param \Drupal\Core\Session\AccountSwitcherInterface|null $account_switcher
   *   The account switcher service.
   * @param \Drupal\Core\Entity\EntityTypeBundleInfoInterface|null $entity_type_bundle_info
   *   The entity type bundle info service.
   */
  public function __construct(array $configuration, $plugin_id, $plugin_definition, MigrationInterface $migration, EntityStorageInterface $storage, array $bundles, EntityFieldManagerInterface $entity_field_manager, FieldTypePluginManagerInterface $field_type_manager, AccountProxyInterface $current_user, EntityTypeManagerInterface $entity_type_manager, TimeInterface $time, ?AccountSwitcherInterface $account_switcher = NULL, ?EntityTypeBundleInfoInterface $entity_type_bundle_info = NULL) {
    parent::__construct($configuration, $plugin_id, $plugin_definition, $migration, $storage, $bundles, $entity_field_manager, $field_type_manager, $account_switcher, $entity_type_bundle_info);
    $this->currentUser = $current_user;
    $this->entityTypeManager = $entity_type_manager;
    $this->time = $time;
  }

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container, array $configuration, $plugin_id, $plugin_definition, ?MigrationInterface $migration = NULL): static {
    $entity_type = static::getEntityTypeId($plugin_id);
    $entity_type_manager = $container->get('entity_type.manager');
    return new static(
      $configuration,
      $plugin_id,
      $plugin_definition,
      $migration,
      $entity_type_manager->getStorage($entity_type),
      array_keys($container->get('entity_type.bundle.info')->getBundleInfo($entity_type)),
      $container->get('entity_field.manager'),
      $container->get('plugin.manager.field.field_type'),
      $container->get('current_user'),
      $entity_type_manager,
      $container->get('datetime.time'),
      $container->get('account_switcher'),
      $container->get('entity_type.bundle.info'),
    );
  }

  /**
   * {@inheritdoc}
   */
  public function import(Row $row, array $old_destination_id_values = []) {
    // Extract and clear */alt destination properties for single-value
    // entity_reference-to-media fields before entity building. Entity
    // reference fields have no 'alt' sub-property, so passing these to the
    // entity storage would throw. We apply them post-save instead.
    $media_alt_updates = $this->extractAndClearMediaAltUpdates($row);
    // Likewise the roles person fields set aside: they are applied to the
    // field's items once the names are set.
    $this->roleFieldOriginals = [];
    $role_updates = $this->extractAndClearRoleUpdates($row);
    // Collection/word list membership is stored on the container, so the
    // item's computed reverse field is applied to containers post-save.
    $membership_updates = $this->extractAndClearMembershipUpdates($row);
    // A paragraph's Parent ID names the item to add it to (#2977).
    $parent_columns = $this->extractAndClearParentColumns($row);

    $this->rollbackAction = MigrateIdMapInterface::ROLLBACK_DELETE;
    $entity = $this->getEntity($row, $old_destination_id_values);
    if (!$entity) {
      throw new MigrateException('Unable to get entity');
    }
    assert($entity instanceof ContentEntityInterface);
    if (!empty($this->configuration['csv_import'])) {
      $this->assertIdExists($entity, $row);
    }
    $this->applyRoles($entity, $role_updates);

    // A new entity with no mapped/available "created" value is left with an
    // empty created field: unlike "changed", core has no fallback default
    // for it, so it would otherwise fail to save with a NOT NULL constraint
    // violation on the created column.
    if ($entity->isNew() && $entity->hasField('created') && $entity->get('created')->isEmpty()) {
      $entity->set('created', $this->time->getRequestTime());
    }

    // For media entities, call prepareSave() before validation to allow
    // auto-population of the name field from the filename (for file-based
    // media) or remote title/URL (for remote media).
    if (method_exists($entity, 'prepareSave')) {
      $entity->prepareSave();
    }

    // Determine if this is a create or update operation. Captured
    // unconditionally (not just for the access check below) so it reflects
    // ground truth for row-result reporting regardless of the uid-1 bypass.
    $was_new = $entity->isNew();

    // Skip access checks for user 1. The initial v3-to-v4 site migration is
    // restricted to user 1 (see MukurtuMigrateAccessCheck) and runs before OG
    // memberships are migrated, so protocol/community access checks would
    // incorrectly deny entity creation.
    if (!$this->currentUserBypassesAccessChecks()) {
      $operation = $was_new ? 'create' : 'update';

      // Check entity access for the current user.
      $access = $entity->access($operation, $this->currentUser, TRUE);
      // A new paragraph passes create access for anyone, because it has no
      // parent yet. It needs the right to create the content it belongs on.
      if ($was_new && $entity->getEntityTypeId() === 'paragraph'
        && !ParagraphImportAccess::canCreateHost($this->entityTypeManager, $this->entityTypeBundleInfo, $this->currentUser)) {
        $access = AccessResult::forbidden();
      }
      if (!$access->isAllowed()) {
        $args = [
          '@type' => mb_strtolower((string) $entity->getEntityType()->getLabel()),
          // A new entity has no ID yet, and t() needs strings.
          '@id' => (string) $entity->id(),
          '@reason' => (string) $access->getReason(),
        ];
        throw $this->importError(match (TRUE) {
          $was_new && $args['@reason'] !== '' => $this->t('The current user does not have create access for this @type (ID: new). @reason', $args),
          $was_new => $this->t('The current user does not have create access for this @type (ID: new).', $args),
          $args['@reason'] !== '' => $this->t('The current user does not have update access for this @type (ID: @id). @reason', $args),
          default => $this->t('The current user does not have update access for this @type (ID: @id).', $args),
        });
      }

      $this->assertCanApplyAddedProtocols($entity, $was_new);
    }

    if (!empty($this->configuration['csv_import'])) {
      $this->assertParagraphsNotOnOtherItems($entity);
    }
    // Checked before anything is saved, so a problem with the parent fails
    // the whole row.
    $attachment = NULL;
    if ($parent_columns && $entity instanceof ParagraphInterface) {
      $attachment = $this->paragraphParentAttacher()->check(
        $entity,
        $parent_columns['parent_id'],
        $parent_columns['parent_type'],
        $parent_columns['parent_field_name'],
        $this->currentUserBypassesAccessChecks() ? NULL : $this->currentUser,
      );
    }

    if ($this->isEntityValidationRequired($entity)) {
      $this->validateEntity($entity);
    }
    // Resolved before anything is saved, so a media item the current user
    // can't edit fails the whole row rather than leaving it half-imported.
    $media_alt_changes = $media_alt_updates ? $this->resolveMediaAltTextChanges($entity, $media_alt_updates) : [];
    // Likewise, an unknown or inaccessible collection fails the row here.
    $membership_changes = $membership_updates ? $this->resolveMembershipChanges($entity, $membership_updates) : [];

    // Worked out before save(), which bumps "changed" and starts a new
    // revision on every row whether or not anything else differs.
    $outcome = $this->determineOutcome($entity, $was_new);
    if (($media_alt_changes || $membership_changes) && $outcome === 'unchanged') {
      $outcome = 'updated';
    }
    $ids = $this->save($entity, $old_destination_id_values);

    if ($media_alt_changes) {
      $this->applyMediaEntityAltText($media_alt_changes);
    }
    if ($membership_changes) {
      $this->applyMembershipChanges($entity, $membership_changes);
    }
    if ($attachment) {
      $definition = $this->migration->getPluginDefinition();
      $record_number = $row->getSourceProperty('_record_number');
      $this->paragraphParentAttacher()->record(
        (string) ($definition['mukurtu_import_id'] ?? $this->migration->id()),
        $entity,
        $attachment,
        $was_new,
        $this->migration->id(),
        is_numeric($record_number) ? (int) $record_number : NULL,
      );
    }

    if ($this->isTranslationDestination()) {
      $ids[] = $entity->language()->getId();
    }

    // Recorded last, after every step that could still throw for this row,
    // so a row that fails during post-save processing (e.g. applying media
    // alt text) isn't also recorded here as a success.
    $this->rowResults[] = [
      'source_id' => implode(':', $row->getSourceIdValues()),
      'status' => $was_new ? 'created' : 'updated',
      'outcome' => $outcome,
      'entity_type_id' => $entity->getEntityTypeId(),
      'entity_id' => (string) $entity->id(),
      'langcode' => $entity->language()->getId(),
      'bundle' => $entity->bundle(),
      'label' => (string) $entity->label(),
      'url' => $entity->hasLinkTemplate('canonical') ? $entity->toUrl()->toString() : NULL,
    ];

    return $ids;
  }

  /**
   * Fails the row if it adds a protocol the current user can't apply.
   *
   * Without this, CulturalProtocolItem::preSave() drops those protocols
   * after validation has passed, which can save a new item with no
   * protocols at all. Protocols already on an existing item are left to
   * preSave(), which keeps them.
   *
   * @throws \Drupal\migrate\MigrateException
   */
  protected function assertCanApplyAddedProtocols(FieldableEntityInterface $entity, bool $was_new): void {
    if (!$entity instanceof CulturalProtocolControlledInterface || !$entity->hasField('field_cultural_protocols')) {
      return;
    }

    $added = $entity->getProtocols();
    if (!$was_new) {
      $original = $this->storage->loadUnchanged($entity->id());
      if ($original instanceof CulturalProtocolControlledInterface) {
        $added = array_diff($added, $original->getProtocols());
      }
    }
    $denied = array_diff($added, CulturalProtocols::getProtocolsByUserPermission(['apply protocol'], $this->currentUser));
    if (!$denied) {
      return;
    }

    // Name a protocol only if the user can view it, so the error doesn't
    // reveal the names of protocols they can't see.
    $protocols = $this->entityTypeManager->getStorage('protocol')->loadMultiple($denied);
    $entity_repository = \Drupal::service('entity.repository');
    $labels = [];
    foreach ($denied as $id) {
      $protocol = $protocols[$id] ?? NULL;
      $labels[] = $protocol && $protocol->access('view', $this->currentUser)
        ? sprintf('%s (ID %s)', $entity_repository->getTranslationFromContext($protocol)->label(), $id)
        : sprintf('ID %s', $id);
    }
    throw $this->importError($this->t("You can't apply these cultural protocols: @protocols. Remove them from this row, or ask a protocol steward to give you a role in them.", ['@protocols' => implode(', ', $labels)]));
  }

  /**
   * Determines whether the current user bypasses entity access checks.
   *
   * By default this is only true for user 1 (see the rationale in import()).
   * Extending classes can override this to grant the bypass to holders of a
   * module-specific permission that is already enforced elsewhere as the
   * real gate for that destination.
   */
  protected function currentUserBypassesAccessChecks(): bool {
    return (int) $this->currentUser->id() === 1;
  }

  /**
   * Returns and clears the created/updated details recorded since the last
   * call.
   *
   * @return array
   *   A list of associative arrays, each with keys: source_id, status
   *   ('created' or 'updated'), outcome ('new', 'updated', or 'unchanged',
   *   see determineOutcome()), entity_type_id, entity_id, langcode, bundle,
   *   label, and url (nullable).
   */
  public function getAndClearRowResults(): array {
    $row_results = $this->rowResults;
    $this->rowResults = [];
    return $row_results;
  }

  /**
   * Extracts and clears /alt destination properties for entity_reference-to-media
   * fields, returning the field-name => alt-text map for post-save processing.
   */
  protected function extractAndClearMediaAltUpdates(Row $row): array {
    $updates = [];
    $entity_type_id = $this->storage->getEntityTypeId();
    // getBundle() falls back to the migration's default_bundle, which is how
    // every import sets the bundle; the row itself rarely carries one.
    $bundle = $this->getKey('bundle') ? ($this->getBundle($row) ?: $entity_type_id) : $entity_type_id;

    $field_defs = $this->entityFieldManager->getFieldDefinitions($entity_type_id, $bundle);

    // Row::setDestinationProperty() nests "field/alt" under "field" in
    // getDestination(), so only the raw destination still has the flat keys.
    foreach ($row->getRawDestination() as $dest_key => $dest_value) {
      if (!str_ends_with((string) $dest_key, '/alt') || empty($dest_value)) {
        continue;
      }
      $field_name = substr($dest_key, 0, strrpos($dest_key, '/'));
      if (!isset($field_defs[$field_name])) {
        continue;
      }
      $field_def = $field_defs[$field_name];
      if ($field_def->getType() === 'entity_reference'
        && $field_def->getSetting('target_type') === 'media'
        && $field_def->getFieldStorageDefinition()->getCardinality() === 1) {
        $updates[$field_name] = $dest_value;
        $row->removeDestinationProperty($dest_key);
      }
    }

    return $updates;
  }

  /**
   * Extracts and clears the roles set aside by mukurtu_person_role_split.
   *
   * They are stored as "<field>/_roles", which nests inside the field's own
   * destination array, so they are read from the raw destination and removed
   * before the entity is built.
   *
   * @return array<string, array<int, array{token: string, role: ?string}>>
   *   Keyed by field name: each name as written in the cell, with its role.
   */
  protected function extractAndClearRoleUpdates(Row $row): array {
    $updates = [];
    $entity_type_id = $this->storage->getEntityTypeId();
    // getBundle() also covers the import's default bundle, which a row that
    // doesn't map the bundle column relies on.
    $bundle = $this->getBundle($row) ?? $entity_type_id;
    $field_defs = $this->entityFieldManager->getFieldDefinitions($entity_type_id, $bundle);

    foreach ($row->getRawDestination() as $dest_key => $dest_value) {
      if (!str_ends_with($dest_key, '/_roles')) {
        continue;
      }
      $field_name = substr($dest_key, 0, -strlen('/_roles'));
      $row->removeDestinationProperty($dest_key);
      if (($field_defs[$field_name] ?? NULL)?->getType() === 'mukurtu_entity_reference_role' && is_array($dest_value)) {
        $updates[$field_name] = $dest_value;
      }
    }

    return $updates;
  }

  /**
   * Sets each person's role on the entity's reference-with-role fields.
   *
   * Each person the row lists is matched back to how the cell wrote them (by
   * ID, UUID or name), so a name that failed to import can't shift another
   * person's role. A "Name>Role" entry sets the role, creating it in the
   * field's role vocabulary like an unknown name is; "Name>" removes it; a
   * name on its own keeps the role that person already had, so older and
   * name-only CSVs never wipe roles.
   *
   * @param \Drupal\Core\Entity\ContentEntityInterface $entity
   *   The entity being imported, with the row's values applied.
   * @param array $role_updates
   *   From extractAndClearRoleUpdates().
   */
  protected function applyRoles(ContentEntityInterface $entity, array $role_updates): void {
    foreach ($entity->getFieldDefinitions() as $field_name => $field_definition) {
      if ($field_definition->getType() !== 'mukurtu_entity_reference_role') {
        continue;
      }

      $previous_roles = [];
      foreach ($this->roleFieldOriginals[$field_name] ?? [] as $value) {
        if (!empty($value['target_id']) && !empty($value['role_target_id'])) {
          $previous_roles[$value['target_id']] ??= $value['role_target_id'];
        }
      }

      $entries = $role_updates[$field_name] ?? [];
      $created = [];
      foreach ($entity->get($field_name) as $item) {
        $entry = $this->takeRoleEntry($entries, $item);
        if ($entry === NULL || $entry['role'] === NULL) {
          $item->role_target_id = $previous_roles[$item->target_id] ?? NULL;
          continue;
        }
        $role = EntityReferenceRoleItem::resolveRole($field_definition, $entry['role'], $created);
        if ($role && $role->isNew()) {
          $role->save();
        }
        $item->role_target_id = $role?->id();
      }
    }
  }

  /**
   * Removes and returns the first role entry that names the given person.
   *
   * @param array $entries
   *   The unused entries for the field. Updated in place.
   * @param \Drupal\Core\Field\FieldItemInterface $item
   *   The saved person.
   *
   * @return array|null
   *   The entry, or NULL if none names this person.
   */
  protected function takeRoleEntry(array &$entries, $item): ?array {
    $person = $item->entity;
    foreach ($entries as $index => $entry) {
      $token = (string) $entry['token'];
      if ($token === (string) $item->target_id
        || ($person && ($token === $person->uuid() || mb_strtolower($token) === mb_strtolower((string) $person->label())))) {
        unset($entries[$index]);
        return $entry;
      }
    }
    return NULL;
  }

  /**
   * Works out what importing this row does to the entity.
   *
   * Unlike the created/updated status, which the import log and counts use,
   * this tells an update that changes nothing apart from one that does. It
   * drives the Status column of the import results tables.
   *
   * @param \Drupal\Core\Entity\ContentEntityInterface $entity
   *   The entity about to be saved, possibly a translation.
   * @param bool $was_new
   *   Whether the entity didn't exist before this row.
   *
   * @return string
   *   'new' for a new entity or a translation this row adds, 'updated' if
   *   any field differs from the stored translation, otherwise 'unchanged'.
   */
  protected function determineOutcome(ContentEntityInterface $entity, bool $was_new): string {
    if ($was_new) {
      return 'new';
    }
    $original = $this->storage->loadUnchanged($entity->id());
    if (!$original instanceof ContentEntityInterface || !$original->hasTranslation($entity->language()->getId())) {
      return 'new';
    }
    // hasTranslationChanges() compares every field of this translation with
    // the stored one, ignoring "changed" and revision metadata.
    return $entity->hasTranslationChanges() ? 'updated' : 'unchanged';
  }

  /**
   * Works out which referenced media items' alt text this row changes.
   *
   * @param \Drupal\Core\Entity\ContentEntityInterface $entity
   *   The entity being imported, before it's saved.
   * @param array $media_alt_updates
   *   Alt text keyed by media reference field name, from
   *   extractAndClearMediaAltUpdates().
   *
   * @return array
   *   A list of changes, each with keys media (the media entity),
   *   field_name (its image field), and alt (the new alt text). Media whose
   *   alt text already matches are left out.
   *
   * @throws \Drupal\migrate\MigrateException
   *   If the current user can't update a media item whose alt text changes.
   */
  protected function resolveMediaAltTextChanges(ContentEntityInterface $entity, array $media_alt_updates): array {
    $media_storage = $this->entityTypeManager->getStorage('media');
    $changes = [];

    foreach ($media_alt_updates as $field_name => $alt_text) {
      if (!$entity->hasField($field_name)) {
        continue;
      }
      $target_id = $entity->get($field_name)->target_id;
      $media = $target_id ? $media_storage->load($target_id) : NULL;
      if (!$media instanceof ContentEntityInterface) {
        continue;
      }
      $image_field_name = $this->getMediaImageFieldName($media);
      if ($image_field_name === NULL) {
        continue;
      }
      $image_field = $media->get($image_field_name);
      if ($image_field->isEmpty() || $image_field->alt === $alt_text) {
        continue;
      }
      if (!$this->currentUserBypassesAccessChecks() && !$media->access('update', $this->currentUser)) {
        throw $this->importError($this->t("The current user does not have update access for media item @id, so its alternative text can't be changed.", ['@id' => $media->id()]));
      }
      $changes[] = ['media' => $media, 'field_name' => $image_field_name, 'alt' => $alt_text];
    }

    return $changes;
  }

  /**
   * Returns the name of the image field that holds a media item's picture.
   *
   * That's the media source field when it's an image. Otherwise it's the
   * first other image field, skipping the generated "thumbnail" base field.
   */
  protected function getMediaImageFieldName(ContentEntityInterface $media): ?string {
    if ($media instanceof MediaInterface) {
      $source_field = $media->getSource()->getConfiguration()['source_field'] ?? NULL;
      if ($source_field && $media->hasField($source_field) && $media->getFieldDefinition($source_field)->getType() === 'image') {
        return $source_field;
      }
    }
    foreach ($media->getFieldDefinitions() as $field_name => $definition) {
      if ($field_name !== 'thumbnail' && $definition->getType() === 'image') {
        return $field_name;
      }
    }
    return NULL;
  }

  /**
   * Saves alt text changes to referenced media items.
   *
   * @param array $changes
   *   Changes from resolveMediaAltTextChanges().
   */
  protected function applyMediaEntityAltText(array $changes): void {
    foreach ($changes as $change) {
      $values = $change['media']->get($change['field_name'])->getValue();
      $values[0]['alt'] = $change['alt'];
      $change['media']->get($change['field_name'])->setValue($values);
      $change['media']->save();
    }
  }

  /**
   * Extracts and clears the collection/word list membership properties.
   *
   * These are computed reverse fields on the item (see
   * ContainerMembershipFields), so they can't be set on the entity itself.
   *
   * @return array<string, string[]>
   *   Reverse field name => the non-blank values from the cell, as written.
   */
  protected function extractAndClearMembershipUpdates(Row $row): array {
    $updates = [];
    if ($this->storage->getEntityTypeId() !== 'node') {
      return $updates;
    }
    foreach (array_keys(ContainerMembershipFields::FIELDS) as $field_name) {
      if (!$row->hasDestinationProperty($field_name)) {
        continue;
      }
      $values = array_filter(array_map('strval', (array) $row->getDestinationProperty($field_name)), 'strlen');
      $row->removeDestinationProperty($field_name);
      if ($values) {
        $updates[$field_name] = array_values($values);
      }
    }
    return $updates;
  }

  /**
   * Extracts and clears a paragraph row's parent columns.
   *
   * The parent fields are set by the Paragraphs module when the item the
   * paragraph is on is saved, so they're never set directly. Only CSV imports
   * take them out: the site migration sets them as they were.
   *
   * @return array<string, string>|null
   *   The parent_id, parent_type and parent_field_name cells, trimmed, or NULL
   *   when this isn't a CSV paragraph import or the cells are all blank.
   */
  protected function extractAndClearParentColumns(Row $row): ?array {
    if (empty($this->configuration['csv_import']) || $this->storage->getEntityTypeId() !== 'paragraph') {
      return NULL;
    }
    $columns = [];
    foreach (MukurtuImportStrategy::PARAGRAPH_PARENT_FIELDS as $field_name) {
      $value = $row->hasDestinationProperty($field_name) ? $row->getDestinationProperty($field_name) : '';
      $row->removeDestinationProperty($field_name);
      $columns[$field_name] = is_scalar($value) ? trim((string) $value) : '';
    }
    return array_filter($columns, 'strlen') ? $columns : NULL;
  }

  /**
   * Gets the service that adds imported paragraphs to their parents.
   */
  protected function paragraphParentAttacher(): ParagraphParentAttacher {
    return \Drupal::service('mukurtu_import.paragraph_parent_attacher');
  }

  /**
   * Resolves membership values to the containers the item must be added to.
   *
   * Runs before the item is saved, so a value that matches no container, or
   * a container the current user can't edit, fails the whole row with
   * nothing saved. Containers that already hold the item are skipped, and
   * need no access, since nothing about them changes. Membership isn't
   * translatable, so a row that targets a translation changes nothing.
   *
   * @param \Drupal\Core\Entity\ContentEntityInterface $entity
   *   The item being imported, not yet saved.
   * @param array $membership_updates
   *   From extractAndClearMembershipUpdates().
   *
   * @return array
   *   Changes keyed by container ID, each with keys container, items_field,
   *   field_name, noun, and value (the cell value that named it).
   *
   * @throws \Drupal\migrate\MigrateException
   */
  protected function resolveMembershipChanges(ContentEntityInterface $entity, array $membership_updates): array {
    if (!$entity->isDefaultTranslation()) {
      return [];
    }

    $changes = [];
    foreach ($membership_updates as $field_name => $values) {
      $definition = ContainerMembershipFields::forItemBundle($this->entityFieldManager, $field_name, $entity->bundle());
      if (!$definition) {
        continue;
      }
      foreach ($values as $value) {
        $container = $this->lookupMembershipContainer($value, $definition['bundle'], $definition['noun']);
        if (isset($changes[$container->id()])) {
          continue;
        }
        if (!$entity->isNew()) {
          $item_ids = array_column($container->get($definition['items_field'])->getValue(), 'target_id');
          if (in_array($entity->id(), $item_ids)) {
            continue;
          }
        }
        if (!$this->currentUserBypassesAccessChecks() && !$container->access('update', $this->currentUser)) {
          throw $this->importError($this->t('The current user does not have permission to add items to the @noun "@value".', [
            '@noun' => $definition['noun'],
            '@value' => $value,
          ]));
        }
        $changes[$container->id()] = [
          'container' => $container,
          'items_field' => $definition['items_field'],
          'field_name' => $field_name,
          'noun' => $definition['noun'],
          'value' => $value,
        ];
      }
    }

    return $changes;
  }

  /**
   * Finds the collection or word list a cell value names.
   *
   * Tries the value as an ID, then a UUID, then a title, always limited to
   * the container bundle. The title match ignores case, as other reference
   * columns do, and skips access checks so a value can't silently resolve
   * to nothing; access is checked by resolveMembershipChanges().
   *
   * @throws \Drupal\migrate\MigrateException
   *   If no container matches, or more than one shares the title.
   */
  protected function lookupMembershipContainer(string $value, string $bundle, string $noun): ContentEntityInterface {
    $storage = $this->entityTypeManager->getStorage('node');

    if (ctype_digit($value)) {
      $node = $storage->load($value);
      if ($node instanceof ContentEntityInterface && $node->bundle() === $bundle) {
        return $node;
      }
    }

    if (Uuid::isValid($value)) {
      $nodes = $storage->loadByProperties(['uuid' => $value, 'type' => $bundle]);
      if ($nodes) {
        return reset($nodes);
      }
    }

    $ids = $storage->getQuery()
      ->accessCheck(FALSE)
      ->condition('type', $bundle)
      ->condition('title', $value)
      ->execute();
    if (count($ids) > 1) {
      throw $this->importError($this->t('"@value" is ambiguous, multiple items share the same label. Try referencing the item\'s ID.', ['@value' => $value]));
    }
    $node = $ids ? $storage->load(reset($ids)) : NULL;
    if (!$node instanceof ContentEntityInterface) {
      throw $this->importError($this->t('No @noun matches "@value". Use the @noun\'s title, ID, or UUID.', [
        '@noun' => $noun,
        '@value' => $value,
      ]));
    }
    return $node;
  }

  /**
   * Adds the saved item to each container from resolveMembershipChanges().
   *
   * @throws \Drupal\migrate\MigrateException
   *   If a container rejects the item.
   */
  protected function applyMembershipChanges(ContentEntityInterface $entity, array $changes): void {
    foreach ($changes as $change) {
      /** @var \Drupal\Core\Entity\ContentEntityInterface $container */
      $container = $change['container'];
      $items = $container->get($change['items_field']);
      $items->appendItem(['target_id' => $entity->id()]);

      $violations = $items->validate();
      if ($violations->count()) {
        throw $this->importError($this->t('Could not add this item to the @noun "@value": @reason', [
          '@noun' => $change['noun'],
          '@value' => $change['value'],
          '@reason' => strip_tags((string) $violations->get(0)->getMessage()),
        ]));
      }

      // Recorded like ContainerMembershipActionBase, with the same revision
      // log messages as the "Add to collection" and "Add to word list" forms.
      if ($container instanceof RevisionLogInterface) {
        $message = $change['field_name'] === 'field_in_word_list'
          ? $this->t('Added @node to the word list.', ['@node' => $entity->label()])
          : $this->t('Added @node to collection.', ['@node' => $entity->label()]);
        $container->setNewRevision(TRUE);
        $container->setRevisionUserId($this->currentUser->id());
        $container->setRevisionCreationTime($this->time->getRequestTime());
        $container->setRevisionLogMessage((string) $message);
      }
      $container->save();
    }
  }

  /**
   * Fails a row whose ID column names an item that doesn't exist.
   *
   * Core would create a new item with that ID. In a CSV import, an ID only
   * ever means an existing item, and a new one leaves the column blank, so a
   * mistyped ID can't create an item or take an ID meant for another one.
   *
   * @param \Drupal\Core\Entity\ContentEntityInterface $entity
   *   The row's entity.
   * @param \Drupal\migrate\Row $row
   *   The row.
   *
   * @throws \Drupal\migrate\MigrateException
   */
  protected function assertIdExists(ContentEntityInterface $entity, Row $row): void {
    if (!$entity->isNew()) {
      return;
    }
    $id = trim((string) $row->getDestinationProperty($this->getKey('id')));
    if ($id === '') {
      return;
    }
    throw $this->importError($this->t('No @type matches the ID "@id". Check that the ID is correct, or leave it blank to add a new @type.', [
      '@type' => $entity->getEntityType()->getSingularLabel(),
      '@id' => $id,
    ]));
  }

  /**
   * Fails a row that would put another item's paragraph on this one.
   *
   * A paragraph belongs to one item. Listing one that's already on another
   * item, or in another field of this one, would make both show it, and an
   * edit to it on either would change the other. A paragraph whose recorded
   * parent no longer lists it, or no longer exists, is free to use. A
   * paragraph the item already lists is left alone, so re-importing an item
   * that older imports left sharing a paragraph doesn't fail.
   *
   * @param \Drupal\Core\Entity\ContentEntityInterface $entity
   *   The row's entity, before it's saved.
   *
   * @throws \Drupal\migrate\MigrateException
   */
  protected function assertParagraphsNotOnOtherItems(ContentEntityInterface $entity): void {
    $paragraph_storage = NULL;
    $original = $entity->isNew() ? NULL : $this->storage->loadUnchanged($entity->id());
    foreach ($entity->getFieldDefinitions() as $field_name => $definition) {
      if ($definition->getType() !== 'entity_reference_revisions' || $definition->getSetting('target_type') !== 'paragraph') {
        continue;
      }
      $ids = array_filter(array_column($entity->get($field_name)->getValue(), 'target_id'));
      if ($original instanceof ContentEntityInterface && $original->hasField($field_name)) {
        $listed = array_map('strval', array_column($original->get($field_name)->getValue(), 'target_id'));
        $ids = array_filter($ids, fn($id) => !in_array((string) $id, $listed, TRUE));
      }
      if (!$ids) {
        continue;
      }
      $paragraph_storage ??= $this->entityTypeManager->getStorage('paragraph');
      foreach ($paragraph_storage->loadMultiple($ids) as $paragraph) {
        if (!$this->isOnOtherItem($paragraph, $entity, $field_name)) {
          continue;
        }
        throw $this->importError($this->t('Paragraph "@id" is already on another item, and a paragraph can only be on one. To reuse its content, import it as a new paragraph.', [
          '@id' => $paragraph->id(),
        ]));
      }
    }
  }

  /**
   * Returns whether a paragraph is on an item other than this field's.
   *
   * @param \Drupal\Core\Entity\EntityInterface $paragraph
   *   The paragraph.
   * @param \Drupal\Core\Entity\ContentEntityInterface $entity
   *   The item the row is saving.
   * @param string $field_name
   *   The field on that item that lists the paragraph.
   */
  protected function isOnOtherItem(EntityInterface $paragraph, ContentEntityInterface $entity, string $field_name): bool {
    $parent_type = $paragraph->get('parent_type')->value;
    $parent_id = $paragraph->get('parent_id')->value;
    $parent_field = $paragraph->get('parent_field_name')->value;
    if (!$parent_type || !$parent_id || !$parent_field) {
      return FALSE;
    }
    if (!$entity->isNew() && $parent_type === $entity->getEntityTypeId() && (string) $parent_id === (string) $entity->id() && $parent_field === $field_name) {
      return FALSE;
    }
    if (!$this->entityTypeManager->hasDefinition($parent_type)) {
      return FALSE;
    }
    $parent = $this->entityTypeManager->getStorage($parent_type)->load($parent_id);
    if (!$parent instanceof ContentEntityInterface || !$parent->hasField($parent_field)) {
      return FALSE;
    }
    // Only a parent that still lists the paragraph holds it.
    foreach ($parent->getTranslationLanguages() as $langcode => $language) {
      $ids = array_column($parent->getTranslation($langcode)->get($parent_field)->getValue(), 'target_id');
      if (in_array((string) $paragraph->id(), array_map('strval', $ids), TRUE)) {
        return TRUE;
      }
    }
    return FALSE;
  }

  /**
   * {@inheritdoc}
   */
  protected function getEntityId(Row $row): ?string {
    // ID get priority.
    if ($id = $row->getDestinationProperty($this->getKey('id'))) {
      return $id;
    }

    // UUID is next.
    if ($uuid = $row->getDestinationProperty($this->getKey('uuid'))) {
      // Need to lookup the ID from the UUID.
      return $this->getEntityIDFromUUID($uuid);
    }

    return NULL;
  }

  /**
   * Gets the entity ID from its UUID.
   *
   * @param string $uuid
   *   The UUID of the entity.
   *
   * @return string|int|null
   *   The entity ID or NULL if not found.
   */
  protected function getEntityIDFromUUID(string $uuid): mixed {
    $entities = $this->storage->loadByProperties(['uuid' => $uuid]);
    $entity = reset($entities);
    if (!$entity instanceof EntityInterface) {
      return NULL;
    }
    return $entity->id();
  }

  /**
   * {@inheritdoc}
   */
  public function validateEntity(FieldableEntityInterface $entity): void {
    // EntityContentBase uses the accountSwitcher to switch to the owner
    // account. We don't want to do that. For the Mukurtu importer the user
    // doing the import is the content creator and all checks should be run
    // using their account.

    // Add alt text validation constraint for image media during import.
    $this->addImageAltConstraint($entity);

    $violations = $entity->validate();

    if (count($violations) > 0) {
      $lines = [];
      foreach ($violations as $violation) {
        // phpcs:ignore DrupalPractice.Objects.GlobalDrupal.GlobalDrupal
        $lines[] = \Drupal::service('mukurtu_import.message_language')->recordViolation($this->formatViolationMessage($violation, $entity), $violation);
      }
      throw new MigrateException(implode("\n", $lines));
    }
  }

  /**
   * Formats a single validation violation using the field's actual label.
   *
   * Replaces core's raw "field_name.delta.column=message" property path
   * with the human-readable field label, e.g. "Title: This value should
   * not be null." instead of "title.0.value=This value should not be
   * null.". For composite fields with more than one independently
   * validated sub-property (e.g. Cultural Protocols' "protocols" and
   * "sharing_setting" columns), the sub-property's own label is appended
   * so two different failures on the same field aren't reported
   * identically, e.g. "Cultural Protocols (Sharing Setting): ...".
   */
  protected function formatViolationMessage(ConstraintViolationInterface $violation, FieldableEntityInterface $entity): string {
    $property_path = $violation->getPropertyPath();
    if ($property_path === '') {
      // Entity-level constraints (not tied to a specific field) have no
      // property path to translate into a field label.
      return (string) $violation->getMessage();
    }
    $parts = explode('.', $property_path);
    $field_name = $parts[0];
    $field_definition = $field_name ? $entity->getFieldDefinition($field_name) : NULL;
    $label = $field_definition ? $field_definition->getLabel() : $property_path;

    if ($field_definition && $this->hasMultipleValidatedProperties($field_definition)) {
      // A violation on a specific sub-property names it directly in its
      // path (field_name.delta.property). A violation on the field/item as
      // a whole - e.g. a composite field's own required-empty check, which
      // for a field like Cultural Protocols fires whenever ANY of its
      // required sub-properties is empty, not just its main one - carries
      // no property segment, so the entity's current value has to be
      // inspected to find which required sub-property is actually empty.
      $property_name = $parts[2] ?? $this->findEmptyRequiredProperty($entity, $field_name, $field_definition);
      $property_definition = $property_name ? $field_definition->getItemDefinition()->getPropertyDefinition($property_name) : NULL;
      if ($property_definition) {
        $label = sprintf('%s (%s)', $label, $property_definition->getLabel());
      }
    }

    return sprintf('%s: %s', $label, $violation->getMessage());
  }

  /**
   * Finds which required sub-property of a field's first item is empty.
   *
   * Used when a violation is reported against a composite field as a whole
   * rather than one of its sub-properties by name. Falls back to the
   * field's main property if no item exists yet or none of its required
   * properties are empty.
   */
  protected function findEmptyRequiredProperty(FieldableEntityInterface $entity, string $field_name, FieldDefinitionInterface $field_definition): ?string {
    $item_definition = $field_definition->getItemDefinition();
    $items = $entity->get($field_name);
    $item = $items->count() > 0 ? $items->get(0) : NULL;
    if ($item) {
      foreach ($item_definition->getPropertyDefinitions() as $property_name => $property_definition) {
        if ($property_definition->isComputed() || !$property_definition->isRequired()) {
          continue;
        }
        $value = $item->get($property_name)->getValue();
        if ($value === NULL || $value === '') {
          return $property_name;
        }
      }
    }
    return $item_definition->getMainPropertyName();
  }

  /**
   * Determines whether a field's item type has more than one independently
   * validated sub-property.
   *
   * Most field types (string, entity_reference, etc.) have only one
   * property that is actually required or constrained - entity_reference's
   * "entity" property, for instance, is computed from "target_id" rather
   * than validated on its own. Fields like Cultural Protocols
   * (CulturalProtocolItem), whose "protocols" and "sharing_setting" columns
   * are each independently required/constrained, are the ones where a bare
   * field label doesn't say which sub-property actually failed.
   */
  protected function hasMultipleValidatedProperties(FieldDefinitionInterface $field_definition): bool {
    $validated_count = 0;
    foreach ($field_definition->getItemDefinition()->getPropertyDefinitions() as $property_definition) {
      if ($property_definition->isComputed()) {
        continue;
      }
      if ($property_definition->isRequired() || $property_definition->getConstraints()) {
        $validated_count++;
      }
    }
    return $validated_count > 1;
  }

  /**
   * Adds alt text validation constraint to image media entities.
   *
   * This ensures that image media entities imported without alt text
   * will fail validation, maintaining accessibility standards.
   *
   * @param \Drupal\Core\Entity\FieldableEntityInterface $entity
   *   The entity being validated.
   */
  protected function addImageAltConstraint(FieldableEntityInterface $entity): void {
    // Only apply to image media entities.
    if ($entity->getEntityTypeId() !== 'media' || $entity->bundle() !== 'image') {
      return;
    }

    // Check if the field exists.
    if (!$entity->hasField('field_media_image')) {
      return;
    }

    // mukurtu_media provides the constraint, and this module does not
    // depend on it.
    if (!\Drupal::service('validation.constraint')->hasDefinition('ImageAltRequired')) {
      return;
    }

    // Get the field definition and add the constraint.
    $field_definition = $entity->getFieldDefinition('field_media_image');
    if (method_exists($field_definition, 'addPropertyConstraints')) {
      $field_definition->addPropertyConstraints('alt', ['ImageAltRequired' => []]);
    }
  }

  /**
   * {@inheritdoc}
   */
  protected function updateEntity(EntityInterface $entity, Row $row) {
    // Record reference-with-role values before the row overwrites them; see
    // applyRoles().
    if ($entity instanceof FieldableEntityInterface) {
      foreach ($entity->getFieldDefinitions() as $field_name => $field_definition) {
        if ($field_definition->getType() === 'mukurtu_entity_reference_role') {
          $this->roleFieldOriginals[$field_name] = $entity->get($field_name)->getValue();
        }
      }
    }

    // Skip access checks for user 1. See the corresponding check in import()
    // for rationale.
    if ($this->currentUserBypassesAccessChecks()) {
      return $this->restoreBlankedFieldValues(parent::updateEntity($entity, $row));
    }

    // Check update access against the original, unmodified entity before the
    // parent applies imported field values. This prevents a user from
    // bypassing access control by importing their own protocol onto content
    // they cannot otherwise edit. Without this check, the protocol change
    // would already be applied in memory by the time the post-edit access
    // check runs in import(), causing it to incorrectly pass.
    $access = $entity->access('update', $this->currentUser, TRUE);
    if (!$access->isAllowed()) {
      $args = [
        '@type' => mb_strtolower((string) $entity->getEntityType()->getLabel()),
        '@id' => (string) $entity->id(),
        '@reason' => (string) $access->getReason(),
      ];
      throw $this->importError($args['@reason'] !== ''
        ? $this->t('The current user does not have access to update this @type (ID: @id). @reason', $args)
        : $this->t('The current user does not have access to update this @type (ID: @id).', $args));
    }

    return $this->restoreBlankedFieldValues(parent::updateEntity($entity, $row));
  }

  /**
   * Field types whose blank import cell means "keep the stored value".
   *
   * Their field processes skip a blank cell (see SkipOnBlank), and core's
   * updateEntity() then empties every skipped field listed in
   * overwrite_properties. Neither a creation time, a yes/no flag such as
   * Published, nor the content's language can meaningfully be cleared, so
   * the stored value is restored.
   */
  protected const KEEP_ON_BLANK_FIELD_TYPES = ['boolean', 'created', 'language'];

  /**
   * Restores field values that an update emptied through a blank cell.
   *
   * @param \Drupal\Core\Entity\EntityInterface $entity
   *   The updated entity, possibly a translation.
   *
   * @return \Drupal\Core\Entity\EntityInterface
   *   The same entity.
   */
  protected function restoreBlankedFieldValues(EntityInterface $entity): EntityInterface {
    if (!$entity instanceof FieldableEntityInterface) {
      return $entity;
    }

    $original = NULL;
    foreach ($entity->getFieldDefinitions() as $field_name => $field_definition) {
      if (!in_array($field_definition->getType(), self::KEEP_ON_BLANK_FIELD_TYPES, TRUE) || !$entity->get($field_name)->isEmpty()) {
        continue;
      }
      $original ??= $this->storage->loadUnchanged($entity->id());
      $langcode = $entity->language()->getId();
      if ($original instanceof ContentEntityInterface && $original->hasTranslation($langcode)) {
        $entity->set($field_name, $original->getTranslation($langcode)->get($field_name)->getValue());
      }
      else {
        // A translation added by this row has no stored value to keep, so
        // it gets the field's default (the import time, for "created").
        $entity->get($field_name)->applyDefaultValue();
      }
    }

    return $entity;
  }

  /**
   * {@inheritdoc}
   */
  protected function save(ContentEntityInterface $entity, array $old_destination_id_values = []): array {
    $is_update = !$entity->isNew();
    if ($entity instanceof RevisionLogInterface) {
      $message = $this->migration->pluginDefinition["mukurtu_import_message"] ?? '';
      $entity->setRevisionUserId($this->currentUser->id());
      $entity->setNewRevision();
      $entity->setRevisionLogMessage($message);
    }
    // EntityContentBase::save() sets the entity as syncing before saving,
    // which suppresses ChangedItem::preSave()'s automatic bump of the
    // "changed" timestamp on update. Set it explicitly so imported edits are
    // treated the same as manual edits (e.g. for "recent content" sorting).
    if ($is_update && $entity instanceof EntityChangedInterface) {
      // Use the current wall-clock time rather than the request time so
      // each row in a multi-row import batch gets a distinct, monotonically
      // increasing "changed" value, matching the relative order they were
      // actually processed in.
      $entity->setChangedTime($this->time->getCurrentTime());
    }
    return parent::save($entity, $old_destination_id_values);
  }

}
