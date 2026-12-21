<?php

declare(strict_types=1);

namespace Drupal\mukurtu_api\Resource;

use Drupal\Core\Cache\CacheableMetadata;
use Drupal\Core\Cache\CacheableResponseInterface;
use Drupal\jsonapi\JsonApiResource\ResourceObjectData;
use Drupal\jsonapi\ResourceResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Route;

/**
 * Answers with one item document, such as an item or a collection.
 *
 * The route can limit the bundle: the collections route serves only
 * collections.
 */
final class ItemResource extends MukurtuResourceBase {

  /**
   * Builds the response.
   */
  public function process(Request $request, string $uuid, string $bundle = ''): ResourceResponse {
    $cacheability = new CacheableMetadata();
    $document = $this->loadDocument($uuid, $bundle === '' ? NULL : $bundle, $cacheability);
    $object = $this->documentObject($document, $cacheability);
    $response = $this->createJsonapiResponse(new ResourceObjectData([$object], 1), $request);
    if ($response instanceof CacheableResponseInterface) {
      $response->addCacheableDependency($cacheability);
    }
    return $response;
  }

  /**
   * {@inheritdoc}
   */
  public function getRouteResourceTypes(Route $route, string $route_name): array {
    return [static::itemType()];
  }

}
