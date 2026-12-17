<?php

declare(strict_types=1);

namespace Drupal\Tests\mukurtu_core\Kernel;

use Drupal\Core\Ajax\AjaxResponse;
use Drupal\Core\Cache\CacheableResponseInterface;
use Drupal\mukurtu_core\Controller\LazyViewDisplayController;
use Drupal\mukurtu_core\LazyViewDisplay;
use Drupal\Tests\views\Kernel\ViewsKernelTestBase;
use Drupal\views\Entity\View;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Tests loading a view display into its placeholder on demand.
 *
 * Browse pages use this for their map, which is expensive to build and is
 * shown only when someone switches to it.
 *
 * @see \Drupal\mukurtu_core\LazyViewDisplay
 * @see \Drupal\mukurtu_core\Controller\LazyViewDisplayController
 */
#[Group('mukurtu_core')]
class LazyViewDisplayTest extends ViewsKernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'field',
    'filter',
    'geofield',
    'leaflet',
    'mukurtu_core',
    'node',
    'text',
    'views_bulk_operations',
  ];

  /**
   * {@inheritdoc}
   */
  public static $testViews = ['test_argument'];

  /**
   * {@inheritdoc}
   */
  protected function setUp($import_test_views = TRUE): void {
    parent::setUp($import_test_views);
    $this->container->get('router.builder')->rebuild();
  }

  /**
   * Calls the controller as the browser would for a placeholder.
   *
   * @param array $placeholder
   *   The placeholder render array.
   * @param array $tamper
   *   Query values to replace in the placeholder's URL.
   */
  protected function load(array $placeholder, array $tamper = []): AjaxResponse {
    $url = parse_url($placeholder['#attributes']['data-mukurtu-lazy-view-url']);
    parse_str($url['query'], $query);
    [, , , $view_id, $display_id] = explode('/', $url['path']);
    $request = Request::create($url['path'], 'GET', $tamper + $query);
    return LazyViewDisplayController::create($this->container)->build($request, $view_id, $display_id);
  }

  /**
   * Returns the HTML the response puts on the page, and where.
   *
   * @return string[]
   *   The selector and the HTML.
   */
  protected function replacement(AjaxResponse $response): array {
    $commands = $response->getCommands();
    $this->assertCount(1, $commands);
    $this->assertSame('insert', $commands[0]['command']);
    $this->assertSame('replaceWith', $commands[0]['method']);
    return [$commands[0]['selector'], (string) $commands[0]['data']];
  }

  /**
   * Tests the placeholder points at the display with a signed URL.
   */
  public function testPlaceholder(): void {
    $placeholder = LazyViewDisplay::placeholder('test_argument', 'default', [2], ['browse-content', 'map']);
    $attributes = $placeholder['#attributes'];
    $token = LazyViewDisplay::token('test_argument', 'default', '2');

    $this->assertSame('div', $placeholder['#tag']);
    $this->assertSame(['browse-content', 'map'], $attributes['class']);
    $this->assertSame($token, $attributes['data-mukurtu-lazy-view']);
    $this->assertSame('/mukurtu/lazy-view/test_argument/default?token=' . $token . '&args=2', $attributes['data-mukurtu-lazy-view-url']);
    $this->assertContains('mukurtu_core/lazy-view-display', $placeholder['#attached']['library']);
  }

  /**
   * Tests the display replaces its placeholder, with the page's arguments.
   */
  public function testLoadsDisplay(): void {
    $placeholder = LazyViewDisplay::placeholder('test_argument', 'default', [2]);
    $response = $this->load($placeholder);
    [$selector, $html] = $this->replacement($response);

    // Cacheable like the page it came from, so the page cache can keep it
    // for anonymous visitors, and dropped when the view changes.
    $this->assertInstanceOf(CacheableResponseInterface::class, $response);
    $this->assertContains('config:views.view.test_argument', $response->getCacheableMetadata()->getCacheTags());
    $this->assertContains('url.query_args', $response->getCacheableMetadata()->getCacheContexts());

    $this->assertSame('[data-mukurtu-lazy-view="' . $placeholder['#attributes']['data-mukurtu-lazy-view'] . '"]', $selector);
    // Row 2 of the test data is George; the others are filtered out.
    $this->assertStringContainsString('George', $html);
    $this->assertStringNotContainsString('Ringo', $html);
  }

  /**
   * Tests a request for anything the server didn't sign is refused.
   */
  #[DataProvider('unsignedProvider')]
  public function testRefusesUnsignedRequests(array $tamper): void {
    $this->expectException(NotFoundHttpException::class);
    $this->load(LazyViewDisplay::placeholder('test_argument', 'default', [2]), $tamper);
  }

  /**
   * Provides changes to a placeholder's signed query.
   */
  public static function unsignedProvider(): array {
    return [
      'no token' => [['token' => '']],
      'wrong token' => [['token' => 'not-a-token']],
      'other arguments' => [['args' => '3']],
    ];
  }

  /**
   * Tests the view's own access check still applies.
   */
  public function testRespectsViewAccess(): void {
    $view = View::load('test_argument');
    $displays = $view->get('display');
    $displays['default']['display_options']['access'] = [
      'type' => 'perm',
      'options' => ['perm' => 'administer views'],
    ];
    $view->set('display', $displays)->save();

    $this->expectException(AccessDeniedHttpException::class);
    $this->load(LazyViewDisplay::placeholder('test_argument', 'default', [2]));
  }

}
