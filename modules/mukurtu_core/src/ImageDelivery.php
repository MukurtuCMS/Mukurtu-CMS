<?php

declare(strict_types=1);

namespace Drupal\mukurtu_core;

use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\image\Entity\ImageStyle;

/**
 * Keeps the images Mukurtu shows small and widely supported.
 *
 * Image styles make resized copies; the uploaded originals are never changed,
 * and downloads, exports and imports keep using them.
 */
final class ImageDelivery {

  /**
   * The image styles that should be served as WebP.
   *
   * Core's own styles convert to AVIF, which Safari before iOS 16 and macOS
   * 13 can't show. Mukurtu's styles had no conversion at all.
   */
  public const WEBP_STYLES = [
    'browse_collections_3_2_',
    'carousel_thumbnail',
    'collection_hero',
    'hero_full_width',
    'large',
    'large_900px',
    'media_library',
    'medium',
    'medium_480px_w_',
    'small_250px_w_',
    'thumbnail',
    'wide',
  ];

  /**
   * Shipped displays that showed the original file, and the style to use.
   *
   * Keyed by config name, then by component (field) name.
   */
  public const SIZED_DISPLAYS = [
    'core.entity_view_display.media.image.default' => ['thumbnail' => 'large_900px'],
    'core.entity_view_display.media.external_embed.default' => ['field_thumbnail' => 'large_900px'],
    'core.entity_view_display.media.external_embed.dictionary_word_thumbnail' => ['field_thumbnail' => 'small_250px_w_'],
    'core.entity_view_display.media.external_embed.image_with_description' => ['thumbnail' => 'large_900px'],
    'core.entity_view_display.taxonomy_term.category.default' => ['field_thumbnail_image' => 'medium_480px_w_'],
  ];

  /**
   * Returns a render array for an image, resized when it can be.
   *
   * Falls back to the original file when the style doesn't exist or can't
   * process the file, such as an SVG.
   *
   * @param string $uri
   *   The image file URI.
   * @param string $style_name
   *   The image style to use.
   * @param array $properties
   *   Other image properties, such as '#alt' and '#attributes'.
   *
   * @return array
   *   An image or image_style render array.
   */
  public static function image(string $uri, string $style_name, array $properties = []): array {
    $style = ImageStyle::load($style_name);
    if ($style && $style->supportsUri($uri)) {
      return ['#theme' => 'image_style', '#style_name' => $style_name, '#uri' => $uri] + $properties;
    }
    return ['#theme' => 'image', '#uri' => $uri] + $properties;
  }

  /**
   * Makes the WebP styles convert to WebP.
   *
   * A style that converts to AVIF is switched to WebP. A style with no
   * conversion gets one. A style a site set to convert to another format is
   * left alone.
   *
   * @return string[]
   *   The IDs of the styles that changed.
   */
  public static function useWebp(): array {
    $changed = [];
    foreach (ImageStyle::loadMultiple(self::WEBP_STYLES) as $id => $style) {
      $avif = NULL;
      foreach ($style->getEffects() as $effect) {
        if ($effect->getPluginId() === 'image_convert') {
          continue 2;
        }
        if ($effect->getPluginId() === 'image_convert_avif') {
          $avif = $effect;
        }
      }

      $weight = $avif ? $avif->getWeight() : NULL;
      if ($avif) {
        $style->deleteImageEffect($avif);
      }
      else {
        foreach ($style->getEffects() as $effect) {
          $weight = max($weight ?? 0, $effect->getWeight() + 1);
        }
      }
      $style->addImageEffect([
        'id' => 'image_convert',
        'weight' => $weight ?? 1,
        'data' => ['extension' => 'webp'],
      ]);
      // Saving flushes the style's existing copies.
      $style->save();
      $changed[] = $id;
    }
    return $changed;
  }

  /**
   * Gives shipped displays a style where they showed the original file.
   *
   * A display a site gave its own style keeps it.
   *
   * @return string[]
   *   The names of the displays that changed.
   */
  public static function sizeDisplays(ConfigFactoryInterface $config_factory): array {
    $changed = [];
    foreach (self::SIZED_DISPLAYS as $name => $components) {
      $config = $config_factory->getEditable($name);
      if ($config->isNew()) {
        continue;
      }
      $dirty = FALSE;
      foreach ($components as $component => $style) {
        $key = "content.$component.settings.image_style";
        if ($config->get("content.$component") !== NULL && $config->get($key) === '' && $config_factory->get("image.style.$style")->get('name') !== NULL) {
          $config->set($key, $style);
          $dependencies = $config->get('dependencies.config') ?? [];
          if (!in_array("image.style.$style", $dependencies, TRUE)) {
            $dependencies[] = "image.style.$style";
            sort($dependencies);
            $config->set('dependencies.config', $dependencies);
          }
          $dirty = TRUE;
        }
      }
      if ($dirty) {
        $config->save();
        $changed[] = $name;
      }
    }
    return $changed;
  }

}
