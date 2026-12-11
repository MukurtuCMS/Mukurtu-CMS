<?php

declare(strict_types=1);

namespace Drupal\Tests\mukurtu_gin_custom\Kernel;

use Drupal\KernelTests\KernelTestBase;
use PHPUnit\Framework\Attributes\Group;

/**
 * Tests the mukurtu_gin_custom/mukurtu-gin-custom library definition.
 *
 * hook_page_attachments() attaches this library for every logged-in user and
 * on the public submission pages anonymous visitors can reach (see
 * GinCustomPageAttachmentsTest). A hard dependency on toolbar/toolbar
 * previously bypassed core's "access toolbar" permission gate and loaded
 * toolbar.anti-flicker.js for every visitor, which could read a stale
 * Drupal.toolbar.toolbarState left in sessionStorage from a prior logged-in
 * session and reserve toolbar-height blank space at the top of the page
 * after logout.
 */
#[Group('mukurtu_gin_custom')]
class GinCustomLibraryTest extends KernelTestBase {

  protected static $modules = [
    'mukurtu_gin_custom',
  ];

  /**
   * Tests the library does not pull in toolbar/toolbar for every visitor.
   */
  public function testLibraryDoesNotDependOnToolbar(): void {
    $library = $this->container->get('library.discovery')
      ->getLibraryByName('mukurtu_gin_custom', 'mukurtu-gin-custom');

    $this->assertNotFalse($library);
    $this->assertArrayNotHasKey('toolbar/toolbar', array_flip($library['dependencies'] ?? []));
  }

  /**
   * Tests the library includes the secondary toolbar Escape handler (#2397).
   */
  public function testLibraryIncludesTrayEscape(): void {
    $library = $this->container->get('library.discovery')
      ->getLibraryByName('mukurtu_gin_custom', 'mukurtu-gin-custom');

    $files = array_column($library['js'], 'data');
    $this->assertNotEmpty(array_filter($files, fn($file) => str_ends_with($file, 'js/gin-secondary-tray-escape.js')));
  }

  /**
   * Tests the library includes the sidebar panel focus handling (#2842).
   */
  public function testLibraryIncludesSidebarFocus(): void {
    $library = $this->container->get('library.discovery')
      ->getLibraryByName('mukurtu_gin_custom', 'mukurtu-gin-custom');

    $files = array_column($library['js'], 'data');
    $this->assertNotEmpty(array_filter($files, fn($file) => str_ends_with($file, 'js/gin-sidebar-focus.js')));
  }

  /**
   * Tests the library includes the sticky header scroll offset (#2847).
   */
  public function testLibraryIncludesStickyScrollOffset(): void {
    $library = $this->container->get('library.discovery')
      ->getLibraryByName('mukurtu_gin_custom', 'mukurtu-gin-custom');

    $files = array_column($library['js'], 'data');
    $this->assertNotEmpty(array_filter($files, fn($file) => str_ends_with($file, 'js/gin-sticky-scroll-offset.js')));
  }

  /**
   * Tests the library includes the media library dialog fixes (#2401).
   */
  public function testLibraryIncludesMediaLibraryDialog(): void {
    $library = $this->container->get('library.discovery')
      ->getLibraryByName('mukurtu_gin_custom', 'mukurtu-gin-custom');

    $files = array_column($library['js'], 'data');
    $this->assertNotEmpty(array_filter($files, fn($file) => str_ends_with($file, 'js/media-library-dialog.js')));
  }

  /**
   * Tests select-all-name.js loads with core's tableselect library (#2397).
   */
  public function testTableselectLoadsSelectAllName(): void {
    $library = $this->container->get('library.discovery')
      ->getLibraryByName('core', 'drupal.tableselect');

    $files = array_column($library['js'], 'data');
    $this->assertNotEmpty(array_filter($files, fn($file) => str_ends_with($file, 'mukurtu_gin_custom/js/select-all-name.js')));
  }

  /**
   * Tests gin-sticky-bar-focus.js loads with Gin's more_actions library.
   *
   * Gin's more_actions library adds the links that move focus to and from
   * the sticky Save bar (#2845).
   */
  public function testMoreActionsLoadsStickyBarFocus(): void {
    $this->container->get('theme_installer')->install(['gin']);
    $library = $this->container->get('library.discovery')
      ->getLibraryByName('gin', 'more_actions');

    $files = array_column($library['js'], 'data');
    $this->assertNotEmpty(array_filter($files, fn($file) => str_ends_with($file, 'mukurtu_gin_custom/js/gin-sticky-bar-focus.js')));
    $this->assertContains('core/drupal', $library['dependencies']);
  }

}
