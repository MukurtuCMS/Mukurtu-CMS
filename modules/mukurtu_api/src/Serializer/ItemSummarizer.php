<?php

declare(strict_types=1);

namespace Drupal\mukurtu_api\Serializer;

use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\mukurtu_api\Serializer\Normalizer\MediaNormalizer;
use Drupal\mukurtu_core\Event\RepresentativeMediaComputationEvent;
use Drupal\node\NodeInterface;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;

/**
 * Turns an item into a short summary, for lists such as a collection's items.
 *
 * Every summary has the same keys, whatever the item's type. The caller
 * checks the person can view the item and passes its translation.
 */
final class ItemSummarizer {

  /**
   * The view mode the website's teasers show representative media in.
   */
  private const MEDIA_VIEW_MODE = 'teaser_featured';

  /**
   * Constructs an ItemSummarizer.
   */
  public function __construct(
    private readonly MediaNormalizer $mediaNormalizer,
    private readonly EventDispatcherInterface $eventDispatcher,
    private readonly EntityTypeManagerInterface $entityTypeManager,
  ) {}

  /**
   * Summarizes an item the person can view.
   *
   * @return array{id: string, bundle: string, title: string, langcode: string, summary: ?string, media: ?array}
   *   The summary.
   */
  public function summarize(NodeInterface $node, NormalizerContext $context): array {
    $summary = NULL;
    if ($node->hasField('field_summary')) {
      $access = $node->get('field_summary')->access('view', $context->account, TRUE);
      $context->cacheability->addCacheableDependency($access);
      $value = trim((string) $node->get('field_summary')->value);
      if ($access->isAllowed() && $value !== '') {
        $summary = $value;
      }
    }
    return [
      'id' => $node->uuid(),
      'bundle' => $node->bundle(),
      'title' => (string) $node->label(),
      'langcode' => $node->language()->getId(),
      'summary' => $summary,
      'media' => $this->representativeMedia($node, $context),
    ];
  }

  /**
   * Finds the first media item the person can view, as the website does.
   *
   * The website's computed field_representative_media checks access as the
   * current user and keeps no record of the media it skipped. This follows
   * the same candidate fields, but checks access as the given person and
   * keeps the cacheability of every check, so a cached summary changes when
   * access does.
   */
  private function representativeMedia(NodeInterface $node, NormalizerContext $context): ?array {
    // A community record shows its original record's media, as on the site.
    $original = $node->hasField('field_mukurtu_original_record')
      ? $node->get('field_mukurtu_original_record')->entity
      : NULL;
    if ($original instanceof NodeInterface) {
      $context->cacheability->addCacheableDependency($original);
      $node = $original;
    }
    $event = new RepresentativeMediaComputationEvent($node);
    $this->eventDispatcher->dispatch($event, RepresentativeMediaComputationEvent::EVENT_NAME);
    $storage = $this->entityTypeManager->getStorage('media');
    foreach ($event->getSourceFields() as $field_name) {
      if (!$node->hasField($field_name)) {
        continue;
      }
      $access = $node->get($field_name)->access('view', $context->account, TRUE);
      $context->cacheability->addCacheableDependency($access);
      if (!$access->isAllowed()) {
        continue;
      }
      foreach ($node->get($field_name) as $item) {
        $media = $item->target_id ? $storage->load($item->target_id) : NULL;
        $entry = $this->mediaNormalizer->entry($media, self::MEDIA_VIEW_MODE, $context);
        if ($entry !== NULL) {
          return $entry;
        }
      }
    }
    return NULL;
  }

}
