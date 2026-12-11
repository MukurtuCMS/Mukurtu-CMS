<?php

namespace Drupal\mukurtu_protocol;

use Drupal\Core\Access\AccessResult;
use Drupal\Core\Access\AccessResultInterface;
use Drupal\Core\Entity\EntityInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\mukurtu_protocol\Entity\ProtocolInterface;
use Drupal\og\Og;
use Drupal\og\OgMembershipInterface;
use Drupal\user\Entity\User;

class CulturalProtocols {
  /**
   * Create a hash key for a protocol set.
   */
  public static function buildProtocolSetKey($protocols) {
    // Filter out any non IDs (nulls, whitespace).
    $filtered_protocols = array_filter($protocols, 'is_numeric');

    // Remove duplicates.
    $filtered_protocols = array_unique($filtered_protocols);

    // Sort so we don't have to worry about different combinations.
    sort($filtered_protocols);

    return implode(',', $filtered_protocols);
  }

  /**
   * Find an existing or create a new protocol set ID.
   *
   * Protocol sets are strings of protocol IDs in a specific order (see
   * buildProtocolSet). The ID is an integer representing a given set to make
   * resolving grants easier. For an example, an item with ALL(1,3) might have
   * a set of '1,3' which might resolve to ID 1. Any other item using ALL(1,3)
   * would resolve to protocol set ID 1 as well.
   */
  public static function getProtocolSetIdFromKey($key) {
    if (empty($key)) {
      return NULL;
    }

    $database = \Drupal::database();

    // Check if this set already has an ID.
    $query = $database->select('mukurtu_protocol_map', 'mpm')
    ->fields('mpm', ['protocol_set_id'])
    ->condition('protocol_set', $key)
      ->range(0, 1);
    $result = $query->execute()->fetch();

    // Return if it does.
    if ($result) {
      return $result->protocol_set_id;
    }

    // ID doesn't exist, insert it here and return new ID.
    $result = $database->insert('mukurtu_protocol_map')
    ->fields([
      'protocol_set' => $key,
    ])->execute();

    // A new protocol set can complete a set an account's grants include.
    self::resetAccountGrantIds();

    return $result;
  }

  public static function getProtocolSetId($protocols) {
    $key = self::buildProtocolSetKey($protocols);
    return self::getProtocolSetIdFromKey($key);
  }

  public static function getItemSharingSettingOptions() {
    return [
      'all' => t('All: This item may only be shared with members belonging to ALL the protocols listed.'),
      'any' => t('Any: This item may be shared with members of ANY protocol listed.'),
    ];
  }

  /**
   * Get the IDs of all published open protocols.
   */
  protected static function getAllOpenProtocols() {
    $query = \Drupal::entityQuery('protocol')
      ->condition('field_access_mode', 'open')
      ->condition('status', 1)
      ->accessCheck(FALSE);
    $results = $query->execute();

    return $results ? $results : [];
  }

  /**
   * Get a list of all compound protocols in use on the site.
   */
  protected static function getCompoundProtocols() {
    $compoundProtocols = [];
    $database = \Drupal::database();

    $query = $database->select('mukurtu_protocol_map', 'mpm')
    ->fields('mpm', ['protocol_set_id', 'protocol_set']);
    $result = $query->execute()->fetchAll();
    foreach ($result as $ps) {
      if (str_contains($ps->protocol_set, ',')) {
        $compoundProtocols[$ps->protocol_set_id] = explode(',', $ps->protocol_set);
      }
    }

    return $compoundProtocols;
  }

  /**
   * Returns TRUE if the account is OG-blocked in any of a protocol's parent communities.
   *
   * A community-level block takes precedence over an active protocol membership,
   * so this check must be applied wherever protocol access is evaluated.
   */
  public static function isUserBlockedFromProtocolViaCommunity(AccountInterface $account, ProtocolInterface $protocol): bool {
    foreach ($protocol->getCommunities() as $community) {
      if (Og::getMembership($community, $account, [OgMembershipInterface::STATE_BLOCKED]) !== NULL) {
        return TRUE;
      }
    }
    return FALSE;
  }

  /**
   * Combines each protocol's OG answer for an update or delete operation.
   *
   * Permission in any one of the account's member protocols is enough, for
   * both 'any' and 'all' sharing. The sharing setting decides who can see the
   * item, which callers check first with isProtocolSetMember(). Once the
   * account can see it, a steward of any of its protocols can edit it, and a
   * contributor can edit their own item.
   *
   * Requiring permission in every protocol for 'all' sharing would lock out
   * stewards: everyone is a virtual member of an open protocol, usually with
   * no role in it, and a steward of one strict protocol is often a plain
   * member of the others.
   *
   * @param string $operation
   *   The operation, 'update' or 'delete'.
   * @param \Drupal\mukurtu_protocol\CulturalProtocolControlledInterface $entity
   *   The entity under protocol control.
   * @param \Drupal\Core\Session\AccountInterface $account
   *   The account to check.
   *
   * @return \Drupal\Core\Access\AccessResultInterface
   *   The combined result. Neutral means no protocol granted the operation.
   */
  public static function protocolOperationAccess(string $operation, CulturalProtocolControlledInterface $entity, AccountInterface $account): AccessResultInterface {
    /** @var \Drupal\og\OgAccessInterface $ogAccess */
    $ogAccess = \Drupal::service('og.access');
    // Start from neutral(), the identity for orIf().
    $result = AccessResult::neutral();
    foreach ($entity->getMemberProtocols($account) as $protocol) {
      $result = $result->orIf($ogAccess->userAccessGroupContentEntityOperation($operation, $protocol, $entity, $account));
    }
    return $result;
  }

  /**
   * Returns the node access grant IDs for an account.
   *
   * Core asks for an account's grants on every access-checked query and every
   * user.node_grants cache lookup, often hundreds of times on one page, so
   * the result is kept for the rest of the request.
   * GrantCacheResetHooks clears it when memberships, protocols or communities
   * change, and getProtocolSetIdFromKey() clears it when it adds a protocol
   * set.
   *
   * @param \Drupal\Core\Session\AccountInterface $account
   *   The account.
   *
   * @return int[]
   *   The grant IDs, keyed by grant ID.
   *
   * @see \Drupal\mukurtu_protocol\Hook\GrantCacheResetHooks
   */
  public static function getAccountGrantIds(AccountInterface $account) {
    $grants = &drupal_static(__METHOD__, []);
    return $grants[$account->id()] ??= self::computeAccountGrantIds($account);
  }

  /**
   * Clears the grant IDs kept for this request.
   */
  public static function resetAccountGrantIds(): void {
    drupal_static_reset(self::class . '::getAccountGrantIds');
  }

  /**
   * Computes the node access grant IDs for an account.
   */
  protected static function computeAccountGrantIds(AccountInterface $account): array {
    $grants = [];

    // Deny grant for missing protocols.
    $grants[0] = 0;

    // Preload blocked community memberships in one query to avoid N+1.
    $blocked_community_ids = array_map(
      fn($m) => $m->getGroupId(),
      array_filter(
        Og::getMemberships($account, [OgMembershipInterface::STATE_BLOCKED]),
        fn($m) => $m->getGroupEntityType() === 'community'
      )
    );

    /** @var \Drupal\og\OgMembershipInterface[] $memberships */
    $memberships = Og::getMemberships($account);
    $memberships = array_filter($memberships, fn ($e) => $e->getGroupEntityType() == 'protocol');

    // Exclude protocols where the user is blocked in a parent community.
    $memberships = array_filter($memberships, function ($m) use ($blocked_community_ids) {
      if (empty($blocked_community_ids)) {
        return TRUE;
      }
      $protocol = $m->getGroup();
      if (!$protocol) {
        return FALSE;
      }
      foreach ($protocol->getCommunities() as $community) {
        if (in_array($community->id(), $blocked_community_ids)) {
          return FALSE;
        }
      }
      return TRUE;
    });

    // Get the protocol NID list and sort them.
    $protocols = array_map(fn ($e) => $e->getGroupId(), $memberships);
    sort($protocols);

    // User has access to all open protocols.
    foreach (self::getAllOpenProtocols() as $openProtocol) {
      $p_gid = self::getProtocolSetId([$openProtocol]);
      if (!in_array($openProtocol, $protocols)) {
        $protocols[] = $openProtocol;
      }
      $grants[$p_gid] = $p_gid;
    }

    // User has access to each single protocol they are a member of.
    foreach ($protocols as $protocol) {
      $p_gid = self::getProtocolSetId([$protocol]);
      $grants[$p_gid] = $p_gid;
    }

    // Search the entire protocol table for combinations of protocols
    // that the user is a member of. This is potentially slow, but it's faster
    // than computing the super set of user protocols.
    foreach (self::getCompoundProtocols() as $id => $setProtocols) {
      $inAll = TRUE;
      foreach ($setProtocols as $setProtocol) {
        if (!in_array($setProtocol, $protocols)) {
          $inAll = FALSE;
          break;
        }
      }
      if ($inAll) {
        $grants[$id] = $id;
      }
    }

    return $grants;
  }

  /**
   * Check if a user has a permission at the site or protocol level.
   *
   * @param EntityInterface $entity
   *   The entity under protocol. These are the protocols that will be queried.
   * @param string $permission
   *   The permission string.
   * @param \Drupal\Core\Session\AccountInterface $account
   *   The account to check.
   * @param boolean $force_require_all
   *   If true, the user will need the permission in all protocols regardless of
   *   privacy setting (any/all).
   *
   * @return boolean
   *   True if the user has the resultant permission. False otherwise.
   */
  public static function hasSiteOrProtocolPermission(EntityInterface $entity, $permission, AccountInterface $account, $force_require_all = FALSE) {
    // Site level has precedence.
    if ($account->hasPermission($permission)) {
      return TRUE;
    }

    // No protocols to check and the site permission was already checked.
    if (!($entity instanceof CulturalProtocolControlledInterface)) {
      return FALSE;
    }

    $protocols = $entity->getProtocolEntities();
    $sharing_setting = $entity->getSharingSetting();

    if (empty($protocols)) {
      return FALSE;
    }

    // Do we require agreement on all protocols or just one?
    if ($force_require_all || $sharing_setting === 'all') {
      $hasProtocolLevelPermission = TRUE;
      $and = TRUE;
    } else {
      $hasProtocolLevelPermission = FALSE;
      $and = FALSE;
    }
    foreach ($protocols as $protocol) {
      $membership = $protocol->getMembership($account);
      if ($and) {
        $hasProtocolLevelPermission = $hasProtocolLevelPermission && ($membership && $membership->hasPermission($permission));
      } else {
        $hasProtocolLevelPermission = $hasProtocolLevelPermission || ($membership && $membership->hasPermission($permission));
      }
    }

    return $hasProtocolLevelPermission;
  }

  public static function getProtocolsByUserPermission(array $permissions, $account = NULL) {
    if (!$account) {
      $account = \Drupal::currentUser()->getAccount();
    }

    // Look-up what OG roles can apply protocols.
    $ogRoleManager = \Drupal::service('og.role_manager');
    $roles = $ogRoleManager->getRolesByPermissions($permissions);
    $role_ids = array_keys($roles);

    // Check if the account has any of those roles.
    $memberships = Og::getMemberships($account);
    $protocols = [];
    foreach ($memberships as $membership) {
      if ($membership->getGroupEntityType() !== 'protocol') {
        continue;
      }

      foreach ($role_ids as $role_id) {
        if ($membership->hasRole($role_id)) {
          $protocols[$membership->getGroupId()] = $membership->getGroupId();
        }
      }
    }
    return $protocols;
  }

}
