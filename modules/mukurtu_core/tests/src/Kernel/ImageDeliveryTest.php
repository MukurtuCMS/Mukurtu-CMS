<?php

declare(strict_types=1);

namespace Drupal\Tests\mukurtu_core\Kernel;

use Drupal\Core\Config\FileStorage;
use Drupal\Core\Serialization\Yaml;
use Drupal\image\Entity\ImageStyle;
use Drupal\KernelTests\KernelTestBase;
use Drupal\mukurtu_core\ImageDelivery;
use PHPUnit\Framework\Attributes\Group;

/**
 * Tests that Mukurtu serves resized WebP images instead of originals.
 *
 * @see \Drupal\mukurtu_core\ImageDelivery
 * @see mukurtu_core_update_40240()
 * @see mukurtu_core_update_40241()
 */
#[Group('mukurtu_core')]
class ImageDeliveryTest extends KernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['system', 'image', 'file', 'user'];

  /**
   * {@inheritdoc}
   *
   * Display config is written raw, without the media and taxonomy modules.
   */
  protected $strictConfigSchema = FALSE;

  /**
   * Shipped image formatters that may keep the original file, and why.
   *
   * Keyed by config name, then component name.
   */
  protected const ORIGINALS_ALLOWED = [
    // An image_url value the media assets template never prints.
    'core.entity_view_display.media.image.media_assets' => ['thumbnail'],
    // The footer block builds logo URLs itself (MukurtuFooterBlock::logoUrl());
    // this display isn't what renders them.
    'core.entity_view_display.paragraph.footer_logo.default' => ['field_footer_logo_image'],
  ];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    // Core's thumbnail, medium, large and wide styles.
    $this->installConfig(['image']);
    $storage = new FileStorage($this->corePath() . '/config/install');
    foreach ($storage->listAll('image.style.') as $name) {
      $this->config($name)->setData($storage->read($name))->save();
    }
    require_once DRUPAL_ROOT . '/' . $this->corePath() . '/mukurtu_core.install';
  }

  /**
   * Returns mukurtu_core's path.
   */
  protected function corePath(): string {
    return \Drupal::service('extension.list.module')->getPath('mukurtu_core');
  }

  /**
   * Returns the image conversion effects of a style.
   */
  protected function conversions(string $id): array {
    $effects = [];
    foreach (ImageStyle::load($id)->getEffects() as $effect) {
      if (str_starts_with($effect->getPluginId(), 'image_convert')) {
        $effects[] = [$effect->getPluginId(), $effect->getConfiguration()['data']['extension'] ?? NULL];
      }
    }
    return $effects;
  }

  /**
   * Mukurtu's shipped styles convert to WebP.
   */
  public function testShippedStylesUseWebp(): void {
    $storage = new FileStorage($this->corePath() . '/config/install');
    $names = $storage->listAll('image.style.');
    $this->assertCount(7, $names);
    foreach ($names as $name) {
      $this->assertSame([['image_convert', 'webp']], $this->conversions(substr($name, strlen('image.style.'))), $name);
    }
  }

  /**
   * The update switches core's AVIF styles to WebP and keeps a site's choice.
   */
  public function testUpdateSwitchesStylesToWebp(): void {
    $this->assertContains(['image_convert_avif', 'webp'], $this->conversions('wide'), 'Core ships wide as AVIF.');

    // A Mukurtu style from before this change, with no conversion.
    $style = ImageStyle::load('large_900px');
    foreach ($style->getEffects() as $effect) {
      if ($effect->getPluginId() === 'image_convert') {
        $style->deleteImageEffect($effect);
      }
    }
    $style->save();

    // A site that chose JPEG for medium.
    $medium = ImageStyle::load('medium');
    foreach ($medium->getEffects() as $effect) {
      if ($effect->getPluginId() === 'image_convert_avif') {
        $medium->deleteImageEffect($effect);
      }
    }
    $medium->addImageEffect(['id' => 'image_convert', 'weight' => 5, 'data' => ['extension' => 'jpg']]);
    $medium->save();

    $message = mukurtu_core_update_40240();

    foreach (['thumbnail', 'large', 'wide', 'large_900px'] as $id) {
      $this->assertSame([['image_convert', 'webp']], $this->conversions($id), $id);
      $this->assertStringContainsString($id, $message);
    }
    $this->assertSame([['image_convert', 'jpg']], $this->conversions('medium'));
    $this->assertStringEndsWith('.webp', ImageStyle::load('wide')->buildUri('public://photo.jpg'));

    $this->assertStringContainsString('nothing to change', mukurtu_core_update_40241());
    $this->assertStringContainsString('nothing to change', mukurtu_core_update_40240());
  }

  /**
   * The update gives displays a style only where they showed the original.
   */
  public function testUpdateSizesDisplays(): void {
    $display = fn(string $style) => [
      'dependencies' => ['config' => ['field.field.media.image.field_media_image']],
      'content' => ['thumbnail' => ['type' => 'image', 'settings' => ['image_style' => $style]]],
    ];
    $this->config('core.entity_view_display.media.image.default')->setData($display(''))->save();
    $this->config('core.entity_view_display.media.external_embed.default')->setData([
      'content' => ['field_thumbnail' => ['type' => 'image', 'settings' => ['image_style' => 'thumbnail']]],
    ])->save();

    $this->assertStringContainsString('core.entity_view_display.media.image.default', mukurtu_core_update_40241());

    $default = $this->config('core.entity_view_display.media.image.default');
    $this->assertSame('large_900px', $default->get('content.thumbnail.settings.image_style'));
    $this->assertContains('image.style.large_900px', $default->get('dependencies.config'));
    $this->assertSame('thumbnail', $this->config('core.entity_view_display.media.external_embed.default')->get('content.field_thumbnail.settings.image_style'), 'A site-chosen style is kept.');
    $this->assertStringContainsString('nothing to change', mukurtu_core_update_40241());
  }

  /**
   * The image helper resizes what it can and keeps SVGs as they are.
   */
  public function testImageHelper(): void {
    $jpeg = ImageDelivery::image('public://photo.jpg', 'large_900px', ['#alt' => 'Photo']);
    $this->assertSame('image_style', $jpeg['#theme']);
    $this->assertSame('large_900px', $jpeg['#style_name']);
    $this->assertSame('Photo', $jpeg['#alt']);

    $this->assertSame('image', ImageDelivery::image('public://logo.svg', 'large_900px')['#theme']);
    $this->assertSame('image', ImageDelivery::image('public://photo.jpg', 'no_such_style')['#theme']);
  }

  /**
   * No shipped display shows an original image file, except the allowed ones.
   */
  public function testNoShippedDisplayShowsOriginals(): void {
    $root = DRUPAL_ROOT . '/' . \Drupal::service('extension.list.profile')->getPath('mukurtu');
    $files = array_merge(
      glob("$root/config/{install,optional}/core.entity_view_display.*.yml", GLOB_BRACE),
      glob("$root/modules/*/config/{install,optional}/core.entity_view_display.*.yml", GLOB_BRACE),
    );
    $this->assertGreaterThan(100, count($files), 'The scan found the shipped displays.');

    $originals = [];
    foreach ($files as $file) {
      $name = basename($file, '.yml');
      $data = Yaml::decode(file_get_contents($file));
      foreach ($data['content'] ?? [] as $component => $settings) {
        if (in_array($settings['type'] ?? '', ['image', 'image_url', 'media_thumbnail'], TRUE)
          && ($settings['settings']['image_style'] ?? NULL) === ''
          && !in_array($component, self::ORIGINALS_ALLOWED[$name] ?? [], TRUE)) {
          $originals[] = "$name $component";
        }
      }
    }
    $this->assertSame([], $originals);
  }

  /**
   * The update's display list matches the shipped displays.
   */
  public function testUpdateListMatchesShippedDisplays(): void {
    $root = DRUPAL_ROOT . '/' . \Drupal::service('extension.list.profile')->getPath('mukurtu');
    foreach (ImageDelivery::SIZED_DISPLAYS as $name => $components) {
      $matches = array_merge(
        glob("$root/config/install/$name.yml"),
        glob("$root/modules/*/config/install/$name.yml"),
      );
      $this->assertCount(1, $matches, "$name is shipped.");
      $data = Yaml::decode(file_get_contents($matches[0]));
      foreach ($components as $component => $style) {
        $this->assertSame($style, $data['content'][$component]['settings']['image_style'] ?? NULL, "$name $component");
      }
    }
  }

}
