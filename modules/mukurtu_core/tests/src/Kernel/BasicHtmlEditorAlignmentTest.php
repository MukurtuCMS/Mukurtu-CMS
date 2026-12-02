<?php

declare(strict_types=1);

namespace Drupal\Tests\mukurtu_core\Kernel;

use Drupal\ckeditor5\HTMLRestrictions;
use Drupal\ckeditor5\Plugin\Editor\CKEditor5;
use Drupal\Core\Serialization\Yaml;
use Drupal\editor\Entity\Editor;
use Drupal\filter\Entity\FilterFormat;
use Drupal\KernelTests\KernelTestBase;
use PHPUnit\Framework\Attributes\Group;

/**
 * Tests that the shipped Basic HTML editor accepts the Alignment button.
 *
 * The Source editing list used to repeat every <drupal-media> attribute the
 * Media plugins already provide. Adding Alignment re-validates that list, and
 * the save failed with "already supported by enabled plugins ... : ." (core
 * leaves the plugin names out of the message).
 */
#[Group('mukurtu_core')]
class BasicHtmlEditorAlignmentTest extends KernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system',
    'user',
    'field',
    'file',
    'image',
    'filter',
    'editor',
    'ckeditor5',
    'media',
    'media_library',
    'views',
  ];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installConfig(['system', 'filter']);
    // CKEditor 5 reads the default theme's stylesheets while it builds its
    // plugin definitions.
    $this->container->get('theme_installer')->install(['stark']);

    $path = $this->container->get('extension.list.profile')->getPath('mukurtu') . '/config/install/';

    $format = Yaml::decode(file_get_contents($path . 'filter.format.basic_html.yml'));
    // Blazy's filter is disabled in the shipped format and plays no part in
    // what CKEditor validates, so it is left out rather than installed.
    unset($format['filters']['blazy_filter'], $format['dependencies']);
    FilterFormat::create($format)->save();

    $editor = Yaml::decode(file_get_contents($path . 'editor.editor.basic_html.yml'));
    unset($editor['dependencies']);
    Editor::create($editor)->save();
  }

  /**
   * Validates the editor after syncing the filter's allowed tags to it.
   *
   * @return string[]
   *   Violation messages keyed by property path.
   */
  protected function violations(Editor $editor): array {
    $format = $editor->getFilterFormat();
    $plugin_manager = $this->container->get('plugin.manager.ckeditor5.plugin');
    $restrictions = new HTMLRestrictions($plugin_manager->getProvidedElements(array_keys($plugin_manager->getEnabledDefinitions($editor)), $editor));
    $config = $format->filters('filter_html')->getConfiguration();
    $config['settings']['allowed_html'] = $restrictions->toFilterHtmlAllowedTagsString();
    $format->setFilterConfig('filter_html', $config);

    $messages = [];
    foreach (CKEditor5::validatePair($editor, $format) as $violation) {
      $messages[$violation->getPropertyPath()] = strip_tags((string) $violation->getMessage());
    }
    return $messages;
  }

  /**
   * Tests the shipped editor as is.
   */
  public function testShippedEditorIsValid(): void {
    $this->assertSame([], $this->violations(Editor::load('basic_html')));
  }

  /**
   * Tests the shipped editor with the Alignment button added.
   */
  public function testAddingAlignmentIsValid(): void {
    $editor = Editor::load('basic_html');
    $settings = $editor->getSettings();
    $settings['toolbar']['items'][] = 'alignment';
    $settings['plugins']['ckeditor5_alignment'] = [
      'enabled_alignments' => ['left', 'center', 'right', 'justify'],
    ];
    $editor->setSettings($settings);

    $this->assertSame([], $this->violations($editor));
  }

}
