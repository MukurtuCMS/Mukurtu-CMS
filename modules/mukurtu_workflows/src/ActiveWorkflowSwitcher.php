<?php

declare(strict_types=1);

namespace Drupal\mukurtu_workflows;

use Drupal\Core\Entity\RevisionableStorageInterface;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\mukurtu_protocol\CulturalProtocolControlledInterface;
use Drupal\node\NodeInterface;
use Drupal\workflows\Entity\Workflow;
use Drupal\workflows\WorkflowInterface;

/**
 * Switches the workflow that controls protocol-controlled content.
 *
 * Articles and pages always use the Default Content Workflow. The active
 * workflow, which can be a custom one, controls every protocol-controlled
 * content type. Before switching, items whose latest revision is in a state
 * the new workflow doesn't have move to Draft. Every active workflow has a
 * draft, published, and archived state, so those items were never published
 * and nothing becomes public.
 */
final class ActiveWorkflowSwitcher {

  /**
   * The workflow articles and pages always use.
   */
  public const DEFAULT_WORKFLOW_ID = 'mukurtu_default_content_workflow';

  /**
   * Node bundles that are never subject to content moderation.
   */
  public const EXCLUDED_BUNDLES = ['landing_page'];

  /**
   * Items moved per batch operation.
   */
  protected const BATCH_SIZE = 25;

  /**
   * Returns the node bundles under cultural protocol access control.
   *
   * @return string[]
   *   Bundle IDs.
   */
  public static function protocolGatedBundles(): array {
    $entity_type_manager = \Drupal::entityTypeManager();
    $node_storage = $entity_type_manager->getStorage('node');
    $gated = [];
    foreach (array_keys($entity_type_manager->getStorage('node_type')->loadMultiple()) as $bundle) {
      if (in_array($bundle, self::EXCLUDED_BUNDLES, TRUE)) {
        continue;
      }
      $class = $node_storage->getEntityClass($bundle);
      if ($class && in_array(CulturalProtocolControlledInterface::class, class_implements($class), TRUE)) {
        $gated[] = $bundle;
      }
    }
    return $gated;
  }

  /**
   * Returns the node bundles that always use the Default Content Workflow.
   *
   * @return string[]
   *   Bundle IDs, for example article and page.
   */
  public static function structuralBundles(): array {
    $bundles = array_keys(\Drupal::entityTypeManager()->getStorage('node_type')->loadMultiple());
    $excluded = array_merge(self::EXCLUDED_BUNDLES, self::protocolGatedBundles());
    return array_values(array_diff($bundles, $excluded));
  }

  /**
   * Returns whether a workflow can be the active workflow.
   *
   * Core requires every content moderation workflow to have draft and
   * published states. Mukurtu also relies on archived, for example to hide
   * content from blocked accounts and for the bulk Archive action.
   */
  public static function canBeActive(WorkflowInterface $workflow): bool {
    return $workflow->getTypePlugin()->hasState('archived');
  }

  /**
   * Counts the items that switching to a workflow would move to Draft.
   *
   * @return int[]
   *   Item counts keyed by the state machine name they're in now.
   */
  public static function strandedCounts(WorkflowInterface $target): array {
    $query = self::strandedQuery($target);
    if (!$query) {
      return [];
    }
    $query->addField('cmfr', 'moderation_state');
    $query->addExpression('COUNT(DISTINCT cmfr.content_entity_id)', 'item_count');
    $query->groupBy('cmfr.moderation_state');
    return array_map('intval', $query->execute()->fetchAllKeyed());
  }

  /**
   * Returns the IDs of items that switching to a workflow would move to Draft.
   *
   * @return int[]
   *   Node IDs.
   */
  public static function strandedNids(WorkflowInterface $target): array {
    $query = self::strandedQuery($target);
    if (!$query) {
      return [];
    }
    $query->addField('cmfr', 'content_entity_id');
    $query->distinct();
    $query->orderBy('cmfr.content_entity_id');
    return array_map('intval', $query->execute()->fetchCol());
  }

  /**
   * Builds a query for protocol-controlled items stranded by a switch.
   *
   * Looks at each item's latest revision, in every translation, because a
   * state like Awaiting Review can sit on a revision that isn't the default.
   *
   * @return \Drupal\Core\Database\Query\SelectInterface|null
   *   The query, without fields, or NULL if no content type would switch.
   */
  protected static function strandedQuery(WorkflowInterface $target) {
    $bundles = self::protocolGatedBundles();
    if (!$bundles) {
      return NULL;
    }
    $states = array_keys($target->getTypePlugin()->getStates());
    $database = \Drupal::database();

    $latest = $database->select('content_moderation_state_field_revision', 's');
    $latest->addField('s', 'content_entity_id');
    $latest->addExpression('MAX(s.content_entity_revision_id)', 'max_vid');
    $latest->condition('s.content_entity_type_id', 'node');
    $latest->groupBy('s.content_entity_id');

    $query = $database->select('content_moderation_state_field_revision', 'cmfr');
    $query->join($latest, 'latest', 'cmfr.content_entity_id = latest.content_entity_id AND cmfr.content_entity_revision_id = latest.max_vid');
    $query->join('node', 'n', 'n.nid = cmfr.content_entity_id');
    $query->condition('cmfr.content_entity_type_id', 'node');
    $query->condition('n.type', $bundles, 'IN');
    $query->condition('cmfr.moderation_state', $states, 'NOT IN');
    return $query;
  }

  /**
   * Moves items to Draft because the site is switching to another workflow.
   *
   * Each item gets a new revision from its latest one, with a revision log
   * note. A revision that wasn't the default stays that way, so a published
   * version stays published. Moderation notifications aren't sent.
   *
   * @param int[] $nids
   *   The node IDs to move.
   * @param \Drupal\workflows\WorkflowInterface $target
   *   The workflow the site is switching to.
   *
   * @return int
   *   The number of items moved.
   */
  public static function moveToDraft(array $nids, WorkflowInterface $target): int {
    /** @var \Drupal\Core\Entity\RevisionableStorageInterface $storage */
    $storage = \Drupal::entityTypeManager()->getStorage('node');
    $log = (string) new TranslatableMarkup('Moved to Draft when the site switched to the @label publishing workflow.', ['@label' => $target->label()]);
    $uid = (int) \Drupal::currentUser()->id();
    $time = \Drupal::time()->getRequestTime();

    $suppressed = &drupal_static('mukurtu_notifications_suppress_moderation_notices', FALSE);
    $previous = $suppressed;
    $suppressed = TRUE;
    $moved = 0;
    try {
      foreach ($nids as $nid) {
        // Content moderation records one translation's state per save, so
        // save once for each translation in a state the target doesn't have.
        // Each translation is tried once, so a save that doesn't take can't
        // loop forever.
        $done = [];
        while ($revision = self::nextStrandedTranslation($storage, (int) $nid, $target, $done)) {
          $done[] = $revision->language()->getId();
          // Syncing keeps content moderation from changing the default
          // revision flag set in nextStrandedTranslation(). Set it first:
          // changing the moderation state recalculates that flag right away.
          $revision->setSyncing(TRUE);
          $revision->set('moderation_state', 'draft');
          $revision->setRevisionLogMessage($log);
          $revision->setRevisionUserId($uid);
          $revision->setRevisionCreationTime($time);
          $revision->save();
        }
        if ($done) {
          $moved++;
        }
      }
    }
    finally {
      $suppressed = $previous;
    }
    return $moved;
  }

  /**
   * Returns a new revision of the next translation that needs to move.
   *
   * The revision starts from the item's latest revision, in the language of
   * a translation whose state the target workflow doesn't have. It's the
   * default revision only if the latest revision is, so a published version
   * stays published.
   *
   * @param \Drupal\Core\Entity\RevisionableStorageInterface $storage
   *   The node storage.
   * @param int $nid
   *   The node ID.
   * @param \Drupal\workflows\WorkflowInterface $target
   *   The workflow the site is switching to.
   * @param string[] $skip
   *   Language codes already moved.
   *
   * @return \Drupal\node\NodeInterface|null
   *   The new, unsaved revision, or NULL if no translation needs to move.
   */
  protected static function nextStrandedTranslation(RevisionableStorageInterface $storage, int $nid, WorkflowInterface $target, array $skip): ?NodeInterface {
    $storage->resetCache([$nid]);
    $default = $storage->load($nid);
    $latest_vid = $storage->getLatestRevisionId($nid);
    /** @var \Drupal\node\NodeInterface|null $latest */
    $latest = ($default && $latest_vid) ? $storage->loadRevision($latest_vid) : NULL;
    if (!$latest) {
      return NULL;
    }
    $type_plugin = $target->getTypePlugin();
    foreach (array_diff(array_keys($latest->getTranslationLanguages()), $skip) as $langcode) {
      $translation = $latest->getTranslation($langcode);
      $state = $translation->get('moderation_state')->value;
      if ($state !== NULL && !$type_plugin->hasState($state)) {
        $is_default = (int) $latest_vid === (int) $default->getRevisionId();
        /** @var \Drupal\node\NodeInterface $revision */
        $revision = $storage->createRevision($translation, $is_default);
        return $revision;
      }
    }
    return NULL;
  }

  /**
   * Makes a workflow the active one and assigns content types to workflows.
   *
   * The Default Content Workflow always gets articles and pages, and the
   * active workflow gets the protocol-controlled content types. Any other
   * workflow gets none.
   *
   * Each of the new workflow's transitions that no role can use yet gets
   * the outgoing workflow's grants for the transition with the same machine
   * name; see TransitionPermissions::copyGrantsToUngranted().
   */
  public static function activate(string $workflow_id): void {
    $previous_id = \Drupal::config('mukurtu_workflows.settings')->get('active_workflow');
    $previous = $previous_id && $previous_id !== $workflow_id ? Workflow::load($previous_id) : NULL;
    $target = Workflow::load($workflow_id);
    if ($previous && $target) {
      TransitionPermissions::copyGrantsToUngranted($previous, $target);
    }

    \Drupal::configFactory()->getEditable('mukurtu_workflows.settings')
      ->set('active_workflow', $workflow_id)
      ->save();

    $structural = self::structuralBundles();
    $protocol_gated = self::protocolGatedBundles();

    foreach (Workflow::loadMultiple() as $id => $workflow) {
      if ($workflow->get('type') !== 'content_moderation') {
        continue;
      }
      $bundles = [];
      if ($id === self::DEFAULT_WORKFLOW_ID) {
        $bundles = $structural;
      }
      if ($id === $workflow_id) {
        $bundles = array_merge($bundles, $protocol_gated);
      }

      $type_settings = $workflow->get('type_settings');
      $type_settings['entity_types'] = $bundles ? ['node' => array_values($bundles)] : [];
      $workflow->set('type_settings', $type_settings);
      $workflow->save();
    }
  }

  /**
   * Batch operation: moves stranded items to Draft.
   */
  public static function batchMoveToDraft(string $workflow_id, array &$context): void {
    $target = Workflow::load($workflow_id);
    if (!$target) {
      $context['finished'] = 1;
      return;
    }
    if (!isset($context['sandbox']['nids'])) {
      $context['sandbox']['nids'] = self::strandedNids($target);
      $context['sandbox']['total'] = count($context['sandbox']['nids']);
      $context['results']['moved'] = 0;
    }
    $chunk = array_splice($context['sandbox']['nids'], 0, self::BATCH_SIZE);
    $context['results']['moved'] += self::moveToDraft($chunk, $target);
    $total = $context['sandbox']['total'];
    $context['finished'] = $total ? ($total - count($context['sandbox']['nids'])) / $total : 1;
  }

  /**
   * Batch operation: activates the workflow.
   *
   * Moves anything that became stranded while the batch ran, then switches.
   */
  public static function batchActivate(string $workflow_id, array &$context): void {
    $target = Workflow::load($workflow_id);
    if (!$target) {
      return;
    }
    $context['results']['moved'] = ($context['results']['moved'] ?? 0) + self::moveToDraft(self::strandedNids($target), $target);
    self::activate($workflow_id);
    $context['results']['activated'] = TRUE;
  }

  /**
   * Batch finished callback.
   */
  public static function batchFinished(bool $success, array $results, array $operations): void {
    $messenger = \Drupal::messenger();
    $translation = \Drupal::translation();
    if (!empty($results['moved'])) {
      $messenger->addStatus($translation->formatPlural($results['moved'], 'Moved 1 item to Draft.', 'Moved @count items to Draft.'));
    }
    if ($success && !empty($results['activated'])) {
      $messenger->addStatus(new TranslatableMarkup('Publishing workflow settings saved.'));
    }
  }

}
