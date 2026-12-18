<?php

declare(strict_types=1);

namespace Drupal\mukurtu_api\Serializer\Normalizer;

use Drupal\Core\Entity\ContentEntityInterface;
use Drupal\Core\Entity\EntityInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Field\FieldDefinitionInterface;
use Drupal\Core\Field\FieldItemListInterface;
use Drupal\Core\File\FileUrlGeneratorInterface;
use Drupal\file\FileInterface;
use Drupal\media\MediaInterface;
use Drupal\mukurtu_api\Serializer\NormalizerContext;
use Drupal\mukurtu_content_warnings\MediaContentWarnings;
use Drupal\mukurtu_core\Entity\PeopleInterface;

/**
 * Normalizes media references, with their files, text and content warnings.
 *
 * The app shows content warnings before the media, as the website does, so
 * the warnings are part of each media entry. Each entry also carries the
 * media's text alternatives, so the app can give images a name and offer
 * transcripts and captions. Every entry has every key, whatever the media
 * type, with NULL or an empty list where a type has no such text.
 */
final class MediaNormalizer implements FieldNormalizerInterface {

  use ViewableTargetTrait;

  /**
   * The audio field with a text version of the recording.
   */
  private const TRANSCRIPT_FIELD = 'field_transcription';

  /**
   * The document field with the text extracted from the file.
   */
  private const EXTRACTED_TEXT_FIELD = 'field_extracted_text';

  /**
   * The video field with caption and subtitle tracks.
   */
  private const TRACKS_FIELD = 'field_media_video_tracks';

  /**
   * Constructs a MediaNormalizer.
   */
  public function __construct(
    private readonly FileUrlGeneratorInterface $fileUrlGenerator,
    private readonly MediaContentWarnings $contentWarnings,
    private readonly EntityTypeManagerInterface $entityTypeManager,
  ) {}

  /**
   * {@inheritdoc}
   */
  public function applies(FieldDefinitionInterface $definition): bool {
    return $definition->getType() === 'entity_reference'
      && $definition->getSetting('target_type') === 'media';
  }

  /**
   * {@inheritdoc}
   */
  public function normalize(FieldItemListInterface $items, array $component, NormalizerContext $context): array {
    // The website shows warnings only in the view modes set for them, and
    // the display decides which view mode its media use.
    $view_mode = $component['settings']['view_mode'] ?? 'default';
    $values = [];
    foreach ($items as $item) {
      $entry = $this->entry($item->entity, $view_mode, $context);
      if ($entry !== NULL) {
        $values[] = $entry;
      }
    }
    return $values;
  }

  /**
   * Describes one media item, if the person can view it.
   *
   * @param \Drupal\Core\Entity\EntityInterface|null $target
   *   The media item.
   * @param string $view_mode
   *   The view mode the website shows the media in, which decides whether
   *   content warnings apply.
   * @param \Drupal\mukurtu_api\Serializer\NormalizerContext $context
   *   The normalizer context.
   *
   * @return array|null
   *   The media entry, or NULL to leave no trace of it.
   */
  public function entry(?EntityInterface $target, string $view_mode, NormalizerContext $context): ?array {
    $media = $this->viewableTarget($target, $context);
    if (!$media instanceof MediaInterface) {
      return NULL;
    }
    $warn = $media instanceof PeopleInterface
      && $this->contentWarnings->appliesToViewMode($view_mode, $context->cacheability);
    if ($warn) {
      // Warning text is site configuration, in the interface language.
      $context->cacheability->addCacheContexts(['languages:language_interface']);
    }
    return [
      'id' => $media->uuid(),
      'bundle' => $media->bundle(),
      'name' => (string) $media->label(),
      'langcode' => $media->language()->getId(),
      'url' => $this->sourceUrl($media, $context),
      'alt' => $this->sourceAlt($media, $context),
      'thumbnail' => $this->thumbnail($media, $context),
      'transcript' => $this->text($media, self::TRANSCRIPT_FIELD, $context),
      'extracted_text' => $this->text($media, self::EXTRACTED_TEXT_FIELD, $context),
      'tracks' => $this->tracks($media, $context),
      'content_warnings' => $warn ? $this->contentWarnings->getWarnings($media, $context->cacheability) : [],
    ];
  }

  /**
   * Gets the address of the media's file, or of its remote source.
   */
  private function sourceUrl(MediaInterface $media, NormalizerContext $context): ?string {
    $source_field = $media->getSource()->getConfiguration()['source_field'] ?? NULL;
    if (!$source_field || !$media->hasField($source_field)) {
      return NULL;
    }
    $target = $media->get($source_field)->entity ?? NULL;
    if ($target instanceof FileInterface) {
      $context->cacheability->addCacheableDependency($target);
      return $this->fileUrlGenerator->generateAbsoluteString($target->getFileUri());
    }
    $value = (string) $media->getSource()->getSourceFieldValue($media);
    return preg_match('#^https?://#i', $value) ? $value : NULL;
  }

  /**
   * Gets the alt text of an image media's own image.
   */
  private function sourceAlt(MediaInterface $media, NormalizerContext $context): ?string {
    $source_field = $media->getSource()->getConfiguration()['source_field'] ?? NULL;
    if (!$source_field || !$media->hasField($source_field)
      || $media->get($source_field)->getFieldDefinition()->getType() !== 'image'
      || !$this->viewableField($media, $source_field, $context)) {
      return NULL;
    }
    return $media->get($source_field)->alt ?? NULL;
  }

  /**
   * Gets the media's thumbnail and its alt text.
   *
   * @return array{url: string, alt: ?string}|null
   *   The thumbnail, or NULL when there is none.
   */
  private function thumbnail(MediaInterface $media, NormalizerContext $context): ?array {
    if (!$this->viewableField($media, 'thumbnail', $context)) {
      return NULL;
    }
    $item = $media->get('thumbnail')->first();
    $file = $item?->entity;
    if (!$file instanceof FileInterface) {
      return NULL;
    }
    $context->cacheability->addCacheableDependency($file);
    return [
      'url' => $this->fileUrlGenerator->generateAbsoluteString($file->getFileUri()),
      'alt' => $item->alt,
    ];
  }

  /**
   * Gets a plain text field, such as an audio transcript.
   */
  private function text(MediaInterface $media, string $field_name, NormalizerContext $context): ?string {
    if (!$this->viewableField($media, $field_name, $context)) {
      return NULL;
    }
    $value = trim((string) $media->get($field_name)->value);
    return $value === '' ? NULL : $value;
  }

  /**
   * Gets a video's caption and subtitle tracks.
   *
   * Like the website's video formatter, a track's language comes from its
   * Language term, whose language code is the track's language.
   *
   * @return list<array{url: string, kind: string, language: ?string, label: ?string}>
   *   The tracks, in field order.
   */
  private function tracks(MediaInterface $media, NormalizerContext $context): array {
    if (!$this->viewableField($media, self::TRACKS_FIELD, $context)) {
      return [];
    }
    $tracks = [];
    foreach ($media->get(self::TRACKS_FIELD) as $item) {
      $file = $item->entity;
      if (!$file instanceof FileInterface) {
        continue;
      }
      $context->cacheability->addCacheableDependency($file);
      $track = [
        'url' => $this->fileUrlGenerator->generateAbsoluteString($file->getFileUri()),
        'kind' => $item->kind === 'subtitles' ? 'subtitles' : 'captions',
        'language' => NULL,
        'label' => NULL,
      ];
      $term = $item->language_target_id
        ? $this->entityTypeManager->getStorage('taxonomy_term')->load($item->language_target_id)
        : NULL;
      if ($term instanceof ContentEntityInterface) {
        $term = $context->serializer->translate($term, $context->cacheability);
        $code = $term->hasField('field_language_code') ? trim((string) $term->get('field_language_code')->value) : '';
        $track['language'] = $code === '' ? NULL : $code;
        $track['label'] = (string) $term->label();
      }
      $tracks[] = $track;
    }
    return $tracks;
  }

  /**
   * Checks that the media has a field the person can view.
   */
  private function viewableField(MediaInterface $media, string $field_name, NormalizerContext $context): bool {
    if (!$media->hasField($field_name)) {
      return FALSE;
    }
    $access = $media->get($field_name)->access('view', $context->account, TRUE);
    $context->cacheability->addCacheableDependency($access);
    return $access->isAllowed();
  }

}
