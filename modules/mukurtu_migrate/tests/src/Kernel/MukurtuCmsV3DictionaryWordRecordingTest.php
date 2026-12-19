<?php

declare(strict_types=1);

namespace Drupal\Tests\mukurtu_migrate\Kernel;

use Drupal\Component\Serialization\Yaml;
use Drupal\field\Entity\FieldConfig;
use Drupal\field\Entity\FieldStorageConfig;
use Drupal\migrate\MigrateExecutable;
use Drupal\migrate\Row;
use Drupal\mukurtu_migrate\Commands\RecordingRepairCommands;
use Drupal\mukurtu_migrate\RecordingRepair;
use Drupal\node\Entity\Node;
use Drupal\node\Entity\NodeType;
use Drupal\node\NodeInterface;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;

/**
 * Tests dictionary word recordings: the migration, update hook and repair.
 *
 * Migrated media get new IDs, so the dictionary word migration has to look
 * each recording's Mukurtu 3 atom ID up in the audio migration's map.
 *
 * @see mukurtu_migrate_update_40216()
 * @see \Drupal\mukurtu_migrate\RecordingRepair
 */
#[Group('mukurtu_migrate')]
class MukurtuCmsV3DictionaryWordRecordingTest extends MukurtuCmsV3UsersMigrationTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system',
    'user',
    'field',
    'file',
    'image',
    'media',
    'migrate',
    'migrate_drupal',
    'migrate_plus',
    'search_api',
    'mukurtu_migrate',
    'node',
    'filter',
    'text',
  ];

  /**
   * The atom ID of a Mukurtu 3 recording.
   */
  const SID = 161;

  /**
   * The media ID that atom became.
   */
  const MID = 7;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installEntitySchema('node');
    $this->installEntitySchema('media');
    $this->installSchema('node', ['node_access']);
    $this->installConfig(['filter', 'node']);

    $module_path = \Drupal::service('extension.list.module')->getPath('mukurtu_migrate');
    require_once \Drupal::root() . '/' . $module_path . '/mukurtu_migrate.install';

    NodeType::create(['type' => 'dictionary_word', 'name' => 'Dictionary word'])->save();
    FieldStorageConfig::create([
      'field_name' => 'field_recording',
      'entity_type' => 'node',
      'type' => 'entity_reference',
      'cardinality' => -1,
      'settings' => ['target_type' => 'media'],
    ])->save();
    FieldConfig::create([
      'field_name' => 'field_recording',
      'entity_type' => 'node',
      'bundle' => 'dictionary_word',
    ])->save();

    $this->installMigrationConfig('mukurtu_cms_v3_media_audio');
    $this->mapAudio(self::SID, self::MID);
    // An atom ID that is also a media ID, as when they happen to match.
    $this->mapAudio(self::MID, self::MID);
  }

  /**
   * Records that a Mukurtu 3 audio atom was migrated to the given media ID.
   */
  protected function mapAudio(int $sid, int $mid): void {
    $migration = \Drupal::service('plugin.manager.migration')->createInstance('mukurtu_cms_v3_media_audio');
    $migration->getIdMap()->saveIdMapping(new Row(['sid' => $sid], ['sid' => ['type' => 'integer']]), [$mid]);
  }

  /**
   * Reads a shipped migration.
   */
  protected function shipped(string $id): array {
    $module_path = \Drupal::service('extension.list.module')->getPath('mukurtu_migrate');
    return Yaml::decode(file_get_contents($module_path . '/config/install/migrate_plus.migration.' . $id . '.yml'));
  }

  /**
   * Returns the media IDs a node's Recording field points at.
   */
  protected function recordings(int $nid): array {
    $node = \Drupal::entityTypeManager()->getStorage('node')->loadUnchanged($nid);
    return array_map('intval', array_column($node->get('field_recording')->getValue(), 'target_id'));
  }

  /**
   * The shipped Recording mapping looks atom IDs up in the audio map.
   */
  public function testRecordingLooksUpMigratedAudio(): void {
    $shipped = $this->shipped('mukurtu_cms_v3_dictionary_word');
    $definition = [
      'id' => 'dictionary_word_recording_pipeline',
      'source' => [
        'plugin' => 'embedded_data',
        'data_rows' => [
          [
            'nid' => 1,
            'title' => 'jala',
            // 500 was never migrated as audio, so it is dropped.
            'field_dictionary_word_recording' => [['target_id' => self::SID], ['target_id' => 500]],
          ],
          ['nid' => 2, 'title' => 'no recording', 'field_dictionary_word_recording' => []],
        ],
        'ids' => ['nid' => ['type' => 'integer']],
      ],
      'process' => [
        'nid' => 'nid',
        'title' => 'title',
        'field_recording' => $shipped['process']['field_recording'],
      ],
      'destination' => $shipped['destination'],
    ];
    $migration = \Drupal::service('plugin.manager.migration')->createStubMigration($definition);
    (new MigrateExecutable($migration))->import();

    $this->assertSame([self::MID], $this->recordings(1));
    $this->assertSame([], $this->recordings(2));
    // No stub media was created for the atom that wasn't migrated.
    $this->assertSame(0, (int) \Drupal::entityQuery('media')->accessCheck(FALSE)->count()->execute());
  }

  /**
   * The media migrations no longer claim to keep atom IDs.
   */
  public function testMediaMigrationsDoNotMapId(): void {
    foreach (['audio', 'document', 'image', 'video'] as $type) {
      $this->assertArrayNotHasKey('id', $this->shipped('mukurtu_cms_v3_media_' . $type)['process'], $type);
    }
  }

  /**
   * The update hook replaces the shipped mappings only.
   */
  public function testUpdateReplacesShippedMappings(): void {
    $this->writeOldMigrations();

    $this->assertNotNull(mukurtu_migrate_update_40216());
    $this->assertGreaterThan(0, \Drupal::state()->get(RecordingRepair::CUTOFF_STATE_KEY));

    $process = $this->config('migrate_plus.migration.mukurtu_cms_v3_dictionary_word')->get('process');
    $this->assertSame($this->shipped('mukurtu_cms_v3_dictionary_word')['process']['field_recording'], $process['field_recording']);
    foreach (['audio', 'document', 'image', 'video'] as $type) {
      $process = $this->config('migrate_plus.migration.mukurtu_cms_v3_media_' . $type)->get('process');
      $this->assertArrayNotHasKey('id', $process, $type);
      $this->assertArrayHasKey('uid', $process, $type);
    }

    // Nothing left to do on a second run.
    $this->assertNull(mukurtu_migrate_update_40216());
  }

  /**
   * Mappings a site customized are left alone.
   */
  public function testCustomizedMappingsAreKept(): void {
    $this->writeOldMigrations(['plugin' => 'get', 'source' => 'field_dictionary_word_recording'], 'custom_sid');

    $this->assertNull(mukurtu_migrate_update_40216());
    $this->assertNull(\Drupal::state()->get(RecordingRepair::CUTOFF_STATE_KEY));

    $this->assertSame(
      ['plugin' => 'get', 'source' => 'field_dictionary_word_recording'],
      $this->config('migrate_plus.migration.mukurtu_cms_v3_dictionary_word')->get('process.field_recording'),
    );
    $this->assertSame('custom_sid', $this->config('migrate_plus.migration.mukurtu_cms_v3_media_image')->get('process.id'));
  }

  /**
   * The update hook does nothing on a site without the migrations.
   */
  public function testUpdateWithoutMigrations(): void {
    \Drupal::entityTypeManager()->getStorage('migration')->load('mukurtu_cms_v3_media_audio')->delete();
    $this->assertNull(mukurtu_migrate_update_40216());
    $this->assertTrue($this->config('migrate_plus.migration.mukurtu_cms_v3_dictionary_word')->isNew());
  }

  /**
   * Writes the dictionary word and media migrations as they shipped before.
   *
   * @param array|string $recording
   *   The field_recording mapping.
   * @param string $media_id
   *   The media migrations' id mapping.
   */
  protected function writeOldMigrations(array|string $recording = 'field_dictionary_word_recording', string $media_id = 'sid'): void {
    $storage = \Drupal::entityTypeManager()->getStorage('migration');
    $data = $this->shipped('mukurtu_cms_v3_dictionary_word');
    $data['process']['field_recording'] = $recording;
    $migrations = [$data];
    foreach (['audio', 'document', 'image', 'video'] as $type) {
      $data = $this->shipped('mukurtu_cms_v3_media_' . $type);
      $data['process'] = ['id' => $media_id] + $data['process'];
      $migrations[] = $data;
    }
    foreach ($migrations as $data) {
      $storage->load($data['id'])?->delete();
      $storage->create($data)->save();
    }
  }

  /**
   * Creates a word as the old migration did, with atom IDs as media IDs.
   *
   * @param string $title
   *   The word.
   * @param int[] $sids
   *   The Mukurtu 3 atom IDs.
   */
  protected function migrateOldWord(string $title, array $sids): NodeInterface {
    $node = Node::create([
      'type' => 'dictionary_word',
      'title' => $title,
      'field_recording' => $sids,
    ]);
    $node->save();
    $migration = \Drupal::service('plugin.manager.migration')->createInstance('mukurtu_cms_v3_dictionary_word');
    $migration->getIdMap()->saveIdMapping(new Row(['nid' => (int) $node->id()], ['nid' => ['type' => 'integer']]), [$node->id()]);
    return $node;
  }

  /**
   * Marks a word as edited after it was migrated.
   */
  protected function editAfterMigration(NodeInterface $node): void {
    \Drupal::database()->update('node_field_revision')
      ->fields(['changed' => \Drupal::time()->getRequestTime() + 3600])
      ->condition('nid', $node->id())
      ->execute();
  }

  /**
   * Records that the update hook fixed the mapping after these imports.
   */
  protected function setCutoff(): void {
    \Drupal::state()->set(RecordingRepair::CUTOFF_STATE_KEY, \Drupal::time()->getRequestTime() + 60);
  }

  /**
   * Words migrated with the fixed mapping are never treated as atom IDs.
   */
  public function testRepairLeavesFixedMigrationsAlone(): void {
    $repair = \Drupal::service('mukurtu_migrate.recording_repair');
    $this->installMigrationConfig('mukurtu_cms_v3_dictionary_word');
    // Holds media 161, which the fixed migration looked up correctly.
    $word = $this->migrateOldWord('new site', [self::SID]);

    // A site that never had the old mapping has no cutoff.
    $this->assertSame([], $repair->findWords());

    // A word imported after the update hook ran is left alone too.
    \Drupal::state()->set(RecordingRepair::CUTOFF_STATE_KEY, \Drupal::time()->getRequestTime() - 60);
    $this->assertSame([], $repair->findWords());
    $this->assertSame([self::SID], $this->recordings((int) $word->id()));
  }

  /**
   * The repair finds, reports and fixes words, once.
   */
  public function testRepair(): void {
    $repair = \Drupal::service('mukurtu_migrate.recording_repair');
    $this->assertFalse($repair->migrationsRan());
    $this->assertSame([], $repair->findWords());

    $this->installMigrationConfig('mukurtu_cms_v3_dictionary_word');
    $jala = $this->migrateOldWord('jala', [self::SID]);
    $missing = $this->migrateOldWord('missing', [self::SID, 500]);
    $edited = $this->migrateOldWord('edited', [self::SID]);
    $this->editAfterMigration($edited);
    $right = $this->migrateOldWord('already right', [self::MID]);
    $this->setCutoff();
    $this->assertTrue($repair->migrationsRan());

    $words = $repair->findWords();
    $this->assertSame([(int) $jala->id(), (int) $missing->id(), (int) $edited->id()], array_keys($words));
    $this->assertSame(RecordingRepair::ACTION_FIX, $words[$jala->id()]['action']);
    $this->assertSame([self::MID], $words[$jala->id()]['correct']);
    $this->assertSame(RecordingRepair::ACTION_NO_AUDIO, $words[$missing->id()]['action']);
    $this->assertSame(500, $words[$missing->id()]['missing_sid']);
    $this->assertSame(RecordingRepair::ACTION_EDITED, $words[$edited->id()]['action']);
    // Finding words changes nothing.
    $this->assertSame([self::SID], $this->recordings((int) $jala->id()));

    $suppressed = &drupal_static('mukurtu_notifications_suppress_all', FALSE);
    $this->assertSame(1, $repair->apply($words));
    $this->assertFalse($suppressed);

    $this->assertSame([self::MID], $this->recordings((int) $jala->id()));
    $this->assertSame([self::SID, 500], $this->recordings((int) $missing->id()));
    $this->assertSame([self::SID], $this->recordings((int) $edited->id()));
    $this->assertSame([self::MID], $this->recordings((int) $right->id()));
    $storage = \Drupal::entityTypeManager()->getStorage('node');
    $revisions = $storage->getQuery()->accessCheck(FALSE)->allRevisions()->condition('nid', $jala->id())->count()->execute();
    $this->assertSame(2, (int) $revisions);
    $this->assertSame(
      'Fixed Recording, which pointed at the wrong media after the Mukurtu 3 migration.',
      $storage->loadUnchanged($jala->id())->getRevisionLogMessage(),
    );

    // A fixed word holds media IDs now, so it isn't looked up again.
    $this->assertArrayNotHasKey($jala->id(), $repair->findWords());
    $this->assertSame(0, $repair->apply($repair->findWords()));
  }

  /**
   * The command lists changes, and saves them only with --apply.
   */
  public function testCommand(): void {
    $this->assertStringContainsString("haven't run on this site", $this->runCommand());

    $this->installMigrationConfig('mukurtu_cms_v3_dictionary_word');
    $jala = $this->migrateOldWord('jala', [self::SID]);
    $this->migrateOldWord('missing', [500]);
    $this->setCutoff();

    $output = $this->runCommand();
    $this->assertStringContainsString('jala', $output);
    $this->assertStringContainsString('Skip: no migrated audio for Mukurtu 3 atom 500', $output);
    $this->assertStringContainsString('1 dictionary word would be fixed. Run the command again with --apply to save the changes.', $output);
    $this->assertSame([self::SID], $this->recordings((int) $jala->id()));

    $this->assertStringContainsString('Fixed 1 dictionary word.', $this->runCommand(TRUE));
    $this->assertSame([self::MID], $this->recordings((int) $jala->id()));

    $output = $this->runCommand();
    $this->assertStringNotContainsString('jala', $output);
    $this->assertStringContainsString('No migrated dictionary words need fixing.', $output);
  }

  /**
   * Runs the repair command and returns its output.
   */
  protected function runCommand(bool $apply = FALSE): string {
    $command = new RecordingRepairCommands(\Drupal::service('mukurtu_migrate.recording_repair'));
    $output = new BufferedOutput();
    $command->setInput(new ArrayInput([]));
    $command->setOutput($output);
    $command->repair(['apply' => $apply]);
    return $output->fetch();
  }

}
