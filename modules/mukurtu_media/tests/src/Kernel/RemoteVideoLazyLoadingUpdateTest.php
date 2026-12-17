<?php

declare(strict_types=1);

namespace Drupal\Tests\mukurtu_media\Kernel;

use Drupal\Core\Entity\Entity\EntityViewDisplay;
use Drupal\Core\Entity\Entity\EntityViewMode;
use Drupal\Core\Serialization\Yaml;
use Drupal\KernelTests\KernelTestBase;
use Drupal\media\Entity\MediaType;
use PHPUnit\Framework\Attributes\Group;

/**
 * Tests that remote video displays load their player lazily.
 *
 * @see mukurtu_media_update_40028()
 */
#[Group('mukurtu_media')]
class RemoteVideoLazyLoadingUpdateTest extends KernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'field',
    'file',
    'filter',
    'geofield',
    'image',
    'key',
    'leaflet',
    'media',
    'media_entity_soundcloud',
    'media_library',
    'node',
    'og',
    'options',
    'system',
    'taxonomy',
    'text',
    'user',
    'views',
    'mukurtu_core',
    'mukurtu_protocol',
    'mukurtu_media',
  ];

  /**
   * The view modes the update covers.
   */
  protected const VIEW_MODES = ['media_assets', 'teaser_featured', 'browse', 'image_with_description'];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();

    $this->installEntitySchema('user');
    $this->installEntitySchema('file');
    $this->installConfig(['field', 'system', 'image', 'file', 'media', 'filter']);

    $mukurtu_core_path = \Drupal::service('extension.list.module')->getPath('mukurtu_core');
    $definition = Yaml::decode(file_get_contents("$mukurtu_core_path/config/install/media.type.remote_video.yml"));
    MediaType::create($definition)->save();
    $this->installEntitySchema('media');

    foreach (self::VIEW_MODES as $mode) {
      EntityViewMode::create(['id' => "media.$mode", 'targetEntityType' => 'media', 'label' => $mode])->save();
    }

    $module_path = \Drupal::service('extension.list.module')->getPath('mukurtu_media');
    require_once \Drupal::root() . '/' . $module_path . '/mukurtu_media.install';
  }

  /**
   * Creates a remote video display as an existing site would have it.
   */
  protected function createDisplay(string $mode, string $formatter, string $loading): void {
    EntityViewDisplay::create([
      'targetEntityType' => 'media',
      'bundle' => 'remote_video',
      'mode' => $mode,
      'status' => TRUE,
    ])->setComponent('field_media_oembed_video', [
      'type' => $formatter,
      'label' => 'hidden',
      'settings' => ['max_width' => 900, 'max_height' => 506, 'loading' => ['attribute' => $loading]],
    ])->save();
  }

  /**
   * Returns a display's loading setting.
   */
  protected function loading(string $mode): ?string {
    $component = EntityViewDisplay::load("media.remote_video.$mode")->getComponent('field_media_oembed_video');
    return $component['settings']['loading']['attribute'] ?? NULL;
  }

  /**
   * Eager displays become lazy; anything else is left as the site set it.
   */
  public function testUpdate(): void {
    $this->createDisplay('media_assets', 'oembed', 'eager');
    $this->createDisplay('teaser_featured', 'oembed', 'eager');
    // Already lazy.
    $this->createDisplay('browse', 'oembed', 'lazy');
    // A site that swapped the formatter keeps its own setup.
    $this->createDisplay('image_with_description', 'string', 'eager');

    $message = mukurtu_media_update_40028();

    $this->assertSame('lazy', $this->loading('media_assets'));
    $this->assertSame('lazy', $this->loading('teaser_featured'));
    $this->assertSame('lazy', $this->loading('browse'));
    $other = EntityViewDisplay::load('media.remote_video.image_with_description')->getComponent('field_media_oembed_video');
    $this->assertSame('string', $other['type']);
    $this->assertNull($this->loading('image_with_description'));
    $this->assertStringContainsString('media_assets, teaser_featured', $message);
    $this->assertStringNotContainsString('browse', $message);
  }

  /**
   * The update does nothing when the displays are missing.
   */
  public function testUpdateWithoutDisplays(): void {
    $this->assertStringContainsString('nothing to change', mukurtu_media_update_40028());
  }

  /**
   * New sites get the same result: no shipped remote video display is eager.
   */
  public function testShippedDisplaysAreLazy(): void {
    $profile_path = dirname(\Drupal::service('extension.list.module')->getPath('mukurtu_media'), 2);
    foreach (self::VIEW_MODES as $mode) {
      $config = Yaml::decode(file_get_contents("$profile_path/config/install/core.entity_view_display.media.remote_video.$mode.yml"));
      $this->assertSame('lazy', $config['content']['field_media_oembed_video']['settings']['loading']['attribute'], $mode);
    }
  }

}
