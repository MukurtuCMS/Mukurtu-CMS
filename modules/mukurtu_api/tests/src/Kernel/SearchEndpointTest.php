<?php

declare(strict_types=1);

namespace Drupal\Tests\mukurtu_api\Kernel;

use Drupal\Component\Serialization\Yaml;
use Drupal\Core\Session\AnonymousUserSession;
use Drupal\facets_exposed_filters\FacetsExposedFiltersHelper;
use Drupal\node\Entity\Node;
use Drupal\search_api\Entity\Index;
use Drupal\search_api\Entity\Server;
use Drupal\views\Entity\View;
use PHPUnit\Framework\Attributes\Group;

/**
 * Tests the app's search endpoint and its facets (#2902).
 *
 * The endpoint runs the website's browse view. This test runs a copy of the
 * shipped view, cut down to the fields its index has here: the fulltext
 * filter, the type and keywords facets, the type and language filters and
 * two sorts, on a database index with the shipped access processors.
 */
#[Group('mukurtu_api')]
final class SearchEndpointTest extends ProtocolFixturesKernelTestBase {

  /**
   * {@inheritdoc}
   *
   * KernelTestBase merges these with the parent class's modules.
   */
  protected static $modules = [
    'facets',
    'facets_exposed_filters',
    'mukurtu_browse',
    'mukurtu_search',
    'search_api',
    'search_api_db',
    'views',
  ];

  /**
   * The shipped index's name, which the view's tables use.
   */
  private const INDEX = 'mukurtu_default_content_index';

  /**
   * The facets the app relies on, by identifier.
   */
  private const SHIPPED_FACETS = [
    'community_title',
    'cultural_protocols',
    'lc_project',
    'lc_label',
    'type',
    'category',
    'collections',
    'media_type',
    'keywords',
  ];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installSchema('search_api', ['search_api_item']);
    $this->installEntitySchema('search_api_task');
    $this->installConfig(['search_api']);

    // A term on both an open and a restricted item: an outsider's count must
    // leave the restricted one out.
    $secret = Node::load($this->fixtures['secret_node']->id());
    $secret->set('field_test_keywords', [$this->fixtures['secret_term'], $this->fixtures['open_term']])->save();

    Server::create([
      'id' => 'test_server',
      'name' => 'Test server',
      'backend' => 'search_api_db',
      'backend_config' => ['database' => 'default:default', 'min_chars' => 3, 'matching' => 'partial'],
      'status' => TRUE,
    ])->save();
    $fields = [
      'title' => ['title', 'string'],
      'title_text' => ['title', 'text'],
      'type' => ['type', 'string'],
      'changed' => ['changed', 'date'],
      'keywords_tid' => ['field_test_keywords', 'integer'],
      'language_with_fallback' => ['language_with_fallback', 'string'],
    ];
    $field_settings = [];
    foreach ($fields as $id => [$path, $type]) {
      $field_settings[$id] = [
        'label' => $id,
        'datasource_id' => $path === 'language_with_fallback' ? NULL : 'entity:node',
        'property_path' => $path,
        'type' => $type,
      ];
    }
    Index::create([
      'id' => self::INDEX,
      'name' => 'Content',
      'status' => TRUE,
      'server' => 'test_server',
      'datasource_settings' => ['entity:node' => []],
      'tracker_settings' => ['default' => []],
      'field_settings' => $field_settings,
      'processor_settings' => [
        'content_access' => ['weights' => ['preprocess_query' => -30]],
        'entity_status' => [],
        'language_with_fallback' => [],
      ],
      'options' => ['index_directly' => FALSE],
    ])->save();
    Index::load(self::INDEX)->indexItems();

    View::create($this->browseView())->save();
  }

  /**
   * Builds a copy of the shipped browse view that this test's index supports.
   */
  private function browseView(): array {
    $view = $this->shippedView();
    unset($view['dependencies'], $view['uuid'], $view['_core']);
    $view['display'] = array_intersect_key($view['display'], ['default' => TRUE, 'mukurtu_browse_block' => TRUE]);
    $options = &$view['display']['default']['display_options'];
    $options['filters'] = array_intersect_key($options['filters'], array_flip([
      'search_api_fulltext',
      'facets_type',
      'facets_name_1',
      'type',
      'language_with_fallback',
    ]));
    $options['filters']['type']['value'] = ['thing' => 'thing', 'collection' => 'collection'];
    $options['filters']['search_api_fulltext']['fields'] = ['title_text'];
    $options['sorts'] = array_intersect_key($options['sorts'], ['title' => TRUE, 'changed' => TRUE]);
    $options['fields'] = [];
    $options['empty'] = [];
    // Better Exposed Filters only changes how the form looks.
    $options['exposed_form'] = ['type' => 'basic', 'options' => []];
    return $view;
  }

  /**
   * Reads the shipped browse view.
   */
  private function shippedView(): array {
    $path = $this->container->get('extension.list.module')->getPath('mukurtu_browse');
    return Yaml::decode(file_get_contents("$path/config/install/views.view.mukurtu_browse.yml"));
  }

  /**
   * Searches as someone.
   *
   * @return array{0: int, 1: array}
   *   The status and the decoded body.
   */
  private function search(string $query, $account): array {
    // Facets keeps processed facets for the rest of the PHP request. Each
    // real HTTP request starts fresh, but these test requests share a process.
    foreach (['processedFacets', 'postExecutedViews'] as $property) {
      (new \ReflectionProperty(FacetsExposedFiltersHelper::class, $property))->setValue(NULL, []);
    }
    [$status, $body] = $this->get('/jsonapi/mukurtu/v1/search' . ($query === '' ? '' : "?$query"), $account);
    return [$status, $body];
  }

  /**
   * Gets the result titles.
   */
  private function titles(array $body): array {
    $titles = array_column(array_column($body['data'] ?? [], 'attributes'), 'title');
    sort($titles);
    return $titles;
  }

  /**
   * Gets a facet's values as value => count, without children.
   */
  private function facet(array $body, string $id): array {
    foreach ($body['meta']['facets'] ?? [] as $facet) {
      if ($facet['id'] === $id) {
        return array_column($facet['values'], 'count', 'value');
      }
    }
    $this->fail("No $id facet.");
  }

  /**
   * Restricted items never appear in results, whatever the search.
   */
  public function testRestrictedItemsNeverAppear(): void {
    $public = ['Public node', 'Public node with restricted media'];
    foreach (['', 'filter[text]=node', 'filter[text]=secret', 'filter[type][]=thing'] as $query) {
      foreach ($this->nonMembers() as $who => $account) {
        [$status, $body] = $this->search($query, $account);
        $this->assertSame(200, $status, "$who: $query " . json_encode($body));
        $this->assertStringNotContainsString('SECRET', json_encode($body['data']), "$who: $query");
        $this->assertNotContains('SECRET node', $this->titles($body), "$who: $query");
      }
    }
    [, $body] = $this->search('filter[text]=node', $this->outsider);
    $this->assertSame($public, $this->titles($body));
    $this->assertSame(2, $body['meta']['count']);

    [, $body] = $this->search('filter[text]=node', $this->member);
    $this->assertSame(['Public node', 'Public node with restricted media', 'SECRET node'], $this->titles($body));
    $this->assertSame(3, $body['meta']['count']);
  }

  /**
   * Facet counts and values leave out what the person can't view.
   */
  public function testFacetsLeakNothing(): void {
    $open = (string) $this->fixtures['open_term']->id();
    $secret = (string) $this->fixtures['secret_term']->id();

    foreach ($this->nonMembers() as $who => $account) {
      [, $body] = $this->search('', $account);
      $keywords = $this->facet($body, 'keywords');
      // Only the open item counts, and the restricted item's own term isn't
      // listed at all, not even with a count of 0.
      $this->assertSame([$open => 1], $keywords, $who);
      $this->assertSame(['thing' => 2], $this->facet($body, 'type'), $who);
    }

    [, $body] = $this->search('', $this->member);
    $keywords = $this->facet($body, 'keywords');
    $this->assertSame(2, $keywords[$open]);
    $this->assertSame(1, $keywords[$secret]);
    $this->assertSame(['collection' => 1, 'thing' => 3], $this->facet($body, 'type'));
  }

  /**
   * A facet filter narrows the results and is marked active.
   */
  public function testFacetFilter(): void {
    $open = (string) $this->fixtures['open_term']->id();
    [$status, $body] = $this->search("filter[keywords][]=$open", $this->member);
    $this->assertSame(200, $status, json_encode($body));
    $this->assertSame(['Public node', 'SECRET node'], $this->titles($body));
    foreach ($body['meta']['facets'] as $facet) {
      if ($facet['id'] === 'keywords') {
        $values = array_column($facet['values'], NULL, 'value');
        $this->assertTrue($values[$open]['active']);
        $this->assertSame('Public term', $values[$open]['label']);
      }
    }

    // An outsider filtering by a term they can't see gets nothing back.
    $secret = (string) $this->fixtures['secret_term']->id();
    [, $body] = $this->search("filter[keywords][]=$secret", $this->outsider);
    $this->assertSame([], $body['data']);
    $this->assertSame(0, $body['meta']['count']);

    // Unknown facets are ignored.
    [$status, $body] = $this->search('filter[nope][]=1', $this->outsider);
    $this->assertSame(200, $status);
    $this->assertSame(2, $body['meta']['count']);
  }

  /**
   * Sorts come from the view, and the chosen one is marked.
   */
  public function testSorts(): void {
    [, $body] = $this->search('sort=title', new AnonymousUserSession());
    $this->assertSame(['newest', 'title'], array_column($body['meta']['sorts'], 'id'));
    $active = array_column($body['meta']['sorts'], 'active', 'id');
    $this->assertTrue($active['title']);
    $this->assertSame(
      ['Public node', 'Public node with restricted media'],
      array_column(array_column($body['data'], 'attributes'), 'title'),
    );
    $this->assertSame('mukurtu--item_summary', $body['data'][0]['type']);

    // An unknown sort falls back to the view's default.
    [, $body] = $this->search('sort=nope', new AnonymousUserSession());
    $active = array_column($body['meta']['sorts'], 'active', 'id');
    $this->assertTrue($active['newest']);

    // With no sort, the view's default is used, as on the website.
    [, $body] = $this->search('', new AnonymousUserSession());
    $this->assertSame(2, $body['meta']['count']);
    $active = array_column($body['meta']['sorts'], 'active', 'id');
    $this->assertTrue($active['newest']);
  }

  /**
   * Pages and their links follow the view's total for the person.
   */
  public function testPaging(): void {
    [, $body] = $this->search('sort=title&page[offset]=0&page[limit]=1', $this->outsider);
    $this->assertSame(['Public node'], $this->titles($body));
    $this->assertSame(2, $body['meta']['count']);
    $this->assertArrayHasKey('next', $body['links']);

    [, $body] = $this->search('sort=title&page[offset]=1&page[limit]=1', $this->outsider);
    $this->assertSame(['Public node with restricted media'], $this->titles($body));
    $this->assertSame(2, $body['meta']['count']);
    $this->assertArrayNotHasKey('next', $body['links']);
  }

  /**
   * The shipped browse view still has what the app relies on.
   *
   * A renamed facet or sort would break apps, so it breaks this test first.
   */
  public function testShippedViewKeepsFacetAndSortNames(): void {
    $options = $this->shippedView()['display']['default']['display_options'];
    $identifiers = [];
    foreach ($options['filters'] as $filter) {
      if ($filter['plugin_id'] === 'facets_filter') {
        $identifiers[] = $filter['expose']['identifier'];
      }
    }
    $this->assertSame(self::SHIPPED_FACETS, $identifiers);
    $this->assertSame(
      ['newest', 'relevance', 'title', 'oldest'],
      array_values(array_map(fn(array $sort) => $sort['expose']['field_identifier'], $options['sorts'])),
    );
  }

}
