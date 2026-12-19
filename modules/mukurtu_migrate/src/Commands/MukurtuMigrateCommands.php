<?php

declare(strict_types=1);

namespace Drupal\mukurtu_migrate\Commands;

use Drupal\Core\Database\Database;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Session\AccountSwitcherInterface;
use Drupal\Core\StringTranslation\StringTranslationTrait;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\Core\TempStore\PrivateTempStoreFactory;
use Drupal\migrate\Plugin\MigrationInterface;
use Drupal\migrate\Plugin\MigrationPluginManagerInterface;
use Drupal\migrate_drupal\MigrationConfigurationTrait;
use Drupal\mukurtu_migrate\Batch\MukurtuMigrateDrushBatch;
use Drupal\mukurtu_migrate\InstallHomepage;
use Drupal\mukurtu_migrate\SearchApiIndexerInterface;
use Drush\Attributes as CLI;
use Drush\Commands\DrushCommands;
use Drush\Exceptions\UserAbortException;

/**
 * Runs the Mukurtu CMS 3 migration from the command line.
 *
 * Runs the same batch as the migration wizard, as user 1.
 *
 * @see \Drupal\mukurtu_migrate\Form\ReviewForm::submitForm()
 * @see \Drupal\mukurtu_migrate\Batch\MukurtuMigrateDrushBatch
 */
class MukurtuMigrateCommands extends DrushCommands {

  use MigrationConfigurationTrait;
  use StringTranslationTrait;

  /**
   * The settings.php database key that holds the Mukurtu 3 database.
   */
  const SOURCE_DATABASE_KEY = 'migrate';

  /**
   * The tag on every Mukurtu 3 migration.
   */
  const MIGRATION_TAG = 'Mukurtu 3';

  /**
   * State key that records the process running a migration from Drush.
   */
  const RUN_STATE_KEY = 'mukurtu_migrate.drush_run_pid';

  /**
   * Constructs the command.
   */
  public function __construct(
    MigrationPluginManagerInterface $migration_plugin_manager,
    private readonly EntityTypeManagerInterface $entityTypeManager,
    private readonly PrivateTempStoreFactory $tempStoreFactory,
    private readonly SearchApiIndexerInterface $searchApiIndexer,
    private readonly AccountSwitcherInterface $accountSwitcher,
    private readonly InstallHomepage $installHomepage,
  ) {
    parent::__construct();
    $this->migrationPluginManager = $migration_plugin_manager;
  }

  /**
   * Migrates a Mukurtu CMS 3 site into this site.
   */
  #[CLI\Command(name: 'mukurtu:migrate', aliases: ['mukurtu-migrate'])]
  #[CLI\Option(name: 'public-files', description: 'Folder that contains the Mukurtu 3 public files folder. Usually the Mukurtu 3 Drupal root.')]
  #[CLI\Option(name: 'private-files', description: "Document root for Mukurtu 3 private files: the folder that contains the site's private files path, usually the Mukurtu 3 Drupal root. Leave blank to use --public-files.")]
  #[CLI\Option(name: 'landing-page', description: 'Create a default landing page and set it as the homepage when the migration succeeds. Use --no-landing-page to skip it.')]
  #[CLI\Help(description: "Migrates a Mukurtu CMS 3 site into this site. Reads the Mukurtu 3 database from the 'migrate' connection in settings.php.")]
  public function migrate(array $options = ['public-files' => '', 'private-files' => '', 'landing-page' => TRUE]): int {
    $error = $this->otherRunError() ?? $this->sourceDatabaseError() ?? $this->runningMigrationError() ?? $this->homepageError();
    if ($error) {
      $this->logger()->error((string) $error);
      return self::EXIT_FAILURE;
    }
    $database = Database::getConnectionInfo(static::SOURCE_DATABASE_KEY)['default'];
    $migration_ids = array_keys($this->getMukurtu3Migrations());

    if ($this->siteHasContent() && !$this->io()->confirm((string) $this->t('This site already has content. Migrating into it can create duplicates. Continue?'))) {
      throw new UserAbortException();
    }

    $notice = $this->installHomepage->clearForSource(Database::getConnection('default', static::SOURCE_DATABASE_KEY));
    if ($notice) {
      $this->logger()->notice((string) $notice);
    }

    $this->getState()->set(static::RUN_STATE_KEY, getmypid());
    try {
      // Register the source the same way the wizard does, so state left over
      // from an earlier wizard run can't point the migrations elsewhere.
      $this->createDatabaseStateSettings($database, '7');

      $this->accountSwitcher->switchTo($this->entityTypeManager->getStorage('user')->load(1));
      $this->tempStoreFactory->get('mukurtu_migrate')->set('create_landing_page', (bool) $options['landing-page']);

      $config = [
        'source_base_path' => (string) $options['public-files'],
        'source_private_file_path' => (string) $options['private-files'],
      ];
      batch_set([
        'title' => $this->t('Running migration'),
        'operations' => [
          [[MukurtuMigrateDrushBatch::class, 'run'], [$migration_ids, $config]],
        ],
        'finished' => [MukurtuMigrateDrushBatch::class, 'finished'],
      ]);
      $this->searchApiIndexer->queueIndexingForAllIndexes();
      drush_backend_batch_process();
    }
    finally {
      $this->getState()->delete(static::RUN_STATE_KEY);
    }
    return self::EXIT_SUCCESS;
  }

  /**
   * Checks whether another Drush migration run is alive.
   *
   * Each run records its process ID. Migrate's own busy flag isn't enough:
   * it resets between batch steps, so a second run could start between them.
   * A run that was killed leaves its ID behind, but that process is gone, so
   * it doesn't block the next run.
   *
   * @return \Drupal\Core\StringTranslation\TranslatableMarkup|null
   *   The error to show, or NULL if no other run is alive.
   */
  protected function otherRunError(): ?TranslatableMarkup {
    $pid = (int) $this->getState()->get(static::RUN_STATE_KEY);
    if ($pid > 0 && $pid !== getmypid() && static::processIsRunning($pid)) {
      return $this->t('Another Mukurtu migration is already running (process @pid). Wait for it to finish, or stop that process first.', [
        '@pid' => $pid,
      ]);
    }
    return NULL;
  }

  /**
   * Whether a process with the given ID is running on this server.
   */
  protected static function processIsRunning(int $pid): bool {
    if (function_exists('posix_kill')) {
      // EPERM (1) means the process exists but belongs to another user.
      return posix_kill($pid, 0) || posix_get_last_error() === 1;
    }
    return is_dir("/proc/$pid");
  }

  /**
   * Checks the Mukurtu 3 database connection in settings.php.
   *
   * @return \Drupal\Core\StringTranslation\TranslatableMarkup|null
   *   The error to show, or NULL if the connection is a Mukurtu 3 site.
   */
  protected function sourceDatabaseError(): ?TranslatableMarkup {
    $database = Database::getConnectionInfo(static::SOURCE_DATABASE_KEY)['default'] ?? NULL;
    if (!$database) {
      return $this->t("No Mukurtu 3 database is configured. Add a 'migrate' database connection to settings.php.");
    }
    if (static::getLegacyDrupalVersion($this->getConnection($database)) !== '7') {
      return $this->t("The 'migrate' database in settings.php isn't a Mukurtu 3 site. Point it at the Mukurtu 3 database.");
    }
    return NULL;
  }

  /**
   * Checks whether a Mukurtu 3 migration is running.
   *
   * This also catches a migration started from the wizard.
   *
   * @return \Drupal\Core\StringTranslation\TranslatableMarkup|null
   *   The error to show, or NULL if every Mukurtu 3 migration is idle.
   */
  protected function runningMigrationError(): ?TranslatableMarkup {
    foreach ($this->getMukurtu3Migrations() as $id => $migration) {
      if ($migration->getStatus() !== MigrationInterface::STATUS_IDLE) {
        return $this->t('The @migration migration is already running. Wait for it to finish. If no migration is running, reset it with: drush migrate:reset-status @id', [
          '@migration' => $migration->label() ?: $id,
          '@id' => $id,
        ]);
      }
    }
    return NULL;
  }

  /**
   * Gets the Mukurtu 3 migrations in run order.
   *
   * @return \Drupal\migrate\Plugin\MigrationInterface[]
   *   The migrations, keyed by ID.
   */
  protected function getMukurtu3Migrations(): array {
    return $this->getMigrationPluginManager()->createInstancesByTag(static::MIGRATION_TAG);
  }

  /**
   * Whether the site already has content.
   *
   * @see \Drupal\mukurtu_migrate\Form\MukurtuMigrateFormBase::siteHasContent()
   */
  protected function siteHasContent(): bool {
    foreach (['node', 'media', 'community', 'protocol'] as $entity_type_id) {
      if (!$this->entityTypeManager->hasDefinition($entity_type_id)) {
        continue;
      }
      $ids = $this->entityTypeManager->getStorage($entity_type_id)->getQuery()
        ->accessCheck(FALSE)
        ->range(0, 2)
        ->execute();
      // The homepage every install creates isn't content of the site's own.
      if ($entity_type_id === 'node' && $this->installHomepage->isOnlyUneditedHomepage($ids)) {
        continue;
      }
      if ($ids) {
        return TRUE;
      }
    }
    return FALSE;
  }

  /**
   * Returns an error if Mukurtu 3 content would replace an edited homepage.
   */
  protected function homepageError(): ?TranslatableMarkup {
    return $this->installHomepage->checkSource(Database::getConnection('default', static::SOURCE_DATABASE_KEY));
  }

}
