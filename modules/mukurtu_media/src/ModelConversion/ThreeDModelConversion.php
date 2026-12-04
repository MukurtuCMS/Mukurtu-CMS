<?php

declare(strict_types=1);

namespace Drupal\mukurtu_media\ModelConversion;

use Drupal\Component\Utility\Environment;
use Drupal\Core\DestructableInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\File\FileExists;
use Drupal\Core\File\FileSystemInterface;
use Drupal\Core\KeyValueStore\KeyValueFactoryInterface;
use Drupal\Core\KeyValueStore\KeyValueStoreInterface;
use Drupal\Core\Lock\LockBackendInterface;
use Drupal\Core\Queue\QueueFactory;
use Drupal\file\FileInterface;
use Drupal\mukurtu_media\Entity\ThreeDModel;
use Drupal\mukurtu_media\ModelViewer;
use Psr\Log\LoggerInterface;

/**
 * Converts 3D models the viewer can't read to GLB, after they're saved.
 *
 * Conversion runs once the response has been sent, so the editor doesn't
 * wait for it. Each model is also queued, and the queue, run on cron, picks
 * up any that didn't finish, such as one that ran out of time. Until a model
 * is converted, the viewer converts it in the visitor's browser.
 *
 * What happened to each source file is kept by file ID, so a file that
 * can't be converted isn't tried again, and the edit form can say why.
 *
 * @see \Drupal\mukurtu_media\Plugin\QueueWorker\ThreeDModelConversionWorker
 */
final class ThreeDModelConversion implements DestructableInterface {

  /**
   * The queue, run on cron.
   */
  public const QUEUE = 'mukurtu_media_3d_model_conversion';

  /**
   * Tries before a model that never finishes converting is given up on.
   */
  public const MAX_ATTEMPTS = 3;

  /**
   * Seconds a conversion is allowed, when PHP's limit can be raised.
   */
  private const TIME_LIMIT = 600;

  /**
   * Media IDs to convert once the response has been sent.
   *
   * @var int[]
   */
  private array $pending = [];

  public function __construct(
    private readonly EntityTypeManagerInterface $entityTypeManager,
    private readonly FileSystemInterface $fileSystem,
    private readonly QueueFactory $queueFactory,
    private readonly KeyValueFactoryInterface $keyValueFactory,
    private readonly LockBackendInterface $lock,
    private readonly LoggerInterface $logger,
  ) {}

  /**
   * Queues a 3D model's conversion, if any of its translations needs one.
   */
  public function schedule(ThreeDModel $media): void {
    $id = (int) $media->id();
    if (isset($this->pending[$id])) {
      return;
    }
    foreach ($media->getTranslationLanguages() as $langcode => $language) {
      if ($this->sourceToConvert($media->getTranslation($langcode))) {
        $this->pending[$id] = $id;
        $this->queueFactory->get(self::QUEUE)->createItem(['id' => $id]);
        return;
      }
    }
  }

  /**
   * {@inheritdoc}
   *
   * Runs after the response has been sent.
   */
  public function destruct(): void {
    if (!$this->pending) {
      return;
    }
    Environment::setTimeLimit(self::TIME_LIMIT);
    foreach ($this->pending as $id) {
      $this->convert($id);
    }
    $this->pending = [];
  }

  /**
   * Converts each translation's model that needs it.
   *
   * Safe to call for a model already converted: it then does nothing.
   *
   * @param int $id
   *   The media ID.
   */
  public function convert(int $id): void {
    $storage = $this->entityTypeManager->getStorage('media');
    $media = $storage->loadUnchanged($id);
    if (!$media instanceof ThreeDModel) {
      return;
    }
    foreach ($media->getTranslationLanguages() as $langcode => $language) {
      $source = $this->sourceToConvert($media->getTranslation($langcode));
      if (!$source) {
        continue;
      }
      $converted = $this->convertedFor($media, $source) ?? $this->convertFile($source);
      if (!$converted) {
        continue;
      }
      // Load the media again: it may have been saved while this ran. Only a
      // translation that still has this source gets its conversion.
      $media = $storage->loadUnchanged($id);
      if (!$media instanceof ThreeDModel) {
        return;
      }
      if (!$media->hasTranslation($langcode)) {
        continue;
      }
      $translation = $media->getTranslation($langcode);
      if ($translation->get('field_media_3d_model')->target_id != $source->id()) {
        continue;
      }
      $translation->set(ThreeDModel::CONVERTED_FIELD, $converted->id());
      // Not an edit: no new revision, and the changed time stays.
      $media->setSyncing(TRUE);
      $media->setNewRevision(FALSE);
      $media->save();
    }
  }

  /**
   * Returns what happened when a file was converted.
   *
   * @return array|null
   *   NULL if it hasn't been tried, or it worked. Otherwise 'attempts', and
   *   once it has been given up on, 'reason', one of the
   *   ModelConversionException constants.
   */
  public function status(int $fid): ?array {
    return $this->store()->get((string) $fid);
  }

  /**
   * Forgets what happened to files, so they're tried again.
   *
   * @param int[]|null $fids
   *   File IDs, or NULL for all.
   */
  public function resetStatus(?array $fids = NULL): void {
    if ($fids === NULL) {
      $this->store()->deleteAll();
    }
    else {
      $this->store()->deleteMultiple(array_map('strval', $fids));
    }
  }

  /**
   * Returns a translation's model file, if it needs converting.
   */
  private function sourceToConvert(ThreeDModel $translation): ?FileInterface {
    if (!$translation->get(ThreeDModel::CONVERTED_FIELD)->isEmpty()) {
      return NULL;
    }
    $source = $translation->get('field_media_3d_model')->entity;
    if (!$source instanceof FileInterface || !ModelViewer::convertedFormat($source->getFileUri())) {
      return NULL;
    }
    $status = $this->status((int) $source->id());
    return isset($status['reason']) ? NULL : $source;
  }

  /**
   * Returns another translation's conversion of the same file, if any.
   */
  private function convertedFor(ThreeDModel $media, FileInterface $source): ?FileInterface {
    foreach ($media->getTranslationLanguages() as $langcode => $language) {
      $translation = $media->getTranslation($langcode);
      if ($translation->get('field_media_3d_model')->target_id == $source->id()) {
        $converted = $translation->get(ThreeDModel::CONVERTED_FIELD)->entity;
        if ($converted instanceof FileInterface) {
          return $converted;
        }
      }
    }
    return NULL;
  }

  /**
   * Converts a model file to a GLB file next to it.
   *
   * @return \Drupal\file\FileInterface|null
   *   The GLB, or NULL if it couldn't be made now.
   */
  private function convertFile(FileInterface $source): ?FileInterface {
    $fid = (int) $source->id();
    $lock = 'mukurtu_media_3d_model_conversion:' . $fid;
    if (!$this->lock->acquire($lock, self::TIME_LIMIT)) {
      return NULL;
    }
    $temporary = NULL;
    try {
      // Counted before starting, so a conversion that runs out of time
      // still counts.
      $status = $this->status($fid) ?? ['attempts' => 0];
      if (isset($status['reason'])) {
        return NULL;
      }
      if ($status['attempts'] >= self::MAX_ATTEMPTS) {
        $this->fail($source, new ModelConversionException("Conversion didn't finish after {$status['attempts']} tries.", ModelConversionException::TIME));
        return NULL;
      }
      $status['attempts']++;
      $this->store()->set((string) $fid, $status);

      $temporary = $this->fileSystem->tempnam('temporary://', 'mukurtu_3d_');
      $format = ModelViewer::convertedFormat($source->getFileUri());
      $result = GlbConverter::convert($source->getFileUri(), $temporary, $format);

      $directory = $this->fileSystem->dirname($source->getFileUri());
      $name = pathinfo($source->getFilename(), PATHINFO_FILENAME) . '.glb';
      $uri = $this->fileSystem->move($temporary, $directory . '/' . $name, FileExists::Rename);
      $temporary = NULL;
      /** @var \Drupal\file\FileInterface $converted */
      $converted = $this->entityTypeManager->getStorage('file')->create([
        'uri' => $uri,
        'filename' => $this->fileSystem->basename($uri),
        'filemime' => 'model/gltf-binary',
        'uid' => $source->getOwnerId(),
      ]);
      $converted->setPermanent();
      $converted->save();

      $this->store()->delete((string) $fid);
      $this->logger->info('Converted the 3D model %file to GLB: @vertices vertices, @triangles triangles.', [
        '%file' => $source->getFilename(),
        '@vertices' => $result['vertices'],
        '@triangles' => $result['triangles'],
      ]);
      return $converted;
    }
    catch (ModelConversionException $e) {
      $this->fail($source, $e);
      return NULL;
    }
    catch (\Throwable $e) {
      // Perhaps the disk was full: try again on a later run, up to
      // MAX_ATTEMPTS.
      $this->logger->error('The 3D model %file could not be converted to GLB: @message', [
        '%file' => $source->getFilename(),
        '@message' => $e->getMessage(),
      ]);
      return NULL;
    }
    finally {
      if ($temporary && file_exists($temporary)) {
        $this->fileSystem->delete($temporary);
      }
      $this->lock->release($lock);
    }
  }

  /**
   * Records that a file can't be converted, so it isn't tried again.
   */
  private function fail(FileInterface $source, ModelConversionException $e): void {
    $fid = (string) $source->id();
    $this->store()->set($fid, ['attempts' => $this->store()->get($fid)['attempts'] ?? 0, 'reason' => $e->reason]);
    $this->logger->warning('The 3D model %file could not be converted to GLB, so it is converted in each visitor\'s browser instead: @message', [
      '%file' => $source->getFilename(),
      '@message' => $e->getMessage(),
    ]);
  }

  /**
   * The store of what happened to each source file.
   */
  private function store(): KeyValueStoreInterface {
    return $this->keyValueFactory->get('mukurtu_media.3d_model_conversion');
  }

}
