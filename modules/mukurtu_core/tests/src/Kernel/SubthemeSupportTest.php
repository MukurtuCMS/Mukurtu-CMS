<?php

declare(strict_types=1);

namespace Drupal\Tests\mukurtu_core\Kernel;

use Drupal\KernelTests\KernelTestBase;
use Drupal\node\NodeInterface;
use PHPUnit\Framework\Attributes\Group;

/**
 * Tests that mukurtu_v4 works when a sub-theme is the active theme (#2718).
 *
 * The mukurtu_v4_subtheme_test fixture has no images folder and no block
 * templates of its own, like a new sub-theme.
 */
#[Group('mukurtu_core')]
class SubthemeSupportTest extends KernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['system', 'user', 'node'];

  /**
   * The sub-theme's machine name.
   */
  protected const SUBTHEME = 'mukurtu_v4_subtheme_test';

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    // mukurtu_v4 lives inside the profile, and the config install scan only
    // looks in the active profile's directories.
    $this->setInstallProfile('mukurtu');
    $this->container->get('theme_installer')->install(['mukurtu_v4', self::SUBTHEME]);
    $this->config('system.theme')->set('default', self::SUBTHEME)->save();
    $this->container->get('theme.manager')->setActiveTheme(
      $this->container->get('theme.initialization')->initTheme(self::SUBTHEME)
    );
    require_once $this->root . '/' . $this->container->get('extension.list.theme')->getPath('mukurtu_v4') . '/mukurtu_v4.theme';
  }

  /**
   * Icons included by mukurtu_v4 templates load from mukurtu_v4's folder.
   *
   * Before the fix, this template looked for the icon in the sub-theme's
   * folder and threw a Twig LoaderError, which broke every browse page.
   */
  public function testQuickActionsIconsRenderInSubtheme(): void {
    $node = $this->createMock(NodeInterface::class);
    $node->method('label')->willReturn('Example');
    $output = (string) $this->container->get('twig')
      ->load('@mukurtu_v4/components/02-molecules/horizontal-card/quick-actions.html.twig')
      ->render([
        'node' => $node,
        'quick_actions' => [
          'icon_actions' => [],
          'overflow_actions' => [['title' => 'Edit', 'url' => '/node/1/edit', 'attributes' => []]],
        ],
      ]);
    $this->assertStringContainsString('<svg', $output);
  }

  /**
   * No mukurtu_v4 template loads files from the active theme's folder.
   */
  public function testNoTemplateUsesActiveThemePath(): void {
    $theme_path = $this->root . '/' . $this->container->get('extension.list.theme')->getPath('mukurtu_v4');
    $offenders = [];
    foreach (['templates', 'components'] as $directory) {
      $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($theme_path . '/' . $directory, \FilesystemIterator::SKIP_DOTS));
      foreach ($files as $file) {
        if (str_ends_with($file->getFilename(), '.html.twig') && str_contains(file_get_contents($file->getPathname()), 'active_theme_path()')) {
          $offenders[] = substr($file->getPathname(), strlen($theme_path) + 1);
        }
      }
    }
    $this->assertSame([], $offenders);
  }

  /**
   * Copies of mukurtu_v4's blocks get mukurtu_v4's block templates.
   */
  public function testCopiedBlocksGetMukurtuV4Suggestions(): void {
    $id = self::SUBTHEME . '_main_menu';
    $suggestions = ['block__system', 'block__system_menu_block', 'block__system_menu_block__main', 'block__' . $id];
    mukurtu_v4_theme_suggestions_block_alter($suggestions, ['elements' => ['#id' => $id]]);
    $this->assertSame([
      'block__system',
      'block__system_menu_block',
      'block__system_menu_block__main',
      'block__mukurtu_v4_main_menu',
      'block__' . $id,
    ], $suggestions);
  }

  /**
   * Other blocks keep their suggestions.
   */
  public function testOtherBlocksUnchanged(): void {
    $id = self::SUBTHEME . '_footer_menu';
    $suggestions = ['block__system', 'block__' . $id];
    mukurtu_v4_theme_suggestions_block_alter($suggestions, ['elements' => ['#id' => $id]]);
    $this->assertSame(['block__system', 'block__' . $id], $suggestions);
  }

  /**
   * On mukurtu_v4 itself, the block ID already matches the template.
   */
  public function testMukurtuV4BlocksUnchanged(): void {
    $this->container->get('theme.manager')->setActiveTheme(
      $this->container->get('theme.initialization')->initTheme('mukurtu_v4')
    );
    $suggestions = ['block__system', 'block__mukurtu_v4_main_menu'];
    mukurtu_v4_theme_suggestions_block_alter($suggestions, ['elements' => ['#id' => 'mukurtu_v4_main_menu']]);
    $this->assertSame(['block__system', 'block__mukurtu_v4_main_menu'], $suggestions);
  }

  /**
   * The multipage fallback image comes from mukurtu_v4's folder.
   */
  public function testMultipageFallbackImageFromMukurtuV4(): void {
    $node = $this->createMock(NodeInterface::class);
    $node->method('bundle')->willReturn('page');
    $node->method('hasField')->willReturn(FALSE);
    $variables = ['node' => $node, 'view_mode' => 'multipage_browse'];
    mukurtu_v4_preprocess_node($variables);
    $expected = base_path() . $this->container->get('extension.list.theme')->getPath('mukurtu_v4') . '/images/no-thumbnail.png';
    $this->assertSame($expected, $variables['no_thumbnail_src']);
  }

}
