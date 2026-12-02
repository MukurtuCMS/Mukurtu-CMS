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
 *
 * @see mukurtu_core_update_40235()
 */
#[Group('mukurtu_core')]
class BasicHtmlEditorAlignmentTest extends KernelTestBase {

  /**
   * The <drupal-media> entry shipped before mukurtu_core_update_40235().
   */
  private const OLD_ENTRY = '<drupal-media title data-entity-type data-entity-uuid alt data-view-mode data-caption data-align>';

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
    $this->assertSame([], $this->violations($this->withAlignment(Editor::load('basic_html'))));
  }

  /**
   * Tests that the update hook fixes a site still on the old entry.
   */
  public function testUpdateTrimsShippedEntry(): void {
    $this->setDrupalMediaEntry(self::OLD_ENTRY);
    // Precondition: the old entry reproduces the error, so the assertions
    // below are not passing for some other reason.
    $this->assertNotSame([], $this->violations($this->withAlignment(Editor::load('basic_html'))));

    $message = $this->runUpdate();

    $this->assertStringStartsWith('Trimmed', $message);
    $this->assertContains('<drupal-media title>', $this->allowedTags());
    $this->assertNotContains(self::OLD_ENTRY, $this->allowedTags());
    $this->assertSame([], $this->violations($this->withAlignment(Editor::load('basic_html'))));
    $this->assertStringStartsWith('The Basic HTML Source editing list had no', $this->runUpdate(), 'A second run changes nothing.');
  }

  /**
   * Tests that the update hook leaves a customized entry alone.
   */
  public function testUpdateLeavesCustomizedEntry(): void {
    $custom = '<drupal-media title data-view-mode>';
    $this->setDrupalMediaEntry($custom);

    $this->assertStringStartsWith('The Basic HTML Source editing list had no', $this->runUpdate());
    $this->assertContains($custom, $this->allowedTags());
  }

  /**
   * Tests that the update hook does nothing on a site without the editor.
   */
  public function testUpdateWithoutEditor(): void {
    Editor::load('basic_html')->delete();

    $this->assertStringStartsWith('The Basic HTML Source editing list had no', $this->runUpdate());
    $this->assertNull(Editor::load('basic_html'));
  }

  /**
   * Returns the editor with the Alignment button added, unsaved.
   */
  private function withAlignment(Editor $editor): Editor {
    $settings = $editor->getSettings();
    $settings['toolbar']['items'][] = 'alignment';
    $settings['plugins']['ckeditor5_alignment'] = [
      'enabled_alignments' => ['left', 'center', 'right', 'justify'],
    ];
    $editor->setSettings($settings);
    return $editor;
  }

  /**
   * Returns the saved Source editing list.
   */
  private function allowedTags(): array {
    return $this->config('editor.editor.basic_html')->get('settings.plugins.ckeditor5_sourceEditing.allowed_tags');
  }

  /**
   * Replaces the saved <drupal-media> Source editing entry.
   */
  private function setDrupalMediaEntry(string $entry): void {
    $tags = $this->allowedTags();
    $key = array_search('<drupal-media title>', $tags, TRUE);
    $this->assertNotFalse($key, 'Precondition: the shipped config has the trimmed entry.');
    $tags[$key] = $entry;
    $this->config('editor.editor.basic_html')->set('settings.plugins.ckeditor5_sourceEditing.allowed_tags', $tags)->save();
  }

  /**
   * Runs mukurtu_core_update_40235().
   */
  private function runUpdate(): string {
    // Required directly by path; mukurtu_core is not enabled here, so neither
    // loadInclude() nor the module list can find it.
    $profile_path = $this->container->get('extension.list.profile')->getPath('mukurtu');
    require_once $this->root . '/' . $profile_path . '/modules/mukurtu_core/mukurtu_core.install';
    return mukurtu_core_update_40235();
  }

}
