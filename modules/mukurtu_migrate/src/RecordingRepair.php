<?php

declare(strict_types=1);

namespace Drupal\mukurtu_migrate;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\Database\Connection;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\State\StateInterface;
use Drupal\Core\StringTranslation\StringTranslationTrait;

/**
 * Fixes dictionary word recordings that point at the wrong media.
 *
 * Until mukurtu_migrate_update_40216(), the dictionary word migration copied
 * each recording's Mukurtu 3 atom ID into field_recording as if it were a
 * media ID. Migrated media get new IDs, so each recording pointed at
 * whichever media had the atom's number. This looks each stored value up in
 * the audio migration's map to find the media the atom became.
 */
class RecordingRepair {

  use StringTranslationTrait;

  /**
   * The dictionary word migration's map table.
   */
  const WORD_MAP = 'migrate_map_mukurtu_cms_v3_dictionary_word';

  /**
   * The audio migration's map table.
   */
  const AUDIO_MAP = 'migrate_map_mukurtu_cms_v3_media_audio';

  /**
   * State key that lists the words already fixed, by node ID.
   *
   * A fixed word holds media IDs, not atom IDs, so looking its values up
   * again would break it.
   */
  const STATE_KEY = 'mukurtu_migrate.repaired_recordings';

  /**
   * State key with the time mukurtu_migrate_update_40216() fixed the mapping.
   *
   * Only words imported before then hold atom IDs. A site that never had the
   * old mapping has no cutoff, and its words already hold media IDs.
   */
  const CUTOFF_STATE_KEY = 'mukurtu_migrate.recording_repair_cutoff';

  /**
   * The word can be fixed.
   */
  const ACTION_FIX = 'fix';

  /**
   * The word was edited after it was migrated, so it is left alone.
   */
  const ACTION_EDITED = 'edited';

  /**
   * A stored atom ID has no migrated audio, so the word is left alone.
   */
  const ACTION_NO_AUDIO = 'no_audio';

  /**
   * Constructs a RecordingRepair.
   */
  public function __construct(
    protected readonly Connection $database,
    protected readonly EntityTypeManagerInterface $entityTypeManager,
    protected readonly StateInterface $state,
    protected readonly TimeInterface $time,
  ) {}

  /**
   * Whether the dictionary word and audio migrations have run on this site.
   */
  public function migrationsRan(): bool {
    $schema = $this->database->schema();
    return $schema->tableExists(static::WORD_MAP) && $schema->tableExists(static::AUDIO_MAP);
  }

  /**
   * Finds the migrated words whose recordings need fixing.
   *
   * @return array<int, array{nid: int, title: string, current: int[], correct: int[], action: string, missing_sid: ?int}>
   *   One entry per word, keyed by node ID. "missing_sid" is set only for
   *   ACTION_NO_AUDIO.
   */
  public function findWords(): array {
    $cutoff = (int) $this->state->get(static::CUTOFF_STATE_KEY, 0);
    if (!$cutoff || !$this->migrationsRan()) {
      return [];
    }

    $query = $this->database->select(static::WORD_MAP, 'm');
    $query->condition('m.last_imported', $cutoff, '<');
    $query->innerJoin('node_field_data', 'n', 'n.nid = m.destid1 AND n.default_langcode = 1');
    $query->innerJoin('node__field_recording', 'r', 'r.entity_id = n.nid AND r.langcode = n.langcode AND r.deleted = 0');
    $query->addField('n', 'nid');
    $query->addField('n', 'title');
    $query->addField('m', 'last_imported');
    $query->addField('r', 'field_recording_target_id', 'target_id');
    $query->orderBy('n.nid');
    $query->orderBy('r.delta');

    $words = [];
    foreach ($query->execute() as $record) {
      $nid = (int) $record->nid;
      $words[$nid] ??= [
        'nid' => $nid,
        'title' => $record->title,
        'last_imported' => (int) $record->last_imported,
        'current' => [],
      ];
      $words[$nid]['current'][] = (int) $record->target_id;
    }
    $repaired = $this->state->get(static::STATE_KEY, []);
    $words = array_diff_key($words, array_flip($repaired));
    if (!$words) {
      return [];
    }

    $sids = array_unique(array_merge(...array_column($words, 'current')));
    $audio = $this->database->select(static::AUDIO_MAP, 'a')
      ->fields('a', ['sourceid1', 'destid1'])
      ->condition('a.sourceid1', $sids, 'IN')
      ->isNotNull('a.destid1')
      ->execute()
      ->fetchAllKeyed();

    // The latest change across all revisions, so a newer draft counts too.
    $changed_query = $this->database->select('node_field_revision', 'nr');
    $changed_query->addField('nr', 'nid');
    $changed_query->addExpression('MAX(nr.changed)', 'changed');
    $changed_query->condition('nr.nid', array_keys($words), 'IN');
    $changed_query->groupBy('nr.nid');
    $changed = $changed_query->execute()->fetchAllKeyed();

    $results = [];
    foreach ($words as $nid => $word) {
      $correct = [];
      $missing_sid = NULL;
      foreach ($word['current'] as $sid) {
        if (!isset($audio[$sid])) {
          $missing_sid = $sid;
          break;
        }
        $correct[] = (int) $audio[$sid];
      }
      if ($missing_sid === NULL && $correct === $word['current']) {
        continue;
      }

      if ((int) ($changed[$nid] ?? 0) > $word['last_imported']) {
        $action = static::ACTION_EDITED;
      }
      elseif ($missing_sid !== NULL) {
        $action = static::ACTION_NO_AUDIO;
      }
      else {
        $action = static::ACTION_FIX;
      }

      $results[$nid] = [
        'nid' => $nid,
        'title' => $word['title'],
        'current' => $word['current'],
        'correct' => $missing_sid === NULL ? $correct : [],
        'action' => $action,
        'missing_sid' => $action === static::ACTION_NO_AUDIO ? $missing_sid : NULL,
      ];
    }
    return $results;
  }

  /**
   * Saves the fix for every word whose action is ACTION_FIX.
   *
   * @param array $words
   *   The result of findWords().
   *
   * @return int
   *   The number of words fixed.
   */
  public function apply(array $words): int {
    $storage = $this->entityTypeManager->getStorage('node');
    $repaired = $this->state->get(static::STATE_KEY, []);
    $count = 0;

    // Fixing a migration mistake isn't new activity, so it doesn't send
    // notifications.
    // @see _mukurtu_notifications_all_suppressed()
    $notifications_suppressed = &drupal_static('mukurtu_notifications_suppress_all', FALSE);
    $notifications_were_suppressed = $notifications_suppressed;
    $notifications_suppressed = TRUE;
    try {
      foreach ($words as $word) {
        if ($word['action'] !== static::ACTION_FIX) {
          continue;
        }
        /** @var \Drupal\node\NodeInterface|null $node */
        $node = $storage->load($word['nid']);
        if (!$node) {
          continue;
        }
        $node->set('field_recording', $word['correct']);
        $node->setNewRevision(TRUE);
        $node->setRevisionCreationTime($this->time->getRequestTime());
        $node->setRevisionLogMessage((string) $this->t('Fixed Recording, which pointed at the wrong media after the Mukurtu 3 migration.'));
        $node->save();
        $repaired[] = $word['nid'];
        $this->state->set(static::STATE_KEY, $repaired);
        $count++;
      }
    }
    finally {
      $notifications_suppressed = $notifications_were_suppressed;
    }
    return $count;
  }

}
