<?php

declare(strict_types=1);

namespace Drupal\mukurtu_workflows\Routing;

use Drupal\Core\Routing\RouteSubscriberBase;
use Symfony\Component\Routing\RouteCollection;

/**
 * Closes content moderation's page for assigning content types (#2906).
 *
 * Publishing workflow assigns content types to workflows, and recalculates
 * the assignments every time it saves. Assigning them on a workflow's
 * "Select" page would skip the checks a switch runs, and the next save
 * would undo it, so nobody can open that page.
 */
final class RouteSubscriber extends RouteSubscriberBase {

  /**
   * {@inheritdoc}
   */
  protected function alterRoutes(RouteCollection $collection): void {
    $collection->get('content_moderation.workflow_type_edit_form')?->setRequirements(['_access' => 'FALSE']);
  }

}
