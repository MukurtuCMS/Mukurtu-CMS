<?php

declare(strict_types=1);

namespace Drupal\mukurtu_api\EventSubscriber;

use Drupal\jsonapi\ResourceType\ResourceTypeBuildEvent;
use Drupal\jsonapi\ResourceType\ResourceTypeBuildEvents;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;

/**
 * Hides every standard JSON:API resource type.
 *
 * Core JSON:API exposes the raw data model: term names, hidden media IDs and
 * account names (#2786). The Mukurtu API serves only the documents its own
 * routes build, so no entity type is exposed directly.
 */
final class HideStandardResourceTypes implements EventSubscriberInterface {

  /**
   * {@inheritdoc}
   */
  public static function getSubscribedEvents(): array {
    return [ResourceTypeBuildEvents::BUILD => 'onBuild'];
  }

  /**
   * Disables the resource type being built.
   */
  public function onBuild(ResourceTypeBuildEvent $event): void {
    $event->disableResourceType();
  }

}
