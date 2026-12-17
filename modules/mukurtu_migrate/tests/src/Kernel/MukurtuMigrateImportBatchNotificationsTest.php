<?php

declare(strict_types=1);

namespace Drupal\Tests\mukurtu_migrate\Kernel;

use Drupal\KernelTests\KernelTestBase;
use Drupal\migrate\Event\MigrateEvents;
use Drupal\migrate_plus\Entity\Migration;
use Drupal\mukurtu_migrate\Batch\MukurtuMigrateImportBatch;
use PHPUnit\Framework\Attributes\Group;

/**
 * Tests that the migration batch turns notifications off while it imports.
 *
 * Migrated content, accounts and memberships aren't new activity, so they
 * don't send notifications.
 *
 * @see _mukurtu_notifications_all_suppressed()
 */
#[Group('mukurtu_migrate')]
class MukurtuMigrateImportBatchNotificationsTest extends KernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system',
    'user',
    'migrate',
    'migrate_drupal',
    'migrate_drupal_ui',
    'migrate_plus',
    'search_api',
    'mukurtu_migrate',
    // The batch saves pathauto.settings.
    'path_alias',
    'token',
    'ctools',
    'pathauto',
  ];

  /**
   * Whether notifications were off when each row was saved, by user name.
   *
   * @var bool[]
   */
  protected array $suppressedOnSave = [];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installEntitySchema('user');
    $this->installSchema('user', ['users_data']);

    // The listeners are added once per process; this test has a new
    // container, so they must be added to it again.
    $property = new \ReflectionProperty(MukurtuMigrateImportBatch::class, 'listenersAdded');
    $property->setValue(NULL, FALSE);

    Migration::create([
      'id' => 'test_users',
      'label' => 'Users',
      'source' => [
        'plugin' => 'embedded_data',
        'data_rows' => [['id' => 1, 'name' => 'migrated_user']],
        'ids' => ['id' => ['type' => 'integer']],
      ],
      'process' => ['name' => 'name'],
      'destination' => ['plugin' => 'entity:user'],
      'migration_tags' => [],
      'migration_dependencies' => [],
    ])->save();

    $this->container->get('event_dispatcher')->addListener(MigrateEvents::PRE_ROW_SAVE, function ($event) {
      $name = $event->getRow()->getSourceProperty('name');
      $this->suppressedOnSave[$name] = (bool) drupal_static('mukurtu_notifications_suppress_all', FALSE);
    });
  }

  /**
   * Runs the batch to completion.
   *
   * @return array
   *   The batch context.
   */
  protected function runBatch(): array {
    $context = [];
    do {
      MukurtuMigrateImportBatch::run(['test_users'], [
        'source_base_path' => '',
        'source_private_file_path' => '',
      ], $context);
    } while ($context['finished'] < 1);
    return $context;
  }

  /**
   * Tests that notifications are off during the import and back on after.
   */
  public function testNotificationsOffDuringImport(): void {
    $context = $this->runBatch();

    $this->assertSame(1, $context['results']['row_created_or_updated']);
    $this->assertSame(['migrated_user' => TRUE], $this->suppressedOnSave);
    $this->assertFalse(drupal_static('mukurtu_notifications_suppress_all', FALSE), 'Notifications are back on after the import.');
  }

  /**
   * Tests that notifications are back on after an import that throws.
   */
  public function testNotificationsBackOnWhenImportThrows(): void {
    $this->container->get('event_dispatcher')->addListener(MigrateEvents::PRE_IMPORT, function () {
      throw new \RuntimeException('The import failed.');
    });

    $context = $this->runBatch();

    $this->assertSame(1, $context['results']['failures']);
    $this->assertFalse(drupal_static('mukurtu_notifications_suppress_all', FALSE));
  }

  /**
   * Tests that a caller who already turned notifications off keeps them off.
   */
  public function testEarlierSuppressionIsKept(): void {
    $flag = &drupal_static('mukurtu_notifications_suppress_all', FALSE);
    $flag = TRUE;

    $this->runBatch();

    $this->assertTrue(drupal_static('mukurtu_notifications_suppress_all', FALSE));
  }

}
