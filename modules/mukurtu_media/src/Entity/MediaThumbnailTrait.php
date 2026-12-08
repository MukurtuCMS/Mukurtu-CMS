<?php

declare(strict_types=1);

namespace Drupal\mukurtu_media\Entity;

/**
 * Sets a media item's thumbnail, with alt text, from its thumbnail image.
 *
 * Media types other than Image show the image uploaded to field_thumbnail, or
 * a default image, as the media's thumbnail. Copying only the file ID lost
 * the alt text the editor wrote, and left some thumbnails with no alt
 * attribute at all (WCAG 1.1.1, ATAG B.2.3, #2860).
 *
 * - An uploaded thumbnail gets the editor's alt text, or the media name when
 *   that's empty.
 * - A default or generic thumbnail says nothing about the item, and the media
 *   name is shown beside it, so it gets an empty alt and screen readers skip
 *   it.
 */
trait MediaThumbnailTrait {

  /**
   * Shows the uploaded thumbnail image, or a default one, as the thumbnail.
   *
   * Call it in preSave(), before parent::preSave().
   *
   * @param int|string|null $default_fid
   *   The file ID of the default thumbnail to use when no image was uploaded,
   *   or NULL to leave the thumbnail as it is.
   */
  protected function setThumbnailFromUpload(int|string|null $default_fid = NULL): void {
    $upload = $this->get('field_thumbnail')->first();
    if ($upload && $upload->target_id) {
      $this->set('thumbnail', [
        'target_id' => $upload->target_id,
        'alt' => static::thumbnailAlt($upload->alt, (string) $this->label()),
        'width' => $upload->width,
        'height' => $upload->height,
      ]);
    }
    elseif ($default_fid) {
      $this->set('thumbnail', ['target_id' => $default_fid, 'alt' => '']);
    }
  }

  /**
   * Gives a thumbnail with no alt text at all an empty alt.
   *
   * Core's Media::preSave() falls back to a generic icon with no alt, so call
   * this after parent::preSave().
   */
  protected function ensureThumbnailAlt(): void {
    $thumbnail = $this->get('thumbnail')->first();
    if ($thumbnail && $thumbnail->target_id && $thumbnail->alt === NULL) {
      $thumbnail->alt = '';
    }
  }

  /**
   * The alt text for an uploaded thumbnail.
   *
   * @param string|null $alt
   *   The alt text the editor wrote for the uploaded image.
   * @param string $name
   *   The media name.
   *
   * @return string
   *   The editor's alt text, or the media name when that's empty.
   */
  public static function thumbnailAlt(?string $alt, string $name): string {
    return trim((string) $alt) !== '' ? $alt : $name;
  }

}
