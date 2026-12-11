<?php

declare(strict_types=1);

namespace Drupal\Tests\mukurtu_media\Kernel;

use Drupal\Core\File\FileSystemInterface;
use Drupal\Core\Routing\RouteObjectInterface;
use Drupal\Core\Serialization\Yaml;
use Drupal\Tests\mukurtu_protocol\Kernel\ProtocolAwareEntityTestBase;
use Drupal\file\Entity\File;
use Drupal\media\Entity\Media;
use Drupal\media\Entity\MediaType;
use Drupal\mukurtu_media\Entity\ThreeDModel;
use Drupal\mukurtu_media\MediaTypeExtensions;
use Drupal\mukurtu_media\ModelViewer;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Route;

/**
 * Tests the 3D Model media type (#336).
 *
 * @see \Drupal\mukurtu_media\Entity\ThreeDModel
 * @see \Drupal\mukurtu_media\EventSubscriber\ThreeDModelMimeTypeSubscriber
 * @see mukurtu_v4_model_3d_viewer_variables()
 */
#[Group('mukurtu_media')]
class ThreeDModelTest extends ProtocolAwareEntityTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'block_content',
    'content_moderation',
    'workflows',
    'field',
    'file',
    'filter',
    'geofield',
    'image',
    'key',
    'leaflet',
    'node',
    'node_access_test',
    'media',
    'media_library',
    'og',
    'options',
    'system',
    'text',
    'taxonomy',
    'user',
    'views',
    'mukurtu_core',
    'mukurtu_protocol',
    'mukurtu_media',
  ];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();

    $this->installEntitySchema('file');
    $this->installEntitySchema('media');
    $this->installSchema('file', ['file_usage']);

    // The shipped media type, so the test covers its source field too.
    $path = \Drupal::service('extension.list.module')->getPath('mukurtu_core');
    MediaType::create(Yaml::decode(file_get_contents("$path/config/install/media.type.3d_model.yml")))->save();

    require_once \Drupal::root() . '/' . \Drupal::service('extension.list.theme')->getPath('mukurtu_v4') . '/mukurtu_v4.theme';
  }

  /**
   * Creates a small image file to use as a thumbnail.
   */
  protected function createImage(string $filename): File {
    $directory = 'public://';
    \Drupal::service('file_system')->prepareDirectory($directory, FileSystemInterface::CREATE_DIRECTORY);
    $file = File::create(['uri' => 'public://' . $filename, 'filename' => $filename, 'status' => 1]);
    file_put_contents($file->getFileUri(), base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNk+A8AAQUBAScY42YAAAAASUVORK5CYII='));
    $file->save();
    return $file;
  }

  /**
   * The bundle gets its class and a source field for GLB, PLY and STL.
   */
  public function testBundleClassAndFields(): void {
    $media = Media::create(['bundle' => '3d_model', 'name' => 'Basket']);
    $this->assertInstanceOf(ThreeDModel::class, $media);
    $this->assertSame('field_media_3d_model', $media->getSource()->getConfiguration()['source_field']);

    $model = $media->getFieldDefinition('field_media_3d_model');
    $this->assertSame('file', $model->getType());
    $this->assertSame('glb ply stl', $model->getSetting('file_extensions'));
    $this->assertSame('private', $model->getSetting('uri_scheme'));
    $this->assertTrue($model->isRequired());

    // model-viewer makes the USDZ that AR on Apple devices needs.
    $this->assertFalse($media->hasField('field_media_3d_model_usdz'));

    foreach (['field_thumbnail', 'field_media_tags', 'field_people', 'field_identifier', 'field_cultural_protocols'] as $field_name) {
      $this->assertTrue($media->hasField($field_name), $field_name);
    }
  }

  /**
   * Bulk upload and submissions recognize each 3D model format (#2810).
   */
  public function testBulkUploadType(): void {
    $this->assertSame('3d_model', MediaTypeExtensions::bundleForFilename('Basket.GLB'));
    $this->assertSame('3d_model', MediaTypeExtensions::bundleForFilename('scan.ply'));
    $this->assertSame('3d_model', MediaTypeExtensions::bundleForFilename('print.stl'));
    $this->assertSame('field_media_3d_model', MediaTypeExtensions::SUPPORTED_TYPES['3d_model']['field']);
    $this->assertSame('private', MediaTypeExtensions::SUPPORTED_TYPES['3d_model']['uri_scheme']);
    $this->assertNull(MediaTypeExtensions::bundleForFilename('basket.usdz'));
  }

  /**
   * GLB and STL files get their real MIME types.
   *
   * Core doesn't know GLB, and gives STL a certificate trust list's type.
   */
  public function testMimeTypes(): void {
    $guesser = \Drupal::service('file.mime_type.guesser');
    $this->assertSame('model/gltf-binary', $guesser->guessMimeType('basket.glb'));
    $this->assertSame('model/stl', $guesser->guessMimeType('print.STL'));
  }

  /**
   * Only formats the viewer can't read are converted (#2811).
   */
  public function testConvertedFormat(): void {
    $this->assertSame('ply', ModelViewer::convertedFormat('private://2026-12/scan.PLY'));
    $this->assertSame('stl', ModelViewer::convertedFormat('print.stl'));
    $this->assertNull(ModelViewer::convertedFormat('private://2026-12/basket.glb'));
    $this->assertNull(ModelViewer::convertedFormat('no-extension'));

    // Every converted format is one a 3D model can be uploaded in.
    $this->assertSame([], array_diff(ModelViewer::CONVERTED_EXTENSIONS, explode(' ', ThreeDModel::MODEL_EXTENSIONS)));

    // The viewer gets the format of a model it can't read, and none for GLB.
    foreach (['scan.ply' => 'ply', 'print.stl' => 'stl', 'basket.glb' => NULL] as $filename => $format) {
      $file = File::create(['uri' => 'public://' . $filename, 'filename' => $filename, 'status' => 1]);
      $file->save();
      $media = Media::create([
        'bundle' => '3d_model',
        'name' => $filename,
        'field_media_3d_model' => ['target_id' => $file->id()],
      ]);
      $media->save();
      $variables = ['media' => $media];
      mukurtu_v4_model_3d_viewer_variables($variables);
      $this->assertSame($format, $variables['model_format'], $filename);
    }
  }

  /**
   * An uploaded thumbnail is used, with the name as its alt text.
   */
  public function testUploadedThumbnail(): void {
    $image = $this->createImage('basket.png');
    $media = Media::create([
      'bundle' => '3d_model',
      'name' => 'Woven basket',
      'field_thumbnail' => ['target_id' => $image->id()],
    ]);
    $media->save();

    $this->assertEquals($image->id(), $media->get('thumbnail')->target_id);
    $this->assertSame('Woven basket', $media->get('field_thumbnail')->alt);
  }

  /**
   * Without an uploaded thumbnail, the site's default 3D model one is used.
   */
  public function testDefaultThumbnail(): void {
    $image = $this->createImage('default-3d.png');
    $this->config('mukurtu_media.thumbnail_settings')->set('3d_model', [(int) $image->id()])->save();

    $media = Media::create(['bundle' => '3d_model', 'name' => 'Canoe']);
    $media->save();

    $this->assertEquals($image->id(), $media->get('thumbnail')->target_id);
    $this->assertTrue($media->get('field_thumbnail')->isEmpty());
  }

  /**
   * Removing the uploaded thumbnail doesn't leave it as the thumbnail.
   */
  public function testRemovedThumbnailIsNotKept(): void {
    $image = $this->createImage('old.png');
    $media = Media::create([
      'bundle' => '3d_model',
      'name' => 'Rattle',
      'field_thumbnail' => ['target_id' => $image->id()],
    ]);
    $media->save();

    $media->set('field_thumbnail', NULL);
    $media->save();

    $this->assertNotEquals($image->id(), $media->get('thumbnail')->target_id);
    $this->assertSame($media->getSource()->getMetadata($media, 'thumbnail_uri'), $media->get('thumbnail')->entity->getFileUri());
  }

  /**
   * A default thumbnail whose file was deleted is ignored.
   */
  public function testDeletedDefaultThumbnailIsIgnored(): void {
    $image = $this->createImage('gone.png');
    $this->config('mukurtu_media.thumbnail_settings')->set('3d_model', [(int) $image->id()])->save();
    $image->delete();

    $media = Media::create(['bundle' => '3d_model', 'name' => 'Mask']);
    $media->save();

    $this->assertNull($media->getDefaultThumbnail());
    $this->assertNotNull($media->get('thumbnail')->entity);
  }

  /**
   * The viewer gets translated announcements, a poster and local decoders.
   */
  public function testMediaAssetsPreprocess(): void {
    $image = $this->createImage('poster.png');
    $media = Media::create([
      'bundle' => '3d_model',
      'name' => 'Paddle',
      'field_thumbnail' => ['target_id' => $image->id()],
    ]);
    $media->save();

    $variables = ['media' => $media];
    mukurtu_v4_model_3d_viewer_variables($variables);

    $this->assertArrayNotHasKey('model_usdz_url', $variables);
    $this->assertStringEndsWith('/poster.png', $variables['model_poster_url']);

    $a11y = json_decode($variables['model_a11y'], TRUE);
    $positions = ['front', 'right', 'back', 'left'];
    foreach (['', 'upper-', 'lower-'] as $prefix) {
      foreach ($positions as $position) {
        $this->assertArrayHasKey($prefix . $position, $a11y);
      }
    }
    $this->assertSame('View from above the back', $a11y['upper-back']);
    $this->assertArrayHasKey('interaction-prompt', $a11y);

    $this->assertContains('mukurtu_v4/media-3d-model', $variables['#attached']['library']);
    $settings = $variables['#attached']['drupalSettings']['mukurtuModelViewer'];
    $this->assertStringEndsWith('/libraries/model-viewer/draco/', $settings['dracoDecoderLocation']);
    $this->assertStringEndsWith('/libraries/model-viewer/basis/', $settings['ktx2TranscoderLocation']);
    $this->assertStringEndsWith('/libraries/model-viewer/meshopt/meshopt_decoder.js', $settings['meshoptDecoderLocation']);
    $this->assertStringEndsWith('/libraries/model-viewer/model-3d-convert.min.js', $settings['converter']);
    $this->assertStringNotContainsString('gstatic', $settings['dracoDecoderLocation'] . $settings['ktx2TranscoderLocation']);

    // The viewer's script is imported when someone asks for the model, not
    // attached with the page, and its URL changes with its version.
    $this->assertTrue($variables['model_load_on_click']);
    $viewer = \Drupal::service('library.discovery')->getLibraryByName('mukurtu_v4', 'model-viewer');
    $this->assertStringEndsWith('/libraries/model-viewer/model-viewer.min.js?v=' . $viewer['version'], $settings['viewer']);
    $this->assertNotEmpty($viewer['version']);
    $behavior = \Drupal::service('library.discovery')->getLibraryByName('mukurtu_v4', 'media-3d-model');
    $this->assertNotContains('mukurtu_v4/model-viewer', $behavior['dependencies']);

    // The theme's build makes the files these point to.
    $theme = \Drupal::service('extension.list.theme')->getPath('mukurtu_v4');
    $this->assertFileExists("$theme/libraries/model-viewer/model-viewer.min.js");
    $this->assertFileExists("$theme/libraries/model-viewer/meshopt/meshopt_decoder.js");
    $this->assertFileExists("$theme/libraries/model-viewer/model-3d-convert.min.js");
  }

  /**
   * The viewer shows where body text embeds a model; cards show a thumbnail.
   */
  public function testViewerViewModes(): void {
    $media = Media::create(['bundle' => '3d_model', 'name' => 'Bowl']);
    $media->save();

    foreach (['media_assets', 'image_with_description', 'small', 'medium', 'large', 'default', 'full'] as $view_mode) {
      $variables = ['media' => $media, 'elements' => ['#view_mode' => $view_mode], 'content' => []];
      mukurtu_v4_preprocess_media($variables);
      $this->assertTrue($variables['model_viewer'], $view_mode);
      $this->assertFalse($variables['model_preview'], $view_mode);
      $this->assertArrayHasKey('model_a11y', $variables, $view_mode);
      $this->assertContains('mukurtu_v4/media-3d-model', $variables['#attached']['library'], $view_mode);
    }
    foreach (['teaser_featured', 'dictionary_word_thumbnail', 'browse', 'media_library', 'carousel_thumbnail'] as $view_mode) {
      $variables = ['media' => $media, 'elements' => ['#view_mode' => $view_mode], 'content' => []];
      mukurtu_v4_preprocess_media($variables);
      $this->assertFalse($variables['model_viewer'], $view_mode);
      $this->assertArrayNotHasKey('model_a11y', $variables, $view_mode);
    }
  }

  /**
   * The text editor's embed preview gets the thumbnail, not the viewer.
   *
   * The preview renders in this theme, but the editor doesn't run the
   * viewer's JavaScript, so it showed only the viewer's AR button.
   */
  public function testEditorPreview(): void {
    $media = Media::create(['bundle' => '3d_model', 'name' => 'Drum']);
    $media->save();

    $request = Request::create('/media/basic_html/preview');
    $request->attributes->set(RouteObjectInterface::ROUTE_NAME, 'media.filter.preview');
    $request->attributes->set(RouteObjectInterface::ROUTE_OBJECT, new Route('/media/{filter_format}/preview'));
    $request->setSession(\Drupal::request()->getSession());
    \Drupal::requestStack()->push($request);

    foreach (['small', 'medium', 'large', 'image_with_description'] as $view_mode) {
      $variables = ['media' => $media, 'elements' => ['#view_mode' => $view_mode], 'content' => []];
      mukurtu_v4_preprocess_media($variables);
      $this->assertTrue($variables['model_preview'], $view_mode);
      $this->assertFalse($variables['model_viewer'], $view_mode);
      $this->assertArrayNotHasKey('model_a11y', $variables, $view_mode);
    }
  }

  /**
   * Core's generic file icon isn't used as the viewer's poster.
   */
  public function testGenericIconIsNotUsedAsPoster(): void {
    // With no uploaded or default thumbnail, the file source sets its icon.
    $media = Media::create(['bundle' => '3d_model', 'name' => 'Drum']);
    $media->save();
    $this->assertSame($media->getSource()->getMetadata($media, 'thumbnail_uri'), $media->get('thumbnail')->entity->getFileUri());

    $variables = ['media' => $media];
    mukurtu_v4_model_3d_viewer_variables($variables);

    $this->assertNull($variables['model_poster_url']);
  }

}
