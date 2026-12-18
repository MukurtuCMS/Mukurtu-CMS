<?php

declare(strict_types=1);

namespace Drupal\mukurtu_api\Routing;

use Drupal\mukurtu_api\Resource\CollectionItemsResource;
use Drupal\mukurtu_api\Resource\ItemResource;
use Drupal\mukurtu_api\Resource\SearchResource;
use Symfony\Component\Routing\Route;
use Symfony\Component\Routing\RouteCollection;

/**
 * Defines the app's JSON:API routes, under the JSON:API base path.
 *
 * Each route is open to everyone: the resource checks access to what it
 * serves, and answers 404 for anything the person can't view.
 */
final class ApiRoutes {

  /**
   * The path prefix of version 1 of the API.
   */
  public const PREFIX = '/%jsonapi%/mukurtu/v1';

  /**
   * Returns the routes.
   */
  public function routes(): RouteCollection {
    $routes = new RouteCollection();
    $definitions = [
      'mukurtu_api.item' => ['/items/{uuid}', ItemResource::class, []],
      'mukurtu_api.collection' => ['/collections/{uuid}', ItemResource::class, ['bundle' => 'collection']],
      'mukurtu_api.collection_items' => ['/collections/{uuid}/items', CollectionItemsResource::class, []],
      'mukurtu_api.search' => ['/search', SearchResource::class, []],
    ];
    foreach ($definitions as $name => [$path, $resource, $defaults]) {
      $route = new Route(
        self::PREFIX . $path,
        ['_jsonapi_resource' => $resource] + $defaults,
        ['_access' => 'TRUE', 'uuid' => '[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}'],
      );
      $route->setMethods(['GET']);
      $routes->add($name, $route);
    }
    return $routes;
  }

}
