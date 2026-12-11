<?php

declare(strict_types=1);

namespace Drupal\mukurtu_media;

/**
 * What the 3D model viewer (model-viewer) needs, wherever it's shown.
 *
 * The viewer's markup, JavaScript and vendored library are in mukurtu_v4.
 * This class holds the parts both mukurtu_v4 and the 3D Model add and edit
 * forms, which render in the admin theme, need.
 *
 * @see themes/mukurtu_v4/templates/media/_model-3d-viewer.html.twig
 */
final class ModelViewer {

  /**
   * File extensions of the 3D models converted to GLB before they're shown.
   *
   * The viewer, model-viewer, reads only glTF. These are converted in the
   * browser, by mukurtu_v4's model-3d-convert.mjs, which needs to know each
   * one.
   *
   * @see \Drupal\mukurtu_media\Entity\ThreeDModel::MODEL_EXTENSIONS
   */
  public const CONVERTED_EXTENSIONS = ['ply', 'stl'];

  /**
   * Returns the format a 3D model is converted from, if it is converted.
   *
   * @param string $uri
   *   The model file's URI or name.
   *
   * @return string|null
   *   Its extension, in lowercase, when the viewer can't read the file as it
   *   is. NULL for a GLB file.
   */
  public static function convertedFormat(string $uri): ?string {
    $extension = strtolower(pathinfo($uri, PATHINFO_EXTENSION));
    return in_array($extension, self::CONVERTED_EXTENSIONS, TRUE) ? $extension : NULL;
  }

  /**
   * Returns the translated text for the viewer's screen reader announcements.
   *
   * Its keys name the camera position: front, right, back and left,
   * prefixed with "upper-" or "lower-" when looking down on or up at the
   * model.
   *
   * @return string
   *   JSON, for the viewer's a11y attribute.
   */
  public static function a11y(): string {
    return json_encode([
      'front' => (string) t('View from the front'),
      'right' => (string) t('View from the right'),
      'back' => (string) t('View from the back'),
      'left' => (string) t('View from the left'),
      'upper-front' => (string) t('View from above the front'),
      'upper-right' => (string) t('View from above the right'),
      'upper-back' => (string) t('View from above the back'),
      'upper-left' => (string) t('View from above the left'),
      'lower-front' => (string) t('View from below the front'),
      'lower-right' => (string) t('View from below the right'),
      'lower-back' => (string) t('View from below the back'),
      'lower-left' => (string) t('View from below the left'),
      'interaction-prompt' => (string) t('Use a mouse, touch, the arrow keys, or the buttons below to move the model.'),
    ], JSON_UNESCAPED_UNICODE);
  }

  /**
   * Attaches the viewer, its controls and its decoder locations.
   *
   * Without the Draco and Basis locations, model-viewer downloads those
   * decoders from gstatic.com, a third-party request. Without the meshopt
   * one, it can't open GLB files compressed with meshopt. The converter is
   * loaded only for a model in one of the CONVERTED_EXTENSIONS formats.
   *
   * The viewer itself, about 290 KB compressed, is imported by
   * media-3d-model.js only when a model is shown, so its URL carries the
   * library's version for browsers' caches.
   *
   * @param array|null $attached
   *   A render array's #attached, which may not be set yet.
   */
  public static function attach(?array &$attached): void {
    $attached ??= [];
    $base = \Drupal::service('file_url_generator')->generateString(\Drupal::service('extension.list.theme')->getPath('mukurtu_v4') . '/libraries/model-viewer');
    $attached['library'][] = 'mukurtu_v4/media-3d-model';
    $version = \Drupal::service('library.discovery')->getLibraryByName('mukurtu_v4', 'model-viewer')['version'] ?? '';
    $attached['drupalSettings']['mukurtuModelViewer'] = [
      'viewer' => $base . '/model-viewer.min.js?v=' . $version,
      'dracoDecoderLocation' => $base . '/draco/',
      'ktx2TranscoderLocation' => $base . '/basis/',
      'meshoptDecoderLocation' => $base . '/meshopt/meshopt_decoder.js',
      'converter' => $base . '/model-3d-convert.min.js',
    ];
  }

}
