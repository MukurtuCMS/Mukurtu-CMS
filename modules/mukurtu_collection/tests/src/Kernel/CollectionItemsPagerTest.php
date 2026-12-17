<?php

declare(strict_types=1);

namespace Drupal\Tests\mukurtu_collection\Kernel;

use Drupal\Core\Config\FileStorage;
use Drupal\KernelTests\KernelTestBase;
use Drupal\mukurtu_collection\Entity\PersonalCollection;
use Drupal\node\Entity\Node;
use Drupal\node\Entity\NodeType;
use Drupal\user\Entity\Role;
use Drupal\user\Entity\User;
use Drupal\views\Entity\View;
use Drupal\views\Views;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;

/**
 * Tests that collection lists show 20 items at a time and maps show all.
 *
 * Covers the shipped mukurtu_collection_items view and
 * mukurtu_collection_update_40030(), which adds the pager on existing sites.
 */
#[Group('mukurtu_collection')]
class CollectionItemsPagerTest extends KernelTestBase {

  /**
   * {@inheritdoc}
   *
   * The same module set as PersonalCollectionItemsBrowseTest, which explains
   * why node schema needs each of them.
   */
  protected static $modules = [
    'content_moderation',
    'field',
    'file',
    'filter',
    'geofield',
    'image',
    'layout_builder',
    'leaflet',
    'leaflet_views',
    'media',
    'node',
    'og',
    'options',
    'path_alias',
    'system',
    'taxonomy',
    'text',
    'user',
    'views',
    'workflows',
    'mukurtu_core',
    'mukurtu_collection',
    'mukurtu_local_contexts',
    'mukurtu_protocol',
  ];

  /**
   * The number of items in the test collection: one more than a page.
   */
  protected const ITEM_COUNT = 21;

  /**
   * The test personal collection.
   *
   * @var \Drupal\mukurtu_collection\Entity\PersonalCollectionInterface
   */
  protected $collection;

  /**
   * The shipped mukurtu_collection_items view config.
   *
   * @var array
   */
  protected array $shipped;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();

    $this->installEntitySchema('user');
    $this->installEntitySchema('node');
    $this->installEntitySchema('personal_collection');
    $this->installEntitySchema('og_membership');
    $this->installEntitySchema('path_alias');
    $this->installSchema('system', ['sequences']);
    $this->installSchema('node', ['node_access']);
    $this->installConfig(['system']);

    $storage = new FileStorage(\Drupal::service('extension.list.module')->getPath('mukurtu_collection') . '/config/install');
    $this->shipped = $storage->read('views.view.mukurtu_collection_items');
    \Drupal::configFactory()->getEditable('views.view.mukurtu_collection_items')->setData($this->shipped)->save(TRUE);
    \Drupal::moduleHandler()->loadInclude('mukurtu_collection', 'install');

    NodeType::create(['type' => 'page', 'name' => 'Basic page'])->save();
    $role = Role::create(['id' => 'authenticated', 'label' => 'authenticated']);
    $role->grantPermission('access content');
    $role->save();

    $owner = User::create(['name' => $this->randomMachineName()]);
    $owner->save();
    \Drupal::service('current_user')->setAccount($owner);

    $ids = [];
    for ($i = 0; $i < static::ITEM_COUNT; $i++) {
      $node = Node::create([
        'title' => $this->randomMachineName(),
        'type' => 'page',
        'status' => TRUE,
        'uid' => $owner->id(),
      ]);
      $node->save();
      $ids[] = $node->id();
    }
    $this->collection = PersonalCollection::create([
      'name' => $this->randomMachineName(),
      'status' => TRUE,
      'user_id' => $owner->id(),
      'field_items_in_collection' => $ids,
    ]);
    $this->collection->save();
  }

  /**
   * The list and grid displays of both collection types.
   */
  public static function listDisplayProvider(): array {
    return [
      'collection list' => ['mukurtu_collection_items_block'],
      'collection grid' => ['mukurtu_collection_items_block_grid'],
      'personal collection list' => ['mukurtu_personal_collection_items_block'],
      'personal collection grid' => ['mukurtu_personal_collection_items_block_grid'],
    ];
  }

  /**
   * The list and grid displays show 20 items per page.
   */
  #[DataProvider('listDisplayProvider')]
  public function testListsShowTwentyItemsPerPage(string $display_id): void {
    $view = Views::getView('mukurtu_collection_items');
    $view->setDisplay($display_id);
    $pager = $view->display_handler->getOption('pager');
    $this->assertSame('full', $pager['type']);
    $this->assertSame(20, $pager['options']['items_per_page']);
  }

  /**
   * The second page of a personal collection lists the remaining item.
   */
  public function testSecondPageListsTheRest(): void {
    $first = $this->executeDisplay('mukurtu_personal_collection_items_block');
    $this->assertCount(20, $first);

    $second = $this->executeDisplay('mukurtu_personal_collection_items_block', 1);
    $this->assertCount(static::ITEM_COUNT - 20, $second);
    $this->assertEmpty(array_intersect($first, $second));
  }

  /**
   * The maps show every item in the collection.
   */
  public function testMapsShowEveryItem(): void {
    $this->assertCount(static::ITEM_COUNT, $this->executeDisplay('mukurtu_personal_collection_items_block_map'));

    $view = Views::getView('mukurtu_collection_items');
    $view->setDisplay('mukurtu_collection_items_block_map');
    $this->assertSame('none', $view->display_handler->getOption('pager')['type']);
  }

  /**
   * The update gives an unpaged view the same pager as new sites.
   */
  public function testUpdateMatchesShippedView(): void {
    $view = View::load('mukurtu_collection_items');
    $displays = $view->get('display');
    $displays['default']['display_options']['pager'] = ['type' => 'none', 'options' => ['offset' => 0]];
    foreach (['mukurtu_collection_items_block_map', 'mukurtu_personal_collection_items_block_map'] as $map_id) {
      unset($displays[$map_id]['display_options']['pager'], $displays[$map_id]['display_options']['defaults']['pager']);
    }
    $view->set('display', $displays)->save();

    $this->assertStringContainsString('20 items', mukurtu_collection_update_40030());

    $updated = View::load('mukurtu_collection_items')->get('display');
    foreach (['default', 'mukurtu_collection_items_block_map', 'mukurtu_personal_collection_items_block_map'] as $display_id) {
      $this->assertEquals($this->shipped['display'][$display_id]['display_options']['pager'], $updated[$display_id]['display_options']['pager'], "$display_id pager matches the shipped view.");
    }
    $this->assertFalse($updated['mukurtu_personal_collection_items_block_map']['display_options']['defaults']['pager']);
    $this->assertCount(20, $this->executeDisplay('mukurtu_personal_collection_items_block'));
    $this->assertCount(static::ITEM_COUNT, $this->executeDisplay('mukurtu_personal_collection_items_block_map'));

    $this->assertStringContainsString('nothing to change', mukurtu_collection_update_40030(), 'A second run changes nothing.');
  }

  /**
   * The update keeps a pager the site already set.
   */
  public function testUpdateKeepsSitePager(): void {
    $view = View::load('mukurtu_collection_items');
    $displays = $view->get('display');
    $site_pager = ['type' => 'mini', 'options' => ['offset' => 0, 'items_per_page' => 10]];
    $displays['default']['display_options']['pager'] = $site_pager;
    $view->set('display', $displays)->save();

    $this->assertStringContainsString('nothing to change', mukurtu_collection_update_40030());
    $this->assertSame($site_pager['type'], View::load('mukurtu_collection_items')->get('display')['default']['display_options']['pager']['type']);
    $this->assertSame(10, View::load('mukurtu_collection_items')->get('display')['default']['display_options']['pager']['options']['items_per_page']);
  }

  /**
   * Runs a display for the test collection and returns the node IDs.
   */
  protected function executeDisplay(string $display_id, int $page = 0): array {
    $view = Views::getView('mukurtu_collection_items');
    $view->setDisplay($display_id);
    $view->setCurrentPage($page);
    $view->preExecute([(string) $this->collection->id()]);
    $view->execute();
    return array_map(fn($row) => (int) $row->nid, $view->result);
  }

}
