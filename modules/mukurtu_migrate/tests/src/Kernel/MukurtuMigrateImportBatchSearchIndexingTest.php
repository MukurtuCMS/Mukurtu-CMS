<?php

declare(strict_types=1);

namespace Drupal\Tests\mukurtu_migrate\Kernel;

use Drupal\KernelTests\KernelTestBase;
use Drupal\migrate\Event\MigrateEvents;
use Drupal\migrate\MigrateExecutable;
use Drupal\migrate\MigrateMessage;
use Drupal\migrate_plus\Entity\Migration;
use Drupal\mukurtu_migrate\Batch\MukurtuMigrateImportBatch;
use Drupal\search_api\Entity\Index;
use Drupal\Tests\search_api\Functional\ExampleContentTrait;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests that the migration batch doesn't index items while it saves them.
 *
 * The migration queues indexing for every index once it finishes, so
 * indexing each item as soon as it's saved only repeats that work.
 */
#[Group('mukurtu_migrate')]
#[RunTestsInSeparateProcesses]
class MukurtuMigrateImportBatchSearchIndexingTest extends KernelTestBase {

  use ExampleContentTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'field',
    'search_api',
    'search_api_db',
    'search_api_test_db',
    'search_api_test',
    'user',
    'system',
    'entity_test',
    'text',
    'migrate',
    'migrate_drupal',
    'migrate_drupal_ui',
    'migrate_plus',
    'mukurtu_migrate',
    // The batch saves pathauto.settings.
    'path_alias',
    'token',
    'ctools',
    'pathauto',
  ];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();

    $this->installSchema('search_api', ['search_api_item']);
    $this->installSchema('user', ['users_data']);
    $this->installEntitySchema('user');
    $this->installEntitySchema('entity_test_mulrev_changed');
    $this->installEntitySchema('search_api_task');
    $this->installConfig('search_api');
    $this->installConfig('system');
    $this->config('system.site')
      ->set('uuid', $this->container->get('uuid')->generate())
      ->save();
    $this->installConfig(['search_api_test_db']);
    $this->setUpExampleStructure();

    // Mukurtu's indexes all index items as soon as they're saved.
    Index::load('database_search_index')
      ->setOption('index_directly', TRUE)
      ->save();

    // The listeners are added once per process; this test has a new
    // container, so they must be added to it again.
    $property = new \ReflectionProperty(MukurtuMigrateImportBatch::class, 'listenersAdded');
    $property->setValue(NULL, FALSE);

    Migration::create([
      'id' => 'test_indexed_items',
      'label' => 'Indexed items',
      'source' => [
        'plugin' => 'embedded_data',
        'data_rows' => [
          ['id' => 1, 'name' => 'First item'],
          ['id' => 2, 'name' => 'Second item'],
        ],
        'ids' => ['id' => ['type' => 'integer']],
      ],
      'process' => [
        'name' => 'name',
        'type' => [
          'plugin' => 'default_value',
          'default_value' => 'item',
        ],
      ],
      'destination' => ['plugin' => 'entity:entity_test_mulrev_changed'],
      'migration_tags' => [],
      'migration_dependencies' => [],
    ])->save();
  }

  /**
   * Gets the test index, loaded fresh.
   */
  protected function getIndex(): Index {
    $storage = $this->container->get('entity_type.manager')->getStorage('search_api_index');
    $storage->resetCache();
    return $storage->load('database_search_index');
  }

  /**
   * Runs Search API's end-of-request indexing, as the end of a request would.
   */
  protected function runPostRequestIndexing(): void {
    $this->container->get('search_api.post_request_indexing')->destruct();
  }

  /**
   * Tests that migrated items are tracked but not indexed during the run.
   */
  public function testBatchLeavesIndexingForLater(): void {
    $context = [];
    do {
      MukurtuMigrateImportBatch::run(['test_indexed_items'], [
        'source_base_path' => '',
        'source_private_file_path' => '',
      ], $context);
    } while ($context['finished'] < 1);
    $this->runPostRequestIndexing();

    $this->assertSame(2, $context['results']['row_created_or_updated']);
    $tracker = $this->getIndex()->getTrackerInstance();
    $this->assertSame(2, $tracker->getTotalItemsCount(), 'The migrated items are tracked.');
    $this->assertSame(0, $tracker->getIndexedItemsCount(), 'The migrated items were not indexed during the run.');
    $this->assertFalse($this->getIndex()->isBatchTracking(), 'Items saved after the run are indexed right away again.');
  }

  /**
   * Tests that the same import outside the batch indexes items right away.
   *
   * This shows the test index really does index items when they're saved,
   * so the test above isn't passing for some other reason.
   */
  public function testImportOutsideBatchIndexesDirectly(): void {
    $migration = $this->container->get('plugin.manager.migration')->createInstance('test_indexed_items');
    (new MigrateExecutable($migration, new MigrateMessage()))->import();
    $this->runPostRequestIndexing();

    $this->assertSame(2, $this->getIndex()->getTrackerInstance()->getIndexedItemsCount());
  }

  /**
   * Tests that batch tracking is turned off again when the import throws.
   */
  public function testBatchTrackingStopsWhenImportThrows(): void {
    $this->container->get('event_dispatcher')->addListener(MigrateEvents::PRE_IMPORT, function () {
      throw new \RuntimeException('The import failed.');
    });

    $context = [];
    MukurtuMigrateImportBatch::run(['test_indexed_items'], [
      'source_base_path' => '',
      'source_private_file_path' => '',
    ], $context);

    $this->assertSame(1, $context['results']['failures']);
    $this->assertFalse($this->getIndex()->isBatchTracking());
  }

}
