<?php

declare(strict_types=1);

namespace Drupal\mukurtu_migrate\Batch;

use Drupal\user\Entity\User;

/**
 * Runs the Mukurtu 3 migration batch from Drush.
 *
 * Mukurtu checks create access on each item it saves, so every batch step
 * runs as user 1. Drush runs batch steps in new processes, so the switch has
 * to happen in each step rather than once in the command.
 *
 * @see \Drupal\mukurtu_migrate\Commands\MukurtuMigrateCommands
 */
class MukurtuMigrateDrushBatch extends MukurtuMigrateImportBatch {

  /**
   * Seconds each batch step may run, set by the first step.
   *
   * @var int|null
   */
  protected static ?int $stepSeconds = NULL;

  /**
   * {@inheritdoc}
   */
  public static function run($initial_ids, $config, &$context) {
    // Drush runs many steps in one process. The parent measures its time limit
    // from when the process started, so after the first minute each step
    // would import a single row. Measure from the start of this step instead.
    if (static::$stepSeconds !== NULL) {
      $time = \Drupal::time();
      static::$maxExecTime = $time->getCurrentTime() - $time->getRequestTime() + static::$stepSeconds;
    }

    $switcher = \Drupal::service('account_switcher');
    $switcher->switchTo(User::load(1));
    try {
      parent::run($initial_ids, $config, $context);
    }
    finally {
      $switcher->switchBack();
    }

    static::$stepSeconds ??= static::$maxExecTime;
  }

  /**
   * {@inheritdoc}
   *
   * The finish step reads the landing page choice from user 1's tempstore.
   */
  public static function finished($success, $results, $operations, $elapsed) {
    $switcher = \Drupal::service('account_switcher');
    $switcher->switchTo(User::load(1));
    try {
      parent::finished($success, $results, $operations, $elapsed);
    }
    finally {
      $switcher->switchBack();
    }
  }

}
