<?php

declare(strict_types=1);

namespace Drupal\mukurtu_api\Serializer\Normalizer;

use Drupal\Core\Entity\ContentEntityInterface;
use Drupal\Core\Entity\EntityInterface;
use Drupal\mukurtu_api\Serializer\ItemSerializer;
use Drupal\mukurtu_api\Serializer\NormalizerContext;

/**
 * Checks access to a referenced entity before a normalizer shows it.
 */
trait ViewableTargetTrait {

  /**
   * Gets a referenced entity in the document's language, if it's viewable.
   *
   * The access result's cacheability is kept whether or not the target is
   * shown, so a cached document changes when access changes. See
   * ItemSerializer::allows().
   *
   * @return \Drupal\Core\Entity\ContentEntityInterface|null
   *   The translated target, or NULL to leave no trace of it.
   */
  protected function viewableTarget(?EntityInterface $target, NormalizerContext $context): ?ContentEntityInterface {
    if (!$target instanceof ContentEntityInterface) {
      return NULL;
    }
    // Each translation has its own published status, so check the one the
    // person would get.
    $target = $context->serializer->translate($target, $context->cacheability);
    if (!ItemSerializer::allows($target->access('view', $context->account, TRUE), $context->cacheability)) {
      return NULL;
    }
    return $target;
  }

}
