<?php

declare(strict_types=1);

namespace Drupal\Tests\mukurtu_gin_custom\Kernel;

use Drupal\KernelTests\KernelTestBase;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;

/**
 * Tests the Gin templates that mukurtu_gin_custom replaces (#2805, #2806).
 *
 * The copies in templates/gin each fix one accessibility problem in Gin's
 * template, or in the Claro template Gin uses. These tests check that Gin
 * uses the copies, that the fixes render, and that each copy still matches its
 * source template apart from the fix, so a Gin or core update can't leave an
 * outdated copy in place.
 */
#[Group('mukurtu_gin_custom')]
class GinTemplateOverrideTest extends KernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['system', 'user', 'mukurtu_gin_custom'];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->container->get('theme_installer')->install(['gin']);
    $this->config('system.theme')->set('default', 'gin')->save();
    $this->setActiveTheme('gin');
  }

  /**
   * Makes a theme the active theme.
   */
  protected function setActiveTheme(string $theme): void {
    $this->container->get('theme.manager')->setActiveTheme(
      $this->container->get('theme.initialization')->initTheme($theme)
    );
  }

  /**
   * Renders a render array as HTML.
   */
  protected function renderHtml(array $build): string {
    return (string) $this->container->get('renderer')->renderInIsolation($build);
  }

  /**
   * Gin uses the copies in templates/gin.
   */
  #[DataProvider('templates')]
  public function testGinUsesCopy(string $hook, string $theme, string $file, string $original, string $replacement): void {
    $registry = $this->container->get('theme.registry')->get();
    $path = $this->container->get('extension.list.module')->getPath('mukurtu_gin_custom') . '/templates/gin';
    $this->assertSame($path, $registry[$hook]['path']);
  }

  /**
   * Themes other than Gin keep their own templates.
   */
  public function testOtherThemesUnchanged(): void {
    $this->container->get('theme_installer')->install(['olivero']);
    $this->setActiveTheme('olivero');
    $registry = $this->container->get('theme.registry')->get();
    $module_path = $this->container->get('extension.list.module')->getPath('mukurtu_gin_custom');
    $this->assertStringStartsNotWith($module_path, $registry['status_messages']['path']);
    $this->assertStringStartsNotWith($module_path, $registry['details']['path']);
    $this->assertStringStartsNotWith($module_path, $registry['details__vertical_tabs']['path'] ?? '');
  }

  /**
   * Each copy matches its source template except for its docblock and fix.
   */
  #[DataProvider('templates')]
  public function testCopyMatchesSource(string $hook, string $theme, string $file, string $original, string $replacement): void {
    $source = file_get_contents($this->root . '/' . $this->container->get('extension.list.theme')->getPath($theme) . '/templates/' . $file);
    $copy = file_get_contents($this->root . '/' . $this->container->get('extension.list.module')->getPath('mukurtu_gin_custom') . '/templates/gin/' . basename($file));

    $this->assertSame(1, substr_count($source, $original), "$theme's $file no longer contains the line this copy fixes. Copy $theme's new template and make the same change.");
    $strip_docblock = fn(string $template): string => preg_replace('/^\{#.*?#\}\n/s', '', $template, 1);
    $this->assertSame(
      $strip_docblock(str_replace($original, $replacement, $source)),
      $strip_docblock($copy),
      "templates/gin/" . basename($file) . " differs from $theme's $file. Copy $theme's new template and make the same change.",
    );
  }

  /**
   * Data provider: the replaced templates and the line each one fixes.
   */
  public static function templates(): array {
    return [
      'status messages (#2805)' => [
        'status_messages',
        'gin',
        'misc/status-messages.html.twig',
        '<div role="contentinfo" aria-labelledby="{{ title_ids[type] }}"{{ attributes.addClass(classes)|without(\'role\', \'aria-label\') }}>',
        '<div{{ attributes.addClass(classes)|without(\'role\', \'aria-label\') }}>',
      ],
      'details (#2806)' => [
        'details',
        'gin',
        'form/details.html.twig',
        '<div{{ create_attribute().addClass(description_classes) }}>{{ description }}</div>',
        '<div{{ create_attribute({id: attributes[\'aria-describedby\']}).addClass(description_classes) }}>{{ description }}</div>',
      ],
      'vertical tabs details (#2806)' => [
        'details__vertical_tabs',
        'claro',
        'navigation/details--vertical-tabs.html.twig',
        '<div class="claro-details__description">{{ description }}</div>',
        '<div{{ create_attribute({id: attributes[\'aria-describedby\']}).addClass(\'claro-details__description\') }}>{{ description }}</div>',
      ],
    ];
  }

  /**
   * Status messages aren't footer landmarks, and keep their headings.
   */
  public function testStatusMessagesHaveNoContentinfoRole(): void {
    $messenger = $this->container->get('messenger');
    $messenger->addStatus('Saved.');
    $messenger->addError('Something went wrong.');
    $html = $this->renderHtml(['#type' => 'status_messages']);

    $this->assertStringContainsString('Something went wrong.', $html);
    $this->assertStringNotContainsString('contentinfo', $html);
    $this->assertStringContainsString('<h2', $html);
  }

  /**
   * A details element's description has the ID its aria-describedby names.
   */
  public function testDetailsDescriptionHasDescribedById(): void {
    // In a form, FormBuilder::doBuildForm() adds aria-describedby to any
    // element with a description. This element is rendered on its own, so the
    // test adds it the same way.
    $html = $this->renderHtml([
      '#type' => 'details',
      '#title' => 'Custom palette colors',
      '#description' => 'Used with the Custom palette.',
      '#id' => 'edit-colors',
      '#attributes' => ['aria-describedby' => 'edit-colors--description'],
    ]);

    $this->assertMatchesRegularExpression('/<details[^>]*aria-describedby="edit-colors--description"/', $html);
    $this->assertMatchesRegularExpression('/<div[^>]*id="edit-colors--description"[^>]*>Used with the Custom palette\.<\/div>/', $html);
  }

  /**
   * The same holds for a details element in vertical tabs.
   */
  public function testVerticalTabsDescriptionHasDescribedById(): void {
    $html = $this->renderHtml([
      '#type' => 'details',
      '#theme' => 'details__vertical_tabs',
      '#title' => 'Welcome (new user created by administrator)',
      '#description' => 'Edit the welcome email.',
      '#id' => 'edit-email-admin-created',
      '#attributes' => [
        'aria-describedby' => 'edit-email-admin-created--description',
      ],
    ]);

    $this->assertMatchesRegularExpression('/<div[^>]*id="edit-email-admin-created--description"[^>]*>Edit the welcome email\.<\/div>/', $html);
  }

}
