<?php

declare(strict_types=1);

namespace Drupal\Tests\mukurtu_migrate\Kernel;

use Drupal\Component\Serialization\Yaml;
use Drupal\migrate\Plugin\MigrateIdMapInterface;
use Drupal\migrate\Plugin\MigrationInterface;
use Drupal\Tests\migrate\Kernel\MigrateTestBase;
use PHPUnit\Framework\Attributes\Group;

/**
 * Tests that Mukurtu 3 paragraphs with no host are recorded as skipped.
 *
 * @see \Drupal\mukurtu_migrate\Plugin\migrate\source\RecordSkippedParagraphsItem
 * @see mukurtu_migrate_update_40217()
 * @see https://github.com/MukurtuCMS/Mukurtu-CMS/issues/3024
 */
#[Group('mukurtu_migrate')]
class RecordSkippedParagraphsItemTest extends MigrateTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system',
    'user',
    'field',
    'migrate',
    'migrate_drupal',
    'migrate_plus',
    'entity_reference_revisions',
    'paragraphs',
    'search_api',
    'mukurtu_migrate',
  ];

  /**
   * The paragraph bundle used in the source database.
   */
  const BUNDLE = 'person_relationship_bundle';

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installEntitySchema('user');
    $this->createSourceTables();
    $module_path = \Drupal::service('extension.list.module')->getPath('mukurtu_migrate');
    require_once \Drupal::root() . '/' . $module_path . '/mukurtu_migrate.install';
  }

  /**
   * Builds the D7 tables the paragraphs source reads.
   *
   * Paragraph 1 is attached to node 10. Paragraph 2 is archived and attached
   * to nothing, like one left behind after its host was edited.
   */
  protected function createSourceTables(): void {
    $schema = $this->sourceDatabase->schema();
    $schema->createTable('system', [
      'fields' => [
        'filename' => ['type' => 'varchar', 'length' => 255, 'not null' => TRUE, 'default' => ''],
        'name' => ['type' => 'varchar', 'length' => 255, 'not null' => TRUE, 'default' => ''],
        'type' => ['type' => 'varchar', 'length' => 12, 'not null' => TRUE, 'default' => ''],
        'status' => ['type' => 'int', 'not null' => TRUE, 'default' => 0],
        'schema_version' => ['type' => 'int', 'not null' => TRUE, 'default' => -1],
      ],
      'primary key' => ['filename'],
    ]);
    $this->sourceDatabase->insert('system')->fields([
      'filename' => 'sites/all/modules/paragraphs/paragraphs.module',
      'name' => 'paragraphs',
      'type' => 'module',
      'status' => 1,
      'schema_version' => 7000,
    ])->execute();

    $schema->createTable('paragraphs_item', [
      'fields' => [
        'item_id' => ['type' => 'int', 'not null' => TRUE],
        'revision_id' => ['type' => 'int', 'not null' => TRUE],
        'bundle' => ['type' => 'varchar', 'length' => 255, 'not null' => TRUE],
        'field_name' => ['type' => 'varchar', 'length' => 32, 'not null' => TRUE],
        'archived' => ['type' => 'int', 'not null' => TRUE, 'default' => 0],
      ],
      'primary key' => ['item_id'],
    ]);
    $schema->createTable('paragraphs_item_revision', [
      'fields' => [
        'revision_id' => ['type' => 'int', 'not null' => TRUE],
        'item_id' => ['type' => 'int', 'not null' => TRUE],
      ],
      'primary key' => ['revision_id'],
    ]);
    $schema->createTable('field_data_field_related_people', [
      'fields' => [
        'entity_type' => ['type' => 'varchar', 'length' => 128, 'not null' => TRUE],
        'entity_id' => ['type' => 'int', 'not null' => TRUE],
        'field_related_people_value' => ['type' => 'int', 'not null' => TRUE],
        'field_related_people_revision_id' => ['type' => 'int', 'not null' => TRUE],
      ],
    ]);
    $schema->createTable('field_config_instance', [
      'fields' => [
        'id' => ['type' => 'int', 'not null' => TRUE],
        'field_id' => ['type' => 'int', 'not null' => TRUE],
        'field_name' => ['type' => 'varchar', 'length' => 32, 'not null' => TRUE],
        'entity_type' => ['type' => 'varchar', 'length' => 32, 'not null' => TRUE],
        'bundle' => ['type' => 'varchar', 'length' => 128, 'not null' => TRUE],
        'deleted' => ['type' => 'int', 'not null' => TRUE, 'default' => 0],
      ],
      'primary key' => ['id'],
    ]);
    $schema->createTable('field_config', [
      'fields' => [
        'id' => ['type' => 'int', 'not null' => TRUE],
        'translatable' => ['type' => 'int', 'not null' => TRUE, 'default' => 0],
      ],
      'primary key' => ['id'],
    ]);

    foreach ([[1, 11, 0], [2, 21, 1]] as [$item_id, $revision_id, $archived]) {
      $this->sourceDatabase->insert('paragraphs_item')->fields([
        'item_id' => $item_id,
        'revision_id' => $revision_id,
        'bundle' => self::BUNDLE,
        'field_name' => 'field_related_people',
        'archived' => $archived,
      ])->execute();
      $this->sourceDatabase->insert('paragraphs_item_revision')->fields([
        'revision_id' => $revision_id,
        'item_id' => $item_id,
      ])->execute();
    }
    $this->sourceDatabase->insert('field_data_field_related_people')->fields([
      'entity_type' => 'node',
      'entity_id' => 10,
      'field_related_people_value' => 1,
      'field_related_people_revision_id' => 11,
    ])->execute();
  }

  /**
   * Returns a migration that reads the paragraphs with a source plugin.
   */
  protected function sourceMigration(string $plugin): MigrationInterface {
    return \Drupal::service('plugin.manager.migration')->createStubMigration([
      'id' => 'paragraphs_' . $plugin,
      'source' => ['plugin' => $plugin, 'bundle' => self::BUNDLE],
      'process' => [],
      'destination' => ['plugin' => 'entity:user'],
    ]);
  }

  /**
   * Returns the IDs of the rows a migration's source returns.
   */
  protected function readSource(MigrationInterface $migration): array {
    $ids = [];
    foreach ($migration->getSourcePlugin() as $row) {
      $ids[] = (int) $row->getSourceProperty('item_id');
    }
    return $ids;
  }

  /**
   * Paragraphs' own source leaves a paragraph with no host unprocessed.
   *
   * This is the behavior the Mukurtu source works around. If it changes in
   * the Paragraphs module, the Mukurtu source may no longer be needed.
   */
  public function testParagraphsSourceLeavesOrphanUnprocessed(): void {
    $migration = $this->sourceMigration('d7_paragraphs_item');
    $this->assertSame([1], $this->readSource($migration));
    $this->assertFalse($migration->getIdMap()->getRowBySource(['item_id' => 2]));
    $this->assertFalse($migration->allRowsProcessed());
  }

  /**
   * The Mukurtu source records a paragraph with no host as ignored.
   */
  public function testOrphanRecordedAsIgnored(): void {
    $migration = $this->sourceMigration('mukurtu_d7_paragraphs_item');
    $this->assertSame([1], $this->readSource($migration));

    $id_map = $migration->getIdMap();
    $map_row = $id_map->getRowBySource(['item_id' => 2]);
    $this->assertSame(MigrateIdMapInterface::STATUS_IGNORED, (int) $map_row['source_row_status']);
    $messages = iterator_to_array($id_map->getMessages(['item_id' => 2]));
    $this->assertCount(1, $messages);
    $this->assertSame('Skipped: this paragraph is not attached to any content in Mukurtu 3.', $messages[0]->message);
    $this->assertSame(MigrationInterface::MESSAGE_INFORMATIONAL, (int) $messages[0]->level);

    // The attached paragraph is left for the import, not marked as skipped.
    $this->assertFalse($id_map->getRowBySource(['item_id' => 1]));
    $this->assertSame([], iterator_to_array($id_map->getMessages(['item_id' => 1])));
  }

  /**
   * The shipped related person migration uses the Mukurtu source.
   */
  public function testShippedMigrationUsesMukurtuSource(): void {
    $this->assertSame('mukurtu_d7_paragraphs_item', $this->shippedMigration()['source']['plugin']);
  }

  /**
   * The update switches a site still on the original source.
   */
  public function testUpdateSwitchesSource(): void {
    $data = $this->shippedMigration();
    $data['source']['plugin'] = 'd7_paragraphs_item';
    \Drupal::entityTypeManager()->getStorage('migration')->create($data)->save();

    $this->assertNotNull(mukurtu_migrate_update_40217());
    $config = $this->config('migrate_plus.migration.mukurtu_cms_v3_paragraphs_related_person');
    $this->assertSame('mukurtu_d7_paragraphs_item', $config->get('source.plugin'));
    $this->assertSame(self::BUNDLE, $config->get('source.bundle'));

    // Running it again changes nothing.
    $this->assertNull(mukurtu_migrate_update_40217());
  }

  /**
   * The update leaves a site's own source plugin alone.
   */
  public function testUpdateKeepsCustomSource(): void {
    $data = $this->shippedMigration();
    $data['source']['plugin'] = 'custom_paragraphs_source';
    \Drupal::entityTypeManager()->getStorage('migration')->create($data)->save();

    $this->assertNull(mukurtu_migrate_update_40217());
    $this->assertSame('custom_paragraphs_source', $this->config('migrate_plus.migration.mukurtu_cms_v3_paragraphs_related_person')->get('source.plugin'));
  }

  /**
   * The update does nothing on a site without the migration.
   */
  public function testUpdateWithoutMigration(): void {
    $this->assertNull(mukurtu_migrate_update_40217());
  }

  /**
   * Returns the shipped related person migration config.
   */
  protected function shippedMigration(): array {
    $module_path = \Drupal::service('extension.list.module')->getPath('mukurtu_migrate');
    return Yaml::decode(file_get_contents($module_path . '/config/install/migrate_plus.migration.mukurtu_cms_v3_paragraphs_related_person.yml'));
  }

}
