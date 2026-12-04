<?php

declare(strict_types=1);

namespace Drupal\Tests\mukurtu_media\Kernel;

use Drupal\Core\File\FileSystemInterface;
use Drupal\Core\Form\FormState;
use Drupal\Core\Serialization\Yaml;
use Drupal\file\Entity\File;
use Drupal\file\FileInterface;
use Drupal\media\Entity\Media;
use Drupal\media\Entity\MediaType;
use Drupal\mukurtu_media\Entity\ThreeDModel;
use Drupal\mukurtu_media\ModelConversion\ModelConversionException;
use Drupal\mukurtu_media\ModelConversion\ThreeDModelConversion;
use Drupal\Tests\mukurtu_protocol\Kernel\ProtocolAwareEntityTestBase;
use PHPUnit\Framework\Attributes\Group;

/**
 * Tests converting 3D models to GLB on the server after they're saved (#2885).
 *
 * The converter itself is tested in GlbConverterTest.
 *
 * @see \Drupal\mukurtu_media\ModelConversion\ThreeDModelConversion
 * @see \Drupal\mukurtu_media\Plugin\QueueWorker\ThreeDModelConversionWorker
 * @see mukurtu_media_3d_model_conversion_note_process()
 * @see mukurtu_v4_model_3d_viewer_variables()
 */
#[Group('mukurtu_media')]
class ThreeDModelConversionTest extends ProtocolAwareEntityTestBase {

  /**
   * A one-triangle ASCII PLY model.
   */
  private const PLY = "ply\nformat ascii 1.0\nelement vertex 3\nproperty float x\nproperty float y\nproperty float z\nelement face 1\nproperty list uchar int vertex_indices\nend_header\n0 0 0\n1 0 0\n0 1 0\n3 0 1 2\n";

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
   * The conversion service.
   */
  private ThreeDModelConversion $conversion;

  /**
   * {@inheritdoc}
   */
  protected function setUpFilesystem(): void {
    parent::setUpFilesystem();
    // 3D models are private files.
    $this->setSetting('file_private_path', $this->siteDirectory . '/private');
  }

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();

    $this->installEntitySchema('file');
    $this->installEntitySchema('media');
    $this->installSchema('file', ['file_usage']);

    $path = \Drupal::service('extension.list.module')->getPath('mukurtu_core');
    MediaType::create(Yaml::decode(file_get_contents("$path/config/install/media.type.3d_model.yml")))->save();

    require_once \Drupal::root() . '/' . \Drupal::service('extension.list.theme')->getPath('mukurtu_v4') . '/mukurtu_v4.theme';

    $this->conversion = \Drupal::service('mukurtu_media.3d_model_conversion');
  }

  /**
   * Writes a model file.
   */
  private function createModel(string $filename, string $contents): FileInterface {
    $directory = 'private://uploads';
    \Drupal::service('file_system')->prepareDirectory($directory, FileSystemInterface::CREATE_DIRECTORY);
    file_put_contents("$directory/$filename", $contents);
    $file = File::create(['uri' => "$directory/$filename", 'filename' => $filename, 'status' => 1]);
    $file->save();
    return $file;
  }

  /**
   * Saves a 3D model with this file.
   */
  private function createMedia(FileInterface $file): ThreeDModel {
    $media = Media::create([
      'bundle' => '3d_model',
      'name' => $file->getFilename(),
      'field_media_3d_model' => ['target_id' => $file->id()],
    ]);
    $media->save();
    return $media;
  }

  /**
   * Loads a 3D model as stored.
   */
  private function reload(ThreeDModel $media): ThreeDModel {
    return \Drupal::entityTypeManager()->getStorage('media')->loadUnchanged($media->id());
  }

  /**
   * Returns the queue of models to convert.
   */
  private function queue() {
    return \Drupal::queue(ThreeDModelConversion::QUEUE);
  }

  /**
   * A PLY model is converted after save, without counting as an edit.
   */
  public function testConvertedAfterSave(): void {
    $media = $this->createMedia($this->createModel('scan.ply', self::PLY));
    $this->assertSame(1, $this->queue()->numberOfItems(), 'Queued, in case it does not finish.');
    $this->assertTrue($this->reload($media)->get(ThreeDModel::CONVERTED_FIELD)->isEmpty(), 'Not converted during save.');
    $revision = $this->reload($media)->getRevisionId();
    $changed = $this->reload($media)->getChangedTime();

    // As at the end of the request.
    $this->conversion->destruct();

    $media = $this->reload($media);
    $converted = $media->get(ThreeDModel::CONVERTED_FIELD)->entity;
    $this->assertInstanceOf(FileInterface::class, $converted);
    $this->assertSame('private://uploads/scan.glb', $converted->getFileUri(), 'Next to the original, so it is as private.');
    $this->assertSame('model/gltf-binary', $converted->getMimeType());
    $this->assertTrue($converted->isPermanent());
    $this->assertStringStartsWith('glTF', file_get_contents($converted->getFileUri()));
    $this->assertSame(['file' => ['media' => [$media->id() => '1']]], \Drupal::service('file.usage')->listUsage($converted), 'The media uses it, so it has the same access.');
    $this->assertSame($revision, $media->getRevisionId(), 'No new revision.');
    $this->assertSame($changed, $media->getChangedTime(), 'The changed time stays.');
    $this->assertNull($this->conversion->status((int) $media->get('field_media_3d_model')->target_id));

    // The viewer shows the GLB.
    $variables = ['media' => $media];
    mukurtu_v4_model_3d_viewer_variables($variables);
    $this->assertStringEndsWith('/scan.glb', $variables['model_url']);
    $this->assertNull($variables['model_format']);

    // When cron gets to the queue, there's nothing left to do.
    $item = $this->queue()->claimItem();
    \Drupal::service('plugin.manager.queue_worker')->createInstance(ThreeDModelConversion::QUEUE)->processItem($item->data);
    $this->queue()->deleteItem($item);
    $this->assertSame($converted->id(), $this->reload($media)->get(ThreeDModel::CONVERTED_FIELD)->target_id);
    $glb = array_filter(File::loadMultiple(), fn($file) => str_ends_with($file->getFileUri(), '.glb'));
    $this->assertCount(1, $glb, 'No second GLB.');
  }

  /**
   * The queue converts a model that wasn't converted after save.
   */
  public function testQueueConverts(): void {
    $media = $this->createMedia($this->createModel('scan.ply', self::PLY));
    $item = $this->queue()->claimItem();
    \Drupal::service('plugin.manager.queue_worker')->createInstance(ThreeDModelConversion::QUEUE)->processItem($item->data);
    $this->assertFalse($this->reload($media)->get(ThreeDModel::CONVERTED_FIELD)->isEmpty());
  }

  /**
   * Files larger than one read of a stream wrapper convert whole.
   *
   * Drupal's private:// gives at most 8 KB a read.
   */
  public function testLargeFiles(): void {
    $triangles = 2000;
    $stl = str_repeat(' ', 80) . pack('V', $triangles);
    $ply = "ply\nformat binary_little_endian 1.0\nelement vertex " . (3 * $triangles) . "\nproperty float x\nproperty float y\nproperty float z\nelement face $triangles\nproperty list uchar int vertex_indices\nend_header\n";
    $faces = '';
    for ($i = 0; $i < $triangles; $i++) {
      $corners = pack('g9', $i, 0, 0, $i + 1, 0, 0, $i, 1, 0);
      $stl .= pack('g3', 0, 0, 1) . $corners . "\0\0";
      $ply .= $corners;
      $faces .= pack('CV3', 3, 3 * $i, 3 * $i + 1, 3 * $i + 2);
    }
    $ply .= $faces;

    foreach (['long.stl' => $stl, 'long.ply' => $ply] as $filename => $contents) {
      $this->assertGreaterThan(8192 * 5, strlen($contents));
      $file = $this->createModel($filename, $contents);
      $media = $this->createMedia($file);
      $this->conversion->destruct();
      $this->assertNull($this->conversion->status((int) $file->id()), $filename);
      $glb = file_get_contents($this->reload($media)->get(ThreeDModel::CONVERTED_FIELD)->entity->getFileUri());
      $json = json_decode(substr($glb, 20, unpack('V', $glb, 12)[1]), TRUE);
      $this->assertSame(3 * $triangles, $json['accessors'][0]['count'], $filename);
      $this->assertEquals([$triangles, 1, 0], $json['accessors'][0]['max'], $filename);
    }
  }

  /**
   * A model the viewer reads, GLB, isn't converted or queued.
   */
  public function testGlbIsNotConverted(): void {
    $media = $this->createMedia($this->createModel('basket.glb', 'glTF'));
    $this->assertSame(0, $this->queue()->numberOfItems());
    $this->conversion->destruct();
    $this->assertTrue($this->reload($media)->get(ThreeDModel::CONVERTED_FIELD)->isEmpty());
  }

  /**
   * Uploading another model drops the old conversion, and converts the new.
   */
  public function testNewModelIsConverted(): void {
    $media = $this->createMedia($this->createModel('scan.ply', self::PLY));
    $this->conversion->destruct();
    $old = $this->reload($media)->get(ThreeDModel::CONVERTED_FIELD)->target_id;
    $this->assertNotEmpty($old);

    // An edit that keeps the model keeps its conversion.
    $media = $this->reload($media);
    $media->setName('Scan of a basket')->save();
    $this->assertSame($old, $this->reload($media)->get(ThreeDModel::CONVERTED_FIELD)->target_id);

    $media = $this->reload($media);
    $media->set('field_media_3d_model', $this->createModel('rescan.ply', self::PLY))->save();
    $this->assertTrue($this->reload($media)->get(ThreeDModel::CONVERTED_FIELD)->isEmpty(), 'Dropped on save.');

    $this->conversion->destruct();
    $this->assertSame('private://uploads/rescan.glb', $this->reload($media)->get(ThreeDModel::CONVERTED_FIELD)->entity->getFileUri());
  }

  /**
   * A damaged file isn't tried again, and the edit form says why.
   */
  public function testDamagedFile(): void {
    $file = $this->createModel('broken.ply', "ply\nformat ascii 1.0\nend_header\n");
    $media = $this->createMedia($file);
    $this->conversion->destruct();

    $this->assertTrue($this->reload($media)->get(ThreeDModel::CONVERTED_FIELD)->isEmpty());
    $this->assertSame(['attempts' => 1, 'reason' => ModelConversionException::DAMAGED], $this->conversion->status((int) $file->id()));

    // Not tried again, or queued again on the next save.
    $this->conversion->convert((int) $media->id());
    $this->assertSame(1, $this->conversion->status((int) $file->id())['attempts']);
    $this->queue()->deleteQueue();
    $this->reload($media)->setName('Broken')->save();
    $this->assertSame(0, $this->queue()->numberOfItems());

    $this->assertSame(
      "This 3D model couldn't be converted for faster viewing. The file may be damaged or incomplete. Each visitor's browser converts it instead, which can be slow for large files.",
      (string) $this->note((int) $file->id())['#value'],
    );
    $this->assertNull($this->note((int) $this->createModel('fine.ply', self::PLY)->id()), 'No note for a file without trouble.');

    // The Drush command forgets failures, so they're tried again.
    $this->conversion->resetStatus([(int) $file->id()]);
    $this->assertNull($this->conversion->status((int) $file->id()));
  }

  /**
   * A Gaussian splat is unsupported, not damaged.
   */
  public function testGaussianSplat(): void {
    $file = $this->createModel('splat.ply', "ply\nformat ascii 1.0\nelement vertex 1\nproperty float x\nproperty float y\nproperty float z\nproperty float f_dc_0\nend_header\n0 0 0 0\n");
    $this->createMedia($file);
    $this->conversion->destruct();
    $this->assertSame(ModelConversionException::UNSUPPORTED, $this->conversion->status((int) $file->id())['reason']);
    $this->assertStringContainsString("Gaussian splat files aren't supported.", (string) $this->note((int) $file->id())['#value']);
  }

  /**
   * A model that never finishes converting is given up on.
   */
  public function testGivesUpAfterMaxAttempts(): void {
    $file = $this->createModel('huge.ply', self::PLY);
    // As if each try ran out of time, so nothing recorded a reason.
    \Drupal::keyValue('mukurtu_media.3d_model_conversion')->set((string) $file->id(), ['attempts' => ThreeDModelConversion::MAX_ATTEMPTS]);
    $media = $this->createMedia($file);
    $this->conversion->destruct();

    $this->assertTrue($this->reload($media)->get(ThreeDModel::CONVERTED_FIELD)->isEmpty());
    $this->assertSame(ModelConversionException::TIME, $this->conversion->status((int) $file->id())['reason']);
    $this->assertStringContainsString('Converting it took too long.', (string) $this->note((int) $file->id())['#value']);
  }

  /**
   * Sites that had 3D models before get the field (#2885).
   */
  public function testUpdateHook(): void {
    $update_manager = \Drupal::entityDefinitionUpdateManager();
    $update_manager->uninstallFieldStorageDefinition($update_manager->getFieldStorageDefinition(ThreeDModel::CONVERTED_FIELD, 'media'));
    $this->assertNull($update_manager->getFieldStorageDefinition(ThreeDModel::CONVERTED_FIELD, 'media'));

    \Drupal::moduleHandler()->loadInclude('mukurtu_media', 'install');
    $this->assertStringStartsWith('Added the converted 3D model field.', mukurtu_media_update_40027());
    $this->assertNotNull($update_manager->getFieldStorageDefinition(ThreeDModel::CONVERTED_FIELD, 'media'));
    $this->assertArrayNotHasKey(ThreeDModel::CONVERTED_FIELD, $update_manager->getChangeList()['media']['field_storage_definitions'] ?? [], 'Installed as defined.');
    $this->assertStringContainsString('already exists', mukurtu_media_update_40027());
  }

  /**
   * Returns the note the model's file widget shows for this file, if any.
   */
  private function note(int $fid): ?array {
    $element = ['#value' => ['fids' => [$fid]]];
    $form = [];
    $element = mukurtu_media_3d_model_conversion_note_process($element, new FormState(), $form);
    return $element['conversion_note'] ?? NULL;
  }

}
