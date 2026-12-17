<?php

declare(strict_types=1);

namespace Drupal\mukurtu_browse;

use Drupal\Core\Cache\CacheableMetadata;
use Drupal\Core\Security\TrustedCallbackInterface;
use Drupal\node\NodeInterface;

/**
 * Renders a browse card's quick actions as a placeholder.
 *
 * Which quick actions show depends on the viewer: their collections and
 * word lists, and their permissions. Built inside the card, that made every
 * card, and so every page that lists content, vary per user, and the
 * dynamic page cache could store none of those pages for signed-in users.
 * As a placeholder, the card is cached for everyone and the actions are
 * filled in for each viewer.
 *
 * @see mukurtu_browse_preprocess_node()
 */
class QuickActionsLazyBuilder implements TrustedCallbackInterface {

  /**
   * Returns the lazy builder element for a node's quick actions.
   */
  public static function placeholder(NodeInterface $node): array {
    $langcode = $node->language()->getId();
    return [
      '#lazy_builder' => [static::class . '::build', [(int) $node->id(), $langcode]],
      '#create_placeholder' => TRUE,
      '#cache' => [
        'keys' => ['mukurtu_browse_quick_actions', $node->id(), $langcode],
      ],
    ];
  }

  /**
   * Lazy builder: builds the quick actions for a node.
   *
   * @param int $nid
   *   The node ID.
   * @param string $langcode
   *   The language of the card's node translation.
   *
   * @return array
   *   A render array.
   */
  public static function build(int $nid, string $langcode): array {
    $build = [];
    $node = \Drupal::entityTypeManager()->getStorage('node')->load($nid);
    if (!$node instanceof NodeInterface) {
      return $build;
    }
    $node = \Drupal::service('entity.repository')->getTranslationFromContext($node, $langcode);
    CacheableMetadata::createFromObject($node)->applyTo($build);

    $quick_actions = mukurtu_browse_build_quick_actions($build, $node);
    $build['#theme'] = 'mukurtu_browse_quick_actions';
    $build['#quick_actions'] = $quick_actions;
    $build['#node'] = $node;
    return $build;
  }

  /**
   * {@inheritdoc}
   */
  public static function trustedCallbacks() {
    return ['build'];
  }

}
