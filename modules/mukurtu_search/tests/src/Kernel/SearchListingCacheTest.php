<?php

declare(strict_types=1);

namespace Drupal\Tests\mukurtu_search\Kernel;

use Drupal\Component\Serialization\Yaml;
use Drupal\Core\Cache\Cache;
use Drupal\KernelTests\KernelTestBase;
use Drupal\node\Entity\Node;
use Drupal\node\Entity\NodeType;
use Drupal\search_api\Entity\Index;
use Drupal\search_api\Item\Field;
use Drupal\Tests\user\Traits\UserCreationTrait;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests caching search listings with Search API's tag-based cache.
 *
 * The cache keys results and rendered output by the view's stored cache
 * contexts, plus any cache contexts the search reports. Three things make
 * that safe for Mukurtu's listings, and testShippedListingsStaySafe() fails
 * if any of them changes:
 * - The entity_status processor keeps unpublished content out of the index.
 *   content_access would otherwise let each signed-in user find their own
 *   unpublished content, without telling the cache the search depends on
 *   who they are.
 * - The content_access processor limits results to the user's node grants,
 *   which the views vary by.
 * - The views check access to each result after the search. Search API
 *   records the cache contexts of those checks, so results that depend on
 *   the user are not served to anyone else.
 *
 * Search API's test node index and view are used, with the fields and
 * processors Mukurtu's indexes have added to the index.
 */
#[Group('mukurtu_search')]
#[RunTestsInSeparateProcesses]
class SearchListingCacheTest extends KernelTestBase {

  use UserCreationTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'field',
    'mukurtu_browse',
    'mukurtu_search',
    'node',
    'rest',
    'search_api',
    'search_api_db',
    'search_api_test',
    'search_api_test_node_indexing',
    'search_api_test_views',
    'serialization',
    'system',
    'text',
    'user',
    'views',
    'views_test_data',
  ];

  /**
   * The test view and display.
   */
  protected const VIEW_ID = 'search_api_test_node_view';
  protected const DISPLAY_ID = 'page_1';

  /**
   * The shipped search listings, by the module that provides each.
   */
  protected const SHIPPED_VIEWS = [
    'mukurtu_browse' => 'mukurtu_browse',
    'mukurtu_browse_by_map' => 'mukurtu_browse',
    'mukurtu_browse_collections' => 'mukurtu_browse',
    'mukurtu_digital_heritage_browse' => 'mukurtu_browse',
    'mukurtu_dictionary' => 'mukurtu_dictionary',
    'mukurtu_taxonomy_references' => 'mukurtu_taxonomy',
  ];

  /**
   * Test users, keyed by name.
   *
   * @var array<string, \Drupal\user\UserInterface>
   */
  protected array $users = [];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();

    $this->installSchema('node', ['node_access']);
    $this->installSchema('search_api', ['search_api_item']);
    $this->installEntitySchema('node');
    $this->installEntitySchema('search_api_task');
    $this->installEntitySchema('user');
    $this->installConfig(['node', 'search_api', 'search_api_test_node_indexing', 'search_api_test_views']);

    // UID 1 bypasses access, so take it first.
    $this->createUser();
    // The same permissions as Mukurtu's authenticated role gives everyone.
    // With no node access module, they also get the same node grants.
    foreach (['alice', 'bob', 'carol'] as $name) {
      $this->users[$name] = $this->createUser(['access content', 'view own unpublished content'], $name);
    }

    NodeType::create(['type' => 'page', 'name' => 'Page'])->save();
    $nodes = [
      'Published page' => [TRUE, 'alice'],
      'Alice draft' => [FALSE, 'alice'],
      'Bob draft' => [FALSE, 'bob'],
    ];
    foreach ($nodes as $title => [$status, $owner]) {
      Node::create([
        'type' => 'page',
        'title' => $title,
        'status' => $status,
        'uid' => $this->users[$owner]->id(),
      ])->save();
    }

    // Index what Mukurtu's indexes do: the fields content_access needs, and
    // both processors.
    $index = Index::load('test_node_index');
    $uid = new Field($index, 'uid');
    $uid->setType('integer')->setPropertyPath('uid')->setDatasourceId('entity:node');
    $index->addField($uid);
    $grants = new Field($index, 'node_grants');
    $grants->setType('string')->setPropertyPath('search_api_node_grants')->setDatasourceId(NULL);
    $index->addField($grants);
    $plugin_helper = $this->container->get('search_api.plugin_helper');
    foreach (['content_access', 'entity_status'] as $processor_id) {
      $index->addProcessor($plugin_helper->createProcessorPlugin($index, $processor_id));
    }
    $index->save();
    $index->indexItems();

    // Cache the test view as the update hook does Mukurtu's listings.
    $view = $this->container->get('entity_type.manager')->getStorage('view')->load(self::VIEW_ID);
    $displays = $view->get('display');
    $displays['default']['display_options']['cache'] = ['type' => 'search_api_tag', 'options' => []];
    $view->set('display', $displays)->save();
  }

  /**
   * Renders the view as a user, like a new page request, and returns the HTML.
   */
  protected function renderAs(string $name): string {
    $this->container->get('cache_tags.invalidator')->resetChecksums();
    $this->container->get('current_user')->setAccount($this->users[$name]);
    $view = $this->container->get('entity_type.manager')->getStorage('view')->load(self::VIEW_ID);
    $executable = $this->container->get('views.executable')->get($view);
    $executable->setDisplay(self::DISPLAY_ID);
    $build = $executable->buildRenderable();
    $build['#cache']['contexts'] = Cache::mergeContexts(
      $build['#cache']['contexts'] ?? [],
      $this->container->getParameter('renderer.config')['required_cache_contexts'],
    );
    return (string) $this->container->get('renderer')->renderRoot($build);
  }

  /**
   * Checks whether the results for a user would come from the cache.
   */
  protected function isResultsCacheHit(string $name): bool {
    $this->container->get('cache_tags.invalidator')->resetChecksums();
    $this->container->get('current_user')->setAccount($this->users[$name]);
    $view = $this->container->get('entity_type.manager')->getStorage('view')->load(self::VIEW_ID);
    $executable = $this->container->get('views.executable')->get($view);
    $executable->setDisplay(self::DISPLAY_ID);
    $executable->build();
    return (bool) $executable->getDisplay()->getPlugin('cache')->cacheGet('results');
  }

  /**
   * Tests nobody sees drafts in a cached listing, whoever searched first.
   *
   * Whoever searches first fills the caches, including someone who could
   * find their own drafts if they were indexed.
   */
  #[DataProvider('orderProvider')]
  public function testCachedListingsShowNoDrafts(array $order): void {
    // Twice: the second round is served from the caches.
    foreach ([...$order, ...$order] as $name) {
      $html = $this->renderAs($name);
      $this->assertStringContainsString('Published page', $html, "$name should see the published page.");
      $this->assertStringNotContainsString('Alice draft', $html, "$name should not see a draft.");
      $this->assertStringNotContainsString('Bob draft', $html, "$name should not see a draft.");
    }
  }

  /**
   * Provides search orders.
   */
  public static function orderProvider(): array {
    return [
      'author first' => [['alice', 'bob', 'carol']],
      'other author first' => [['bob', 'alice', 'carol']],
      'someone without drafts first' => [['carol', 'bob', 'alice']],
    ];
  }

  /**
   * Tests users with the same access share one cached copy of the results.
   */
  public function testUsersWithSameAccessShareResults(): void {
    $this->assertFalse($this->isResultsCacheHit('alice'));
    $this->renderAs('alice');
    $this->assertTrue($this->isResultsCacheHit('bob'), 'Bob has the same access as Alice, so he must be served her cached results.');
  }

  /**
   * Tests a cached listing is rebuilt when the collapse settings change.
   *
   * mukurtu_browse_views_query_alter() hides additional multipage item pages
   * and community records depending on mukurtu_search.settings.
   */
  public function testListingDependsOnCollapseSettings(): void {
    $this->container->get('current_user')->setAccount($this->users['alice']);
    $view = $this->container->get('entity_type.manager')->getStorage('view')->load(self::VIEW_ID);
    $executable = $this->container->get('views.executable')->get($view);
    $executable->setDisplay(self::DISPLAY_ID);
    $build = $executable->buildRenderable();
    $this->container->get('renderer')->renderRoot($build);
    $this->assertContains('config:mukurtu_search.settings', $build['#cache']['tags']);
  }

  /**
   * Tests the update hook switches uncached listings and leaves others alone.
   */
  public function testUpdateHook(): void {
    $storage = $this->container->get('entity_type.manager')->getStorage('view');
    $source = $storage->load(self::VIEW_ID);
    // Stand-ins for two shipped listings: one still uncached, one a site has
    // set to cache for a while.
    foreach (['mukurtu_browse' => 'search_api_none', 'mukurtu_dictionary' => 'search_api_time'] as $id => $type) {
      $view = $source->createDuplicate();
      $displays = $view->get('display');
      $displays['default']['display_options']['cache'] = ['type' => $type, 'options' => []];
      $view->set('id', $id)->set('display', $displays)->save();
    }

    require_once $this->container->get('extension.list.module')->getPath('mukurtu_search') . '/mukurtu_search.install';
    $this->assertSame('Search listings now keep their results until content changes: mukurtu_browse.', mukurtu_search_update_40013());

    $browse = $storage->loadUnchanged('mukurtu_browse');
    $this->assertSame('search_api_tag', $browse->getDisplay('default')['display_options']['cache']['type']);
    // The test view's page_2 sets its own time-based cache, which is kept.
    $this->assertSame('search_api_time', $browse->getDisplay('page_2')['display_options']['cache']['type']);
    // page_1 uses the default display's cache, so it is now kept until
    // content changes.
    $this->assertSame(Cache::PERMANENT, $browse->getDisplay('page_1')['cache_metadata']['max-age']);
    $dictionary = $storage->loadUnchanged('mukurtu_dictionary');
    $this->assertSame('search_api_time', $dictionary->getDisplay('default')['display_options']['cache']['type']);

    $this->assertSame('No search listing was set to skip caching; nothing to change.', mukurtu_search_update_40013());
  }

  /**
   * Tests the shipped listings keep what makes caching them safe.
   *
   * See the class comment. If this fails, caching these listings may show
   * people results they should not see.
   */
  public function testShippedListingsStaySafe(): void {
    $modules = dirname($this->container->get('extension.list.module')->getPath('mukurtu_search'));
    $read = fn (string $module, string $name): array => Yaml::decode(file_get_contents("$modules/$module/config/install/$name.yml"));
    $index_modules = [];
    foreach (glob("$modules/*/config/install/search_api.index.*.yml") as $file) {
      $index_modules[basename($file, '.yml')] = basename(dirname($file, 3));
    }

    foreach (self::SHIPPED_VIEWS as $view_id => $module) {
      $view = $read($module, "views.view.$view_id");
      $index_id = substr($view['base_table'], strlen('search_api_index_'));
      $index = $read($index_modules["search_api.index.$index_id"], "search_api.index.$index_id");
      foreach (['entity_status', 'content_access'] as $processor_id) {
        $this->assertArrayHasKey($processor_id, $index['processor_settings'], "$view_id: index $index_id must use $processor_id.");
      }

      foreach ($view['display'] as $display_id => $display) {
        $options = $display['display_options'];
        $defaults = $view['display']['default']['display_options'];
        $cache = $options['cache']['type'] ?? $defaults['cache']['type'];
        $this->assertSame('search_api_tag', $cache, "$view_id $display_id cache");
        $query = $options['query']['options'] ?? $defaults['query']['options'];
        $this->assertFalse($query['skip_access'], "$view_id $display_id must check access to each result.");
        $this->assertFalse($query['bypass_access'], "$view_id $display_id must not bypass access.");
      }
    }
  }

}
