<?php

namespace Drupal\mukurtu_protocol;

use Drupal\Core\Cache\CacheableMetadata;
use Drupal\Core\Entity\EntityInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\Core\Access\AccessResult;
use Drupal\media\MediaAccessControlHandler;
use Drupal\og\Og;
use Drupal\mukurtu_protocol\CulturalProtocolControlledInterface;
use Drupal\mukurtu_protocol\CulturalProtocols;

/**
 * Access controller for media entities under Mukurtu protocol control.
 */
class MukurtuProtocolMediaAccessControlHandler extends MediaAccessControlHandler {

  /**
   * {@inheritdoc}
   */
  protected function checkAccess(EntityInterface $entity, $operation, AccountInterface $account) {
    /** @var \Drupal\media\MediaInterface $entity */

    // Exit early if this entity doesn't implement cultural protocols.
    if (!($entity instanceof CulturalProtocolControlledInterface)) {
      // Fall back to normal media access checks.
      return parent::checkAccess($entity, $operation, $account);
    }

    // For an empty protocol set, default to owner only for everything.
    // The decision depends on entity fields, so carry entity as cache dep.
    if (empty($entity->getProtocols())) {
      if ($entity->getOwnerId() == $account->id()) {
        return parent::checkAccess($entity, $operation, $account)
          ->addCacheableDependency($entity);
      }
      // Role-based media type permissions are sufficient when no protocols
      // are set - same intent as MukurtuProtocolNodeAccessControlHandler's
      // equivalent fallback for nodes. Unlike that handler, this also
      // covers 'view': core's own media access (see parent::checkAccess())
      // ties unpublished view strictly to ownership with no per-bundle "view
      // any" permission to fall back on, so a reviewer who isn't the owner
      // of a pending, protocol-less submission (e.g. visitor-uploaded media)
      // would otherwise never be able to see it at all. "Edit any X media"
      // is treated as sufficient proof of trust to view it too.
      $bundle = $entity->bundle();
      if (($operation === 'view' || $operation === 'update') && $account->hasPermission("edit any $bundle media")) {
        return AccessResult::allowedIfHasPermission($account, "edit any $bundle media")
          ->addCacheableDependency($entity);
      }
      if ($operation === 'delete' && $account->hasPermission("delete any $bundle media")) {
        return AccessResult::allowedIfHasPermission($account, "delete any $bundle media")
          ->addCacheableDependency($entity);
      }
      // Denied because the account isn't the owner and lacks the
      // permissions above, so it varies by both.
      return AccessResult::forbidden()
        ->addCacheableDependency($entity)
        ->cachePerUser()
        ->cachePerPermissions();
    }

    // Whether the account can see the media depends only on its community
    // and protocol memberships, which mukurtu_memberships varies by, and on
    // the media's protocols: which they are, its sharing setting, and
    // whether each protocol is open. Every result below carries all of that,
    // so accounts with the same memberships share cached renders, and a
    // result cached for one account is never served to another whose
    // memberships differ. Varying by the individual user instead gave every
    // account its own copy of every page that shows media.
    $cacheability = (new CacheableMetadata())
      ->addCacheableDependency($entity)
      ->addCacheContexts(['mukurtu_memberships']);
    foreach ($entity->getProtocolEntities() as $protocol) {
      $cacheability->addCacheableDependency($protocol);
    }

    if (!$entity->isProtocolSetMember($account)) {
      return AccessResult::forbidden()->addCacheableDependency($cacheability);
    }

    switch ($operation) {
      case 'view':
        // Unpublished media has no protocol-aware "view" concept in this
        // codebase yet - keep deferring to core's owner/'view own
        // unpublished media' logic, unchanged.
        if (!$entity->isPublished()) {
          return parent::checkAccess($entity, $operation, $account);
        }

        // Protocol membership (checked above, including "virtual"
        // membership via an open protocol) is itself sufficient to view
        // a published item - parent::checkAccess() would instead require
        // the global 'view media' permission, which no role ever holds
        // (see MediaProtocolMemberViewAccessTest for the full rationale).
        return AccessResult::allowed()->addCacheableDependency($cacheability);

      case 'update':
      case 'delete':
        // The account can see the item, so permission in any one of its member
        // protocols is enough, for 'all' sharing too (see
        // protocolOperationAccess()).
        $result = CulturalProtocols::protocolOperationAccess($operation, $entity, $account);

        // Protocols are very opinionated, neutral is not good enough for
        // update/delete, allowed is required. Protocol roles are part of
        // mukurtu_memberships.
        $result = $result->isNeutral() ? AccessResult::forbidden() : $result;
        return $result->addCacheableDependency($cacheability);
    }

    // Unknown operation, no opinion.
    return AccessResult::neutral();
  }

  /**
   * {@inheritdoc}
   */
  protected function checkCreateAccess(AccountInterface $account, array $context, $entity_bundle = NULL) {
    /*
     * To create media of type entity_bundle, the account needs at least
     * one protocol membership that grants the 'Create new' permission
     * for that entity_bundle.
     */
    $memberships = Og::getMemberships($account);

    // Accumulate membership cache deps so role changes auto-invalidate, and
    // tag with user:{id} so new memberships (Community::addMember) do too.
    $cacheability = new CacheableMetadata();
    $cacheability->addCacheTags(["user:{$account->id()}"]);

    foreach ($memberships as $membership) {
      if ($membership->getGroupEntityType() !== 'protocol') {
        continue;
      }

      $cacheability->addCacheableDependency($membership);

      // Skip if the user is blocked in any parent community.
      $protocol = $membership->getGroup();
      if (!$protocol || CulturalProtocols::isUserBlockedFromProtocolViaCommunity($account, $protocol)) {
        continue;
      }

      // Account must be permitted to use the protocol on content.
      if (!$membership->hasPermission("apply protocol")) {
        continue;
      }

      // Account must have create permission for the given type.
      if ($membership->hasPermission("create $entity_bundle media")) {
        return AccessResult::allowed()->addCacheableDependency($cacheability);
      }
    }
    return AccessResult::forbidden()->addCacheableDependency($cacheability);
  }

}
