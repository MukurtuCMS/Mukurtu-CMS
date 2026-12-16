<?php

declare(strict_types=1);

namespace Drupal\mukurtu_import;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\Component\Uuid\Uuid;
use Drupal\Core\Entity\ContentEntityInterface;
use Drupal\Core\Entity\EntityChangedInterface;
use Drupal\Core\Entity\EntityRepositoryInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Entity\RevisionLogInterface;
use Drupal\Core\Field\FieldDefinitionInterface;
use Drupal\Core\Field\FieldStorageDefinitionInterface;
use Drupal\Core\KeyValueStore\KeyValueExpirableFactoryInterface;
use Drupal\Core\KeyValueStore\KeyValueStoreExpirableInterface;
use Drupal\Core\Logger\LoggerChannelFactoryInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\Core\StringTranslation\StringTranslationTrait;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\Core\Utility\Error;
use Drupal\migrate\MigrateException;
use Drupal\paragraphs\ParagraphInterface;

/**
 * Adds imported paragraphs to the items their Parent ID names (#2977).
 *
 * A paragraph sheet row with a Parent ID and Parent type is checked against
 * its parent when the row imports, so a problem fails that row. The paragraph
 * is added to the parent only once every sheet in the import has run.
 * Paragraph sheets run before item sheets, and an item sheet's paragraph
 * column replaces the item's whole list, so adding it any earlier could be
 * undone by the item sheet. Adding them last also lets each parent be saved
 * once, with one new revision, however many paragraphs it gets.
 *
 * @see \Drupal\mukurtu_import\Plugin\migrate\destination\ProtocolAwareEntityContent::import()
 * @see \Drupal\mukurtu_import\ImportBatchExecutable::batchAttachParagraphs()
 */
class ParagraphParentAttacher {

  use StringTranslationTrait;

  /**
   * Prefix of the key-value collection of paragraphs still to add.
   *
   * Each import gets its own collection, with one entry per paragraph.
   */
  const COLLECTION = 'mukurtu_import.deferred_paragraph_parents.';

  /**
   * How long an unfinished import's records are kept, in seconds.
   */
  const EXPIRE = 86400;

  /**
   * Parent types that can have paragraphs, as Parent type spells them.
   */
  const PARENT_TYPES = ['node', 'paragraph'];

  public function __construct(
    protected EntityTypeManagerInterface $entityTypeManager,
    protected EntityRepositoryInterface $entityRepository,
    protected KeyValueExpirableFactoryInterface $keyValueExpirable,
    protected TimeInterface $time,
    protected LoggerChannelFactoryInterface $loggerFactory,
    protected ImportMessageLanguage $messageLanguage,
  ) {}

  /**
   * Checks a paragraph row's parent columns before the paragraph is saved.
   *
   * @param \Drupal\paragraphs\ParagraphInterface $paragraph
   *   The row's paragraph, not yet saved.
   * @param string $parent_id
   *   The Parent ID cell: an ID or UUID.
   * @param string $parent_type
   *   The Parent type cell.
   * @param string $field_name
   *   The Parent field name cell, which may be blank.
   * @param \Drupal\Core\Session\AccountInterface|null $account
   *   The account that must be able to edit the parent, or NULL to skip the
   *   access check.
   *
   * @return array|null
   *   The attachment to record with record() once the paragraph is saved,
   *   with keys parent_type, parent_id and field_name. NULL when there is
   *   nothing to do: the parent columns are blank, or the parent already
   *   lists the paragraph.
   *
   * @throws \Drupal\migrate\MigrateException
   *   When the paragraph can't be added to the parent.
   */
  public function check(ParagraphInterface $paragraph, string $parent_id, string $parent_type, string $field_name, ?AccountInterface $account): ?array {
    $parent_id = trim($parent_id);
    $parent_type = trim($parent_type);
    $field_name = trim($field_name);
    if ($parent_id === '' && $parent_type === '') {
      return NULL;
    }
    if ($parent_id === '' || $parent_type === '') {
      throw $this->error($this->t('Fill in both Parent ID and Parent type, or leave both blank.'));
    }
    if (!in_array($parent_type, self::PARENT_TYPES, TRUE)) {
      throw $this->error($this->t('Parent type "@type" can\'t have paragraphs. Use "node" for a content item, or "paragraph" for a dictionary word entry.', ['@type' => $parent_type]));
    }

    $parent = $this->loadParent($parent_type, $parent_id);
    if (!$parent) {
      throw $this->error($this->notFound($parent_type, $parent_id));
    }

    $fields = $this->findFields($parent, $paragraph->bundle());
    if (!$fields) {
      throw $this->error($this->t('"@parent" can\'t have @paragraph_type paragraphs.', [
        '@parent' => $this->label($parent),
        '@paragraph_type' => $this->paragraphTypeLabel($paragraph->bundle()),
      ]));
    }
    if ($field_name !== '' && !isset($fields[$field_name])) {
      throw $this->error($this->t('Parent field name "@name" doesn\'t match. Leave it blank, or use "@expected".', [
        '@name' => $field_name,
        '@expected' => array_key_first($fields),
      ]));
    }
    $field = $field_name !== '' ? $fields[$field_name] : reset($fields);

    // An existing paragraph is only checked against a parent: it can't move.
    if (!$paragraph->isNew()) {
      $current = $this->currentParent($paragraph);
      if ($current && ($current->getEntityTypeId() !== $parent->getEntityTypeId() || (string) $current->id() !== (string) $parent->id())) {
        throw $this->error($this->t('Paragraph "@id" is already on another item. To put this content on a different item, import it as a new paragraph.', ['@id' => $paragraph->id()]));
      }
      if ($this->lists($parent, $field->getName(), $paragraph)) {
        return NULL;
      }
    }

    if ($account && !$parent->access('update', $account)) {
      throw $this->error($this->t('You can\'t edit "@parent", so this paragraph can\'t be added to it.', ['@parent' => $this->label($parent)]));
    }
    $this->assertRoom($parent, $field, $paragraph->bundle());

    return [
      'parent_type' => $parent->getEntityTypeId(),
      'parent_id' => (string) $parent->id(),
      'field_name' => $field->getName(),
    ];
  }

  /**
   * Records a saved paragraph to add to its parent at the end of the import.
   *
   * @param string $key
   *   The import this paragraph is part of.
   * @param \Drupal\paragraphs\ParagraphInterface $paragraph
   *   The saved paragraph.
   * @param array $attachment
   *   From check().
   * @param bool $was_new
   *   Whether the row created the paragraph.
   * @param string $migration_id
   *   The migration of the paragraph's sheet, for its row messages.
   * @param int|null $record_number
   *   The row's record number in that sheet.
   */
  public function record(string $key, ParagraphInterface $paragraph, array $attachment, bool $was_new, string $migration_id, ?int $record_number): void {
    $this->store($key)->setWithExpire((string) $paragraph->id(), $attachment + [
      'paragraph_id' => (string) $paragraph->id(),
      'was_new' => $was_new,
      'migration_id' => $migration_id,
      'record_number' => $record_number,
    ], self::EXPIRE);
  }

  /**
   * Adds every recorded paragraph to its parent, one save per parent.
   *
   * @param string $key
   *   The import the paragraphs were recorded under.
   * @param string $revision_message
   *   The import's revision log message.
   * @param \Drupal\Core\Session\AccountInterface $account
   *   The account saving the parents.
   *
   * @return array
   *   The paragraphs that couldn't be added, each with keys paragraph_id,
   *   was_new, migration_id, record_number and message. A new paragraph that
   *   couldn't be added has been deleted, so it isn't left on no item.
   */
  public function attachDeferred(string $key, string $revision_message, AccountInterface $account): array {
    $store = $this->store($key);
    $records = $store->getAll();
    $store->deleteAll();
    if (!$records) {
      return [];
    }

    // Group by the item that's saved. For a paragraph on a word entry, that's
    // the word the entry is on, so the word points at the entry's new
    // revision.
    $groups = [];
    $failures = [];
    foreach ($records as $record) {
      $parent = $this->loadParent($record['parent_type'], $record['parent_id']);
      if (!$parent) {
        $failures[] = $record + ['message' => $this->text($this->notFound($record['parent_type'], $record['parent_id']))];
        continue;
      }
      $root = $this->root($parent);
      $groups[$root->getEntityTypeId() . ':' . $root->id()][] = $record;
    }

    $paragraph_storage = $this->entityTypeManager->getStorage('paragraph');
    foreach ($groups as $group_key => $group) {
      [$root_type, $root_id] = explode(':', $group_key, 2);
      $root = $this->entityTypeManager->getStorage($root_type)->loadUnchanged($root_id);
      $added = [];
      foreach ($group as $record) {
        $paragraph = $paragraph_storage->loadUnchanged($record['paragraph_id']);
        $parent = $root instanceof ContentEntityInterface ? $this->findInRoot($root, $record['parent_type'], $record['parent_id']) : NULL;
        if (!$paragraph instanceof ParagraphInterface || !$parent) {
          $failures[] = $record + ['message' => $this->text($this->notFound($record['parent_type'], $record['parent_id']))];
          continue;
        }
        if ($this->lists($parent, $record['field_name'], $paragraph)) {
          continue;
        }
        // An item sheet in the same import may have filled a field that holds
        // only one paragraph since the row was checked.
        try {
          $this->assertRoom($parent, $parent->getFieldDefinition($record['field_name']), $paragraph->bundle());
        }
        catch (MigrateException $e) {
          $failures[] = $record + ['message' => $e->getMessage()];
          continue;
        }
        $parent->get($record['field_name'])->appendItem($paragraph);
        $added[] = $record;
      }
      if (!$added) {
        continue;
      }
      try {
        $this->saveRoot($root, $revision_message, $account);
      }
      catch (\Throwable $e) {
        Error::logException($this->loggerFactory->get('mukurtu_import'), $e);
        foreach ($added as $record) {
          $failures[] = $record + ['message' => $this->text($this->t('"@parent" couldn\'t be saved, so this paragraph wasn\'t added to it.', ['@parent' => $this->label($root)]))];
        }
      }
    }

    foreach ($failures as $failure) {
      if (!empty($failure['was_new']) && ($paragraph = $paragraph_storage->load($failure['paragraph_id']))) {
        $paragraph->delete();
      }
    }
    return $failures;
  }

  /**
   * Loads a parent by ID or UUID.
   */
  protected function loadParent(string $parent_type, string $value): ?ContentEntityInterface {
    $storage = $this->entityTypeManager->getStorage($parent_type);
    if (Uuid::isValid($value)) {
      $entities = $storage->loadByProperties(['uuid' => $value]);
      $entity = reset($entities);
    }
    else {
      $entity = ctype_digit($value) ? $storage->load($value) : NULL;
    }
    return $entity instanceof ContentEntityInterface ? $entity : NULL;
  }

  /**
   * Finds the parent's fields that hold paragraphs of a type.
   *
   * The shipped item types have at most one field for each paragraph type,
   * so Parent field name can be left blank. A site that adds a second one
   * names it there: left blank, the first of them is used.
   *
   * @return \Drupal\Core\Field\FieldDefinitionInterface[]
   *   The fields, keyed by name, in the item's field order.
   */
  protected function findFields(ContentEntityInterface $parent, string $bundle): array {
    $fields = [];
    foreach ($parent->getFieldDefinitions() as $field_name => $definition) {
      if ($definition->getType() !== 'entity_reference_revisions' || $definition->getSetting('target_type') !== 'paragraph') {
        continue;
      }
      $settings = $definition->getSetting('handler_settings') ?: [];
      $bundles = array_keys(array_filter($settings['target_bundles'] ?? []));
      $listed = in_array($bundle, $bundles, TRUE);
      $accepts = !empty($settings['negate']) ? !$listed : ($listed || !$bundles);
      if ($accepts) {
        $fields[$field_name] = $definition;
      }
    }
    return $fields;
  }

  /**
   * Fails when the field holds one paragraph and already has it.
   *
   * @throws \Drupal\migrate\MigrateException
   */
  protected function assertRoom(ContentEntityInterface $parent, FieldDefinitionInterface $field, string $bundle): void {
    $cardinality = $field->getFieldStorageDefinition()->getCardinality();
    if ($cardinality === FieldStorageDefinitionInterface::CARDINALITY_UNLIMITED || $parent->get($field->getName())->count() < $cardinality) {
      return;
    }
    throw $this->error($this->t('"@parent" already has a @paragraph_type paragraph, and it can have only one. To replace it, use the item\'s own sheet.', [
      '@parent' => $this->label($parent),
      '@paragraph_type' => $this->paragraphTypeLabel($bundle),
    ]));
  }

  /**
   * Returns the item a paragraph is on, if that item still lists it.
   */
  protected function currentParent(ParagraphInterface $paragraph): ?ContentEntityInterface {
    $parent = $paragraph->getParentEntity();
    $field_name = $paragraph->get('parent_field_name')->value;
    if (!$parent instanceof ContentEntityInterface || !$field_name || !$parent->hasField($field_name)) {
      return NULL;
    }
    return $this->lists($parent, $field_name, $paragraph) ? $parent : NULL;
  }

  /**
   * Returns whether a parent's field lists a paragraph, in any translation.
   */
  protected function lists(ContentEntityInterface $parent, string $field_name, ParagraphInterface $paragraph): bool {
    foreach (array_keys($parent->getTranslationLanguages()) as $langcode) {
      $ids = array_map('strval', array_column($parent->getTranslation($langcode)->get($field_name)->getValue(), 'target_id'));
      if (in_array((string) $paragraph->id(), $ids, TRUE)) {
        return TRUE;
      }
    }
    return FALSE;
  }

  /**
   * Returns the item that is saved to change a parent: its top-level item.
   */
  protected function root(ContentEntityInterface $parent): ContentEntityInterface {
    while ($parent instanceof ParagraphInterface && ($up = $this->currentParent($parent))) {
      $parent = $up;
    }
    return $parent;
  }

  /**
   * Finds a parent within a loaded top-level item.
   *
   * A paragraph parent is changed through the item it's on, so that saving
   * the item gives it a new revision the item points at.
   */
  protected function findInRoot(ContentEntityInterface $root, string $parent_type, string $parent_id): ?ContentEntityInterface {
    if ($root->getEntityTypeId() === $parent_type && (string) $root->id() === $parent_id) {
      return $root;
    }
    foreach ($root->getFieldDefinitions() as $field_name => $definition) {
      if ($definition->getType() !== 'entity_reference_revisions' || $definition->getSetting('target_type') !== 'paragraph') {
        continue;
      }
      foreach ($root->get($field_name) as $item) {
        if ($item->entity instanceof ParagraphInterface && ($found = $this->findInRoot($item->entity, $parent_type, $parent_id))) {
          // Saving the item saves a changed paragraph only when it's marked.
          $item->entity->setNeedsSave(TRUE);
          return $found;
        }
      }
    }
    return NULL;
  }

  /**
   * Saves a top-level item the way an imported row is saved.
   */
  protected function saveRoot(ContentEntityInterface $root, string $revision_message, AccountInterface $account): void {
    if ($root instanceof RevisionLogInterface) {
      $root->setRevisionUserId($account->id());
      $root->setNewRevision();
      $root->setRevisionLogMessage($revision_message);
    }
    if ($root instanceof EntityChangedInterface) {
      $root->setChangedTime($this->time->getCurrentTime());
    }
    $root->save();
  }

  /**
   * Builds the message for a Parent ID that matches nothing.
   */
  protected function notFound(string $parent_type, string $parent_id): TranslatableMarkup {
    return $this->t('No @type matches the Parent ID "@id". Check that the ID or UUID is correct.', [
      '@type' => $this->entityTypeManager->getDefinition($parent_type)->getSingularLabel(),
      '@id' => $parent_id,
    ]);
  }

  /**
   * Returns an entity's label in the current language context.
   *
   * A paragraph's own label describes where it is, or says it's orphaned,
   * so a paragraph is named by its type and ID instead.
   */
  protected function label(ContentEntityInterface $entity): string {
    if ($entity instanceof ParagraphInterface) {
      return (string) $this->t('@paragraph_type @id', [
        '@paragraph_type' => $this->paragraphTypeLabel($entity->bundle()),
        '@id' => $entity->id(),
      ]);
    }
    return (string) $this->entityRepository->getTranslationFromContext($entity)->label();
  }

  /**
   * Returns a paragraph type's label.
   */
  protected function paragraphTypeLabel(string $bundle): string {
    $type = $this->entityTypeManager->getStorage('paragraphs_type')->load($bundle);
    return $type ? (string) $type->label() : $bundle;
  }

  /**
   * Returns the key-value store for one import.
   */
  protected function store(string $key): KeyValueStoreExpirableInterface {
    return $this->keyValueExpirable->get(self::COLLECTION . $key);
  }

  /**
   * Converts a translated message to row message text.
   *
   * @see \Drupal\mukurtu_import\ImportMessageLanguage::render()
   */
  protected function text(TranslatableMarkup $message): string {
    return $this->messageLanguage->render($message);
  }

  /**
   * Builds a row error from a translated message.
   */
  protected function error(TranslatableMarkup $message): MigrateException {
    return new MigrateException($this->text($message));
  }

}
