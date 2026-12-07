<?php

declare(strict_types=1);

namespace Drupal\mukurtu_workflows;

use Drupal\og\OgRoleInterface;
use Drupal\user\Entity\Role;
use Drupal\user\RoleInterface;
use Drupal\workflows\WorkflowInterface;

/**
 * Reads and sets which roles can use a workflow's transitions.
 *
 * Content moderation names each permission "use WORKFLOW transition
 * TRANSITION". Mukurtu checks it on both site roles and protocol (OG) roles;
 * see \Drupal\mukurtu_protocol\ProtocolAwareStateTransitionValidation.
 */
final class TransitionPermissions {

  /**
   * Returns the permission for using a transition.
   */
  public static function permission(string $workflow_id, string $transition_id): string {
    return 'use ' . $workflow_id . ' transition ' . $transition_id;
  }

  /**
   * Returns the site roles whose transition grants can be set.
   *
   * Leaves out Visitor, who never saves content through a workflow, and
   * administrator roles, which have every permission.
   *
   * @return \Drupal\user\RoleInterface[]
   *   Roles keyed by ID, in role weight order.
   */
  public static function siteRoles(): array {
    $roles = array_filter(Role::loadMultiple(), fn (RoleInterface $role) => $role->id() !== RoleInterface::ANONYMOUS_ID && !$role->isAdmin());
    uasort($roles, fn (RoleInterface $a, RoleInterface $b) => $a->getWeight() <=> $b->getWeight());
    return $roles;
  }

  /**
   * Returns the protocol roles whose transition grants can be set.
   *
   * Leaves out OG's built-in member, non-member, and administrator roles.
   *
   * @return \Drupal\og\OgRoleInterface[]
   *   Roles keyed by ID, in role weight order.
   */
  public static function protocolRoles(): array {
    $roles = \Drupal::entityTypeManager()->getStorage('og_role')->loadByProperties([
      'group_type' => 'protocol',
      'group_bundle' => 'protocol',
    ]);
    $roles = array_filter($roles, fn (OgRoleInterface $role) => !$role->isAdmin() && !in_array($role->getName(), [
      OgRoleInterface::ANONYMOUS,
      OgRoleInterface::AUTHENTICATED,
      OgRoleInterface::ADMINISTRATOR,
    ], TRUE));
    uasort($roles, fn (OgRoleInterface $a, OgRoleInterface $b) => $a->getWeight() <=> $b->getWeight());
    return $roles;
  }

  /**
   * Gives a new workflow the source workflow's transition grants.
   *
   * A role that can use a transition in the source can use the transition
   * with the same machine name in the target, for site and protocol roles.
   */
  public static function copyGrants(WorkflowInterface $source, WorkflowInterface $target): void {
    $transition_ids = array_intersect(
      array_keys($source->getTypePlugin()->getTransitions()),
      array_keys($target->getTypePlugin()->getTransitions()),
    );
    foreach (array_merge(array_values(self::siteRoles()), array_values(self::protocolRoles())) as $role) {
      $changed = FALSE;
      foreach ($transition_ids as $transition_id) {
        if ($role->hasPermission(self::permission((string) $source->id(), $transition_id))) {
          $role->grantPermission(self::permission((string) $target->id(), $transition_id));
          $changed = TRUE;
        }
      }
      if ($changed) {
        $role->save();
      }
    }
  }

  /**
   * Sets which roles can use each of a workflow's transitions.
   *
   * @param \Drupal\workflows\WorkflowInterface $workflow
   *   The workflow.
   * @param \Drupal\user\RoleInterface[] $roles
   *   The roles to update, keyed by ID. Site and protocol roles both work.
   * @param bool[][] $grants
   *   Whether each role can use each transition, keyed by transition ID and
   *   then role ID. Roles left out of a transition's list are unchanged.
   */
  public static function setGrants(WorkflowInterface $workflow, array $roles, array $grants): void {
    $transitions = $workflow->getTypePlugin()->getTransitions();
    foreach ($roles as $role_id => $role) {
      $changed = FALSE;
      foreach ($grants as $transition_id => $role_grants) {
        if (!isset($transitions[$transition_id]) || !array_key_exists($role_id, $role_grants)) {
          continue;
        }
        $permission = self::permission((string) $workflow->id(), (string) $transition_id);
        $granted = (bool) $role_grants[$role_id];
        if ($granted !== $role->hasPermission($permission)) {
          $granted ? $role->grantPermission($permission) : $role->revokePermission($permission);
          $changed = TRUE;
        }
      }
      if ($changed) {
        $role->save();
      }
    }
  }

}
