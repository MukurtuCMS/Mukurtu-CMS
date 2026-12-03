<?php

declare(strict_types=1);

namespace Drupal\Tests\mukurtu_media\Kernel;

use Drupal\Core\Serialization\Yaml;
use Drupal\file\Entity\File;
use Drupal\KernelTests\KernelTestBase;
use Drupal\media\Entity\Media;
use Drupal\media\Entity\MediaType;
use Drupal\media\MediaInterface;
use Drupal\user\Entity\User;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;

/**
 * Tests the alt text of media thumbnails (#2860).
 *
 * Media types other than Image copied only the file ID of their thumbnail
 * image into the media's thumbnail, losing the editor's alt text, and some
 * thumbnails had no alt at all.
 *
 * @see \Drupal\mukurtu_media\Entity\MediaThumbnailTrait
 * @see mukurtu_media_update_40026()
 */
#[Group('mukurtu_media')]
class MediaThumbnailAltTest extends KernelTestBase {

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
   * The media types that show an uploaded thumbnail image.
   */
  const BUNDLES = ['audio', 'document', 'external_embed', 'remote_video', 'soundcloud', 'video'];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();

    $this->installEntitySchema('user');
    $this->installEntitySchema('file');
    $this->installEntitySchema('taxonomy_term');
    $this->installEntitySchema('node');
    $this->installSchema('file', ['file_usage']);
    $this->installSchema('mukurtu_protocol', 'mukurtu_protocol_map');
    $this->installSchema('mukurtu_protocol', 'mukurtu_protocol_access');
    $this->installConfig(['field', 'system', 'image', 'file', 'media', 'filter']);

    // The production media types, without the rest of mukurtu_core's config.
    $path = \Drupal::service('extension.list.module')->getPath('mukurtu_core');
    foreach (self::BUNDLES as $bundle) {
      MediaType::create(Yaml::decode(file_get_contents("$path/config/install/media.type.$bundle.yml")))->save();
    }
    $this->installEntitySchema('media');

    User::create(['uid' => 1, 'name' => 'uid1-placeholder', 'status' => 1])->save();
  }

  /**
   * Creates an image file.
   */
  protected function createImage(string $name): File {
    $file = File::create(['uri' => "public://$name.png", 'filename' => "$name.png", 'status' => 1]);
    $file->save();
    return $file;
  }

  /**
   * Creates and reloads a media item.
   */
  protected function createMedia(string $bundle, array $values = []): MediaInterface {
    $media = Media::create($values + ['bundle' => $bundle, 'name' => "A $bundle item"]);
    $media->save();
    return $this->reload($media);
  }

  /**
   * Reloads a media item from the database.
   */
  protected function reload(MediaInterface $media): MediaInterface {
    $storage = \Drupal::entityTypeManager()->getStorage('media');
    $storage->resetCache([$media->id()]);
    return $storage->load($media->id());
  }

  /**
   * Data provider of the media types.
   */
  public static function bundles(): array {
    return array_combine(self::BUNDLES, array_map(fn ($bundle) => [$bundle], self::BUNDLES));
  }

  /**
   * An uploaded thumbnail keeps the alt text the editor wrote.
   */
  #[DataProvider('bundles')]
  public function testUploadedThumbnailKeepsItsAltText(string $bundle): void {
    $image = $this->createImage('upload');
    $media = $this->createMedia($bundle, [
      'field_thumbnail' => ['target_id' => $image->id(), 'alt' => 'A drawing of the river'],
    ]);

    $this->assertSame((string) $image->id(), (string) $media->get('thumbnail')->target_id);
    $this->assertSame('A drawing of the river', $media->get('thumbnail')->alt);
  }

  /**
   * An uploaded thumbnail without alt text gets the media name.
   */
  #[DataProvider('bundles')]
  public function testUploadedThumbnailWithoutAltTextGetsTheName(string $bundle): void {
    $image = $this->createImage('upload');
    $media = $this->createMedia($bundle, [
      'field_thumbnail' => ['target_id' => $image->id(), 'alt' => ''],
    ]);

    $this->assertSame((string) $image->id(), (string) $media->get('thumbnail')->target_id);
    $this->assertSame("A $bundle item", $media->get('thumbnail')->alt);
  }

  /**
   * Changing the alt text of an uploaded thumbnail changes the thumbnail's.
   */
  public function testEditingTheAltTextUpdatesTheThumbnail(): void {
    $image = $this->createImage('upload');
    $media = $this->createMedia('video', [
      'field_thumbnail' => ['target_id' => $image->id(), 'alt' => 'Old'],
    ]);
    $media->get('field_thumbnail')->alt = 'New';
    $media->save();

    $this->assertSame('New', $this->reload($media)->get('thumbnail')->alt);
  }

  /**
   * The site's default audio or video thumbnail gets an empty alt.
   */
  #[DataProvider('defaultThumbnailBundles')]
  public function testDefaultThumbnailHasEmptyAlt(string $bundle, string $setting): void {
    $default = $this->createImage('default');
    $this->config('mukurtu_media.thumbnail_settings')->set($setting, [(int) $default->id()])->save();
    $media = $this->createMedia($bundle);

    $this->assertSame((string) $default->id(), (string) $media->get('thumbnail')->target_id);
    $this->assertSame('', $media->get('thumbnail')->alt);
  }

  /**
   * Data provider of the media types with a default thumbnail setting.
   */
  public static function defaultThumbnailBundles(): array {
    return [
      'audio' => ['audio', 'audio_default_thumbnail'],
      'video' => ['video', 'video_default_thumbnail'],
    ];
  }

  /**
   * Drupal's generic icon gets an empty alt, not none at all.
   */
  #[DataProvider('bundles')]
  public function testGenericThumbnailHasEmptyAlt(string $bundle): void {
    $media = $this->createMedia($bundle);

    $this->assertNotEmpty($media->get('thumbnail')->target_id);
    $this->assertSame('', $media->get('thumbnail')->alt);
  }

  /**
   * The update hook gives existing thumbnails alt text, by the same rule.
   */
  public function testUpdateHookFillsInExistingAltText(): void {
    $with_alt = $this->createMedia('audio', [
      'field_thumbnail' => ['target_id' => $this->createImage('a')->id(), 'alt' => 'A singer'],
    ]);
    $without_alt = $this->createMedia('remote_video', [
      'name' => 'Canoe journey',
      'field_thumbnail' => ['target_id' => $this->createImage('b')->id(), 'alt' => ''],
    ]);
    $generic = $this->createMedia('document');
    $kept = $this->createMedia('video', [
      'field_thumbnail' => ['target_id' => $this->createImage('c')->id(), 'alt' => 'Uploaded alt'],
    ]);

    // Put the thumbnails back as the old code saved them.
    $database = \Drupal::database();
    foreach ([
      [$with_alt, NULL],
      [$without_alt, ''],
      [$generic, NULL],
      [$kept, 'Custom thumbnail alt'],
    ] as [$media, $alt]) {
      foreach (['media_field_data', 'media_field_revision'] as $table) {
        $database->update($table)->fields(['thumbnail__alt' => $alt])->condition('mid', $media->id())->execute();
      }
    }
    $this->assertNull($this->reload($with_alt)->get('thumbnail')->alt);

    \Drupal::moduleHandler()->loadInclude('mukurtu_media', 'install');
    $sandbox = [];
    do {
      $message = mukurtu_media_update_40026($sandbox);
    } while ($sandbox['#finished'] < 1);

    $this->assertSame('A singer', $this->reload($with_alt)->get('thumbnail')->alt);
    $this->assertSame('Canoe journey', $this->reload($without_alt)->get('thumbnail')->alt);
    $this->assertSame('', $this->reload($generic)->get('thumbnail')->alt);
    $this->assertSame('Custom thumbnail alt', $this->reload($kept)->get('thumbnail')->alt, 'Alt text that is already set is kept.');
    $this->assertSame('Gave 3 media thumbnails alt text.', $message);

    // Running it again changes nothing.
    $sandbox = [];
    do {
      $message = mukurtu_media_update_40026($sandbox);
    } while ($sandbox['#finished'] < 1);
    $this->assertSame('Gave 0 media thumbnails alt text.', $message);
  }

}
