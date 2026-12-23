<?php

declare(strict_types=1);

namespace Drupal\mukurtu_api\Routing;

use Drupal\Core\DependencyInjection\ContainerInjectionInterface;
use Drupal\mukurtu_api\Controller\DeviceSignOutController;
use Drupal\mukurtu_api\Resource\CollectionItemsResource;
use Drupal\mukurtu_api\Resource\DevicesResource;
use Drupal\mukurtu_api\Resource\ItemResource;
use Drupal\mukurtu_api\Resource\SearchResource;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\Routing\Route;
use Symfony\Component\Routing\RouteCollection;

/**
 * Defines the app's routes, under the JSON:API base path.
 *
 * Content routes are open to everyone: the resource checks access to what it
 * serves, and answers 404 for anything the person can't view.
 */
final class ApiRoutes implements ContainerInjectionInterface {

  /**
   * The path prefix of version 1 of the API.
   *
   * JSON:API replaces the placeholder with its base path, on its own routes.
   */
  public const PREFIX = '/%jsonapi%/mukurtu/v1';

  /**
   * Constructs the route provider.
   *
   * @param string $basePath
   *   The JSON:API base path, for routes JSON:API doesn't handle.
   */
  public function __construct(
    private readonly string $basePath,
  ) {}

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container): static {
    return new static($container->getParameter('jsonapi.base_path'));
  }

  /**
   * Returns the routes.
   */
  public function routes(): RouteCollection {
    $routes = new RouteCollection();
    $uuid = '[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}';
    $public = ['_access' => 'TRUE', 'uuid' => $uuid];
    $signed_in = ['_user_is_logged_in' => 'TRUE'];
    $collection = ['bundle' => 'collection'];
    $definitions = [
      'mukurtu_api.item' => ['/items/{uuid}', ItemResource::class, [], 'GET', $public],
      'mukurtu_api.collection' => ['/collections/{uuid}', ItemResource::class, $collection, 'GET', $public],
      'mukurtu_api.collection_items' => [
        '/collections/{uuid}/items', CollectionItemsResource::class, [], 'GET', $public,
      ],
      'mukurtu_api.search' => ['/search', SearchResource::class, [], 'GET', $public],
      'mukurtu_api.devices' => ['/devices', DevicesResource::class, [], 'GET', $signed_in],
    ];
    foreach ($definitions as $name => [$path, $resource, $defaults, $method, $requirements]) {
      $route = new Route(self::PREFIX . $path, ['_jsonapi_resource' => $resource] + $defaults, $requirements);
      $route->setMethods([$method]);
      $routes->add($name, $route);
    }

    // Not a JSON:API route, which read-only mode would refuse. A website
    // session must also send a CSRF token; app tokens needn't.
    $sign_out = new Route(
      $this->basePath . '/mukurtu/v1/devices/{id}',
      ['_controller' => DeviceSignOutController::class . '::signOut'],
      $signed_in + ['_csrf_request_header_token' => 'TRUE', 'id' => $uuid],
      ['_auth' => ['oauth2', 'cookie']],
    );
    $sign_out->setMethods(['DELETE']);
    $routes->add('mukurtu_api.device', $sign_out);
    return $routes;
  }

}
