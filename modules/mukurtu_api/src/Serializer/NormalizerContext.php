<?php

declare(strict_types=1);

namespace Drupal\mukurtu_api\Serializer;

use Drupal\Core\Cache\CacheableMetadata;
use Drupal\Core\Session\AccountInterface;

/**
 * What a field normalizer needs besides the field values.
 */
final class NormalizerContext {

  /**
   * Constructs a NormalizerContext.
   *
   * @param \Drupal\Core\Session\AccountInterface $account
   *   The person the document is for. Every access check uses this account.
   * @param \Drupal\Core\Cache\CacheableMetadata $cacheability
   *   Collects the cacheability of everything the document depends on,
   *   including access results that hid something.
   * @param \Drupal\mukurtu_api\Serializer\ItemSerializer $serializer
   *   The serializer, for values that hold fields of their own.
   */
  public function __construct(
    public readonly AccountInterface $account,
    public readonly CacheableMetadata $cacheability,
    public readonly ItemSerializer $serializer,
  ) {}

}
