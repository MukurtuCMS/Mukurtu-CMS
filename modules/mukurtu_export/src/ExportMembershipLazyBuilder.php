<?php

declare(strict_types=1);

namespace Drupal\mukurtu_export;

use Drupal\Core\Cache\CacheableMetadata;
use Drupal\Core\Security\TrustedCallbackInterface;

/**
 * Renders "In N export lists" as a placeholder.
 *
 * Which export lists contain an item depends on the viewer, whose own
 * lists count. Built inside the item, that made the item page vary per
 * user for everyone with export access, and the dynamic page cache could
 * store none of those pages. As a placeholder, the page is cached and the
 * lists are filled in for each viewer.
 *
 * @see mukurtu_export_entity_view()
 * @see mukurtu_export_preprocess_block()
 */
class ExportMembershipLazyBuilder implements TrustedCallbackInterface {

  /**
   * Returns a lazy builder element for one of the builders below.
   *
   * @param string $method
   *   The builder: buildEntityMembership or buildTasksMembership.
   * @param array $args
   *   The builder's arguments: scalars only.
   */
  public static function placeholder(string $method, array $args): array {
    return [
      '#lazy_builder' => [static::class . '::' . $method, $args],
      '#create_placeholder' => TRUE,
    ];
  }

  /**
   * Lazy builder: the disclosure shown on a node or media item.
   *
   * @param string $entity_type
   *   'node' or 'media'.
   * @param string $entity_id
   *   The entity ID.
   *
   * @return array
   *   A render array.
   */
  public static function buildEntityMembership(string $entity_type, string $entity_id): array {
    $cacheability = new CacheableMetadata();
    $matching = static::matchingLists($entity_type, $entity_id, $cacheability);
    $build = [];
    if ($matching) {
      $count = count($matching);
      $build = [
        '#type' => 'html_tag',
        '#tag' => 'details',
        '#attributes' => ['class' => ['export-list-membership']],
        'summary' => [
          '#type' => 'html_tag',
          '#tag' => 'summary',
          '#value' => \Drupal::translation()->formatPlural($count, 'In 1 export list', 'In @count export lists'),
        ],
        'list' => [
          '#theme' => 'item_list',
          '#items' => static::listLinks($matching),
        ],
      ];
    }
    $cacheability->applyTo($build);
    return $build;
  }

  /**
   * Lazy builder: the dropdown beside a node's tabs.
   *
   * @param string $nid
   *   The node ID.
   *
   * @return array
   *   A render array.
   */
  public static function buildTasksMembership(string $nid): array {
    $cacheability = new CacheableMetadata();
    $matching = static::matchingLists('node', $nid, $cacheability);
    $build = [];
    if ($matching) {
      $count = count($matching);
      $build = [
        '#type' => 'html_tag',
        '#tag' => 'details',
        '#attributes' => ['class' => ['export-list-dropdown']],
        '#attached' => ['library' => ['mukurtu_export/export_list_dropdown']],
        'summary' => [
          '#type' => 'html_tag',
          '#tag' => 'summary',
          '#value' => \Drupal::translation()->formatPlural($count, 'In 1 list', 'In @count lists'),
        ],
        'menu' => [
          '#type' => 'html_tag',
          '#tag' => 'div',
          '#attributes' => ['class' => ['export-list-dropdown__menu'], 'role' => 'list'],
          'list' => [
            '#theme' => 'item_list',
            '#items' => static::listLinks($matching),
          ],
        ],
      ];
    }
    $cacheability->applyTo($build);
    return $build;
  }

  /**
   * Finds the viewer's and the site-wide export lists that hold an entity.
   *
   * Carries the cache tags of every list the viewer can see, not just the
   * matching ones, so any list change, including adding this entity to a
   * list for the first time, invalidates the result. The list tag covers
   * new lists.
   *
   * @return \Drupal\mukurtu_export\Entity\ExportList[]
   *   The matching lists.
   */
  protected static function matchingLists(string $entity_type, string $entity_id, CacheableMetadata $cacheability): array {
    $cacheability->addCacheContexts(['user'])->addCacheTags(['export_list_list']);
    $storage = \Drupal::entityTypeManager()->getStorage('export_list');
    $query = $storage->getQuery()->accessCheck(TRUE);
    $or = $query->orConditionGroup()
      ->condition('uid', \Drupal::currentUser()->id())
      ->condition('site_wide', TRUE);
    $lists = $storage->loadMultiple($query->condition($or)->execute());
    foreach ($lists as $list) {
      $cacheability->addCacheableDependency($list);
    }
    return array_filter($lists, function ($list) use ($entity_type, $entity_id) {
      $items = $list->getItems();
      return isset($items[$entity_type][$entity_id]);
    });
  }

  /**
   * Builds links to the lists' edit forms.
   */
  protected static function listLinks(array $lists): array {
    $links = [];
    foreach ($lists as $list) {
      $links[] = [
        '#type' => 'link',
        '#title' => $list->label(),
        '#url' => $list->toUrl('edit-form'),
      ];
    }
    return $links;
  }

  /**
   * {@inheritdoc}
   */
  public static function trustedCallbacks() {
    return ['buildEntityMembership', 'buildTasksMembership'];
  }

}
