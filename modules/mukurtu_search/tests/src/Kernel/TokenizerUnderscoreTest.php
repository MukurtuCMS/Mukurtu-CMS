<?php

declare(strict_types=1);

namespace Drupal\Tests\mukurtu_search\Kernel;

use Drupal\Component\Serialization\Yaml;
use Drupal\entity_test\Entity\EntityTestMulRevChanged;
use Drupal\KernelTests\KernelTestBase;
use Drupal\search_api\Entity\Index;
use Drupal\search_api\Entity\Server;
use PHPUnit\Framework\Attributes\Group;

/**
 * Tests that underscores split words in search (#2813).
 *
 * The tokenizer deleted underscores, so a file name such as
 * "1502032_box26_field_notes2_dance_songs_transcript_part1.pdf" became one
 * word, longer than the database backend's 50-character limit. Indexing
 * logged a warning, and none of the words in it could be found.
 *
 * mukurtu_search itself is not enabled here, since its dependency chain is
 * not needed. The install file is required directly.
 */
#[Group('mukurtu_search')]
class TokenizerUnderscoreTest extends KernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'entity_test',
    'field',
    'search_api',
    'search_api_db',
    'system',
    'text',
    'user',
  ];

  /**
   * The file name from the issue.
   */
  protected const FILE_NAME = '1502032_box26_field_notes2_dance_songs_transcript_part1.pdf';

  /**
   * The indexes the update hook changes.
   */
  protected const INDEX_IDS = [
    'mukurtu_default_content_index',
    'mukurtu_browse_auto_index',
    'mukurtu_dictionary_index',
    'mukurtu_collection_index',
  ];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();

    $this->installSchema('search_api', ['search_api_item']);
    $this->installEntitySchema('entity_test_mulrev_changed');
    $this->installEntitySchema('search_api_task');
    $this->installEntitySchema('user');
    $this->installConfig(['search_api']);

    // Same backend settings as search_api.server.mukurtu_database_server.
    Server::create([
      'id' => 'test_server',
      'name' => 'Test server',
      'backend' => 'search_api_db',
      'backend_config' => [
        'database' => 'default:default',
        'min_chars' => 3,
        'matching' => 'partial',
      ],
      'status' => TRUE,
    ])->save();
  }

  /**
   * Creates an index with the shipped tokenizer settings.
   *
   * @param string $id
   *   The index ID.
   * @param string $ignored
   *   The tokenizer's "ignored" setting.
   */
  protected function createIndex(string $id, string $ignored): Index {
    $index = Index::create([
      'id' => $id,
      'name' => $id,
      'status' => TRUE,
      'server' => 'test_server',
      'datasource_settings' => [
        'entity:entity_test_mulrev_changed' => [],
      ],
      'tracker_settings' => [
        'default' => [],
      ],
      'field_settings' => [
        'name' => [
          'label' => 'Name',
          'datasource_id' => 'entity:entity_test_mulrev_changed',
          'property_path' => 'name',
          'type' => 'text',
        ],
      ],
      'processor_settings' => [
        'ignorecase' => [
          'all_fields' => TRUE,
          'weights' => ['preprocess_index' => -20, 'preprocess_query' => -20],
        ],
        'tokenizer' => [
          'all_fields' => TRUE,
          'spaces' => '',
          'ignored' => $ignored,
          'overlap_cjk' => 1,
          'minimum_word_size' => '3',
          'weights' => ['preprocess_index' => -6, 'preprocess_query' => -6],
        ],
      ],
      'options' => [
        'cron_limit' => -1,
        'index_directly' => FALSE,
      ],
    ]);
    $index->save();
    return $index;
  }

  /**
   * Saves an entity named with the file name.
   */
  protected function createFileNameEntity(): int {
    $entity = EntityTestMulRevChanged::create([
      'name' => static::FILE_NAME,
      'type' => 'entity_test_mulrev_changed',
    ]);
    $entity->save();
    return (int) $entity->id();
  }

  /**
   * Returns the IDs of the entities a search finds.
   */
  protected function search(string $index_id, string $keys): array {
    $ids = [];
    foreach (Index::load($index_id)->query()->keys($keys)->execute() as $item) {
      $ids[] = (int) $item->getOriginalObject()->getValue()->id();
    }
    return $ids;
  }

  /**
   * Words in a file name with underscores can be found.
   */
  public function testWordsInFileNameAreFound(): void {
    $this->createIndex('old_index', '._-');
    $this->createIndex('new_index', '.-');
    $id = $this->createFileNameEntity();
    Index::load('old_index')->indexItems();
    Index::load('new_index')->indexItems();

    foreach (['transcript', 'dance', 'field', 'box26'] as $word) {
      $this->assertSame([], $this->search('old_index', $word), "Before the fix, \"$word\" isn't found.");
      $this->assertSame([$id], $this->search('new_index', $word), "\"$word\" is found.");
    }
    // A search with underscores is split the same way.
    $this->assertSame([$id], $this->search('new_index', 'dance_songs'));
  }

  /**
   * Hyphens and periods still join words, as before.
   */
  public function testHyphensAndPeriodsStillJoinWords(): void {
    $index = $this->createIndex('new_index', '.-');
    $tokens = [];
    $processor = $index->getProcessor('tokenizer');
    $method = new \ReflectionMethod($processor, 'simplifyText');
    foreach (['well-known', 'e.g.', 'field_notes'] as $text) {
      $tokens[$text] = $method->invoke($processor, $text);
    }
    $this->assertSame('wellknown', $tokens['well-known']);
    $this->assertSame('eg', $tokens['e.g.']);
    $this->assertSame('field notes', $tokens['field_notes']);
  }

  /**
   * The update hook changes the shipped setting and queues a reindex.
   */
  public function testUpdateHookChangesShippedSetting(): void {
    foreach (static::INDEX_IDS as $index_id) {
      $this->createIndex($index_id, '._-');
    }
    // A site that set its own value keeps it.
    $collection = Index::load('mukurtu_collection_index');
    $tokenizer = $collection->getProcessor('tokenizer');
    $tokenizer->setConfiguration(['ignored' => '._-#'] + $tokenizer->getConfiguration());
    $collection->save();

    $this->createFileNameEntity();
    foreach (static::INDEX_IDS as $index_id) {
      Index::load($index_id)->indexItems();
      $this->assertSame(0, Index::load($index_id)->getTrackerInstance()->getRemainingItemsCount());
    }

    $module_path = \Drupal::service('extension.list.module')->getPath('mukurtu_search');
    require_once $module_path . '/mukurtu_search.install';
    mukurtu_search_update_40012();

    foreach (['mukurtu_default_content_index', 'mukurtu_browse_auto_index', 'mukurtu_dictionary_index'] as $index_id) {
      $index = Index::load($index_id);
      $this->assertSame('.-', $index->getProcessor('tokenizer')->getConfiguration()['ignored'], "$index_id no longer ignores underscores.");
      $this->assertSame(1, $index->getTrackerInstance()->getRemainingItemsCount(), "$index_id is queued for reindexing.");
    }
    $collection = Index::load('mukurtu_collection_index');
    $this->assertSame('._-#', $collection->getProcessor('tokenizer')->getConfiguration()['ignored']);
    $this->assertSame(0, $collection->getTrackerInstance()->getRemainingItemsCount());
  }

  /**
   * New sites get the same setting as the update hook gives existing ones.
   */
  public function testShippedConfigMatchesUpdateHook(): void {
    $module_list = \Drupal::service('extension.list.module');
    $files = [
      'mukurtu_default_content_index' => 'mukurtu_browse',
      'mukurtu_browse_auto_index' => 'mukurtu_search',
      'mukurtu_dictionary_index' => 'mukurtu_dictionary',
      'mukurtu_collection_index' => 'mukurtu_collection',
    ];
    foreach ($files as $index_id => $module) {
      $config = Yaml::decode(file_get_contents($module_list->getPath($module) . "/config/install/search_api.index.$index_id.yml"));
      $this->assertSame('.-', $config['processor_settings']['tokenizer']['ignored'], "$index_id ships without the underscore.");
    }
  }

}
