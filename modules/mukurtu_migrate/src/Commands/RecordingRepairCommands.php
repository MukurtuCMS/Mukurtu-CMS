<?php

declare(strict_types=1);

namespace Drupal\mukurtu_migrate\Commands;

use Drupal\Core\StringTranslation\StringTranslationTrait;
use Drupal\mukurtu_migrate\RecordingRepair;
use Drush\Attributes as CLI;
use Drush\Commands\DrushCommands;

/**
 * Fixes migrated dictionary word recordings from the command line.
 *
 * @see \Drupal\mukurtu_migrate\RecordingRepair
 */
class RecordingRepairCommands extends DrushCommands {

  use StringTranslationTrait;

  /**
   * Constructs the command.
   */
  public function __construct(
    private readonly RecordingRepair $recordingRepair,
  ) {
    parent::__construct();
  }

  /**
   * Fixes migrated dictionary word recordings that point at the wrong media.
   */
  #[CLI\Command(name: 'mukurtu:repair-migrated-recordings', aliases: ['mukurtu-repair-migrated-recordings'])]
  #[CLI\Help(description: 'Fix dictionary word recordings migrated from Mukurtu 3 that point at the wrong media. Lists the changes unless --apply is given.')]
  #[CLI\Option(name: 'apply', description: 'Save the changes. Each fixed word gets a new revision.')]
  public function repair(array $options = ['apply' => FALSE]): int {
    if (!$this->recordingRepair->migrationsRan()) {
      $this->io()->writeln((string) $this->t("The Mukurtu 3 dictionary word and audio migrations haven't run on this site, so there's nothing to fix."));
      return self::EXIT_SUCCESS;
    }

    $words = $this->recordingRepair->findWords();
    $fixable = count(array_filter($words, fn(array $word) => $word['action'] === RecordingRepair::ACTION_FIX));
    if (!$words) {
      $this->io()->writeln((string) $this->t('No migrated dictionary words need fixing.'));
      return self::EXIT_SUCCESS;
    }

    $rows = [];
    foreach ($words as $word) {
      $action = match ($word['action']) {
        RecordingRepair::ACTION_FIX => $this->t('Fix'),
        RecordingRepair::ACTION_EDITED => $this->t('Skip: edited after migration'),
        RecordingRepair::ACTION_NO_AUDIO => $this->t('Skip: no migrated audio for Mukurtu 3 atom @sid', ['@sid' => $word['missing_sid']]),
      };
      $rows[] = [
        $word['nid'],
        $word['title'],
        implode(', ', $word['current']),
        implode(', ', $word['correct']),
        (string) $action,
      ];
    }
    $this->io()->table([
      (string) $this->t('Node ID'),
      (string) $this->t('Word'),
      (string) $this->t('Current media'),
      (string) $this->t('Correct media'),
      (string) $this->t('Action'),
    ], $rows);

    if (!$fixable) {
      $this->io()->writeln((string) $this->t('No migrated dictionary words need fixing.'));
      return self::EXIT_SUCCESS;
    }
    if (!$options['apply']) {
      $this->io()->writeln((string) $this->formatPlural($fixable, '1 dictionary word would be fixed. Run the command again with --apply to save the changes.', '@count dictionary words would be fixed. Run the command again with --apply to save the changes.'));
      return self::EXIT_SUCCESS;
    }

    $count = $this->recordingRepair->apply($words);
    $this->io()->writeln((string) $this->formatPlural($count, 'Fixed 1 dictionary word.', 'Fixed @count dictionary words.'));
    return self::EXIT_SUCCESS;
  }

}
