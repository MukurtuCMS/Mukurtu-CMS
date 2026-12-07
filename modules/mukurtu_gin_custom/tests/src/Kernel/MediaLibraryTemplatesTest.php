<?php

declare(strict_types=1);

namespace Drupal\Tests\mukurtu_gin_custom\Kernel;

use Drupal\KernelTests\KernelTestBase;
use PHPUnit\Framework\Attributes\Group;

/**
 * Tests that every media type has its own media library card template.
 *
 * Without one, a media type falls back to Claro's media library template,
 * whose markup the card styles don't expect, so its card in a media field
 * came out twice as tall, with the thumbnail blown up.
 */
#[Group('mukurtu_gin_custom')]
class MediaLibraryTemplatesTest extends KernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'mukurtu_gin_custom',
    'system',
    'user',
  ];

  /**
   * Each media type the profile ships has a registered card template.
   */
  public function testEveryMediaTypeHasCardTemplate(): void {
    $module_path = dirname(__DIR__, 3);
    require_once $module_path . '/mukurtu_gin_custom.module';
    $hooks = mukurtu_gin_custom_theme([], 'module', 'mukurtu_gin_custom', $module_path);

    $types = [];
    foreach (glob(dirname($module_path) . '/*/config/install/media.type.*.yml') as $file) {
      $types[] = substr(basename($file, '.yml'), strlen('media.type.'));
    }
    $this->assertContains('3d_model', $types);

    foreach ($types as $type) {
      $hook = "media__{$type}__media_library";
      $this->assertArrayHasKey($hook, $hooks, "$type has a media library card template.");
      $this->assertSame('media', $hooks[$hook]['base hook']);
      $this->assertFileExists($hooks[$hook]['path'] . '/' . $hooks[$hook]['template'] . '.html.twig');
    }
  }

}
