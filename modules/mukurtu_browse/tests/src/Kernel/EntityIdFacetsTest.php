<?php

declare(strict_types=1);

namespace Drupal\Tests\mukurtu_browse\Kernel;

use Drupal\Component\Serialization\Yaml;
use Drupal\field\Entity\FieldConfig;
use Drupal\field\Entity\FieldStorageConfig;
use Drupal\KernelTests\KernelTestBase;
use Drupal\node\Entity\Node;
use Drupal\node\Entity\NodeType;
use Drupal\search_api\Entity\Index;
use Drupal\search_api\Entity\Server;
use Drupal\Tests\user\Traits\UserCreationTrait;
use Drupal\views\Entity\View;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\HttpKernelInterface;

/**
 * Tests facets on IDs of entities other than terms, such as collections.
 *
 * The Community, Collections and Word Lists facets used names, which the
 * transliteration processor turned into "?" for scripts such as Osage, so
 * different names merged. They now use entity IDs and translated labels.
 *
 * @see \Drupal\mukurtu_search\NestedTermFacets::updateShippedFacets()
 * @see \Drupal\mukurtu_browse\EventSubscriber\TermFacetNameRedirectSubscriber
 * @see \Drupal\mukurtu_browse\Service\FacetUrlCodec
 */
#[Group('mukurtu_browse')]
class EntityIdFacetsTest extends KernelTestBase {

  use UserCreationTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'facets',
    'facets_exposed_filters',
    'field',
    'filter',
    'mukurtu_browse',
    'mukurtu_search',
    'node',
    'search_api',
    'search_api_db',
    'system',
    'taxonomy',
    'text',
    'user',
    'views',
  ];

  /**
   * The index the tests use, named like the shipped content index.
   */
  const INDEX = 'mukurtu_default_content_index';

  /**
   * Two collection titles in Osage, the same length, and a shared title.
   */
  const OSAGE_A = '𐓏𐓘𐓻𐓘𐓻𐓟';
  const OSAGE_B = '𐒻𐓟𐒻𐓟𐒻𐓟';
  const SHARED = 'Baskets';

  /**
   * Collection nodes, keyed by title, with the shared title last.
   *
   * @var \Drupal\node\NodeInterface[]
   */
  protected array $collections = [];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();

    $this->installSchema('search_api', ['search_api_item']);
    $this->installSchema('node', ['node_access']);
    $this->installEntitySchema('search_api_task');
    $this->installEntitySchema('user');
    $this->installEntitySchema('node');
    $this->installConfig(['search_api', 'node', 'filter']);
    $this->setUpCurrentUser([], ['access content']);

    NodeType::create(['type' => 'collection', 'name' => 'Collection'])->save();
    NodeType::create(['type' => 'digital_heritage', 'name' => 'Digital heritage'])->save();
    FieldStorageConfig::create([
      'field_name' => 'field_in_collection',
      'entity_type' => 'node',
      'type' => 'entity_reference',
      'cardinality' => -1,
      'settings' => ['target_type' => 'node'],
    ])->save();
    FieldConfig::create([
      'field_name' => 'field_in_collection',
      'entity_type' => 'node',
      'bundle' => 'digital_heritage',
      'settings' => ['handler_settings' => ['target_bundles' => ['collection' => 'collection']]],
    ])->save();

    Server::create([
      'id' => 'test_server',
      'name' => 'Test server',
      'backend' => 'search_api_db',
      'backend_config' => ['database' => 'default:default', 'min_chars' => 3, 'matching' => 'partial'],
      'status' => TRUE,
    ])->save();

    foreach ([self::OSAGE_A, self::OSAGE_B, self::SHARED] as $title) {
      $collection = Node::create(['type' => 'collection', 'title' => $title, 'status' => 1]);
      $collection->save();
      $this->collections[$title] = $collection;
    }
  }

  /**
   * Creates a published item in a collection, returning its ID.
   */
  protected function createItem(string $collection_title): int {
    $node = Node::create([
      'type' => 'digital_heritage',
      'title' => "Item in $collection_title",
      'status' => 1,
      'field_in_collection' => [$this->collections[$collection_title]->id()],
    ]);
    $node->save();
    return (int) $node->id();
  }

  /**
   * Creates the index, with transliteration on every field like shipped.
   */
  protected function createIndex(array $fields): void {
    $field_settings = [];
    foreach ($fields as $field_id => [$property_path, $type]) {
      $field_settings[$field_id] = [
        'label' => $field_id,
        'datasource_id' => 'entity:node',
        'property_path' => $property_path,
        'type' => $type,
      ];
    }
    Index::create([
      'id' => self::INDEX,
      'name' => 'Test index',
      'status' => TRUE,
      'server' => 'test_server',
      'datasource_settings' => ['entity:node' => []],
      'tracker_settings' => ['default' => []],
      'field_settings' => $field_settings,
      'processor_settings' => [
        'transliteration' => [
          'weights' => ['preprocess_index' => -20, 'preprocess_query' => -20],
          'all_fields' => TRUE,
          'fields' => array_keys($field_settings),
        ],
      ],
      'options' => ['index_directly' => FALSE],
    ])->save();
  }

  /**
   * Gets the facet values and counts for a field, sorted by value.
   */
  protected function facetValues(string $field_id): array {
    $query = Index::load(self::INDEX)->query();
    $query->setOption('search_api_facets', [
      $field_id => [
        'field' => $field_id,
        'limit' => 0,
        'operator' => 'or',
        'min_count' => 1,
        'missing' => FALSE,
      ],
    ]);
    $values = [];
    foreach ($query->execute()->getExtraData('search_api_facets')[$field_id] ?? [] as $result) {
      $values[trim((string) $result['filter'], '"')] = (int) $result['count'];
    }
    ksort($values);
    return $values;
  }

  /**
   * Osage names merge into "?" as names, and stay separate as IDs.
   */
  public function testOsageCollectionsStaySeparate(): void {
    $this->createIndex([
      'collections' => ['field_in_collection:entity:title', 'string'],
      'collection_id' => ['field_in_collection', 'integer'],
    ]);
    $this->createItem(self::OSAGE_A);
    $this->createItem(self::OSAGE_B);
    $this->createItem(self::OSAGE_B);
    Index::load(self::INDEX)->indexItems();

    // The bug: both titles become the same string of question marks.
    $this->assertSame(['??????' => 3], $this->facetValues('collections'));

    $a = (string) $this->collections[self::OSAGE_A]->id();
    $b = (string) $this->collections[self::OSAGE_B]->id();
    $expected = [$a => 1, $b => 2];
    ksort($expected);
    $this->assertSame($expected, $this->facetValues('collection_id'));
  }

  /**
   * Builds the shipped Collections filter as it was before the update.
   */
  protected function oldCollectionsFilter(): array {
    $path = \Drupal::service('extension.list.module')->getPath('mukurtu_browse');
    $shipped = Yaml::decode(file_get_contents("$path/config/install/views.view.mukurtu_digital_heritage_browse.yml"));
    $filter = $shipped['display']['default']['display_options']['filters']['facets_collections'];
    $filter['field'] = 'facets_collections';
    $filter['hierarchy'] = TRUE;
    unset($filter['facet']['processor_configs']['translate_entity']);
    $filter['facet']['processor_configs']['hierarchy_processor'] = [
      'processor_id' => 'hierarchy_processor',
      'weights' => ['build' => 100],
      'settings' => [],
    ];
    return $filter;
  }

  /**
   * Creates the digital heritage browse view with the given facet filters.
   */
  protected function createView(array $filters): void {
    View::create([
      'id' => 'mukurtu_digital_heritage_browse',
      'label' => 'Browse',
      'base_table' => 'search_api_index_' . self::INDEX,
      'display' => [
        'default' => [
          'id' => 'default',
          'display_plugin' => 'default',
          'display_title' => 'Default',
          'position' => 0,
          'display_options' => ['filters' => $filters],
        ],
      ],
    ])->save();
  }

  /**
   * Gets a stored facet filter.
   */
  protected function storedFilter(string $filter_id): array {
    return View::load('mukurtu_digital_heritage_browse')->get('display')['default']['display_options']['filters'][$filter_id];
  }

  /**
   * The update moves the facet onto IDs, flat, with translated labels.
   *
   * It doesn't nest: the taxonomy hierarchy would look up term parents by
   * collection IDs. Its translate_entity settings come from the shipped
   * filter with the same ID, so the Community facet keeps listing
   * community-only communities. A facet a site changed is left alone.
   */
  public function testUpdateMovesFacetOntoIds(): void {
    $this->createIndex(['collections' => ['field_in_collection:entity:title', 'string']]);
    $site_changed = ['id' => 'facets_site'] + $this->oldCollectionsFilter();
    $site_changed['field'] = 'facets_custom';
    $this->createView([
      'facets_collections' => $this->oldCollectionsFilter(),
      // On the collections field here; the settings are what's checked.
      'facets_community_title' => ['id' => 'facets_community_title'] + $this->oldCollectionsFilter(),
      'facets_site' => $site_changed,
    ]);
    $this->createItem(self::OSAGE_A);

    $sandbox = [];
    $service = \Drupal::service('mukurtu_search.nested_term_facets');
    $config_dir = \Drupal::service('extension.list.module')->getPath('mukurtu_browse') . '/config/install';
    $filters = [
      'mukurtu_digital_heritage_browse' => [
        'facets_collections' => ['facets_collections', 'facets_collection_id'],
        'facets_community_title' => ['facets_collections', 'facets_collection_id'],
        'facets_site' => ['facets_collections', 'facets_collection_id'],
      ],
    ];
    do {
      $indexed = $service->updateShippedFacets($sandbox, $config_dir, self::INDEX, ['collection_id'], $filters);
    } while ($sandbox['#finished'] < 1);

    // The three collections and the item.
    $this->assertSame(4, $indexed);
    $this->assertNotNull(Index::load(self::INDEX)->getField('collection_id'));
    $filter = $this->storedFilter('facets_collections');
    $this->assertSame('facets_collection_id', $filter['field']);
    $this->assertFalse($filter['hierarchy']);
    $this->assertArrayHasKey('translate_entity', $filter['facet']['processor_configs']);
    $this->assertArrayNotHasKey('hierarchy_processor', $filter['facet']['processor_configs']);
    $this->assertSame([], $filter['facet']['processor_configs']['translate_entity']['settings']);
    $community = $this->storedFilter('facets_community_title');
    $this->assertSame(['skip_access_check' => TRUE], $community['facet']['processor_configs']['translate_entity']['settings']);
    $this->assertSame($site_changed, $this->storedFilter('facets_site'));

    $id = (string) $this->collections[self::OSAGE_A]->id();
    $this->assertSame([$id => 1], $this->facetValues('collection_id'));
  }

  /**
   * Sends a request through the old-link redirect.
   */
  protected function redirect(array $query): RequestEvent {
    $request = Request::create('/digital-heritage', 'GET', $query);
    $request->attributes->set('_route', 'mukurtu_browse.browse_digital_heritage_page');
    $event = new RequestEvent($this->container->get('http_kernel'), $request, HttpKernelInterface::MAIN_REQUEST);
    $this->container->get('mukurtu_browse.term_facet_name_redirect')->redirectTermNames($event);
    return $event;
  }

  /**
   * Old links that filter by collection title redirect to its ID.
   *
   * They land on the readable form (#659), with the title kept in Osage. A
   * title shared by two nodes is left alone.
   */
  public function testOldTitleLinksRedirect(): void {
    $this->container->get('router.builder')->rebuild();
    $this->createIndex(['collection_id' => ['field_in_collection', 'integer']]);
    $filter = $this->oldCollectionsFilter();
    $filter['field'] = 'facets_collection_id';
    $this->createView(['facets_collections' => $filter]);

    $event = $this->redirect(['collections' => [self::OSAGE_A => self::OSAGE_A]]);
    $this->assertSame(301, $event->getResponse()?->getStatusCode());
    parse_str((string) parse_url($event->getResponse()->getTargetUrl(), PHP_URL_QUERY), $query);
    $id = (string) $this->collections[self::OSAGE_A]->id();
    $slug = $this->container->get('mukurtu_browse.facet_url_codec')->slug(self::OSAGE_A);
    $this->assertNotSame('', $slug);
    $this->assertSame("$slug-$id", $query['collection']);
    $this->assertArrayNotHasKey('collections', $query);
    $cacheability = $event->getResponse()->getCacheableMetadata();
    $this->assertContains('url.query_args', $cacheability->getCacheContexts());
    $this->assertContains('node_list', $cacheability->getCacheTags());

    Node::create(['type' => 'collection', 'title' => self::SHARED, 'status' => 1])->save();
    $this->assertNull($this->redirect(['collections' => [self::SHARED => self::SHARED]])->getResponse());

    // With utf8mb4_general_ci (MariaDB 10, MySQL 5.7) the database finds
    // both Osage titles for either one. A link to a deleted collection must
    // not go to the other.
    $this->collections[self::OSAGE_A]->delete();
    $this->assertNull($this->redirect(['collections' => [self::OSAGE_A => self::OSAGE_A]])->getResponse());
  }

  /**
   * The redirect finds entities the viewer can't view only if the facet does.
   *
   * The Community facet lists community-only communities to non-members.
   * Without a node grants module nothing hides a node from an access-checked
   * query, so this checks the setting the lookup is given.
   */
  public function testRedirectFollowsFacetAccessCheck(): void {
    $this->createIndex(['collection_id' => ['field_in_collection', 'integer']]);
    $filter = $this->oldCollectionsFilter();
    $filter['field'] = 'facets_collection_id';
    $skipping = ['id' => 'facets_skipping'] + $filter;
    $skipping['expose']['identifier'] = 'skipping';
    $skipping['facet']['processor_configs']['translate_entity'] = [
      'processor_id' => 'translate_entity',
      'weights' => ['build' => 5],
      'settings' => ['skip_access_check' => TRUE],
    ];
    $this->createView(['facets_collections' => $filter, 'facets_skipping' => $skipping]);

    $facets = $this->container->get('mukurtu_browse.facet_url_codec')->getEntityFacets('mukurtu_digital_heritage_browse');
    $this->assertTrue($facets['collections']['access_check']);
    $this->assertFalse($facets['skipping']['access_check']);
  }

}
