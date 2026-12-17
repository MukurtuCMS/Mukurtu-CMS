<?php

declare(strict_types=1);

namespace Drupal\Tests\mukurtu_import\Kernel;

use Drupal\Core\Form\FormState;
use Drupal\field\Entity\FieldConfig;
use Drupal\field\Entity\FieldStorageConfig;
use Drupal\migrate\MigrateExecutable;
use Drupal\migrate\MigrateMessage;
use Drupal\mukurtu_import\Form\ImportFieldDescriptionListForm;
use Drupal\mukurtu_import\ImportBatchExecutable;
use Drupal\mukurtu_import\ParagraphParentAttacher;
use Drupal\node\Entity\Node;
use Drupal\node\NodeInterface;
use Drupal\paragraphs\Entity\Paragraph;
use Drupal\paragraphs\Entity\ParagraphsType;
use Drupal\paragraphs\ParagraphInterface;

/**
 * Tests how imports put paragraphs on items (#2975, #2977).
 *
 * - A paragraph sheet's Parent ID and Parent type add a paragraph to an
 *   existing item once every sheet has run. Paragraphs can't move.
 * - A row whose ID column names an item that doesn't exist fails, instead of
 *   creating an item with that ID.
 * - A content row can't list a paragraph that's already on another item.
 */
class ImportParagraphSnagsTest extends MukurtuImportTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['entity_reference_revisions', 'paragraphs'];

  /**
   * The parent columns, as the shipped paragraph templates map them.
   */
  protected const PARENT_MAPPING = [
    ['target' => 'parent_id', 'source' => 'Parent ID'],
    ['target' => 'parent_type', 'source' => 'Parent type'],
    ['target' => 'parent_field_name', 'source' => 'Parent field name'],
  ];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();

    $this->installEntitySchema('paragraphs_type');
    $this->installEntitySchema('paragraph');
    $this->installConfig(['entity_reference_revisions', 'paragraphs']);

    FieldStorageConfig::create([
      'field_name' => 'field_paragraph_text',
      'entity_type' => 'paragraph',
      'type' => 'string',
    ])->save();
    // A container paragraph holds simple ones, as a dictionary word entry
    // holds sample sentences. A single paragraph goes in a field that holds
    // only one, as knowledge keepers do.
    $types = [
      'simple_paragraph' => 'Simple Paragraph',
      'container_paragraph' => 'Container',
      'single_paragraph' => 'Single',
    ];
    foreach ($types as $bundle => $label) {
      ParagraphsType::create(['id' => $bundle, 'label' => $label])->save();
      FieldConfig::create([
        'field_name' => 'field_paragraph_text',
        'entity_type' => 'paragraph',
        'bundle' => $bundle,
        'label' => 'Simple Text',
      ])->save();
    }

    foreach (['field_paragraphs', 'field_other_paragraphs'] as $field_name) {
      $this->paragraphField('node', 'protocol_aware_content', $field_name, 'simple_paragraph');
    }
    $this->paragraphField('node', 'protocol_aware_content', 'field_containers', 'container_paragraph');
    $this->paragraphField('node', 'protocol_aware_content', 'field_single', 'single_paragraph', 1);
    $this->paragraphField('paragraph', 'container_paragraph', 'field_nested', 'simple_paragraph');
  }

  /**
   * Adds a field that holds one type of paragraph.
   */
  protected function paragraphField(string $entity_type, string $bundle, string $field_name, string $paragraph_type, int $cardinality = -1): void {
    FieldStorageConfig::create([
      'field_name' => $field_name,
      'entity_type' => $entity_type,
      'type' => 'entity_reference_revisions',
      'cardinality' => $cardinality,
      'settings' => ['target_type' => 'paragraph'],
    ])->save();
    FieldConfig::create([
      'field_name' => $field_name,
      'entity_type' => $entity_type,
      'bundle' => $bundle,
      'label' => $field_name,
      'settings' => [
        'handler' => 'default:paragraph',
        'handler_settings' => [
          'target_bundles' => [$paragraph_type => $paragraph_type],
          'negate' => FALSE,
        ],
      ],
    ])->save();
  }

  /**
   * Creates a paragraph.
   */
  protected function paragraph(string $text, string $bundle = 'simple_paragraph', array $values = []): ParagraphInterface {
    $paragraph = Paragraph::create(['type' => $bundle, 'field_paragraph_text' => $text] + $values);
    $paragraph->save();
    return $paragraph;
  }

  /**
   * Creates an item that lists the given paragraphs.
   */
  protected function item(string $title, array $paragraphs = [], array $values = []): NodeInterface {
    $node = Node::create($values + [
      'title' => $title,
      'type' => 'protocol_aware_content',
      'field_paragraphs' => $paragraphs,
      'status' => TRUE,
      'uid' => $this->currentUser->id(),
    ]);
    $node->setSharingSetting('any');
    $node->setProtocols([$this->protocol]);
    $node->save();
    return $node;
  }

  /**
   * Imports a paragraph sheet.
   */
  protected function importParagraphs(array $rows, array $mapping, string $bundle = 'simple_paragraph'): void {
    $this->importCsvFile($this->createCsvFile($rows), $mapping, 'paragraph', $bundle);
  }

  /**
   * Imports a paragraph sheet with Text and the parent columns.
   *
   * @param array $rows
   *   Data rows: text, parent ID, parent type, parent field name.
   * @param string $bundle
   *   The paragraph type.
   *
   * @return string
   *   The sheet's migration ID, which its paragraphs are recorded under.
   */
  protected function importWithParents(array $rows, string $bundle = 'simple_paragraph'): string {
    $header = ['Text', 'Parent ID', 'Parent type', 'Parent field name'];
    $mapping = array_merge([
      ['target' => 'field_paragraph_text', 'source' => 'Text'],
    ], self::PARENT_MAPPING);
    $this->importParagraphs(array_merge([$header], $rows), $mapping, $bundle);
    return $this->lastMigration->id();
  }

  /**
   * Adds the paragraphs recorded by a sheet, as the import's last step does.
   *
   * @return array
   *   The paragraphs that couldn't be added.
   */
  protected function attach(string $migration_id): array {
    return $this->container->get('mukurtu_import.paragraph_parent_attacher')->attachDeferred($migration_id, 'Imported', $this->container->get('current_user'));
  }

  /**
   * Gets paragraph IDs by text.
   *
   * @return int[]
   *   The IDs, oldest first.
   */
  protected function idsByText(string $text): array {
    $ids = $this->entityTypeManager->getStorage('paragraph')->getQuery()->accessCheck(FALSE)->condition('field_paragraph_text', $text)->sort('id')->execute();
    return array_map('intval', array_values($ids));
  }

  /**
   * Counts an item's revisions.
   */
  protected function revisionCount(NodeInterface $node): int {
    return (int) $this->entityTypeManager->getStorage('node')->getQuery()->accessCheck(FALSE)->allRevisions()->condition('nid', $node->id())->count()->execute();
  }

  /**
   * Imports a content sheet.
   */
  protected function importItems(array $rows, array $mapping): void {
    $this->importCsvFile($this->createCsvFile($rows), $mapping);
  }

  /**
   * Gets the last import's row messages.
   *
   * @return string[]
   *   The messages.
   */
  protected function messages(): array {
    return array_values(array_map(fn ($message) => (string) $message->message, iterator_to_array($this->lastMigration->getIdMap()->getMessages())));
  }

  /**
   * Reloads an entity, bypassing the static cache.
   */
  protected function reload(string $entity_type_id, int|string $id): mixed {
    $storage = $this->entityTypeManager->getStorage($entity_type_id);
    $storage->resetCache([$id]);
    return $storage->load($id);
  }

  /**
   * Gets the paragraph IDs a field on an item lists.
   *
   * @return int[]
   *   The paragraph IDs, in field order.
   */
  protected function listed(NodeInterface $node, string $field_name = 'field_paragraphs'): array {
    return array_map('intval', array_column($this->reload('node', $node->id())->get($field_name)->getValue(), 'target_id'));
  }

  /**
   * Gets a paragraph's recorded parent.
   *
   * @return array
   *   Parent type, ID and field name.
   */
  protected function parentOf(int|string $paragraph_id): array {
    $paragraph = $this->reload('paragraph', $paragraph_id);
    return [
      $paragraph->get('parent_type')->value,
      $paragraph->get('parent_id')->value,
      $paragraph->get('parent_field_name')->value,
    ];
  }

  /**
   * Parent ID adds new paragraphs to the end of an existing item's list.
   *
   * By ID or UUID, with or without Parent field name, in row order, and with
   * one new revision of the item however many it gets.
   */
  public function testParentIdAddsNewParagraphs(): void {
    $existing = $this->paragraph('Existing');
    $item = $this->item('Item', [$existing]);
    $revisions = $this->revisionCount($item);

    $migration_id = $this->importWithParents([
      // The test item type has two fields for this paragraph type, so rows
      // name the field. A blank name is tested where there's only one.
      ['First', $item->id(), 'node', 'field_paragraphs'],
      ['No parent', '', '', ''],
      ['Second', $item->uuid(), 'node', 'field_paragraphs'],
    ]);
    $this->assertSame([], $this->messages());
    // Nothing is added until the import's last step.
    $this->assertSame([(int) $existing->id()], $this->listed($item));

    $this->assertSame([], $this->attach($migration_id));
    [$first] = $this->idsByText('First');
    [$second] = $this->idsByText('Second');
    $this->assertSame([(int) $existing->id(), $first, $second], $this->listed($item));
    $this->assertSame(['node', (string) $item->id(), 'field_paragraphs'], $this->parentOf($first));
    $this->assertSame(['node', (string) $item->id(), 'field_paragraphs'], $this->parentOf($second));
    $this->assertSame([NULL, NULL, NULL], $this->parentOf($this->idsByText('No parent')[0]));
    $this->assertSame($revisions + 1, $this->revisionCount($item));
    $this->assertSame('Imported', $this->reload('node', $item->id())->getRevisionLogMessage());

    // Parent field name picks between fields that take the same type.
    $migration_id = $this->importWithParents([['Other', $item->id(), 'node', 'field_other_paragraphs']]);
    $this->attach($migration_id);
    $this->assertSame($this->idsByText('Other'), $this->listed($item, 'field_other_paragraphs'));
  }

  /**
   * Each problem with the parent fails the row with its own message.
   */
  public function testParentProblemsFailRow(): void {
    $item = $this->item('Item');
    $free = $this->paragraph('Free');

    $this->importWithParents([
      ['Only ID', $item->id(), '', ''],
      ['Only type', '', 'node', ''],
      ['Bad type', $item->id(), 'user', ''],
      ['Missing', '99999', 'node', ''],
      ['Missing UUID', '1b4e28ba-2fa1-11d2-883f-0016d3cca427', 'node', ''],
      ['No field', $free->id(), 'paragraph', ''],
      ['Wrong field', $item->id(), 'node', 'field_containers'],
    ]);

    $this->assertSame([
      'Fill in both Parent ID and Parent type, or leave both blank.',
      'Fill in both Parent ID and Parent type, or leave both blank.',
      'Parent type "user" can\'t have paragraphs. Use "node" for a content item, or "paragraph" for a dictionary word entry.',
      'No content item matches the Parent ID "99999". Check that the ID or UUID is correct.',
      'No content item matches the Parent ID "1b4e28ba-2fa1-11d2-883f-0016d3cca427". Check that the ID or UUID is correct.',
      '"Simple Paragraph ' . $free->id() . '" can\'t have Simple Paragraph paragraphs.',
      'Parent field name "field_containers" doesn\'t match. Leave it blank, or use "field_other_paragraphs".',
    ], $this->messages());
    // No row saved a paragraph.
    $this->assertSame([(int) $free->id()], array_map('intval', array_values($this->entityTypeManager->getStorage('paragraph')->getQuery()->accessCheck(FALSE)->execute())));
  }

  /**
   * An existing paragraph can't move, but one on no item can be added.
   */
  public function testExistingParagraphs(): void {
    $attached = $this->paragraph('Attached');
    $item = $this->item('Item', [$attached]);
    $other = $this->item('Other item');
    $free = $this->paragraph('Free');
    $revisions = $this->revisionCount($item);
    $mapping = array_merge([
      ['target' => 'id', 'source' => 'ID'],
      ['target' => 'field_paragraph_text', 'source' => 'Text'],
    ], self::PARENT_MAPPING);

    $this->importParagraphs([
      ['ID', 'Text', 'Parent ID', 'Parent type', 'Parent field name'],
      [$attached->id(), 'Same parent', $item->id(), 'node', 'field_paragraphs'],
      [$attached->id(), 'Moved', $other->id(), 'node', 'field_paragraphs'],
      [$free->id(), 'Free, now added', $other->id(), 'node', 'field_paragraphs'],
    ], $mapping);
    $this->assertSame([sprintf('Paragraph "%s" is already on another item. To put this content on a different item, import it as a new paragraph.', $attached->id())], $this->messages());
    $this->assertSame([], $this->attach($this->lastMigration->id()));

    $this->assertSame('Same parent', $this->reload('paragraph', $attached->id())->get('field_paragraph_text')->value);
    // Updating a paragraph keeps the parent it has.
    $this->assertSame(['node', (string) $item->id(), 'field_paragraphs'], $this->parentOf($attached->id()));
    $this->assertSame([(int) $attached->id()], $this->listed($item));
    $this->assertSame($revisions, $this->revisionCount($item));
    $this->assertSame([(int) $free->id()], $this->listed($other));
  }

  /**
   * A field that holds one paragraph can't take a second.
   */
  public function testFullSingleParagraphFieldFailsRow(): void {
    $single = $this->paragraph('Already there', 'single_paragraph');
    $full = $this->item('Full', [], ['field_single' => [$single]]);
    $empty = $this->item('Empty');

    $migration_id = $this->importWithParents([
      ['Second', $full->id(), 'node', ''],
      ['First', $empty->id(), 'node', ''],
    ], 'single_paragraph');
    $this->assertSame(['"Full" already has a Single paragraph, and it can have only one. To replace it, use the item\'s own sheet.'], $this->messages());
    $this->attach($migration_id);
    $this->assertSame([(int) $single->id()], $this->listed($full, 'field_single'));
    $this->assertSame($this->idsByText('First'), $this->listed($empty, 'field_single'));
    $this->assertSame([], $this->idsByText('Second'));
  }

  /**
   * Adding a paragraph to an item needs permission to edit the item.
   */
  public function testParentNeedsEditAccess(): void {
    $item = $this->item('Not theirs');
    $outsider = $this->createUser();
    $this->community->addMember($outsider);
    $this->protocol->addMember($outsider);
    $this->setCurrentUser($outsider);

    $this->importWithParents([['Added', $item->id(), 'node', '']]);
    $this->assertSame(['You can\'t edit "Not theirs", so this paragraph can\'t be added to it.'], $this->messages());
    $this->assertSame([], $this->idsByText('Added'));
  }

  /**
   * An item sheet in the same import doesn't undo an added paragraph.
   *
   * Paragraph sheets run first, and the item sheet's column replaces the
   * item's list, so the paragraph is added after both.
   */
  public function testItemSheetInSameImportKeepsAddedParagraph(): void {
    $old = $this->paragraph('Old');
    $kept = $this->paragraph('Kept');
    $item = $this->item('Item', [$old]);

    $migration_id = $this->importWithParents([['Added', $item->id(), 'node', 'field_paragraphs']]);
    [$added] = $this->idsByText('Added');
    $this->importItems([['nid', 'Paragraphs'], [$item->id(), "{$kept->id()};$added"]], [
      ['target' => 'nid', 'source' => 'nid'],
      ['target' => 'field_paragraphs', 'source' => 'Paragraphs'],
    ]);
    $this->assertSame([], $this->messages());
    // The item sheet already lists it, so it isn't added twice.
    $this->assertSame([], $this->attach($migration_id));
    $this->assertSame([(int) $kept->id(), $added], $this->listed($item));

    // An item sheet that leaves it out doesn't remove it either.
    $migration_id = $this->importWithParents([['Added later', $item->id(), 'node', 'field_paragraphs']]);
    $this->importItems([['nid', 'Paragraphs'], [$item->id(), (string) $kept->id()]], [
      ['target' => 'nid', 'source' => 'nid'],
      ['target' => 'field_paragraphs', 'source' => 'Paragraphs'],
    ]);
    $this->attach($migration_id);
    $this->assertSame([(int) $kept->id(), ...$this->idsByText('Added later')], $this->listed($item));
  }

  /**
   * A paragraph can be added to a paragraph, such as a word entry.
   *
   * The item the parent is on is saved, so it points at the parent's new
   * revision.
   */
  public function testParagraphParent(): void {
    $container = $this->paragraph('Container', 'container_paragraph');
    $item = $this->item('Item', [], ['field_containers' => [$container]]);

    $migration_id = $this->importWithParents([['Nested', $container->uuid(), 'paragraph', '']]);
    $this->assertSame([], $this->messages());
    $this->assertSame([], $this->attach($migration_id));

    $container = $this->reload('paragraph', $container->id());
    $this->assertSame($this->idsByText('Nested'), array_map('intval', array_column($container->get('field_nested')->getValue(), 'target_id')));
    $this->assertSame(['paragraph', (string) $container->id(), 'field_nested'], $this->parentOf($this->idsByText('Nested')[0]));
    $this->assertSame((int) $container->getRevisionId(), (int) $this->reload('node', $item->id())->get('field_containers')->target_revision_id);
  }

  /**
   * A paragraph that can't be added at the end fails its own row.
   *
   * The new paragraph is deleted, so it isn't left on no item.
   */
  public function testLateFailureIsReportedOnItsRow(): void {
    $item = $this->item('Item');
    $migration_id = $this->importWithParents([['Orphan', $item->id(), 'node', '']]);
    [$orphan] = $this->idsByText('Orphan');
    $item->delete();

    // The wizard records a sheet's paragraphs under its import ID, and the
    // test helper under the migration ID. Move them across.
    $import_id = 'import_' . $this->randomMachineName();
    $key_value = $this->container->get('keyvalue.expirable');
    $records = $key_value->get(ParagraphParentAttacher::COLLECTION . $migration_id)->getAll();
    $this->assertNotEmpty($records);
    $key_value->get(ParagraphParentAttacher::COLLECTION . $import_id)->setMultipleWithExpire($records, 60);

    $context = [
      'results' => [
        $migration_id => [
          '@numitems' => 1,
          '@created' => 1,
          '@updated' => 0,
          '@failures' => 0,
          'messages' => [],
          'row_details' => [
            ['status' => 'created', 'entity_type_id' => 'paragraph', 'entity_id' => (string) $orphan],
          ],
        ],
      ],
    ];
    ImportBatchExecutable::batchAttachParagraphs($import_id, 'Imported', $context);

    $result = $context['results'][$migration_id];
    $this->assertSame(1, $result['@failures']);
    $this->assertSame(0, $result['@created']);
    $this->assertSame([], $result['row_details']);
    $this->assertSame('No content item matches the Parent ID "' . $item->id() . '". Check that the ID or UUID is correct.', $result['messages'][0]->message);
    // The data row after the header row.
    $this->assertSame(1, $result['messages'][0]->src__record_number);
    $this->assertNull($this->reload('paragraph', $orphan));
  }

  /**
   * An ID that doesn't exist fails the row instead of creating an item.
   */
  public function testUnknownIdFailsRow(): void {
    $this->importParagraphs([['ID', 'Text'], ['50', 'Made-up ID'], ['', 'Blank ID']], [
      ['target' => 'id', 'source' => 'ID'],
      ['target' => 'field_paragraph_text', 'source' => 'Text'],
    ]);
    $this->assertSame(['No Paragraph matches the ID "50". Check that the ID is correct, or leave it blank to add a new Paragraph.'], $this->messages());
    $this->assertNull($this->reload('paragraph', 50));
    $this->assertCount(1, $this->entityTypeManager->getStorage('paragraph')->loadByProperties(['field_paragraph_text' => 'Blank ID']));

    $this->importItems([['nid', 'Title', 'Protocols', 'Sharing'], ['9001', 'Made-up nid', $this->protocol->id(), 'any']], [
      ['target' => 'nid', 'source' => 'nid'],
      ['target' => 'title', 'source' => 'Title'],
      ['target' => 'field_cultural_protocols/protocols', 'source' => 'Protocols'],
      ['target' => 'field_cultural_protocols/sharing_setting', 'source' => 'Sharing'],
    ]);
    $this->assertSame(['No content item matches the ID "9001". Check that the ID is correct, or leave it blank to add a new content item.'], $this->messages());
    $this->assertNull($this->reload('node', 9001));
  }

  /**
   * Migrations other than CSV imports can still create items with set IDs.
   *
   * The site migration shares this destination and keeps v3 IDs.
   */
  public function testNonCsvMigrationKeepsSetIds(): void {
    $migration = $this->container->get('plugin.manager.migration')->createStubMigration([
      'id' => 'set_id_paragraphs',
      'source' => [
        'plugin' => 'embedded_data',
        // The destination reads IDs as strings, as a CSV source gives them.
        'data_rows' => [['id' => '77', 'text' => 'Kept ID']],
        'ids' => ['id' => ['type' => 'string']],
      ],
      'process' => [
        'id' => 'id',
        'field_paragraph_text' => 'text',
        'type' => ['plugin' => 'default_value', 'default_value' => 'simple_paragraph'],
      ],
      'destination' => ['plugin' => 'entity:paragraph'],
    ]);
    (new MigrateExecutable($migration, new MigrateMessage()))->import();

    $this->assertSame('Kept ID', $this->reload('paragraph', 77)?->get('field_paragraph_text')->value);
  }

  /**
   * A paragraph already on another item can't be listed on a second one.
   */
  public function testParagraphOnAnotherItemFailsRow(): void {
    $shared = $this->paragraph('On item A');
    $item_a = $this->item('Item A', [$shared]);
    $item_b = $this->item('Item B');
    $message = sprintf('Paragraph "%s" is already on another item, and a paragraph can only be on one. To reuse its content, import it as a new paragraph.', $shared->id());
    $mapping = [
      ['target' => 'nid', 'source' => 'nid'],
      ['target' => 'field_paragraphs', 'source' => 'Paragraphs'],
    ];

    // An existing item, by the paragraph's ID or UUID.
    foreach ([$shared->id(), $shared->uuid()] as $cell) {
      $this->importItems([['nid', 'Paragraphs'], [$item_b->id(), $cell]], $mapping);
      $this->assertSame([$message], $this->messages());
      $this->assertSame([], $this->listed($item_b));
    }

    // A new item.
    $this->importItems([
      ['Title', 'Protocols', 'Sharing', 'Paragraphs'],
      ['Item C', $this->protocol->id(), 'any', $shared->id()],
    ], [
      ['target' => 'title', 'source' => 'Title'],
      ['target' => 'field_cultural_protocols/protocols', 'source' => 'Protocols'],
      ['target' => 'field_cultural_protocols/sharing_setting', 'source' => 'Sharing'],
      ['target' => 'field_paragraphs', 'source' => 'Paragraphs'],
    ]);
    $this->assertSame([$message], $this->messages());
    $this->assertEmpty($this->entityTypeManager->getStorage('node')->loadByProperties(['title' => 'Item C']));

    // Another field on the same item.
    $this->importItems([['nid', 'Other'], [$item_a->id(), $shared->id()]], [
      ['target' => 'nid', 'source' => 'nid'],
      ['target' => 'field_other_paragraphs', 'source' => 'Other'],
    ]);
    $this->assertSame([$message], $this->messages());
    $this->assertSame([], $this->listed($item_a, 'field_other_paragraphs'));

    $this->assertSame([(int) $shared->id()], $this->listed($item_a));
  }

  /**
   * An item can keep its own paragraphs and take free ones.
   */
  public function testOwnAndFreeParagraphsImport(): void {
    $own = $this->paragraph('Own');
    $item = $this->item('Item', [$own]);
    $unattached = $this->paragraph('Never attached');

    // A paragraph that was removed from its item is free again, though it
    // still records that item as its parent.
    $removed = $this->paragraph('Removed');
    $old_item = $this->item('Old item', [$removed]);
    $old_item->set('field_paragraphs', [])->save();
    $this->assertSame('node', $this->parentOf($removed->id())[0]);

    $this->importItems([['nid', 'Paragraphs'], [$item->id(), "{$own->id()};{$unattached->id()};{$removed->uuid()}"]], [
      ['target' => 'nid', 'source' => 'nid'],
      ['target' => 'field_paragraphs', 'source' => 'Paragraphs'],
    ]);

    $this->assertSame([], $this->messages());
    $this->assertSame([(int) $own->id(), (int) $unattached->id(), (int) $removed->id()], $this->listed($item));
  }

  /**
   * An item that already shares a paragraph can still be re-imported.
   *
   * Imports before #2975 could leave one paragraph on two items. Listing it
   * again on an item that already has it adds nothing, so it isn't blocked.
   */
  public function testAlreadySharedParagraphIsGrandfathered(): void {
    $shared = $this->paragraph('Shared');
    $item_a = $this->item('Item A', [$shared]);
    // Item B takes it too, as an old import could, and becomes its parent.
    $item_b = $this->item('Item B', [$shared]);
    $this->assertSame(['node', (string) $item_b->id(), 'field_paragraphs'], $this->parentOf($shared->id()));

    $this->importItems([['nid', 'Title', 'Paragraphs'], [$item_a->id(), 'Item A edited', $shared->id()]], [
      ['target' => 'nid', 'source' => 'nid'],
      ['target' => 'title', 'source' => 'Title'],
      ['target' => 'field_paragraphs', 'source' => 'Paragraphs'],
    ]);

    $this->assertSame([], $this->messages());
    $this->assertSame('Item A edited', $this->reload('node', $item_a->id())->label());
    $this->assertSame([(int) $shared->id()], $this->listed($item_a));
  }

  /**
   * The field reference page explains how paragraphs attach.
   */
  public function testParentColumnDescriptions(): void {
    $form = ImportFieldDescriptionListForm::create($this->container)->buildForm([], new FormState(), 'paragraph', 'simple_paragraph');
    $options = ($form['table_required']['#options'] ?? []) + ($form['table_optional']['#options'] ?? []);
    $expected = [
      'parent_id' => [
        "The ID or UUID of the item this paragraph is on. Fill it in on a new paragraph to add it to the end of that item's paragraphs. The item must already exist.",
        'An ID or UUID.',
      ],
      'parent_type' => [
        'The type of the item this paragraph is on: "node" for a content item, or "paragraph" for a dictionary word entry. Required when Parent ID is filled in.',
        'node or paragraph.',
      ],
      'parent_field_name' => [
        "The item's field this paragraph is in. Optional on import: it's worked out from the paragraph type.",
        "Optional. A field's machine name, such as field_sample_sentences.",
      ],
    ];
    foreach ($expected as $field_name => [$description, $format]) {
      $this->assertArrayHasKey($field_name, $options);
      $this->assertSame($description, (string) $options[$field_name]['description']);
      $this->assertSame($format, (string) $options[$field_name]['format']);
    }
    $this->assertStringContainsString('To add new paragraphs to existing items, fill in Parent ID and Parent type.', (string) $form['paragraph_note']['#markup']);

    // Only paragraph pages get the note.
    $form = ImportFieldDescriptionListForm::create($this->container)->buildForm([], new FormState(), 'node', 'protocol_aware_content');
    $this->assertArrayNotHasKey('paragraph_note', $form);

    // An item's paragraph column explains that it replaces the list.
    $options = ($form['table_required']['#options'] ?? []) + ($form['table_optional']['#options'] ?? []);
    $this->assertStringContainsString('This replaces the item\'s paragraphs', (string) $options['field_paragraphs']['format']);
  }

}
