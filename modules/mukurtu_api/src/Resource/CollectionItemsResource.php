<?php

declare(strict_types=1);

namespace Drupal\mukurtu_api\Resource;

use Drupal\Core\Cache\CacheableMetadata;
use Drupal\Core\Cache\CacheableResponseInterface;
use Drupal\Core\Http\Exception\CacheableBadRequestHttpException;
use Drupal\Core\Url;
use Drupal\jsonapi\JsonApiResource\Link;
use Drupal\jsonapi\JsonApiResource\LinkCollection;
use Drupal\jsonapi\JsonApiResource\ResourceObject;
use Drupal\jsonapi\JsonApiResource\ResourceObjectData;
use Drupal\jsonapi\Query\OffsetPage;
use Drupal\jsonapi\ResourceResponse;
use Drupal\mukurtu_api\Serializer\ItemSerializer;
use Drupal\mukurtu_api\Serializer\NormalizerContext;
use Drupal\node\NodeInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Route;

/**
 * Answers with a page of a collection's item summaries, in collection order.
 *
 * Items the person can't view are left out before paging, so neither the
 * count nor the paging links show that they exist.
 */
final class CollectionItemsResource extends MukurtuResourceBase {

  /**
   * The field that lists a collection's items, in order.
   */
  private const ITEMS_FIELD = 'field_items_in_collection';

  /**
   * Builds the response.
   */
  public function process(Request $request, string $uuid): ResourceResponse {
    $cacheability = new CacheableMetadata();
    $cacheability->addCacheContexts(['url.query_args:page']);
    $collection = $this->loadViewable($uuid, 'collection', $cacheability);

    $page = OffsetPage::createFromQueryParameter($request->query->all(OffsetPage::KEY_NAME));
    $offset = filter_var($page->getOffset(), FILTER_VALIDATE_INT, ['options' => ['min_range' => 0]]);
    $size = filter_var($page->getSize(), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
    if ($offset === FALSE || $size === FALSE) {
      throw new CacheableBadRequestHttpException($cacheability, 'The page offset must be 0 or more, and the page limit must be 1 or more.');
    }
    $page = new OffsetPage($offset, min($size, OffsetPage::SIZE_MAX));

    $context = new NormalizerContext($this->currentUser, $cacheability, $this->serializer);
    $items = $this->viewableItems($collection, $cacheability);
    $objects = [];
    foreach (array_slice($items, $page->getOffset(), $page->getSize()) as $node) {
      $summary = $this->summarizer->summarize($node, $context);
      $objects[] = new ResourceObject(
        $cacheability,
        static::summaryType(),
        $summary['id'],
        NULL,
        array_diff_key($summary, ['id' => TRUE]),
        new LinkCollection([]),
      );
    }

    $links = $this->pagerLinks($request, $page, count($items));
    $data = new ResourceObjectData($objects);
    $response = $this->createJsonapiResponse($data, $request, 200, [], $links, ['count' => count($items)]);
    if ($response instanceof CacheableResponseInterface) {
      $response->addCacheableDependency($cacheability);
    }
    return $response;
  }

  /**
   * {@inheritdoc}
   */
  public function getRouteResourceTypes(Route $route, string $route_name): array {
    return [static::summaryType()];
  }

  /**
   * Gets the collection's items the person can view, in collection order.
   *
   * An access-checked query narrows the list first, so node grants and the
   * protocol query alters apply as on the website's lists. Each remaining
   * item's translation then gets the same view check as an item page, so the
   * count and paging links match exactly what the person can see.
   *
   * @return \Drupal\node\NodeInterface[]
   *   The items' translations, in collection order.
   */
  private function viewableItems(NodeInterface $collection, CacheableMetadata $cacheability): array {
    $access = $collection->get(self::ITEMS_FIELD)->access('view', $this->currentUser, TRUE);
    $cacheability->addCacheableDependency($access);
    if (!$access->isAllowed()) {
      return [];
    }
    $ids = array_values(array_unique(array_map('intval', array_column($collection->get(self::ITEMS_FIELD)->getValue(), 'target_id'))));
    if (!$ids) {
      return [];
    }
    $cacheability->addCacheContexts(['user.node_grants:view']);
    $storage = $this->entityTypeManager->getStorage('node');
    $candidates = $storage->getQuery()
      ->accessCheck(TRUE)
      ->condition('nid', $ids, 'IN')
      ->execute();
    $nodes = $storage->loadMultiple(array_intersect($ids, array_map('intval', $candidates)));
    $items = [];
    foreach ($ids as $id) {
      if (!isset($nodes[$id])) {
        continue;
      }
      $node = $this->serializer->translate($nodes[$id], $cacheability);
      if (ItemSerializer::allows($node->access('view', $this->currentUser, TRUE), $cacheability)) {
        $items[] = $node;
      }
    }
    return $items;
  }

  /**
   * Builds the first, previous and next links.
   */
  private function pagerLinks(Request $request, OffsetPage $page, int $total): LinkCollection {
    $links = new LinkCollection([]);
    $offset = $page->getOffset();
    $size = $page->getSize();
    $pages = ['self' => $offset];
    if ($offset > 0) {
      $pages['first'] = 0;
      $pages['prev'] = max(0, $offset - $size);
    }
    if ($offset + $size < $total) {
      $pages['next'] = $offset + $size;
    }
    $query = $request->query->all();
    foreach ($pages as $rel => $page_offset) {
      $query[OffsetPage::KEY_NAME] = [
        OffsetPage::OFFSET_KEY => $page_offset,
        OffsetPage::SIZE_KEY => $size,
      ];
      $url = Url::fromUri($request->getSchemeAndHttpHost() . $request->getBaseUrl() . $request->getPathInfo(), ['query' => $query]);
      $links = $links->withLink($rel, new Link(new CacheableMetadata(), $url, $rel));
    }
    return $links;
  }

}
