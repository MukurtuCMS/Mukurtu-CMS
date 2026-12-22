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
 * Tests the Mukurtu 3 digital heritage Location and Original Date mappings.
 *
 * @see mukurtu_migrate_update_40219()
 * @see mukurtu_migrate_update_40220()
 */
#[Group('mukurtu_migrate')]
class MukurtuCmsV3DigitalHeritageMapAndDateTest extends MukurtuCmsV3UsersMigrationTestBase {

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
    'geofield',
    'original_date',
  ];

  /**
   * The config name of the digital heritage migration.
   */
  const CONFIG = 'migrate_plus.migration.mukurtu_cms_v3_digital_heritage';

  /**
   * A valid point, as the geolocation plugin writes it.
   */
  const POINT = '{"type":"FeatureCollection","features":[{"type":"Feature","properties":{},"geometry":{"type":"Point","coordinates":[-72.1,41.5]}}]}';

  /**
   * The point the geolocation plugin wrote for an item with no location.
   */
  const EMPTY_POINT = '{"type":"FeatureCollection","features":[{"type":"Feature","properties":{},"geometry":{"type":"Point","coordinates":[,]}}]}';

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

    NodeType::create(['type' => 'digital_heritage', 'name' => 'Digital heritage'])->save();
    foreach (['field_coverage' => 'geofield', 'field_original_date' => 'original_date'] as $field_name => $type) {
      FieldStorageConfig::create([
        'field_name' => $field_name,
        'entity_type' => 'node',
        'type' => $type,
      ])->save();
      FieldConfig::create([
        'field_name' => $field_name,
        'entity_type' => 'node',
        'bundle' => 'digital_heritage',
      ])->save();
    }
  }

  /**
   * Reads the shipped digital heritage migration.
   */
  protected function shippedMigration(): array {
    $module_path = \Drupal::service('extension.list.module')->getPath('mukurtu_migrate');
    return Yaml::decode(file_get_contents($module_path . '/config/install/' . self::CONFIG . '.yml'));
  }

  /**
   * Runs the given mappings over Mukurtu 3 digital heritage rows.
   *
   * @param string $prefix
   *   Only the shipped mappings whose destination starts with this are run.
   * @param array $process
   *   The mappings to run instead of the shipped ones, if any.
   *
   * @return \Drupal\node\NodeInterface[]
   *   The migrated items, keyed by title.
   */
  protected function migrate(string $prefix, ?array $process = NULL): array {
    $process ??= array_filter($this->shippedMigration()['process'], fn($key) => str_starts_with($key, $prefix), ARRAY_FILTER_USE_KEY);
    $point = [
      'geom' => 'POINT (-72.1 41.5)',
      'geo_type' => 'point',
      'lat' => '41.500000000000',
      'lon' => '-72.100000000000',
      'left' => '-72.1',
      'top' => '41.5',
      'right' => '-72.1',
      'bottom' => '41.5',
      'geohash' => 'drk',
    ];
    $definition = [
      'id' => 'digital_heritage_pipeline',
      'source' => [
        'plugin' => 'embedded_data',
        // The Mukurtu 3 partial date source gives the date's parts as flat
        // keys; the parts of a partial date that aren't known are NULL.
        'data_rows' => [
          [
            'nid' => 1,
            'title' => 'Full date',
            'field_original_date' => [['year' => '1843', 'month' => '1', 'day' => '18']],
            'field_coverage' => [$point],
          ],
          [
            'nid' => 2,
            'title' => 'Year and month',
            'field_original_date' => [['year' => '1787', 'month' => '10', 'day' => NULL]],
            'field_coverage' => [],
          ],
          [
            'nid' => 3,
            'title' => 'Year only',
            'field_original_date' => [['year' => '1761', 'month' => NULL, 'day' => NULL]],
            'field_coverage' => [],
          ],
          ['nid' => 4, 'title' => 'Nothing', 'field_original_date' => [], 'field_coverage' => []],
        ],
        'ids' => ['nid' => ['type' => 'integer']],
      ],
      'process' => ['title' => 'title'] + $process,
      'destination' => $this->shippedMigration()['destination'],
    ];
    $migration = \Drupal::service('plugin.manager.migration')->createStubMigration($definition);
    (new MigrateExecutable($migration))->import();

    $nodes = [];
    foreach (Node::loadMultiple() as $node) {
      $nodes[$node->label()] = $node;
    }
    return $nodes;
  }

  /**
   * Gets an item's Original Date as [year, month, day].
   */
  protected function dateParts(Node $node): ?array {
    $date = $node->get('field_original_date')->first();
    if (!$date) {
      return NULL;
    }
    return array_map(fn($part) => $part === NULL ? NULL : (string) $part, [$date->year, $date->month, $date->day]);
  }

  /**
   * The shipped mappings migrate full and partial Original Dates.
   */
  public function testShippedMappingMigratesOriginalDate(): void {
    $nodes = $this->migrate('field_original_date/');

    $this->assertSame(['1843', '1', '18'], $this->dateParts($nodes['Full date']));
    $this->assertSame(['1787', '10', NULL], $this->dateParts($nodes['Year and month']));
    $this->assertSame(['1761', NULL, NULL], $this->dateParts($nodes['Year only']));
    $this->assertNull($this->dateParts($nodes['Nothing']));
  }

  /**
   * The mappings as they shipped before the update lose every date.
   *
   * This documents the bug the update hook fixes.
   */
  public function testOldMappingDropsOriginalDate(): void {
    $old = $this->oldMigration()['process'];

    $nodes = $this->migrate('', [
      'field_original_date/year' => $old['field_original_date/year'],
      'field_original_date/month' => $old['field_original_date/month'],
      'field_original_date/day' => $old['field_original_date/day'],
    ]);

    $this->assertNull($this->dateParts($nodes['Full date']));
  }

  /**
   * The update hook fixes the shipped mappings and keeps their order.
   */
  public function testUpdateFixesShippedMappings(): void {
    \Drupal::entityTypeManager()->getStorage('migration')->create($this->oldMigration())->save();

    $this->assertNotNull(mukurtu_migrate_update_40219());

    $process = $this->config(self::CONFIG)->get('process');
    $shipped = $this->shippedMigration()['process'];
    foreach (['year', 'month', 'day'] as $part) {
      $this->assertSame($shipped['field_original_date/' . $part], $process['field_original_date/' . $part]);
    }
    $this->assertSame(array_keys($shipped), array_keys($process));

    // Nothing left to do on a second run.
    $this->assertNull(mukurtu_migrate_update_40219());
  }

  /**
   * A mapping a site customized is left alone.
   */
  public function testCustomizedMappingIsKept(): void {
    $old = $this->oldMigration();
    $old['process']['field_original_date/year'][0]['source'] = 'field_year';
    \Drupal::entityTypeManager()->getStorage('migration')->create($old)->save();

    mukurtu_migrate_update_40219();

    $process = $this->config(self::CONFIG)->get('process');
    $this->assertSame('field_year', $process['field_original_date/year'][0]['source']);
    // The other mappings were still the shipped ones, so they are fixed.
    $this->assertSame('field_original_date/0/month', $process['field_original_date/month'][0]['source']);
    $this->assertSame('field_original_date/0/day', $process['field_original_date/day'][0]['source']);
  }

  /**
   * A site without the digital heritage migration is left alone.
   */
  public function testNoMigrationConfig(): void {
    $this->assertNull(mukurtu_migrate_update_40219());
  }

  /**
   * Only an item with a Mukurtu 3 location gets a Location.
   */
  public function testShippedMappingMigratesLocation(): void {
    $nodes = $this->migrate('field_coverage/');

    // The coordinates are kept exactly as Mukurtu 3 stored them.
    $expected = str_replace('[-72.1,41.5]', '[-72.100000000000,41.500000000000]', self::POINT);
    $this->assertSame($expected, $nodes['Full date']->get('field_coverage')->value);
    $this->assertTrue($nodes['Nothing']->get('field_coverage')->isEmpty());
    $this->assertTrue($nodes['Year only']->get('field_coverage')->isEmpty());
  }

  /**
   * The update hook removes empty map points and keeps real ones.
   */
  public function testUpdateRemovesEmptyPoints(): void {
    $empty = Node::create(['type' => 'digital_heritage', 'title' => 'Empty', 'field_coverage' => self::EMPTY_POINT]);
    $empty->save();
    // A second revision, so the revision table holds the value twice.
    $empty->setNewRevision();
    $empty->save();
    $no_latitude = Node::create([
      'type' => 'digital_heritage',
      'title' => 'No latitude',
      'field_coverage' => str_replace('[-72.1,41.5]', '[-72.1,]', self::POINT),
    ]);
    $no_latitude->save();
    $real = Node::create(['type' => 'digital_heritage', 'title' => 'Real', 'field_coverage' => self::POINT]);
    $real->save();
    // Load the items, so the update must clear them from the entity cache.
    Node::loadMultiple();
    // Record what the update queues for search indexing.
    $tracking = new class() {

      /**
       * Each queued item's Map Points, keyed by node ID.
       *
       * @var array
       */
      public array $tracked = [];

      /**
       * Records a queued item.
       */
      public function trackEntityChange(Node $node): void {
        $this->tracked[$node->id()] = $node->get('field_coverage')->value;
      }

    };
    $this->container->set('search_api.entity_datasource.tracking_manager', $tracking);

    $this->assertSame('Removed empty map points from 2 items that had no location in Mukurtu 3.', mukurtu_migrate_update_40220());

    // Both items are queued, as they are now: without the empty point.
    $this->assertSame([$empty->id() => NULL, $no_latitude->id() => NULL], $tracking->tracked);

    $this->assertTrue(Node::load($empty->id())->get('field_coverage')->isEmpty());
    $this->assertTrue(Node::load($no_latitude->id())->get('field_coverage')->isEmpty());
    $this->assertSame(self::POINT, Node::load($real->id())->get('field_coverage')->value);
    $revisions = \Drupal::database()->select('node_revision__field_coverage', 'r')
      ->fields('r', ['entity_id'])
      ->execute()
      ->fetchCol();
    $this->assertSame([(string) $real->id()], $revisions);

    // Nothing left to do on a second run.
    $this->assertNull(mukurtu_migrate_update_40220());
  }

  /**
   * A site without a Location field is left alone.
   */
  public function testNoLocationField(): void {
    FieldStorageConfig::loadByName('node', 'field_coverage')->delete();

    $this->assertNull(mukurtu_migrate_update_40220());
  }

  /**
   * Builds the digital heritage migration as it shipped before the update.
   */
  protected function oldMigration(): array {
    $data = $this->shippedMigration();
    foreach (['year', 'month', 'day'] as $part) {
      $data['process']['field_original_date/' . $part][0]['source'] = 'field_original_date/0/from/' . $part;
    }
    return $data;
  }

}
