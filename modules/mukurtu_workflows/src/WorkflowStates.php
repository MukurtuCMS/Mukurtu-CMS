<?php

declare(strict_types=1);

namespace Drupal\mukurtu_workflows;

use Drupal\workflows\Entity\Workflow;
use Drupal\workflows\WorkflowInterface;

/**
 * Groups workflow states the way Mukurtu features use them.
 *
 * Every active workflow has draft, published, and archived states. Any other
 * unpublished state, such as the editorial workflow's Awaiting Review and
 * Edits Needed, is a review state: content in it waits on a steward.
 */
final class WorkflowStates {

  /**
   * States that are never review states.
   */
  protected const BASE_STATES = ['draft', 'published', 'archived'];

  /**
   * Returns the active workflow, which controls protocol-controlled content.
   */
  public static function activeWorkflow(): ?WorkflowInterface {
    $id = \Drupal::config('mukurtu_workflows.settings')->get('active_workflow');
    return $id ? Workflow::load($id) : NULL;
  }

  /**
   * Returns a workflow's review states.
   *
   * @return string[]
   *   State machine names, in workflow order.
   */
  public static function reviewStates(WorkflowInterface $workflow): array {
    $states = [];
    foreach ($workflow->getTypePlugin()->getStates() as $id => $state) {
      if (!in_array($id, self::BASE_STATES, TRUE) && !$state->isPublishedState()) {
        $states[] = $id;
      }
    }
    return $states;
  }

  /**
   * Returns the active workflow's review states.
   *
   * @return string[]
   *   State machine names, or none if no workflow is active.
   */
  public static function activeReviewStates(): array {
    $workflow = self::activeWorkflow();
    return $workflow ? self::reviewStates($workflow) : [];
  }

  /**
   * Returns the states that count as in progress on My content.
   *
   * That's every unpublished state except archived, in any content
   * moderation workflow.
   *
   * @return string[]
   *   State machine names.
   */
  public static function inProgressStates(): array {
    $states = [];
    foreach (Workflow::loadMultipleByType('content_moderation') as $workflow) {
      foreach ($workflow->getTypePlugin()->getStates() as $id => $state) {
        if ($id !== 'archived' && !$state->isPublishedState()) {
          $states[$id] = $id;
        }
      }
    }
    return array_values($states);
  }

}
