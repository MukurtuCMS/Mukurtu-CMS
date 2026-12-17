<?php

declare(strict_types = 1);

namespace Drupal\Tests\mukurtu_import\Kernel;

use Drupal\field\Entity\FieldConfig;
use Drupal\field\Entity\FieldStorageConfig;
use Drupal\migrate\Plugin\MigrationInterface;
use Drupal\node\Entity\Node;
use Drupal\paragraphs\Entity\Paragraph;
use Drupal\paragraphs\Entity\ParagraphsType;


/**
 * Test the import of paragraph references.
 */
class ImportParagraphReferenceTest extends MukurtuImportTestBase {
  protected $node;
  protected $paragraphs;
  protected static $modules = ['entity_reference_revisions', 'paragraphs'];


  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();

    $this->installEntitySchema('paragraphs_type');
    $this->installEntitySchema('paragraph');
    $this->installConfig(['entity_reference_revisions', 'paragraphs']);

    $paragraph_type = ParagraphsType::create([
      'id' => 'simple_paragraph',
      'label' => 'Simple Paragraph',
      'description' => '',
    ]);
    $paragraph_type->save();

    // A paragraph type that field_paragraphs does not accept.
    ParagraphsType::create([
      'id' => 'other_paragraph',
      'label' => 'Other Paragraph',
      'description' => '',
    ])->save();

    $field_storage = FieldStorageConfig::create([
      'field_name' => 'field_paragraph_text',
      'entity_type' => 'paragraph',
      'type' => 'string',
    ]);
    $field_storage->save();

    $field = FieldConfig::create([
      'field_name' => 'field_paragraph_text',
      'entity_type' => 'paragraph',
      'bundle' => 'simple_paragraph',
      'label' => 'Simple Text',
      'settings' => [],
    ]);
    $field->save();

    $field_storage = FieldStorageConfig::create([
      'field_name' => 'field_paragraphs',
      'entity_type' => 'node',
      'type' => 'entity_reference_revisions',
      'cardinality' => -1,
      'settings' => [
        'target_type' => 'paragraph',
      ]
    ]);
    $field_storage->save();

    FieldConfig::create([
      'field_name' => 'field_paragraphs',
      'entity_type' => 'node',
      'bundle' => 'protocol_aware_content',
      'label' => 'Paragraphs',
      'settings' => [
        'handler' => 'default:paragraph',
        'handler_settings' => [
          'target_bundles' => [
            'simple_paragraph' => 'simple_paragraph',
          ],
          'negate' => FALSE,
          'target_bundles_drag_drop' => [
            'simple_paragraph' => [
              'enabled' => TRUE,
              'weight' => 0,
            ],
          ],
        ],
      ],
    ])->save();

    foreach (range(0, 2) as $i) {
      $paragraph = Paragraph::create([
        'field_paragraph_text' => "Sample Text $i",
        'type' => 'simple_paragraph',
      ]);
      $paragraph->save();
      $this->paragraphs[$i] = $paragraph;
    }

    $node = Node::create([
      'title' => 'Title',
      'type' => 'protocol_aware_content',
      'field_paragraphs' => [],
      'status' => TRUE,
      'uid' => $this->currentUser->id(),
    ]);
    $node->setSharingSetting('any');
    $node->setProtocols([$this->protocol]);
    $node->save();
    $this->node = $node;
  }

  /**
   * Testing importing paragraph references.
   */
  public function testParagraphReferenceImport() {
    $data = [
      ['nid', 'Paragraphs'],
      [$this->node->id(), "{$this->paragraphs[2]->id()};{$this->paragraphs[0]->uuid()}"],
    ];
    $import_file = $this->createCsvFile($data);

    $mapping = [
      ['target' => 'nid', 'source' => 'nid'],
      ['target' => 'field_paragraphs', 'source' => 'Paragraphs'],
    ];

    $result = $this->importCsvFile($import_file, $mapping);

    $this->assertEquals(MigrationInterface::RESULT_COMPLETED, $result);

    $updated_node = $this->entityTypeManager->getStorage('node')->load($this->node->id());
    $refs = $updated_node->get('field_paragraphs')->referencedEntities();
    $this->assertCount(2, $refs);

    // Testing ordering and existence.
    $this->assertEquals($this->paragraphs[2]->id(), $refs[0]->id());
    $this->assertEquals($this->paragraphs[0]->id(), $refs[1]->id());
  }

  /**
   * Imports one paragraph reference cell onto the test node.
   *
   * @param string $cell
   *   The Paragraphs cell.
   */
  protected function importParagraphCell(string $cell): void {
    $import_file = $this->createCsvFile([
      ['nid', 'Paragraphs'],
      [$this->node->id(), $cell],
    ]);
    $this->importCsvFile($import_file, [
      ['target' => 'nid', 'source' => 'nid'],
      ['target' => 'field_paragraphs', 'source' => 'Paragraphs'],
    ]);
  }

  /**
   * Gets the paragraph IDs the test node references, freshly loaded.
   *
   * @return int[]
   *   The referenced paragraph IDs, in field order.
   */
  protected function referencedParagraphIds(): array {
    $storage = $this->entityTypeManager->getStorage('node');
    $storage->resetCache([$this->node->id()]);
    $node = $storage->load($this->node->id());
    return array_map('intval', array_column($node->get('field_paragraphs')->getValue(), 'target_id'));
  }

  /**
   * Gets the import's row messages.
   *
   * @return string[]
   *   The messages.
   */
  protected function messages(): array {
    return array_values(array_map(fn ($message) => (string) $message->message, iterator_to_array($this->lastMigration->getIdMap()->getMessages())));
  }

  /**
   * A paragraph reference that matches nothing fails the row.
   *
   * Before, the reference was dropped and the row reported success.
   */
  public function testUnmatchedParagraphFailsRow(): void {
    $this->node->set('field_paragraphs', [$this->paragraphs[1]]);
    $this->node->save();
    $kept = [(int) $this->paragraphs[1]->id()];

    $unused_id = (string) ((int) $this->paragraphs[2]->id() + 100);
    $unused_uuid = \Drupal::service('uuid')->generate();
    $cases = [
      'an unused ID' => [$unused_id, $unused_id],
      'an unused UUID' => [$unused_uuid, $unused_uuid],
      'a valid ID followed by an unused one' => ["{$this->paragraphs[0]->id()};$unused_id", $unused_id],
      'an unused ID followed by a valid one' => ["$unused_id;{$this->paragraphs[0]->id()}", $unused_id],
    ];
    foreach ($cases as $case => [$cell, $bad_value]) {
      $this->importParagraphCell($cell);
      $this->assertSame([sprintf('No Paragraph matches "%s". Check that the ID, UUID, or name is correct.', $bad_value)], $this->messages(), $case);
      $this->assertSame($kept, $this->referencedParagraphIds(), "With $case, the node must keep its paragraphs.");
    }
  }

  /**
   * A paragraph of a type the field doesn't accept still fails validation.
   */
  public function testDisallowedParagraphTypeFailsRow(): void {
    $other = Paragraph::create(['type' => 'other_paragraph']);
    $other->save();

    $this->importParagraphCell((string) $other->id());

    $messages = $this->messages();
    $this->assertCount(1, $messages);
    $this->assertStringContainsString(sprintf('(paragraph: %s) cannot be referenced', $other->id()), strip_tags($messages[0]));
    $this->assertSame([], $this->referencedParagraphIds());
  }

  /**
   * A blank cell is not a reference, so it imports without an error.
   */
  public function testBlankParagraphCellImports(): void {
    $this->importParagraphCell('');

    $this->assertSame([], $this->messages());
  }

}
