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
 * template. These tests check that Gin uses the copies, that the fixes
 * render, and that each copy still matches Gin's current template apart from
 * the fix, so a Gin update can't leave an outdated copy in place.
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
  public function testGinUsesCopy(string $hook, string $gin_file, string $original, string $replacement): void {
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
  }

  /**
   * Each copy matches Gin's template except for its docblock and its fix.
   */
  #[DataProvider('templates')]
  public function testCopyMatchesGin(string $hook, string $gin_file, string $original, string $replacement): void {
    $gin = file_get_contents($this->root . '/' . $this->container->get('extension.list.theme')->getPath('gin') . '/templates/' . $gin_file);
    $copy = file_get_contents($this->root . '/' . $this->container->get('extension.list.module')->getPath('mukurtu_gin_custom') . '/templates/gin/' . basename($gin_file));

    $this->assertSame(1, substr_count($gin, $original), "Gin's $gin_file no longer contains the line this copy fixes. Copy Gin's new template and make the same change.");
    $strip_docblock = fn(string $template): string => preg_replace('/^\{#.*?#\}\n/s', '', $template, 1);
    $this->assertSame(
      $strip_docblock(str_replace($original, $replacement, $gin)),
      $strip_docblock($copy),
      "templates/gin/" . basename($gin_file) . " differs from Gin's $gin_file. Copy Gin's new template and make the same change.",
    );
  }

  /**
   * Data provider: the replaced templates and the line each one fixes.
   */
  public static function templates(): array {
    return [
      'status messages (#2805)' => [
        'status_messages',
        'misc/status-messages.html.twig',
        '<div role="contentinfo" aria-labelledby="{{ title_ids[type] }}"{{ attributes.addClass(classes)|without(\'role\', \'aria-label\') }}>',
        '<div{{ attributes.addClass(classes)|without(\'role\', \'aria-label\') }}>',
      ],
      'details (#2806)' => [
        'details',
        'form/details.html.twig',
        '<div{{ create_attribute().addClass(description_classes) }}>{{ description }}</div>',
        '<div{{ create_attribute({id: attributes[\'aria-describedby\']}).addClass(description_classes) }}>{{ description }}</div>',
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

}
