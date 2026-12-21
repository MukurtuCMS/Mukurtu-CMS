<?php

namespace Drupal\mukurtu_migrate\Batch;

use Drupal\Core\Cache\Cache;
use Drupal\Core\StringTranslation\PluralTranslatableMarkup;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\migrate_drupal_ui\Batch\MigrateMessageCapture;
use Drupal\migrate_drupal_ui\Batch\MigrateUpgradeImportBatch;
use Drupal\migrate\Event\MigrateEvents;
use Drupal\migrate\Event\MigrateMapSaveEvent;
use Drupal\migrate\MigrateExecutable;
use Drupal\migrate\Plugin\MigrateIdMapInterface;
use Drupal\migrate\Plugin\MigrationInterface;
use Drupal\migrate\Plugin\migrate\id_map\Sql;

class MukurtuMigrateImportBatch extends MigrateUpgradeImportBatch {

  /**
   * Migrations that stop the run if any of their rows fail.
   *
   * Memberships and nearly all content belong to a community or protocol, so
   * running them after a group failed only produces more failures.
   */
  const MUST_SUCCEED_MIGRATIONS = [
    'mukurtu_cms_v3_communities',
    'mukurtu_cms_v3_cultural_protocols',
    'mukurtu_cms_v3_language_communities',
  ];

  /**
   * Number of rows created or updated by the migration task in progress.
   *
   * @var int
   */
  protected static $rowCreatedOrUpdatedCount = 0;

  /**
   * Number of rows that failed within the migration task in progress.
   *
   * @var int
   */
  protected static $rowFailedCount = 0;

  /**
   * Number of rows ignored within the migration task in progress.
   *
   * @var int
   */
  protected static $rowIgnoredCount = 0;

  /**
   * {@inheritdoc}
   */
  public static function run($initial_ids, $config, &$context) {
    // Turn off transliteration to preserve diacritics in urls.
    \Drupal::service('config.factory')
      ->getEditable('pathauto.settings')
      ->set('transliterate', 0)
      ->save();
    /**
     * We've basically copied MigrateUpgradeImportBatch::run completely here.
     * We need some Mukurtu specific logging that we couldn't easily inject
     * otherwise.
     */

    if (!static::$listenersAdded) {
      $event_dispatcher = \Drupal::service('event_dispatcher');
      $event_dispatcher->addListener(MigrateEvents::POST_ROW_SAVE, [static::class, 'onPostRowSave']);
      $event_dispatcher->addListener(MigrateEvents::POST_IMPORT, [static::class, 'onPostImport']);
      $event_dispatcher->addListener(MigrateEvents::MAP_SAVE, [static::class, 'onMapSave']);
      $event_dispatcher->addListener(MigrateEvents::IDMAP_MESSAGE, [static::class, 'onIdMapMessage']);

      static::$maxExecTime = ini_get('max_execution_time');
      if (static::$maxExecTime <= 0) {
        static::$maxExecTime = 60;
      }
      // Set an arbitrary threshold of 3 seconds (e.g., if max_execution_time is
      // 45 seconds, we will quit at 42 seconds so a slow item or cleanup
      // overhead don't put us over 45).
      static::$maxExecTime -= 3;
      static::$listenersAdded = TRUE;
    }
    if (!isset($context['sandbox']['migration_ids'])) {
      $context['sandbox']['max'] = count($initial_ids);
      $context['sandbox']['current'] = 1;
      // Total number processed for this migration.
      $context['sandbox']['num_processed'] = 0;
      // migration_ids will be the list of IDs remaining to run.
      $context['sandbox']['migration_ids'] = $initial_ids;
      $context['sandbox']['messages'] = [];
      $context['results']['failures'] = 0;
      $context['results']['successes'] = 0;
      $context['results']['row_created_or_updated'] = 0;
      $context['results']['row_failures'] = 0;
      $context['results']['row_ignored'] = 0;
    }

    // Number processed in this batch.
    static::$numProcessed = 0;
    static::$rowCreatedOrUpdatedCount = 0;
    static::$rowFailedCount = 0;
    static::$rowIgnoredCount = 0;

    $migration_id = reset($context['sandbox']['migration_ids']);
    $definition = \Drupal::service('plugin.manager.migration')->getDefinition($migration_id);
    $configuration = [];

    // Set the source plugin constant, source_base_path, for all migrations with
    // a file entity destination.
    // @todo https://www.drupal.org/node/2804611.
    //   Find a way to avoid having to set configuration here.
    if ($definition['destination']['plugin'] === 'entity:file') {
      $configuration['source']['constants']['source_base_path'] = static::fileSourceBasePath($definition, $config);
    }

    /** @var \Drupal\migrate\Plugin\Migration $migration */
    $migration = \Drupal::service('plugin.manager.migration')->createInstance($migration_id, $configuration);

    if ($migration) {
      $current_migration_id = $migration->id();
      // Core only re-imports rows marked as needing an update, so a row that
      // failed in an earlier run would otherwise stay failed for good.
      if (empty($context['sandbox']['retried'][$current_migration_id])) {
        static::retryFailedRows($migration);
        $context['sandbox']['retried'][$current_migration_id] = TRUE;
        $context['sandbox']['migration_row_failures'] = 0;
      }

      static::$messages = new MigrateMessageCapture();
      $executable = new MigrateExecutable($migration, static::$messages);

      $migration_name = $migration->label() ? $migration->label() : $migration_id;

      $tracking_indexes = static::startSearchApiBatchTracking();
      // Migrated content, accounts and memberships aren't new activity, so
      // they don't send notifications.
      // @see _mukurtu_notifications_all_suppressed()
      $notifications_suppressed = &drupal_static('mukurtu_notifications_suppress_all', FALSE);
      $notifications_were_suppressed = $notifications_suppressed;
      $notifications_suppressed = TRUE;
      try {
        $migration_status = $executable->import();
      }
      catch (\Exception $e) {
        \Drupal::logger('mukurtu_migrate')->error($e->getMessage());
        $migration_status = MigrationInterface::RESULT_FAILED;
      }
      finally {
        $notifications_suppressed = $notifications_were_suppressed;
        foreach ($tracking_indexes as $index) {
          $index->stopBatchTracking();
        }
      }

      // Roll up row-level outcomes regardless of the overall migration
      // task status: a task can report RESULT_COMPLETED while individual
      // rows failed. See https://github.com/MukurtuCMS/Mukurtu-CMS/issues/154.
      $context['results']['row_created_or_updated'] += static::$rowCreatedOrUpdatedCount;
      $context['results']['row_failures'] += static::$rowFailedCount;
      $context['results']['row_ignored'] += static::$rowIgnoredCount;
      $context['sandbox']['migration_row_failures'] += static::$rowFailedCount;

      switch ($migration_status) {
        case MigrationInterface::RESULT_COMPLETED:
          // Store the number processed in the sandbox.
          $context['sandbox']['num_processed'] += static::$numProcessed;
          $message = new PluralTranslatableMarkup(
            $context['sandbox']['num_processed'], 'Migration task "@migration" completed: 1 item', 'Migration task "@migration" completed: @count items',
            ['@migration' => $migration_name]);
          $context['sandbox']['messages'][] = (string) $message;
          \Drupal::logger('mukurtu_migrate')->notice($message);
          $context['sandbox']['num_processed'] = 0;
          $context['results']['successes']++;

          // If the completed migration has any follow-up migrations, add them
          // to the batch migrations.
          // @see onPostImport()
          if (!empty(static::$followUpMigrations)) {
            foreach (static::$followUpMigrations as $migration_id => $migration) {
              if (!in_array($migration_id, $context['sandbox']['migration_ids'], TRUE)) {
                // Add the follow-up migration ID to the batch migration IDs for
                // later execution.
                $context['sandbox']['migration_ids'][] = $migration_id;
                // Increase the number of migrations in the batch to update the
                // progress bar and keep it accurate.
                $context['sandbox']['max']++;
                // Unset the follow-up migration to make sure it won't get added
                // to the batch twice.
                unset(static::$followUpMigrations[$migration_id]);
              }
            }
          }
          break;

        case MigrationInterface::RESULT_INCOMPLETE:
          $context['sandbox']['messages'][] = (string) new PluralTranslatableMarkup(
            static::$numProcessed, 'Continuing with migration task "@migration" (processed 1 item)', 'Continuing with migration task "@migration" (processed @count items)',
            ['@migration' => $migration_name]);
          $context['sandbox']['num_processed'] += static::$numProcessed;
          break;

        case MigrationInterface::RESULT_STOPPED:
          $context['sandbox']['messages'][] = (string) new TranslatableMarkup('Operation stopped by request');
          break;

        case MigrationInterface::RESULT_FAILED:
          $context['sandbox']['messages'][] = (string) new TranslatableMarkup('Migration task "@migration" failed', ['@migration' => $migration_name]);
          $context['results']['failures']++;
          \Drupal::logger('mukurtu_migrate')->error('Migration task "@migration" failed', ['@migration' => $migration_name]);
          break;

        case MigrationInterface::RESULT_SKIPPED:
          $context['sandbox']['messages'][] = (string) new TranslatableMarkup('Migration task "@migration" skipped due to unfulfilled dependencies', ['@migration' => $migration_name]);
          \Drupal::logger('mukurtu_migrate')->error('Migration task "@migration" skipped due to unfulfilled dependencies', ['@migration' => $migration_name]);
          break;

        case MigrationInterface::RESULT_DISABLED:
          // Skip silently if disabled.
          break;
      }

      // Unless we're continuing on with this migration, take it off the list.
      if ($migration_status != MigrationInterface::RESULT_INCOMPLETE) {
        array_shift($context['sandbox']['migration_ids']);
        $context['sandbox']['current']++;

        $row_failures = $context['sandbox']['migration_row_failures'];
        if (in_array($current_migration_id, static::MUST_SUCCEED_MIGRATIONS, TRUE) && ($row_failures > 0 || $migration_status == MigrationInterface::RESULT_FAILED)) {
          if ($row_failures > 0) {
            $message = new PluralTranslatableMarkup(
              $row_failures, 'Migration stopped: 1 @migration item failed to migrate. Nothing after this step was migrated.', 'Migration stopped: @count @migration items failed to migrate. Nothing after this step was migrated.',
              ['@migration' => $migration_name]);
            $context['sandbox']['messages'][] = (string) $message;
            \Drupal::logger('mukurtu_migrate')->error($message);
          }
          if ($migration_status != MigrationInterface::RESULT_FAILED) {
            $context['results']['failures']++;
          }
          $context['results']['stopped_by'] = (string) $migration_name;
          $context['sandbox']['migration_ids'] = [];
        }
      }

      // Add and log any captured messages.
      foreach (static::$messages->getMessages() as $message) {
        $context['sandbox']['messages'][] = (string) $message;
        \Drupal::logger('mukurtu_migrate')->error($message);
      }

      // Only display the last MESSAGE_LENGTH messages, in reverse order.
      $message_count = count($context['sandbox']['messages']);
      $context['message'] = '';
      for ($index = max(0, $message_count - self::MESSAGE_LENGTH); $index < $message_count; $index++) {
        $context['message'] = $context['sandbox']['messages'][$index] . "<br />\n" . $context['message'];
      }
      if ($message_count > self::MESSAGE_LENGTH) {
        // Indicate there are earlier messages not displayed.
        $context['message'] .= '&hellip;';
      }
      // At the top of the list, display the next one (which will be the one
      // that is running while this message is visible).
      if (!empty($context['sandbox']['migration_ids'])) {
        $migration_id = reset($context['sandbox']['migration_ids']);
        $migration = \Drupal::service('plugin.manager.migration')->createInstance($migration_id);
        $migration_name = $migration->label() ? $migration->label() : $migration_id;
        $context['message'] = (string) new TranslatableMarkup('Currently running migration task "@migration" (@current of @max total tasks)', [
          '@migration' => $migration_name,
          '@current' => $context['sandbox']['current'],
          '@max' => $context['sandbox']['max'],
        ]) . "<br />\n" . $context['message'];
      }
    }
    else {
      array_shift($context['sandbox']['migration_ids']);
      $context['sandbox']['current']++;
    }

    $context['finished'] = 1 - count($context['sandbox']['migration_ids']) / $context['sandbox']['max'];
  }

  /**
   * Returns the folder a file migration copies Mukurtu 3 files from.
   *
   * The d7_file source builds each file's path from the Mukurtu 3 public or
   * private files path, such as sites/default/files/private/image.jpg, and
   * prepends this folder, so it is the document root that contains that path.
   * A private file migration uses the private files document root when one is
   * given, and the public one otherwise.
   *
   * @param array $definition
   *   The file migration's plugin definition.
   * @param array $config
   *   The migration run's settings, with the source_base_path and
   *   source_private_file_path document roots.
   *
   * @return string
   *   The document root, without a trailing slash.
   */
  public static function fileSourceBasePath(array $definition, array $config): string {
    $scheme = $definition['source']['scheme'] ?? NULL;
    $base_path = ($scheme === 'private' && $config['source_private_file_path'])
      ? $config['source_private_file_path']
      : $config['source_base_path'];
    return rtrim((string) $base_path, '/');
  }

  /**
   * {@inheritdoc}
   */
  public static function onMapSave(MigrateMapSaveEvent $event) {
    parent::onMapSave($event);
    switch ((int) ($event->getFields()['source_row_status'] ?? -1)) {
      case MigrateIdMapInterface::STATUS_FAILED:
        static::$rowFailedCount++;
        break;

      case MigrateIdMapInterface::STATUS_IMPORTED:
      case MigrateIdMapInterface::STATUS_NEEDS_UPDATE:
        static::$rowCreatedOrUpdatedCount++;
        break;

      case MigrateIdMapInterface::STATUS_IGNORED:
        static::$rowIgnoredCount++;
        break;
    }
  }

  /**
   * Callback executed when the Mukurtu migrate batch process completes.
   *
   * @param bool $success
   *   TRUE if batch successfully completed.
   * @param array $results
   *   Batch results.
   * @param array $operations
   *   An array of methods run in the batch.
   * @param string $elapsed
   *   The time to run the batch.
   */
  public static function finished($success, $results, $operations, $elapsed) {
    $successes = $results['successes'];
    $failures = $results['failures'];
    $row_created_or_updated = $results['row_created_or_updated'] ?? 0;
    $row_failures = $results['row_failures'] ?? 0;
    $row_ignored = $results['row_ignored'] ?? 0;

    // The source database credentials are only needed while the batch runs,
    // and the credential step saves them again before every run.
    static::deleteSourceCredentials();

    // Lead with why the run stopped, before the generic failure messages.
    if (!empty($results['stopped_by'])) {
      \Drupal::messenger()->addError(t('The migration was stopped because some @migration items failed to migrate. The memberships and content that depend on them were not migrated. Fix the problems listed in the log, then run the migration again. Failed items will be retried.', [
        '@migration' => $results['stopped_by'],
      ]));
    }
    if ($successes > 0) {
      \Drupal::messenger()->addStatus(\Drupal::translation()
        ->formatPlural($successes, 'Completed 1 migration task successfully', 'Completed @count migration tasks successfully'));
    }
    if ($failures > 0) {
      \Drupal::messenger()->addError(\Drupal::translation()
        ->formatPlural($failures, '1 migration failed', '@count migrations failed'));
      \Drupal::messenger()->addError(t('Migration process not completed'));
    }

    // A migration task can report RESULT_COMPLETED while individual rows
    // within it failed; surface that separately from task-level failures.
    // See https://github.com/MukurtuCMS/Mukurtu-CMS/issues/154.
    if ($row_failures > 0) {
      \Drupal::messenger()->addError(t('Some items failed to migrate.'));
    }
    elseif ($row_failures === 0 && $row_created_or_updated === 0 && ($row_created_or_updated + $row_failures + $row_ignored) > 0) {
      \Drupal::messenger()->addWarning(t('No content was created or updated for this migration task.'));
    }

    // Turn transliteration setting back on.
    \Drupal::service('config.factory')
      ->getEditable('pathauto.settings')
      ->set('transliterate', 1)
      ->save();

    // Create landing page if requested, otherwise set the Drupal default.
    // Without a landing page set, the Mukurtu install profile default may
    // be set to an arbitraty migrated node.
    $store = \Drupal::service('tempstore.private')->get('mukurtu_migrate');
    $create_landing_page = $store->get('create_landing_page');
    if ($success && $failures == 0 && $row_failures == 0) {
      // Record that this site has been migrated. mukurtu_setup reads this
      // key to complete its "Migrate from Mukurtu CMS 3" task and hide the
      // dashboard's Migration panel. A run that brought nothing over does
      // not count.
      if ($row_created_or_updated > 0) {
        \Drupal::state()->set('mukurtu_migrate.migration_succeeded', TRUE);
        Cache::invalidateTags(['mukurtu_setup:tasks']);
      }

      if ($create_landing_page) {
        try {
          $landing_page_service = \Drupal::service('mukurtu_landing_page.default_landing_page');
          $homepage_node = $landing_page_service->createDefaultLandingPage();
          if ($homepage_node) {
            \Drupal::messenger()
              ->addStatus(t('Default landing page created and set as homepage.'));
          }
        }
        catch (\Exception $e) {
          \Drupal::logger('mukurtu_migrate')
            ->error('Failed to create landing page: @message', ['@message' => $e->getMessage()]);
          \Drupal::messenger()
            ->addWarning(t('Failed to create default landing page.'));
        }
      }
      else {
        // Set the homepage to the Drupal default, so its set to something,
        // preventing errors.
        \Drupal::service('config.factory')
          ->getEditable('system.site')
          ->set('page.front', '/node')
          ->save();
        \Drupal::messenger()
          ->addStatus(t('The front page was set to the Drupal default of "/node". You will likely want to update this by navigating to <a href="/admin/config/system/site-information">Configuration > System > Basic Site Settings</a>.'));
      }
    }
  }

  /**
   * Stops Search API from indexing each migrated item as soon as it's saved.
   *
   * Saved items are still marked as needing indexing, and the migration
   * queues indexing for every index once it finishes, so indexing each item
   * during the run only repeats that work. Batch tracking lasts until
   * stopBatchTracking() is called or the PHP process ends.
   *
   * @return \Drupal\search_api\IndexInterface[]
   *   The indexes put into batch tracking mode. Pass each one to
   *   stopBatchTracking() when the import ends.
   *
   * @see \Drupal\mukurtu_migrate\SearchApiIndexer::queueIndexingForAllIndexes()
   */
  public static function startSearchApiBatchTracking(): array {
    if (!\Drupal::entityTypeManager()->hasDefinition('search_api_index')) {
      return [];
    }
    /** @var \Drupal\search_api\IndexInterface[] $indexes */
    $indexes = \Drupal::entityTypeManager()->getStorage('search_api_index')->loadMultiple();
    foreach ($indexes as $index) {
      $index->startBatchTracking();
    }
    return $indexes;
  }

  /**
   * Marks a migration's failed rows so the next import retries them.
   *
   * @param \Drupal\migrate\Plugin\MigrationInterface $migration
   *   The migration.
   *
   * @return int
   *   The number of rows marked for retry.
   */
  public static function retryFailedRows(MigrationInterface $migration): int {
    $id_map = $migration->getIdMap();
    if (!$id_map instanceof Sql) {
      return 0;
    }
    $database = $id_map->getDatabase();
    // Core doesn't clear a retried row's old messages, so drop them now. The
    // retry logs a fresh message if the row fails again.
    $failed = $database->select($id_map->mapTableName(), 'map')
      ->fields('map', ['source_ids_hash'])
      ->condition('source_row_status', MigrateIdMapInterface::STATUS_FAILED);
    $database->delete($id_map->messageTableName())
      ->condition('source_ids_hash', $failed, 'IN')
      ->execute();
    return (int) $database->update($id_map->mapTableName())
      ->fields(['source_row_status' => MigrateIdMapInterface::STATUS_NEEDS_UPDATE])
      ->condition('source_row_status', MigrateIdMapInterface::STATUS_FAILED)
      ->execute();
  }

  /**
   * Deletes the saved source database credentials from state.
   *
   * The credential form saves them, including the password, through
   * MigrationConfigurationTrait::createDatabaseStateSettings().
   *
   * @return bool
   *   TRUE if saved credentials were found and deleted.
   */
  public static function deleteSourceCredentials(): bool {
    $state = \Drupal::state();
    $database_state_key = $state->get('migrate.fallback_state_key');
    if ($database_state_key === NULL) {
      return FALSE;
    }
    $state->deleteMultiple([$database_state_key, 'migrate.fallback_state_key']);
    return TRUE;
  }

}
