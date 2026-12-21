<?php

declare(strict_types=1);

namespace Drupal\Tests\mukurtu_migrate\Kernel;

use Drupal\Component\Serialization\Yaml;
use Drupal\field\Entity\FieldConfig;
use Drupal\field\Entity\FieldStorageConfig;
use Drupal\migrate\MigrateExecutable;
use Drupal\node\Entity\Node;
use Drupal\node\Entity\NodeType;
use PHPUnit\Framework\Attributes\Group;

/**
 * Tests the Mukurtu 3 person migration's Date Born and Date Died mappings.
 *
 * @see mukurtu_migrate_update_40218()
 */
#[Group('mukurtu_migrate')]
class MukurtuCmsV3PersonDatesTest extends MukurtuCmsV3UsersMigrationTestBase {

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
    'search_api',
    'mukurtu_migrate',
    'node',
    'filter',
    'text',
    'original_date',
  ];

  /**
   * The config name of the person migration.
   */
  const CONFIG = 'migrate_plus.migration.mukurtu_cms_v3_person';

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installEntitySchema('node');
    $this->installSchema('node', ['node_access']);
    $this->installConfig(['filter', 'node']);

    $module_path = \Drupal::service('extension.list.module')->getPath('mukurtu_migrate');
    require_once \Drupal::root() . '/' . $module_path . '/mukurtu_migrate.install';

    NodeType::create(['type' => 'person', 'name' => 'Person'])->save();
    foreach (['field_date_born', 'field_date_died'] as $field_name) {
      FieldStorageConfig::create([
        'field_name' => $field_name,
        'entity_type' => 'node',
        'type' => 'original_date',
      ])->save();
      FieldConfig::create([
        'field_name' => $field_name,
        'entity_type' => 'node',
        'bundle' => 'person',
      ])->save();
    }
  }

  /**
   * Reads the shipped person migration.
   */
  protected function shippedPersonMigration(): array {
    $module_path = \Drupal::service('extension.list.module')->getPath('mukurtu_migrate');
    return Yaml::decode(file_get_contents($module_path . '/config/install/migrate_plus.migration.mukurtu_cms_v3_person.yml'));
  }

  /**
   * Runs the given date mappings over Mukurtu 3 person rows.
   *
   * @param array $process
   *   The date mappings, keyed by destination.
   *
   * @return array
   *   Each migrated person's Date Born and Date Died, keyed by title.
   */
  protected function migrateDates(array $process): array {
    $definition = [
      'id' => 'person_dates_pipeline',
      'source' => [
        'plugin' => 'embedded_data',
        'data_rows' => [
          [
            'nid' => 1,
            'title' => 'Both dates',
            'field_date_born' => [['value' => '1890-03-07 00:00:00']],
            'field_date_died' => [['value' => '1960-11-21 00:00:00']],
          ],
          ['nid' => 2, 'title' => 'No dates', 'field_date_born' => [], 'field_date_died' => []],
        ],
        'ids' => ['nid' => ['type' => 'integer']],
      ],
      'process' => ['title' => 'title'] + $process,
      'destination' => $this->shippedPersonMigration()['destination'],
    ];
    $migration = \Drupal::service('plugin.manager.migration')->createStubMigration($definition);
    (new MigrateExecutable($migration))->import();

    $dates = [];
    foreach (Node::loadMultiple() as $node) {
      $dates[$node->label()] = [
        $node->get('field_date_born')->date,
        $node->get('field_date_died')->date,
      ];
    }
    return $dates;
  }

  /**
   * The shipped mappings migrate both dates.
   */
  public function testShippedMappingMigratesDates(): void {
    $process = $this->shippedPersonMigration()['process'];

    $dates = $this->migrateDates([
      'field_date_born' => $process['field_date_born'],
      'field_date_died' => $process['field_date_died'],
    ]);

    $this->assertSame(['1890-03-07', '1960-11-21'], $dates['Both dates']);
    $this->assertSame([NULL, NULL], $dates['No dates']);
    $born = Node::load(1)->get('field_date_born')->first();
    $this->assertSame('1890', (string) $born->year);
    $this->assertSame('3', (string) $born->month);
    $this->assertSame('7', (string) $born->day);
  }

  /**
   * The mappings as they shipped before the update lose every date.
   *
   * This documents the bug the update hook fixes.
   */
  public function testOldMappingDropsDates(): void {
    $old = $this->oldPersonMigration()['process'];

    $dates = $this->migrateDates([
      'field_date_born/value' => $old['field_date_born/value'],
      'field_date_died/value' => $old['field_date_died/value'],
    ]);

    $this->assertSame([NULL, NULL], $dates['Both dates']);
  }

  /**
   * The update hook renames the shipped mappings and keeps their order.
   */
  public function testUpdateFixesShippedMappings(): void {
    $old = $this->oldPersonMigration();
    \Drupal::entityTypeManager()->getStorage('migration')->create($old)->save();

    $message = mukurtu_migrate_update_40218();

    $this->assertNotNull($message);
    $process = $this->config(self::CONFIG)->get('process');
    $this->assertArrayNotHasKey('field_date_born/value', $process);
    $this->assertArrayNotHasKey('field_date_died/value', $process);
    $shipped = $this->shippedPersonMigration()['process'];
    $this->assertSame($shipped['field_date_born'], $process['field_date_born']);
    $this->assertSame($shipped['field_date_died'], $process['field_date_died']);
    $this->assertSame(array_keys($shipped), array_keys($process));

    // Nothing left to do on a second run.
    $this->assertNull(mukurtu_migrate_update_40218());
  }

  /**
   * A mapping a site customized is left alone.
   */
  public function testCustomizedMappingIsKept(): void {
    $old = $this->oldPersonMigration();
    $old['process']['field_date_born/value']['to_format'] = 'Y';
    \Drupal::entityTypeManager()->getStorage('migration')->create($old)->save();

    mukurtu_migrate_update_40218();

    $process = $this->config(self::CONFIG)->get('process');
    $this->assertSame('Y', $process['field_date_born/value']['to_format']);
    $this->assertArrayNotHasKey('field_date_born', $process);
    // The other mapping was still the shipped one, so it is fixed.
    $this->assertArrayHasKey('field_date_died', $process);
    $this->assertArrayNotHasKey('field_date_died/value', $process);
  }

  /**
   * A site without the person migration is left alone.
   */
  public function testNoMigrationConfig(): void {
    $this->assertNull(mukurtu_migrate_update_40218());
  }

  /**
   * Builds the person migration as it shipped before the update.
   */
  protected function oldPersonMigration(): array {
    $data = $this->shippedPersonMigration();
    $process = [];
    foreach ($data['process'] as $key => $value) {
      $process[in_array($key, ['field_date_born', 'field_date_died'], TRUE) ? $key . '/value' : $key] = $value;
    }
    $data['process'] = $process;
    return $data;
  }

}
