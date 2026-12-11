<?php

declare(strict_types=1);

namespace Drupal\Tests\mukurtu_core\Kernel;

use Drupal\Core\Serialization\Yaml;
use Drupal\KernelTests\KernelTestBase;
use PHPUnit\Framework\Attributes\Group;

/**
 * Tests that Mukurtu's shipped maps load only when they scroll into view.
 *
 * Covers the shipped config and mukurtu_core_update_40239(), which turns on
 * lazy loading for existing sites.
 */
#[Group('mukurtu_core')]
class LazyMapConfigTest extends KernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['system'];

  /**
   * {@inheritdoc}
   *
   * Config is written raw, without the views and leaflet modules installed.
   * mukurtu_core is not installed either: it needs the leaflet service, and
   * the test only needs its .install file.
   */
  protected $strictConfigSchema = FALSE;

  /**
   * The Leaflet formatters Mukurtu uses on entity displays.
   */
  protected const FORMATTERS = ['leaflet_formatter_default', 'mukurtu_leaflet_formatter'];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    require_once DRUPAL_ROOT . '/' . \Drupal::service('extension.list.module')->getPath('mukurtu_core') . '/mukurtu_core.install';
  }

  /**
   * Every map in the profile's shipped config lazy loads.
   */
  public function testShippedMapsLazyLoad(): void {
    $maps = $this->shippedMaps();
    // There are 14 shipped maps; a much lower count means the scan broke.
    $this->assertGreaterThanOrEqual(14, count($maps));
    foreach ($maps as $label => [$data, $key]) {
      $this->assertTrue($this->getNested($data, $key), "$label must lazy load.");
    }
  }

  /**
   * The update hook turns lazy loading on for every shipped map.
   *
   * Guards the hook's list of config names: a new shipped map that the
   * hook misses fails here.
   */
  public function testUpdateCoversEveryShippedMap(): void {
    $expected = [];
    foreach ($this->shippedMaps() as [$data, $key, $name]) {
      $config = \Drupal::configFactory()->getEditable($name);
      $stored = $config->isNew() ? $data : $config->getRawData();
      $this->setNested($stored, $key, FALSE);
      $config->setData($stored)->save(TRUE);
      $expected[$name] = $name;
    }

    $changed = _mukurtu_core_enable_lazy_maps(\Drupal::configFactory());
    sort($changed);
    ksort($expected);
    $this->assertSame(array_values($expected), $changed);

    foreach ($this->shippedMaps() as $label => [, $key, $name]) {
      $this->assertTrue(\Drupal::config($name)->get(implode('.', $key)), "$label must lazy load after the update.");
    }

    $this->assertSame([], _mukurtu_core_enable_lazy_maps(\Drupal::configFactory()), 'A second run changes nothing.');
    $this->assertStringContainsString('nothing to change', mukurtu_core_update_40239());
  }

  /**
   * Maps a site built itself keep their setting.
   */
  public function testUpdateSkipsSiteBuiltMaps(): void {
    \Drupal::configFactory()->getEditable('views.view.site_map')->setData([
      'id' => 'site_map',
      'display' => [
        'default' => [
          'display_options' => [
            'style' => [
              'type' => 'leaflet_map',
              'options' => ['map_lazy_load' => ['lazy_load' => FALSE]],
            ],
          ],
        ],
      ],
    ])->save(TRUE);

    $this->assertSame([], _mukurtu_core_enable_lazy_maps(\Drupal::configFactory()));
    $this->assertFalse(\Drupal::config('views.view.site_map')->get('display.default.display_options.style.options.map_lazy_load.lazy_load'));
  }

  /**
   * Finds every Leaflet map in the profile's shipped config.
   *
   * @return array
   *   Arrays of [config data, lazy_load key path, config name], keyed by a
   *   label naming the config and the map.
   */
  protected function shippedMaps(): array {
    $modules_dir = dirname(\Drupal::service('extension.list.module')->getPath('mukurtu_core'));
    $files = array_merge(
      glob(DRUPAL_ROOT . "/$modules_dir/*/config/install/*.yml"),
      glob(DRUPAL_ROOT . "/$modules_dir/*/config/optional/*.yml"),
    );
    $maps = [];
    foreach ($files as $file) {
      $name = basename($file, '.yml');
      if (!str_starts_with($name, 'views.view.') && !str_starts_with($name, 'core.entity_view_display.')) {
        continue;
      }
      $data = Yaml::decode(file_get_contents($file));
      foreach ($data['display'] ?? [] as $display_id => $display) {
        if (str_starts_with($name, 'views.view.') && ($display['display_options']['style']['type'] ?? NULL) === 'leaflet_map') {
          $key = ['display', $display_id, 'display_options', 'style', 'options', 'map_lazy_load', 'lazy_load'];
          $maps["$name $display_id"] = [$data, $key, $name];
        }
      }
      foreach ($data['content'] ?? [] as $field_name => $component) {
        if (in_array($component['type'] ?? NULL, static::FORMATTERS, TRUE)) {
          $key = ['content', $field_name, 'settings', 'map_lazy_load', 'lazy_load'];
          $maps["$name $field_name"] = [$data, $key, $name];
        }
      }
    }
    return $maps;
  }

  /**
   * Reads a nested value.
   */
  protected function getNested(array $data, array $key): mixed {
    foreach ($key as $part) {
      $data = $data[$part] ?? NULL;
    }
    return $data;
  }

  /**
   * Writes a nested value.
   */
  protected function setNested(array &$data, array $key, mixed $value): void {
    $ref = &$data;
    foreach ($key as $part) {
      $ref = &$ref[$part];
    }
    $ref = $value;
  }

}
