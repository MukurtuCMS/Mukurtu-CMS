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
   * Gives a workflow the source workflow's transition grants.
   *
   * A role that can use a transition in the source can use the transition
   * with the same machine name in the target, for site and protocol roles.
   */
  public static function copyGrants(WorkflowInterface $source, WorkflowInterface $target): void {
    $source_ids = array_keys($source->getTypePlugin()->getTransitions());
    $map = [];
    foreach (array_intersect($source_ids, array_keys($target->getTypePlugin()->getTransitions())) as $transition_id) {
      $map[$transition_id] = [$transition_id];
    }
    self::grantFromMap($source, $target, $map);
  }

  /**
   * Copies grants only to the transitions that no role can use yet.
   *
   * Used when a workflow becomes active, so a workflow made with "Create new
   * workflow" doesn't leave everyone but Administrators unable to save
   * content. Transitions that already have grants keep them as they are.
   *
   * A target transition takes the grants of each source transition with the
   * same machine name, or with the same "to" state and at least one "from"
   * state in common. That matches core's "Create new draft" to the editorial
   * workflow's "Save draft", but not to "Restore", which only leaves
   * Archived.
   */
  public static function copyGrantsToUngranted(WorkflowInterface $source, WorkflowInterface $target): void {
    $roles = self::roles();
    $source_transitions = $source->getTypePlugin()->getTransitions();
    $map = [];
    foreach ($target->getTypePlugin()->getTransitions() as $transition_id => $transition) {
      $permission = self::permission((string) $target->id(), $transition_id);
      if (array_filter($roles, fn ($role) => $role->hasPermission($permission))) {
        continue;
      }
      foreach ($source_transitions as $source_id => $source_transition) {
        $same_states = $source_transition->to()->id() === $transition->to()->id()
          && array_intersect_key($source_transition->from(), $transition->from());
        if ($source_id === $transition_id || $same_states) {
          $map[$transition_id][] = $source_id;
        }
      }
    }
    self::grantFromMap($source, $target, $map);
  }

  /**
   * Grants target transitions to the roles that can use matching sources.
   *
   * @param \Drupal\workflows\WorkflowInterface $source
   *   The workflow to copy grants from.
   * @param \Drupal\workflows\WorkflowInterface $target
   *   The workflow to copy grants to.
   * @param string[][] $map
   *   Source transition IDs, keyed by target transition ID. A role that can
   *   use any of the source transitions can use the target transition.
   */
  protected static function grantFromMap(WorkflowInterface $source, WorkflowInterface $target, array $map): void {
    if (!$map) {
      return;
    }
    foreach (self::roles() as $role) {
      $changed = FALSE;
      foreach ($map as $target_id => $source_ids) {
        foreach ($source_ids as $source_id) {
          if ($role->hasPermission(self::permission((string) $source->id(), $source_id))) {
            $role->grantPermission(self::permission((string) $target->id(), $target_id));
            $changed = TRUE;
            break;
          }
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

  /**
   * Returns the site and protocol roles whose transition grants can be set.
   *
   * @return \Drupal\user\RoleInterface[]
   *   Site roles, then protocol roles.
   */
  protected static function roles(): array {
    return array_merge(array_values(self::siteRoles()), array_values(self::protocolRoles()));
  }

}
