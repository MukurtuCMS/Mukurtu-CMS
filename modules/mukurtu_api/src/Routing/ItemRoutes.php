<?php

declare(strict_types=1);

namespace Drupal\mukurtu_api\Routing;

use Drupal\Core\Extension\ModuleHandlerInterface;
use Drupal\Core\DependencyInjection\ContainerInjectionInterface;
use Drupal\mukurtu_api\Resource\ItemResource;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\Routing\Route;
use Symfony\Component\Routing\RouteCollection;

/**
 * Adds the spike's item route when JSON:API Resources is enabled.
 *
 * The module doesn't depend on JSON:API, so the route only exists on sites
 * that turn it on.
 */
final class ItemRoutes implements ContainerInjectionInterface {

  public function __construct(
    private readonly ModuleHandlerInterface $moduleHandler,
  ) {}

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container): static {
    return new static($container->get('module_handler'));
  }

  /**
   * Returns the item route, or nothing.
   */
  public function routes(): RouteCollection {
    $routes = new RouteCollection();
    if (!$this->moduleHandler->moduleExists('jsonapi_resources')) {
      return $routes;
    }
    $route = new Route('/%jsonapi%/mukurtu/v1/items/{node}', [
      '_jsonapi_resource' => ItemResource::class,
    ], [
      '_entity_access' => 'node.view',
    ], [
      'parameters' => ['node' => ['type' => 'entity:node']],
    ]);
    $route->setMethods(['GET']);
    $routes->add('mukurtu_api.item', $route);
    return $routes;
  }

}
