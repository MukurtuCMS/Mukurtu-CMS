<?php

declare(strict_types=1);

namespace Drupal\mukurtu_api\Resource;

use Drupal\Core\Cache\CacheableMetadata;
use Drupal\Core\Cache\CacheableResponseInterface;
use Drupal\jsonapi\JsonApiResource\ResourceObjectData;
use Drupal\jsonapi\ResourceResponse;
use Drupal\mukurtu_api\Search\BrowseViewSearch;
use Drupal\mukurtu_api\Serializer\ItemSerializer;
use Drupal\mukurtu_api\Serializer\NormalizerContext;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Route;

/**
 * Answers with a page of search results, as item summaries, and facets.
 *
 * Results, sorts and facets come from the website's browse view, so they
 * match the /browse page for the same person.
 */
final class SearchResource extends MukurtuResourceBase {

  /**
   * The search, which runs the website's browse view.
   */
  private BrowseViewSearch $search;

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container): static {
    $resource = parent::create($container);
    $resource->search = $container->get(BrowseViewSearch::class);
    return $resource;
  }

  /**
   * Builds the response.
   */
  public function process(Request $request): ResourceResponse {
    $cacheability = new CacheableMetadata();
    $cacheability->addCacheContexts(['url.query_args', 'user.node_grants:view', 'user.permissions']);
    $page = $this->page($request, $cacheability);
    $filters = $request->query->all('filter');
    $result = $this->search->search(
      is_string($filters['text'] ?? NULL) ? trim($filters['text']) : '',
      $request->query->has('sort') ? (string) $request->query->get('sort') : NULL,
      array_filter($filters, 'is_array'),
      $page->getOffset(),
      $page->getSize(),
      $cacheability,
    );

    // The view's query already checked access; this also checks the
    // translation each summary shows.
    $nodes = [];
    foreach ($result['items'] as $node) {
      $node = $this->serializer->translate($node, $cacheability);
      if (ItemSerializer::allows($node->access('view', $this->currentUser, TRUE), $cacheability)) {
        $nodes[] = $node;
      }
    }
    $context = new NormalizerContext($this->currentUser, $cacheability, $this->serializer);
    $data = new ResourceObjectData($this->summaryObjects($nodes, $context));
    $meta = [
      'count' => $result['total'],
      'sorts' => $result['sorts'],
      'facets' => $result['facets'],
    ];
    $links = $this->pagerLinks($request, $page, $result['total']);
    $response = $this->createJsonapiResponse($data, $request, 200, [], $links, $meta);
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

}
