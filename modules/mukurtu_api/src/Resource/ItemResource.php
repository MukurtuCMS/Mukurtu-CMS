<?php

declare(strict_types=1);

namespace Drupal\mukurtu_api\Resource;

use Drupal\Core\Cache\CacheableMetadata;
use Drupal\Core\Cache\CacheableResponseInterface;
use Drupal\jsonapi\JsonApiResource\LinkCollection;
use Drupal\jsonapi\JsonApiResource\ResourceObject;
use Drupal\jsonapi\JsonApiResource\ResourceObjectData;
use Drupal\jsonapi\ResourceResponse;
use Drupal\jsonapi\ResourceType\ResourceType;
use Drupal\jsonapi\ResourceType\ResourceTypeAttribute;
use Drupal\jsonapi_resources\Resource\ResourceBase;
use Drupal\node\NodeInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Route;

/**
 * Research spike (#400): one item document in JSON:API format.
 *
 * Tests option C from the endpoint decision: Mukurtu's own endpoints built
 * with JSON:API Resources. The resource type is not tied to an entity, so
 * the response holds only what this class writes, and core JSON:API's
 * standard resources can all stay hidden. References list only targets the
 * person can view, leaving no ID for the rest (Finding 2).
 */
final class ItemResource extends ResourceBase {

  /**
   * Builds the item document.
   */
  public function process(Request $request, NodeInterface $node, array $resource_types): ResourceResponse {
    $cacheability = new CacheableMetadata();
    $cacheability->addCacheableDependency($node);

    $media = [];
    foreach ($node->getFieldDefinitions() as $name => $definition) {
      if ($definition->getType() !== 'entity_reference' || $definition->getSetting('target_type') !== 'media') {
        continue;
      }
      foreach ($node->get($name)->referencedEntities() as $target) {
        $access = $target->access('view', NULL, TRUE);
        $cacheability->addCacheableDependency($access);
        if ($access->isAllowed()) {
          $cacheability->addCacheableDependency($target);
          $media[] = ['id' => $target->uuid(), 'name' => $target->label()];
        }
      }
    }

    $item = new ResourceObject(
      $cacheability,
      reset($resource_types),
      $node->uuid(),
      NULL,
      ['title' => $node->label(), 'media' => $media],
      new LinkCollection([]),
    );
    $response = $this->createJsonapiResponse(new ResourceObjectData([$item], 1), $request);
    if ($response instanceof CacheableResponseInterface) {
      $response->addCacheableDependency($cacheability);
    }
    return $response;
  }

  /**
   * {@inheritdoc}
   */
  public function getRouteResourceTypes(Route $route, string $route_name): array {
    $fields = [
      'title' => new ResourceTypeAttribute('title'),
      'media' => new ResourceTypeAttribute('media'),
    ];
    // Not internal, locatable, not mutable, not versionable.
    $resource_type = new ResourceType('mukurtu', 'item', NULL, FALSE, TRUE, FALSE, FALSE, $fields);
    $resource_type->setRelatableResourceTypes([]);
    return [$resource_type];
  }

}
