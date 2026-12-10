<?php

declare(strict_types = 1);

namespace Drupal\Tests\mukurtu_import\Kernel;

use Drupal\field\Entity\FieldConfig;
use Drupal\field\Entity\FieldStorageConfig;
use Drupal\migrate\MigrateMessage;
use Drupal\migrate\Plugin\MigrationInterface;
use Drupal\mukurtu_import\Entity\MukurtuImportStrategy;
use Drupal\mukurtu_import\Form\ImportFileUploadForm;
use Drupal\mukurtu_import\Form\ImportResultsForm;
use Drupal\mukurtu_import\ImportBatchExecutable;
use Drupal\mukurtu_import\Plugin\views\field\ImportStatus;
use Drupal\node\Entity\Node;

/**
 * Tests the success/no-op gating logic in
 * ImportBatchExecutable::batchFinishedImport().
 *
 * @see https://github.com/MukurtuCMS/Mukurtu-CMS/issues/154
 */
class ImportBatchFinishedSuccessGatingTest extends MukurtuImportTestBase {

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installSchema('mukurtu_import', ['mukurtu_import_log']);
  }

  /**
   * Reads a key from the mukurtu_import private tempstore.
   */
  protected function getTempstoreValue(string $key) {
    return \Drupal::service('tempstore.private')->get('mukurtu_import')->get($key);
  }

  /**
   * A normal successful migration (rows created, no failures) is reported
   * as a success and not a no-op.
   */
  public function testNormalSuccessIsReportedAsSuccess(): void {
    $results = [
      'test_migration' => [
        '@numitems' => 2,
        '@created' => 2,
        '@updated' => 0,
        '@failures' => 0,
        '@ignored' => 0,
        '@name' => 'test_migration',
      ],
    ];

    ImportBatchExecutable::batchFinishedImport(TRUE, $results, []);

    $this->assertTrue($this->getTempstoreValue('batch_results_success'));
    $this->assertFalse((bool) $this->getTempstoreValue('batch_results_noop'));
  }

  /**
   * A migration with row-level failures is not reported as a success, and
   * is not treated as a silent no-op (the failure messages already explain
   * what happened).
   */
  public function testRowFailuresAreNotReportedAsSuccess(): void {
    $results = [
      '12345__1__node' => [
        '@numitems' => 2,
        '@created' => 1,
        '@updated' => 0,
        '@failures' => 1,
        '@ignored' => 0,
        '@name' => '12345__1__node',
      ],
    ];

    ImportBatchExecutable::batchFinishedImport(TRUE, $results, []);

    $this->assertFalse($this->getTempstoreValue('batch_results_success'));
    $this->assertFalse((bool) $this->getTempstoreValue('batch_results_noop'));
  }

  /**
   * A migration that processed rows but created/updated nothing, and
   * reported no per-row failures, is a silent no-op: not a success, and
   * flagged so the results form can say so.
   */
  public function testSilentNoopIsNotReportedAsSuccess(): void {
    $results = [
      'test_migration' => [
        '@numitems' => 3,
        '@created' => 0,
        '@updated' => 0,
        '@failures' => 0,
        '@ignored' => 3,
        '@name' => 'test_migration',
      ],
    ];

    ImportBatchExecutable::batchFinishedImport(TRUE, $results, []);

    $this->assertFalse($this->getTempstoreValue('batch_results_success'));
    $this->assertTrue($this->getTempstoreValue('batch_results_noop'));
  }

  /**
   * A batch made up of multiple migrations (e.g. one file/entity type each)
   * where one migration is a silent no-op but another genuinely created
   * content is not reported as a no-op: content WAS imported, even though
   * not every migration in the batch contributed something.
   */
  public function testSilentNoopInOneMigrationIsNotReportedWhenAnotherMigrationSucceeds(): void {
    $results = [
      'content_migration' => [
        '@numitems' => 3,
        '@created' => 0,
        '@updated' => 0,
        '@failures' => 0,
        '@ignored' => 3,
        '@name' => 'content_migration',
      ],
      'media_migration' => [
        '@numitems' => 15,
        '@created' => 15,
        '@updated' => 0,
        '@failures' => 0,
        '@ignored' => 0,
        '@name' => 'media_migration',
      ],
    ];

    ImportBatchExecutable::batchFinishedImport(TRUE, $results, []);

    $this->assertFalse((bool) $this->getTempstoreValue('batch_results_noop'));
  }

  /**
   * An end-to-end import that engineers a real row failure (an ambiguous
   * mukurtu_entity_lookup match, which throws a MigrateException) results
   * in getFailedCount() > 0 on the executable, and feeding the executable's
   * accumulated results into batchFinishedImport() yields
   * batch_results_success === FALSE.
   */
  public function testEndToEndRowFailureYieldsUnsuccessfulResult(): void {
    // Set up a self-referencing entity_reference field, as in
    // ImportEntityReferenceTest.
    $field_storage = FieldStorageConfig::create([
      'field_name' => 'field_ref',
      'entity_type' => 'node',
      'type' => 'entity_reference',
      'cardinality' => -1,
      'settings' => [
        'target_type' => 'node',
      ],
    ]);
    $field_storage->save();

    FieldConfig::create([
      'field_name' => 'field_ref',
      'entity_type' => 'node',
      'bundle' => 'protocol_aware_content',
      'label' => 'Related Items',
      'settings' => [
        'handler' => 'default:node',
        'handler_settings' => [
          'target_bundles' => [
            'protocol_aware_content' => 'protocol_aware_content',
          ],
          'auto_create' => FALSE,
        ],
      ],
    ])->save();

    // Two nodes sharing the same title make a title-based lookup ambiguous,
    // which trips mukurtu_entity_lookup's "throw on ambiguous match" guard.
    foreach (range(0, 1) as $i) {
      $node = Node::create([
        'title' => 'Duplicate Title',
        'type' => 'protocol_aware_content',
        'status' => TRUE,
        'uid' => $this->currentUser->id(),
      ]);
      $node->setSharingSetting('any');
      $node->setProtocols([$this->protocol]);
      $node->save();
    }

    $data = [
      ['title', 'ref'],
      ['New Node', 'Duplicate Title'],
    ];
    $import_file = $this->createCsvFile($data);

    $mapping = [
      ['target' => 'title', 'source' => 'title'],
      ['target' => 'field_ref', 'source' => 'ref'],
    ];

    // Build the executable directly (rather than via importCsvFile()) so we
    // can read the per-status counters off of it afterward.
    $import_config = MukurtuImportStrategy::create(['uid' => $this->currentUser->id()]);
    $import_config->setTargetEntityTypeId('node');
    $import_config->setTargetBundle('protocol_aware_content');
    $import_config->setMapping($mapping);
    $definition = $import_config->toDefinition($import_file);

    $message = new MigrateMessage();
    $migration_plugin_manager = \Drupal::service('plugin.manager.migration');
    $migration = $migration_plugin_manager->createStubMigration($definition);
    $this->lastMigration = $migration;
    $time = \Drupal::service('datetime.time');
    $translation = \Drupal::service('string_translation');
    $executable = new ImportBatchExecutable(
      $migration,
      $message,
      $this->keyValue,
      $time,
      $translation,
      $migration_plugin_manager,
      [],
    );
    $executable->import();

    $this->assertGreaterThan(0, $executable->getFailedCount());

    $results = [
      $migration->id() => [
        '@numitems' => $executable->getProcessedCount(),
        '@created' => $executable->getCreatedCount(),
        '@updated' => $executable->getUpdatedCount(),
        '@failures' => $executable->getFailedCount(),
        '@ignored' => $executable->getIgnoredCount(),
        '@name' => $migration->id(),
      ],
    ];

    ImportBatchExecutable::batchFinishedImport(TRUE, $results, []);

    $this->assertFalse($this->getTempstoreValue('batch_results_success'));
  }

  /**
   * A migration flagged as fully failed (RESULT_FAILED, e.g. a source
   * plugin exception at rewind() before any row was processed) is not
   * reported as a success, even though every row counter is zero and no
   * per-row failure was ever recorded.
   */
  public function testMigrationFailedFlagIsNotReportedAsSuccess(): void {
    $results = [
      'test_migration' => [
        '@numitems' => 0,
        '@created' => 0,
        '@updated' => 0,
        '@failures' => 0,
        '@ignored' => 0,
        '@migration_failed' => TRUE,
        '@name' => 'test_migration',
      ],
    ];

    ImportBatchExecutable::batchFinishedImport(TRUE, $results, []);

    $this->assertFalse($this->getTempstoreValue('batch_results_success'));
    $this->assertFalse((bool) $this->getTempstoreValue('batch_results_noop'));
  }

  /**
   * An end-to-end import whose migration aborts entirely at rewind() (a
   * cross-migration lookup column doesn't actually exist in the file, so
   * the CSV source throws building the first Row) is reported as
   * unsuccessful, and the real error reaches batch_results_messages with
   * the "in /path/to/File.php line N" suffix stripped.
   *
   * This used to reproduce via a stale template's own "ID" column mapping
   * to a file with no such column, but #1573 intentionally changed that
   * case to fall back to record numbers instead of failing (see
   * ImportStrategyMismatchedColumnsTest). A lookup column passed in from
   * ExecuteImportForm::detectUpstreamDependencies() (used to correlate a
   * row with an upstream migration's real source IDs when importing
   * dependent entity types from separate files) bypasses that fallback,
   * since it's expected to already be validated by the caller rather than
   * user-editable mapping.
   */
  public function testEndToEndMigrationFailureYieldsUnsuccessfulResult(): void {
    $data = [
      ['title'],
      ['New Node'],
    ];
    $import_file = $this->createCsvFile($data);

    $mapping = [
      ['target' => 'title', 'source' => 'title'],
    ];

    $import_config = MukurtuImportStrategy::create(['uid' => $this->currentUser->id()]);
    $import_config->setTargetEntityTypeId('node');
    $import_config->setTargetBundle('protocol_aware_content');
    $import_config->setMapping($mapping);
    $definition = $import_config->toDefinition($import_file, ['Reference Number']);

    $context = [];
    ImportBatchExecutable::batchProcessImportDefinition($definition, [], $context);

    ImportBatchExecutable::batchFinishedImport(TRUE, $context['results'], []);

    $this->assertFalse($this->getTempstoreValue('batch_results_success'));
    $this->assertFalse((bool) $this->getTempstoreValue('batch_results_noop'));

    $messages = $this->getTempstoreValue('batch_results_messages');
    $this->assertNotEmpty($messages);
    $combined = implode(' ', array_column($messages, 'message'));
    // The message text passes through a TranslatableMarkup "@" placeholder,
    // which HTML-escapes it -- this is correct, since it's later inserted
    // as raw markup on the results page.
    $this->assertStringContainsString('is defined as a source ID but has no value.', $combined);
    $this->assertStringNotContainsString('.php line', $combined);
  }

  /**
   * Re-importing an item unchanged records it as Unchanged for the results
   * tables, and still reports the import as a success rather than a no-op.
   *
   * @see https://github.com/MukurtuCMS/Mukurtu-CMS/issues/2309
   */
  public function testUnchangedReimportRecordsOutcomeAndSucceeds(): void {
    $node = Node::create([
      'title' => 'Unchanged Item',
      'type' => 'protocol_aware_content',
      'status' => TRUE,
      'uid' => $this->currentUser->id(),
    ]);
    $node->setSharingSetting('any');
    $node->setProtocols([$this->protocol]);
    $node->save();

    $import_file = $this->createCsvFile([
      ['ID', 'Title', 'Protocols', 'Sharing Setting'],
      [$node->id(), 'Unchanged Item', (string) $this->protocol->id(), 'any'],
    ]);
    $import_config = MukurtuImportStrategy::create(['uid' => $this->currentUser->id()]);
    $import_config->setTargetEntityTypeId('node');
    $import_config->setTargetBundle('protocol_aware_content');
    $import_config->setMapping([
      ['target' => 'nid', 'source' => 'ID'],
      ['target' => 'title', 'source' => 'Title'],
      ['target' => 'field_cultural_protocols/protocols', 'source' => 'Protocols'],
      ['target' => 'field_cultural_protocols/sharing_setting', 'source' => 'Sharing Setting'],
    ]);
    $definition = $import_config->toDefinition($import_file);

    $context = [];
    ImportBatchExecutable::batchProcessImportDefinition($definition, [], $context);
    ImportBatchExecutable::batchFinishedImport(TRUE, $context['results'], []);

    $this->assertTrue($this->getTempstoreValue('batch_results_success'));
    $this->assertFalse((bool) $this->getTempstoreValue('batch_results_noop'));
    $this->assertSame(
      ['node' => [(string) $node->id() => [$node->language()->getId() => 'unchanged']]],
      $this->getTempstoreValue(ImportStatus::TEMPSTORE_KEY),
    );
  }

  /**
   * When several rows touch the same item, the strongest outcome is kept,
   * and rows without an outcome (failures) are skipped.
   */
  public function testStrongestOutcomeWinsPerItem(): void {
    $results = [
      'test_migration' => [
        '@numitems' => 4,
        '@created' => 1,
        '@updated' => 2,
        '@failures' => 1,
        '@ignored' => 0,
        '@name' => 'test_migration',
        'row_details' => [
          ['status' => 'updated', 'outcome' => 'unchanged', 'entity_type_id' => 'node', 'entity_id' => '5', 'langcode' => 'en'],
          ['status' => 'updated', 'outcome' => 'updated', 'entity_type_id' => 'node', 'entity_id' => '5', 'langcode' => 'en'],
          ['status' => 'updated', 'outcome' => 'unchanged', 'entity_type_id' => 'node', 'entity_id' => '5', 'langcode' => 'en'],
          ['status' => 'created', 'outcome' => 'new', 'entity_type_id' => 'media', 'entity_id' => '9', 'langcode' => 'en'],
          ['status' => 'failed', 'source_id' => '3', 'message' => 'Broken row'],
        ],
      ],
    ];

    ImportBatchExecutable::batchFinishedImport(TRUE, $results, []);

    $this->assertSame([
      'node' => ['5' => ['en' => 'updated']],
      'media' => ['9' => ['en' => 'new']],
    ], $this->getTempstoreValue(ImportStatus::TEMPSTORE_KEY));
  }


  /**
   * A row message with quotes is stored as plain text, escaped only once.
   */
  public function testRowMessageIsPlainText(): void {
    $message = 'No collection matches "Collecfn". Use the collection\'s title, ID, or UUID.';
    $results = [
      'test_migration' => [
        '@numitems' => 1,
        '@created' => 0,
        '@updated' => 0,
        '@failures' => 1,
        '@ignored' => 0,
        '@name' => 'test_migration',
        'messages' => [(object) ['src__record_number' => 2, 'message' => $message]],
      ],
    ];

    ImportBatchExecutable::batchFinishedImport(TRUE, $results, []);

    $messages = $this->getTempstoreValue('batch_results_messages');
    $this->assertSame('Row 3: ' . $message, $messages[0]['message']);

    // The results table renders it with the quotes intact.
    $build = ['#theme' => 'item_list', '#items' => [$messages[0]['message']]];
    $html = (string) \Drupal::service('renderer')->renderInIsolation($build);
    $this->assertStringContainsString('Row 3: No collection matches &quot;Collecfn&quot;. Use the collection&#039;s', $html);
    $this->assertStringNotContainsString('&amp;', $html);
  }


  /**
   * The upload form keeps placeholder emphasis but no other markup.
   *
   * @see https://github.com/MukurtuCMS/Mukurtu-CMS/issues/2940
   */
  public function testUploadFormFiltersFileMessages(): void {
    $element = [
      'file_7' => ['selected' => ['#title' => 'data.csv']],
      'file_9' => ['selected' => ['#title' => 'other.csv']],
    ];
    ImportFileUploadForm::appendFileMessages($element, [
      ['fid' => 7, 'message' => 'Row 3: No collection matches "<img src=x>".'],
      ['fid' => 8, 'message' => 'Another file'],
      ['fid' => 9, 'message' => 'Row 2: Communities: This entity (<em class="placeholder">community</em>: <em class="placeholder">2</em>) cannot be referenced.'],
    ]);

    $this->assertSame('data.csv<span class="import--error">Row 3: No collection matches "".</span>', $element['file_7']['selected']['#title']);
    $this->assertSame('other.csv<span class="import--error">Row 2: Communities: This entity (<em class="placeholder">community</em>: <em class="placeholder">2</em>) cannot be referenced.</span>', $element['file_9']['selected']['#title']);
    $this->assertArrayNotHasKey('file_8', $element);
  }

  /**
   * The results table renders placeholder emphasis instead of raw tags.
   *
   * @see https://github.com/MukurtuCMS/Mukurtu-CMS/issues/2940
   */
  public function testResultsTableRendersPlaceholderEmphasis(): void {
    $form = \Drupal::classResolver()->getInstanceFromDefinition(ImportResultsForm::class);
    $method = new \ReflectionMethod($form, 'buildMessagesTable');
    $build = $method->invoke($form, [
      [
        'fid' => 1,
        'message' => "Row 2: Communities: This entity (<em class=\"placeholder\">community</em>: <em class=\"placeholder\">2</em>) cannot be referenced.\nRow 3: Title \"<script>alert(1)</script>\" is too long.",
      ],
    ]);
    $html = (string) \Drupal::service('renderer')->renderInIsolation($build);

    $this->assertStringContainsString('This entity (<em class="placeholder">community</em>: <em class="placeholder">2</em>) cannot be referenced.', $html);
    $this->assertStringNotContainsString('&lt;em', $html);
    $this->assertStringNotContainsString('<script', $html);
    $this->assertStringContainsString('Row 3: Title', $html);
  }

  /**
   * Parents that couldn't be found are a warning, not a failure (#2520).
   *
   * The terms themselves were imported, so the import still succeeds, and
   * the warning joins any set before the batch ran.
   */
  public function testUnresolvedParentsWarnNotFail(): void {
    \Drupal::service('tempstore.private')->get('mukurtu_import')->set('batch_results_warnings', [
      ['fid' => 7, 'message' => 'Earlier warning.'],
    ]);
    $results = [
      '12345__7__taxonomy_term' => [
        '@numitems' => 3,
        '@created' => 3,
        '@updated' => 0,
        '@failures' => 0,
        '@ignored' => 0,
        '@unresolved_parents' => 2,
        '@name' => '12345__7__taxonomy_term',
        'fid' => 7,
        'messages' => [],
      ],
    ];

    ImportBatchExecutable::batchFinishedImport(TRUE, $results, []);

    $this->assertTrue($this->getTempstoreValue('batch_results_success'));
    $this->assertSame([], $this->getTempstoreValue('batch_results_messages'));
    $warnings = $this->getTempstoreValue('batch_results_warnings');
    $this->assertCount(2, $warnings);
    $this->assertSame(7, $warnings[1]['fid']);
    $this->assertSame('2 terms were imported at the top level because their parent terms couldn\'t be found.', (string) $warnings[1]['message']);
  }

}
