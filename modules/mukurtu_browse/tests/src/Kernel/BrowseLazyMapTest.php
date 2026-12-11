<?php

declare(strict_types=1);

namespace Drupal\Tests\mukurtu_browse\Kernel;

use Drupal\KernelTests\KernelTestBase;
use Drupal\mukurtu_browse\Controller\MukurtuBrowseController;
use Drupal\mukurtu_browse\Controller\MukurtuDigitalHeritageBrowseController;
use Drupal\mukurtu_core\LazyViewDisplay;
use Drupal\mukurtu_dictionary\Controller\MukurtuDictionaryController;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;

/**
 * Tests browse pages build their map only when someone switches to it.
 *
 * The map is the most expensive browse mode and brings Leaflet with it, so
 * the pages put a placeholder in its place. List and grid are still built
 * with the page.
 *
 * @see \Drupal\mukurtu_core\LazyViewDisplay
 */
#[Group('mukurtu_browse')]
class BrowseLazyMapTest extends KernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'facets',
    'field',
    'filter',
    'geofield',
    'leaflet',
    'mukurtu_browse',
    'mukurtu_core',
    'mukurtu_dictionary',
    'node',
    'system',
    'text',
    'user',
    'views',
    'views_bulk_operations',
  ];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->container->get('router.builder')->rebuild();
  }

  /**
   * Tests each page's map is a placeholder for the right display.
   */
  #[DataProvider('pageProvider')]
  public function testMapIsPlaceholder(string $controller, string $view_id, string $map_display, array $built, array $classes): void {
    $page = (new $controller())->content();

    $map = $page['#map_results'];
    $this->assertSame('html_tag', $map['#type']);
    $this->assertSame($classes, $map['#attributes']['class']);
    $this->assertSame(LazyViewDisplay::token($view_id, $map_display, ''), $map['#attributes']['data-mukurtu-lazy-view']);
    $this->assertStringStartsWith("/mukurtu/lazy-view/$view_id/$map_display?", $map['#attributes']['data-mukurtu-lazy-view-url']);

    // The other modes are still built with the page.
    foreach ($built as $key => $display_id) {
      $this->assertSame('view', $page[$key]['#type'], $key);
      $this->assertSame($display_id, $page[$key]['#display_id'], $key);
    }
  }

  /**
   * Provides the browse pages.
   */
  public static function pageProvider(): array {
    return [
      'browse' => [
        MukurtuBrowseController::class,
        'mukurtu_browse',
        'mukurtu_browse_block_map',
        ['#list_results' => 'mukurtu_browse_block', '#grid_results' => 'mukurtu_browse_block_grid'],
        ['browse-content', 'map'],
      ],
      'digital heritage' => [
        MukurtuDigitalHeritageBrowseController::class,
        'mukurtu_digital_heritage_browse',
        'mukurtu_digital_heritage_browse_block_map',
        [
          '#list_results' => 'mukurtu_digital_heritage_browse_block',
          '#grid_results' => 'mukurtu_digital_heritage_browse_block_grid',
        ],
        ['browse-content', 'map'],
      ],
      'dictionary' => [
        MukurtuDictionaryController::class,
        'mukurtu_dictionary',
        'mukurtu_dictionary_block_map',
        ['#list_results' => 'mukurtu_dictionary_block'],
        ['map'],
      ],
    ];
  }

}
