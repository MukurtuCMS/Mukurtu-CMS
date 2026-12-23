<?php

declare(strict_types=1);

namespace Drupal\Tests\mukurtu_browse\Kernel;

use Drupal\Component\Serialization\Yaml;
use Drupal\field\Entity\FieldConfig;
use Drupal\field\Entity\FieldStorageConfig;
use Drupal\KernelTests\KernelTestBase;
use Drupal\language\Entity\ConfigurableLanguage;
use Drupal\mukurtu_browse\EventSubscriber\TermFacetNameRedirectSubscriber;
use Drupal\mukurtu_browse\Hook\FacetUrlHooks;
use Drupal\mukurtu_browse\Service\FacetUrlCodec;
use Drupal\node\Entity\Node;
use Drupal\node\Entity\NodeType;
use Drupal\node\NodeInterface;
use Drupal\search_api\Entity\Index;
use Drupal\search_api\Entity\Server;
use Drupal\Tests\user\Traits\UserCreationTrait;
use Drupal\views\Entity\View;
use Drupal\views\Views;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\HttpKernelInterface;

/**
 * Tests readable facet URLs on the browse and dictionary pages (#659).
 *
 * The facet checkboxes submit ?collections[3]=3, and pages are linked with
 * ?collection=baskets-3: a name for people, and the ID the site reads.
 *
 * @see \Drupal\mukurtu_browse\Service\FacetUrlCodec
 * @see \Drupal\mukurtu_browse\EventSubscriber\TermFacetNameRedirectSubscriber
 * @see \Drupal\mukurtu_browse\Hook\FacetUrlHooks
 */
#[Group('mukurtu_browse')]
class FacetUrlCodecTest extends KernelTestBase {

  use UserCreationTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'content_translation',
    'facets',
    'facets_exposed_filters',
    'field',
    'filter',
    'language',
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
   * The view the tests use, as on the Digital Heritage browse page.
   */
  const VIEW = 'mukurtu_digital_heritage_browse';

  /**
   * The route of the Digital Heritage browse page.
   */
  const ROUTE = 'mukurtu_browse.browse_digital_heritage_page';

  /**
   * A collection title in Osage.
   */
  const OSAGE = '𐓏𐓘𐓻𐓘𐓻𐓟';

  /**
   * The codec under test.
   */
  protected FacetUrlCodec $codec;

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
    $this->installConfig(['search_api', 'node', 'filter', 'language']);
    // User 1 bypasses access, so the current user is the second.
    $this->createUser();
    $this->setUpCurrentUser([], ['access content']);
    $this->container->get('router.builder')->rebuild();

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
    Index::create([
      'id' => 'mukurtu_default_content_index',
      'name' => 'Test index',
      'status' => TRUE,
      'server' => 'test_server',
      'datasource_settings' => ['entity:node' => []],
      'tracker_settings' => ['default' => []],
      'field_settings' => [
        'collection_id' => [
          'label' => 'Collection',
          'datasource_id' => 'entity:node',
          'property_path' => 'field_in_collection',
          'type' => 'integer',
        ],
      ],
      'options' => ['index_directly' => FALSE],
    ])->save();

    // The shipped Collections facet, on collection IDs.
    $path = \Drupal::service('extension.list.module')->getPath('mukurtu_browse');
    $shipped = Yaml::decode(file_get_contents("$path/config/install/views.view.mukurtu_digital_heritage_browse.yml"));
    $filter = $shipped['display']['default']['display_options']['filters']['facets_collections'];
    $filter['field'] = 'facets_collection_id';
    View::create([
      'id' => self::VIEW,
      'label' => 'Browse',
      'base_table' => 'search_api_index_mukurtu_default_content_index',
      'display' => [
        'default' => [
          'id' => 'default',
          'display_plugin' => 'default',
          'display_title' => 'Default',
          'position' => 0,
          'display_options' => ['filters' => ['facets_collections' => $filter]],
        ],
      ],
    ])->save();

    $this->codec = $this->container->get('mukurtu_browse.facet_url_codec');
  }

  /**
   * Creates a collection.
   */
  protected function collection(string $title, bool $published = TRUE): NodeInterface {
    $collection = Node::create(['type' => 'collection', 'title' => $title, 'status' => (int) $published]);
    $collection->save();
    return $collection;
  }

  /**
   * Sends a Digital Heritage browse request through the subscriber.
   */
  protected function request(array $query): RequestEvent {
    $request = Request::create('/digital-heritage', 'GET', $query);
    $request->setSession($this->container->get('request_stack')->getCurrentRequest()->getSession());
    $request->attributes->set('_route', self::ROUTE);
    $event = new RequestEvent($this->container->get('http_kernel'), $request, HttpKernelInterface::MAIN_REQUEST);
    $this->container->get('mukurtu_browse.term_facet_name_redirect')->redirectTermNames($event);
    return $event;
  }

  /**
   * Gets the query a redirect goes to.
   */
  protected function target(RequestEvent $event): array {
    $this->assertSame(301, $event->getResponse()?->getStatusCode());
    parse_str((string) parse_url($event->getResponse()->getTargetUrl(), PHP_URL_QUERY), $query);
    return $query;
  }

  /**
   * Names keep their script, with words joined by hyphens.
   */
  #[DataProvider('slugProvider')]
  public function testSlug(string $label, string $expected): void {
    $this->assertSame($expected, $this->codec->slug($label));
  }

  /**
   * Labels and their readable form.
   */
  public static function slugProvider(): array {
    return [
      'words' => ['Plants & Animals', 'plants-animals'],
      'accents' => ['Café du Monde', 'café-du-monde'],
      // Osage capitals become small letters, never "?".
      'osage' => ['𐒻𐓟 / Osage Nation', '𐓣𐓟-osage-nation'],
      'digits' => ['1900s Photos', '1900s-photos'],
      'emoji and punctuation' => ['🌿 "Weaving"!', 'weaving'],
      'nothing readable' => [' -- ', ''],
      'long' => [str_repeat('a', 70), str_repeat('a', 60)],
      'long, cut at a word' => [str_repeat('a', 59) . ' bcd', str_repeat('a', 59)],
    ];
  }

  /**
   * The ID is read from the end of a value.
   */
  public function testIdFromValue(): void {
    $this->assertSame('68', $this->codec->idFromValue('plants-68'));
    $this->assertSame('68', $this->codec->idFromValue('68'));
    $this->assertSame('68', $this->codec->idFromValue('1900s-photos-68'));
    $this->assertNull($this->codec->idFromValue('plants'));
    $this->assertNull($this->codec->idFromValue('plants-'));
    $this->assertNull($this->codec->idFromValue('plants68'));
  }

  /**
   * Exposed input and the readable query convert both ways.
   *
   * Collections with the same title get different values. Facets on other
   * values, such as media types, keep them as they are.
   */
  public function testRoundTrip(): void {
    $osage = $this->collection(self::OSAGE);
    $first = $this->collection('Baskets');
    $second = $this->collection('Baskets');
    $input = [
      'collections' => [
        $osage->id() => $osage->id(),
        $first->id() => $first->id(),
        $second->id() => $second->id(),
      ],
      'media_type' => ['image' => 'image', 'document' => 'document'],
      'search_api_fulltext' => 'woven',
      'page' => '2',
    ];

    $readable = $this->codec->toReadableQuery(self::VIEW, $input);
    $expected = [
      'search_api_fulltext' => 'woven',
      'page' => '2',
      'collection' => mb_strtolower(self::OSAGE) . '-' . $osage->id() . ',baskets-' . $first->id() . ',baskets-' . $second->id(),
      'media' => 'image,document',
    ];
    $this->assertSame($expected, $readable);
    $this->assertEquals($input, $this->codec->toExposedInput(self::VIEW, $readable));
  }

  /**
   * The checkboxes' submission redirects to the readable form.
   */
  public function testSubmissionRedirects(): void {
    $collection = $this->collection('Baskets');
    $id = (string) $collection->id();
    $event = $this->request([
      'collections' => [$id => $id],
      'media_type' => ['image' => 'image'],
      'search_api_fulltext' => 'woven',
    ]);
    $this->assertSame([
      'search_api_fulltext' => 'woven',
      'collection' => "baskets-$id",
      'media' => 'image',
    ], $this->target($event));

    $cacheability = $event->getResponse()->getCacheableMetadata();
    $this->assertContains('url.query_args', $cacheability->getCacheContexts());
    $this->assertContains('node_list', $cacheability->getCacheTags());
    // The Collections facet only lists collections the viewer can view, so
    // the name in the redirect depends on who asks.
    $this->assertSame(0, $cacheability->getCacheMaxAge());
  }

  /**
   * A readable request isn't redirected, and reaches the view as input.
   */
  public function testReadableRequestReachesView(): void {
    $collection = $this->collection('Baskets');
    $id = (string) $collection->id();
    $event = $this->request(['collection' => "baskets-$id", 'media' => 'image,document']);
    $this->assertNull($event->getResponse());
    $expected = ['collections' => [$id => $id], 'media_type' => ['image' => 'image', 'document' => 'document']];
    $facets = $event->getRequest()->attributes->get(TermFacetNameRedirectSubscriber::INPUT_ATTRIBUTE);
    $this->assertSame(self::VIEW, $facets['view']);
    $this->assertEquals($expected, $facets['input']);

    // hook_views_pre_view() gives the view that input, as its checkboxes
    // would have submitted it.
    $this->container->get('request_stack')->push($event->getRequest());
    $view = Views::getView(self::VIEW);
    $view->setDisplay('default');
    $view->preExecute();
    $this->assertEquals($expected, $view->getExposedInput());

    // Other views keep reading the query.
    $other = View::create([
      'id' => 'other',
      'base_table' => 'node_field_data',
      'display' => [
        'default' => [
          'id' => 'default',
          'display_plugin' => 'default',
          'display_title' => 'Default',
          'position' => 0,
        ],
      ],
    ]);
    $other->save();
    $view = Views::getView('other');
    $view->setDisplay('default');
    $view->preExecute();
    $this->assertEquals(['collection' => "baskets-$id", 'media' => 'image,document'], $view->getExposedInput());
    $this->container->get('request_stack')->pop();
  }

  /**
   * Tests that pager links on a readable request stay readable.
   */
  public function testPagerLinksStayReadable(): void {
    $collection = $this->collection('Baskets');
    $id = (string) $collection->id();
    $event = $this->request(['collection' => "baskets-$id", 'sort_by' => 'title']);
    $this->container->get('request_stack')->push($event->getRequest());

    // Views gives the pager the facet filters' checkbox-form input.
    $variables['items']['next']['href'] = "?collection=baskets-$id&sort_by=title&collections%5B$id%5D=$id&page=1";
    $variables['items']['pages'][1]['href'] = "?collections%5B$id%5D=$id&page=0";
    (new FacetUrlHooks())->preprocessPager($variables);
    $this->assertSame("?collection=baskets-$id&sort_by=title&page=1", $variables['items']['next']['href']);
    $this->assertSame("?page=0&collection=baskets-$id", $variables['items']['pages'][1]['href']);
    $this->container->get('request_stack')->pop();

    // Pagers elsewhere are left alone.
    $variables['items']['next']['href'] = "?collections%5B$id%5D=$id&page=1";
    (new FacetUrlHooks())->preprocessPager($variables);
    $this->assertSame("?collections%5B$id%5D=$id&page=1", $variables['items']['next']['href']);
  }

  /**
   * Out-of-date names and bare IDs redirect to the current name.
   */
  public function testOutdatedNamesRedirect(): void {
    $collection = $this->collection('Baskets');
    $id = (string) $collection->id();
    $this->assertSame(['collection' => "baskets-$id"], $this->target($this->request(['collection' => "old-name-$id"])));
    $this->assertSame(['collection' => "baskets-$id"], $this->target($this->request(['collection' => $id])));

    $collection->setTitle('Woven Baskets')->save();
    $this->assertSame(['collection' => "woven-baskets-$id"], $this->target($this->request(['collection' => "baskets-$id"])));

    // A value without an ID is dropped, rather than filtering by nothing.
    $this->assertSame(['page' => '1'], $this->target($this->request(['collection' => 'baskets', 'page' => '1'])));
  }

  /**
   * Names in the site's default language are used in every language.
   */
  public function testDefaultLanguageName(): void {
    ConfigurableLanguage::createFromLangcode('fr')->save();
    $this->container->get('content_translation.manager')->setEnabled('node', 'collection', TRUE);
    $collection = $this->collection('Baskets');
    $collection->addTranslation('fr', ['title' => 'Paniers'])->save();
    $id = (string) $collection->id();
    $this->config('system.site')->set('default_langcode', 'en')->save();
    // Even when the page is in French.
    $this->config('language.negotiation')->set('selected_langcode', 'fr')->save();
    \Drupal::languageManager()->reset();

    $this->assertSame(['collection' => "baskets-$id"], $this->codec->toReadableQuery(self::VIEW, ['collections' => [$id => $id]]));
  }

  /**
   * A collection the viewer can't view isn't named, and isn't cached.
   */
  public function testHiddenCollectionIsNotNamed(): void {
    $hidden = $this->collection('Secret Baskets', FALSE);
    $id = (string) $hidden->id();
    $this->assertFalse($hidden->access('view'));
    $event = $this->request(['collections' => [$id => $id]]);
    $this->assertSame(['collection' => $id], $this->target($event));
    $this->assertSame(0, $event->getResponse()->getCacheableMetadata()->getCacheMaxAge());
    $this->assertNull($this->request(['collection' => $id])->getResponse());
  }

  /**
   * Values that can't be written readably keep the checkbox form.
   *
   * So do names no single collection has, which old links may carry.
   */
  public function testUnreadableValuesStay(): void {
    $this->collection('Baskets');
    $this->collection('Baskets');
    $query = ['media_type' => ['a,b' => 'a,b'], 'collections' => ['Baskets' => 'Baskets']];
    $this->assertNull($this->request($query)->getResponse());
  }

  /**
   * Solr sites keep their own facet URLs.
   */
  public function testSolrIsUntouched(): void {
    $this->config('mukurtu_search.settings')->set('backend', 'solr')->save();
    $this->assertNull($this->codec->getViewForRoute(self::ROUTE));
    $this->assertNull($this->request(['collections' => ['1' => '1']])->getResponse());
  }

}
