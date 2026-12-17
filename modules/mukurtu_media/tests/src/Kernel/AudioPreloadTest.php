<?php

declare(strict_types=1);

namespace Drupal\Tests\mukurtu_media\Kernel;

use Drupal\Core\Template\Attribute;
use Drupal\KernelTests\KernelTestBase;
use PHPUnit\Framework\Attributes\Group;

/**
 * Tests that audio players don't download before someone presses play.
 *
 * @see \Drupal\mukurtu_media\Hook\MediaPlayerPreloadHooks
 */
#[Group('mukurtu_media')]
class AudioPreloadTest extends KernelTestBase {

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
   * Renders a file_audio element and returns its HTML.
   */
  protected function renderAudio(array $attributes): string {
    $build = [
      '#theme' => 'file_audio',
      '#attributes' => new Attribute($attributes),
      '#files' => [],
    ];
    return (string) $this->container->get('renderer')->renderInIsolation($build);
  }

  /**
   * Audio players get preload="none".
   */
  public function testPreloadNone(): void {
    $html = $this->renderAudio(['controls' => 'controls']);
    $this->assertStringContainsString('preload="none"', $html);
  }

  /**
   * A preload setting from elsewhere is kept.
   */
  public function testExistingPreloadKept(): void {
    $html = $this->renderAudio(['controls' => 'controls', 'preload' => 'auto']);
    $this->assertStringContainsString('preload="auto"', $html);
    $this->assertStringNotContainsString('preload="none"', $html);
  }

}
