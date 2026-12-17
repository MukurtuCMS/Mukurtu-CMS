<?php

declare(strict_types=1);

namespace Drupal\Tests\mukurtu_import\Kernel;

use Drupal\Core\Form\FormState;
use Drupal\field\Entity\FieldConfig;
use Drupal\field\Entity\FieldStorageConfig;
use Drupal\migrate\MigrateExecutable;
use Drupal\migrate\MigrateMessage;
use Drupal\mukurtu_import\Form\ImportFieldDescriptionListForm;
use Drupal\node\Entity\Node;
use Drupal\node\NodeInterface;
use Drupal\paragraphs\Entity\Paragraph;
use Drupal\paragraphs\Entity\ParagraphsType;
use Drupal\paragraphs\ParagraphInterface;

/**
 * Tests the paragraph import fixes from #2975.
 *
 * - A paragraph sheet's Parent ID, Parent type and Parent field name columns
 *   are export only: imports ignore them.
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

    ParagraphsType::create(['id' => 'simple_paragraph', 'label' => 'Simple Paragraph'])->save();
    FieldStorageConfig::create([
      'field_name' => 'field_paragraph_text',
      'entity_type' => 'paragraph',
      'type' => 'string',
    ])->save();
    FieldConfig::create([
      'field_name' => 'field_paragraph_text',
      'entity_type' => 'paragraph',
      'bundle' => 'simple_paragraph',
      'label' => 'Simple Text',
    ])->save();

    foreach (['field_paragraphs', 'field_other_paragraphs'] as $field_name) {
      FieldStorageConfig::create([
        'field_name' => $field_name,
        'entity_type' => 'node',
        'type' => 'entity_reference_revisions',
        'cardinality' => -1,
        'settings' => ['target_type' => 'paragraph'],
      ])->save();
      FieldConfig::create([
        'field_name' => $field_name,
        'entity_type' => 'node',
        'bundle' => 'protocol_aware_content',
        'label' => $field_name,
        'settings' => [
          'handler' => 'default:paragraph',
          'handler_settings' => [
            'target_bundles' => ['simple_paragraph' => 'simple_paragraph'],
            'negate' => FALSE,
          ],
        ],
      ])->save();
    }
  }

  /**
   * Creates a paragraph.
   */
  protected function paragraph(string $text): ParagraphInterface {
    $paragraph = Paragraph::create(['type' => 'simple_paragraph', 'field_paragraph_text' => $text]);
    $paragraph->save();
    return $paragraph;
  }

  /**
   * Creates an item that lists the given paragraphs.
   */
  protected function item(string $title, array $paragraphs = []): NodeInterface {
    $node = Node::create([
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
  protected function importParagraphs(array $rows, array $mapping): void {
    $this->importCsvFile($this->createCsvFile($rows), $mapping, 'paragraph', 'simple_paragraph');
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
   * The parent columns don't attach a new paragraph or record a parent.
   */
  public function testParentColumnsIgnoredOnNewParagraph(): void {
    $item = $this->item('Item');

    $this->importParagraphs([
      ['Text', 'Parent ID', 'Parent type', 'Parent field name'],
      ['Valid parent', $item->id(), 'node', 'field_paragraphs'],
      ['Missing parent', '99999', 'node', 'field_paragraphs'],
    ], array_merge([['target' => 'field_paragraph_text', 'source' => 'Text']], self::PARENT_MAPPING));

    $this->assertSame([], $this->messages());
    $ids = $this->entityTypeManager->getStorage('paragraph')->getQuery()->accessCheck(FALSE)->execute();
    $this->assertCount(2, $ids);
    foreach ($ids as $id) {
      $this->assertSame([NULL, NULL, NULL], $this->parentOf($id));
    }
    $this->assertSame([], $this->listed($item));
  }

  /**
   * The parent columns can't change an attached paragraph's parent.
   */
  public function testParentColumnsIgnoredOnUpdate(): void {
    $paragraph = $this->paragraph('Attached');
    $item = $this->item('Item', [$paragraph]);
    $before = $this->parentOf($paragraph->id());
    $this->assertSame(['node', (string) $item->id(), 'field_paragraphs'], $before);

    $this->importParagraphs([
      ['ID', 'Text', 'Parent ID', 'Parent type', 'Parent field name'],
      [$paragraph->id(), 'Edited', '99999', 'node', 'field_other_paragraphs'],
    ], array_merge([
      ['target' => 'id', 'source' => 'ID'],
      ['target' => 'field_paragraph_text', 'source' => 'Text'],
    ], self::PARENT_MAPPING));

    $this->assertSame([], $this->messages());
    $this->assertSame('Edited', $this->reload('paragraph', $paragraph->id())->get('field_paragraph_text')->value);
    $this->assertSame($before, $this->parentOf($paragraph->id()));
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
    foreach (['parent_id', 'parent_type', 'parent_field_name'] as $field_name) {
      $this->assertArrayHasKey($field_name, $options);
      $this->assertSame("Export only. Shows which item this paragraph is on. It's ignored on import: to add a paragraph to an item, list it in that item's own paragraph column.", (string) $options[$field_name]['description']);
      $this->assertSame('Ignored on import.', (string) $options[$field_name]['format']);
    }
    $this->assertStringContainsString('give each new paragraph a UUID here', (string) $form['paragraph_note']['#markup']);

    // Only paragraph pages get the note.
    $form = ImportFieldDescriptionListForm::create($this->container)->buildForm([], new FormState(), 'node', 'protocol_aware_content');
    $this->assertArrayNotHasKey('paragraph_note', $form);

    // An item's paragraph column explains that it replaces the list.
    $options = ($form['table_required']['#options'] ?? []) + ($form['table_optional']['#options'] ?? []);
    $this->assertStringContainsString('This replaces the item\'s paragraphs', (string) $options['field_paragraphs']['format']);
  }

}
