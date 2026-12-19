<?php

declare(strict_types=1);

namespace Drupal\Tests\mukurtu_migrate\Kernel;

use Drupal\Component\Serialization\Yaml;
use Drupal\Core\Database\Database;
use Drupal\KernelTests\KernelTestBase;
use Drupal\migrate\Plugin\MigrationInterface;
use Drupal\migrate_plus\Entity\Migration;
use Drupal\mukurtu_migrate\Batch\MukurtuMigrateDrushBatch;
use Drupal\mukurtu_migrate\Batch\MukurtuMigrateImportBatch;
use Drupal\mukurtu_migrate\Commands\MukurtuMigrateCommands;
use Drupal\user\Entity\User;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests the mukurtu:migrate Drush command.
 */
#[Group('mukurtu_migrate')]
#[RunTestsInSeparateProcesses]
class MukurtuMigrateCommandsTest extends KernelTestBase {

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
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installEntitySchema('user');
    $this->installSchema('user', ['users_data']);
    User::create(['uid' => 1, 'name' => 'admin', 'status' => 1])->save();

    // The listeners are added once per process; this test has a new
    // container, so they must be added to it again.
    $property = new \ReflectionProperty(MukurtuMigrateImportBatch::class, 'listenersAdded');
    $property->setValue(NULL, FALSE);
    (new \ReflectionProperty(MukurtuMigrateDrushBatch::class, 'stepSeconds'))->setValue(NULL, NULL);
  }

  /**
   * {@inheritdoc}
   */
  protected function tearDown(): void {
    Database::removeConnection(MukurtuMigrateCommands::SOURCE_DATABASE_KEY);
    Database::removeConnection('upgrade');
    parent::tearDown();
  }

  /**
   * Creates the command with its real services.
   */
  protected function createCommand(): MukurtuMigrateCommands {
    return new MukurtuMigrateCommands(
      $this->container->get('plugin.manager.migration'),
      $this->container->get('entity_type.manager'),
      $this->container->get('tempstore.private'),
      $this->container->get('mukurtu_migrate.search_api_indexer'),
      $this->container->get('account_switcher'),
      $this->container->get('mukurtu_migrate.install_homepage'),
    );
  }

  /**
   * Calls one of the command's check methods.
   *
   * @return string|null
   *   The error message, or NULL if the check passed.
   */
  protected function check(string $method): ?string {
    $error = (new \ReflectionMethod(MukurtuMigrateCommands::class, $method))->invoke($this->createCommand());
    return $error === NULL ? NULL : (string) $error;
  }

  /**
   * Creates a Mukurtu 3 migration that names each user after the runner.
   */
  protected function createMigration(string $id): void {
    Migration::create([
      'id' => $id,
      'label' => 'Test users',
      'migration_tags' => ['Mukurtu 3'],
      'source' => [
        'plugin' => 'embedded_data',
        'data_rows' => [['id' => 1]],
        'ids' => ['id' => ['type' => 'integer']],
      ],
      'process' => [
        'name' => [
          'plugin' => 'callback',
          'callable' => [static::class, 'nameForCurrentUser'],
          'source' => 'id',
        ],
      ],
      'destination' => ['plugin' => 'entity:user'],
      'migration_dependencies' => [],
    ])->save();
  }

  /**
   * Process callback: a user name that records who ran the row.
   */
  public static function nameForCurrentUser($value): string {
    return 'imported_by_' . \Drupal::currentUser()->id();
  }

  /**
   * Tests that the command needs a 'migrate' connection in settings.php.
   */
  public function testRequiresSourceDatabase(): void {
    $this->assertSame("No Mukurtu 3 database is configured. Add a 'migrate' database connection to settings.php.", $this->check('sourceDatabaseError'));
  }

  /**
   * Tests that the 'migrate' connection must be a Mukurtu 3 site.
   */
  public function testRequiresMukurtu3Database(): void {
    // This site's own database is Drupal 11, not Drupal 7.
    Database::addConnectionInfo(MukurtuMigrateCommands::SOURCE_DATABASE_KEY, 'default', Database::getConnectionInfo('default')['default']);
    $this->assertSame("The 'migrate' database in settings.php isn't a Mukurtu 3 site. Point it at the Mukurtu 3 database.", $this->check('sourceDatabaseError'));
  }

  /**
   * Tests that a run can't start while a Mukurtu 3 migration is running.
   */
  public function testRefusesWhileMigrationRuns(): void {
    $this->createMigration('test_mukurtu3_users');
    $this->assertNull($this->check('runningMigrationError'));

    $this->container->get('plugin.manager.migration')
      ->createInstance('test_mukurtu3_users')
      ->setStatus(MigrationInterface::STATUS_IMPORTING);
    $this->assertSame('The Test users migration is already running. Wait for it to finish. If no migration is running, reset it with: drush migrate:reset-status test_mukurtu3_users', $this->check('runningMigrationError'));
  }

  /**
   * Tests that each batch step runs as user 1, then switches back.
   */
  public function testBatchStepRunsAsUser1(): void {
    $this->createMigration('test_mukurtu3_users');
    $this->assertSame(0, (int) \Drupal::currentUser()->id());

    $context = [];
    do {
      MukurtuMigrateDrushBatch::run(['test_mukurtu3_users'], [
        'source_base_path' => '',
        'source_private_file_path' => '',
      ], $context);
    } while ($context['finished'] < 1);

    $names = \Drupal::entityQuery('user')->accessCheck(FALSE)->condition('name', 'imported_by_1')->execute();
    $this->assertCount(1, $names, 'The row was migrated by user 1.');
    $this->assertSame(0, (int) \Drupal::currentUser()->id(), 'The batch step switched back to the previous user.');
  }

  /**
   * Tests that a run refuses to start while another run's process is alive.
   */
  public function testRefusesWhileAnotherRunIsAlive(): void {
    $state = $this->container->get('state');

    // Nothing recorded, or this process itself: no other run.
    $this->assertNull($this->check('otherRunError'));
    $state->set(MukurtuMigrateCommands::RUN_STATE_KEY, getmypid());
    $this->assertNull($this->check('otherRunError'));

    // A process that has exited, such as a killed run, doesn't block.
    $exited = proc_open(['true'], [], $pipes);
    $exited_pid = proc_get_status($exited)['pid'];
    proc_close($exited);
    $state->set(MukurtuMigrateCommands::RUN_STATE_KEY, $exited_pid);
    $this->assertNull($this->check('otherRunError'));

    // A live process does.
    $live = proc_open(['sleep', '30'], [], $pipes);
    $live_pid = proc_get_status($live)['pid'];
    $state->set(MukurtuMigrateCommands::RUN_STATE_KEY, $live_pid);
    try {
      $this->assertSame("Another Mukurtu migration is already running (process $live_pid). Wait for it to finish, or stop that process first.", $this->check('otherRunError'));
    }
    finally {
      proc_terminate($live);
      proc_close($live);
    }
  }

  /**
   * Tests which document root each file migration copies files from.
   *
   * The --public-files and --private-files options are document roots: the
   * Mukurtu 3 files path is appended to them. A blank --private-files falls
   * back to --public-files.
   *
   * @see https://github.com/MukurtuCMS/Mukurtu-CMS/issues/3025
   */
  public function testFileSourceBasePath(): void {
    $module_path = \Drupal::service('extension.list.module')->getPath('mukurtu_migrate');
    $public = Yaml::decode(file_get_contents($module_path . '/config/install/migrate_plus.migration.mukurtu_cms_v3_file.yml'));
    $private = Yaml::decode(file_get_contents($module_path . '/config/install/migrate_plus.migration.mukurtu_cms_v3_file_private.yml'));
    $both = ['source_base_path' => '/v3/public-root/', 'source_private_file_path' => '/v3/private-root'];
    $public_only = ['source_base_path' => '/v3/public-root', 'source_private_file_path' => ''];

    $this->assertSame('/v3/public-root', MukurtuMigrateImportBatch::fileSourceBasePath($public, $both));
    $this->assertSame('/v3/private-root', MukurtuMigrateImportBatch::fileSourceBasePath($private, $both));
    $this->assertSame('/v3/public-root', MukurtuMigrateImportBatch::fileSourceBasePath($private, $public_only));
    $this->assertSame('/v3/public-root', MukurtuMigrateImportBatch::fileSourceBasePath($public, $public_only));
  }

}
