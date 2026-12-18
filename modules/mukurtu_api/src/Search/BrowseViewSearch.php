<?php

declare(strict_types=1);

namespace Drupal\mukurtu_api\Search;

use Drupal\Core\Cache\CacheableMetadata;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\facets\Result\ResultInterface;
use Drupal\facets_exposed_filters\FacetsExposedFiltersHelper;
use Drupal\facets_exposed_filters\Plugin\views\filter\FacetsFilter;
use Drupal\node\NodeInterface;
use Drupal\views\ViewEntityInterface;
use Drupal\views\ViewExecutable;

/**
 * Searches by running the website's own browse view.
 *
 * The app's search matches the /browse page for the same person: the same
 * index, access check, type and language filters, collapsing, sorts and
 * facets. The facets have been through the site's own processors, which
 * translate labels and drop values the person can't view, and their counts
 * come from the same access-checked query as the results.
 */
final class BrowseViewSearch {

  /**
   * Constructs a BrowseViewSearch.
   *
   * @param \Drupal\Core\Entity\EntityTypeManagerInterface $entityTypeManager
   *   The entity type manager.
   * @param \Drupal\Core\Config\ConfigFactoryInterface $configFactory
   *   The config factory.
   * @param array $views
   *   The view and display to run for each search backend, keyed by backend,
   *   as MukurtuBrowseController chooses them.
   */
  public function __construct(
    private readonly EntityTypeManagerInterface $entityTypeManager,
    private readonly ConfigFactoryInterface $configFactory,
    private readonly array $views,
  ) {}

  /**
   * Runs a search.
   *
   * @param string $text
   *   The words to search for, or an empty string for everything.
   * @param string|null $sort
   *   One of the view's exposed sort identifiers, as used in the website's
   *   sort_by URLs, or NULL for the view's default.
   * @param array<string, string[]> $filters
   *   Facet values to filter by, keyed by facet identifier. Unknown facets
   *   are ignored.
   * @param int $offset
   *   The first result to return.
   * @param int $limit
   *   The most results to return.
   * @param \Drupal\Core\Cache\CacheableMetadata $cacheability
   *   Collects the search's cacheability.
   *
   * @return array{items: \Drupal\node\NodeInterface[], total: int, sorts: array, facets: array}
   *   The page of items, the total count, the sorts and the facets.
   */
  public function search(string $text, ?string $sort, array $filters, int $offset, int $limit, CacheableMetadata $cacheability): array {
    $view = $this->loadView($cacheability);
    $sorts = array_values($this->sortIdentifiers($view));
    $sort = in_array($sort, $sorts, TRUE) ? $sort : ($sorts[0] ?? NULL);
    $identifiers = $this->facetIdentifiers($view);

    $input = [];
    if ($this->fulltextIdentifier($view) !== NULL) {
      $input[$this->fulltextIdentifier($view)] = $text;
    }
    if ($sort !== NULL) {
      $input['sort_by'] = $sort;
    }
    foreach ($filters as $identifier => $values) {
      if (in_array($identifier, $identifiers, TRUE)) {
        $input[$identifier] = array_values(array_map('strval', (array) $values));
      }
    }
    $view->setExposedInput($input);
    // The website's full pager reads the page number from the request, which
    // here holds JSON:API's page[offset] and page[limit] instead.
    $view->display_handler->setOption('pager', [
      'type' => 'some',
      'options' => ['items_per_page' => $limit, 'offset' => $offset],
    ]);
    $view->get_total_rows = TRUE;
    $view->execute();

    $cacheability->addCacheableDependency($view->display_handler->getCacheMetadata());
    $cacheability->addCacheTags($view->getCacheTags());
    // The facets record their own: the terms behind their labels, and the
    // access checks that decide which values the person sees. Their max-age
    // is left out: Facets copies it from the view's results cache setting,
    // which on the browse view is "none", and the tags above keep the
    // response fresh.
    foreach ($view->filter as $id => $filter) {
      if ($filter instanceof FacetsFilter) {
        $facet = FacetsExposedFiltersHelper::getProcessedFacet($view->id(), $view->current_display, $id);
        if ($facet !== NULL) {
          $cacheability->addCacheContexts($facet->getCacheContexts());
          $cacheability->addCacheTags($facet->getCacheTags());
        }
      }
    }

    $items = [];
    foreach ($view->result as $row) {
      $entity = $row->_object?->getValue();
      if ($entity instanceof NodeInterface) {
        $items[] = $entity;
      }
    }

    return [
      'items' => $items,
      // Search API leaves the pager's offset out of the total.
      'total' => (int) $view->total_rows + $offset,
      'sorts' => $this->sorts($view, $sort),
      'facets' => $this->facets($view),
    ];
  }

  /**
   * Loads the browse view for the site's search backend.
   */
  private function loadView(CacheableMetadata $cacheability): ViewExecutable {
    $settings = $this->configFactory->get('mukurtu_search.settings');
    $cacheability->addCacheableDependency($settings);
    $backend = $settings->get('backend') ?? 'db';
    ['view' => $view_id, 'display' => $display_id] = $this->views[$backend] ?? $this->views['db'];
    $storage = $this->entityTypeManager->getStorage('view')->load($view_id);
    if (!$storage instanceof ViewEntityInterface) {
      throw new \RuntimeException("The browse view $view_id is missing.");
    }
    $view = $storage->getExecutable();
    $view->setDisplay($display_id);
    $view->initHandlers();
    return $view;
  }

  /**
   * Gets the identifier of the view's exposed fulltext filter, if any.
   */
  private function fulltextIdentifier(ViewExecutable $view): ?string {
    foreach ($view->filter as $filter) {
      if ($filter->getPluginId() === 'search_api_fulltext' && $filter->isExposed()) {
        return $filter->options['expose']['identifier'];
      }
    }
    return NULL;
  }

  /**
   * Gets the identifiers of the view's facets.
   *
   * @return string[]
   *   The identifiers, as used in the website's URLs.
   */
  private function facetIdentifiers(ViewExecutable $view): array {
    $identifiers = [];
    foreach ($view->filter as $filter) {
      if ($filter instanceof FacetsFilter && $filter->isExposed()) {
        $identifiers[] = $filter->options['expose']['identifier'];
      }
    }
    return $identifiers;
  }

  /**
   * Gets the identifiers of the view's exposed sorts, the default first.
   *
   * The exposed form accepts these, not the sort handler IDs, as sort_by.
   *
   * @return string[]
   *   The sort identifiers, keyed by sort handler ID.
   */
  private function sortIdentifiers(ViewExecutable $view): array {
    $identifiers = [];
    foreach ($view->sort as $id => $sort) {
      if ($sort->isExposed()) {
        $identifiers[$id] = $sort->options['expose']['field_identifier'] ?? $id;
      }
    }
    return $identifiers;
  }

  /**
   * Describes the view's exposed sorts.
   */
  private function sorts(ViewExecutable $view, ?string $active): array {
    $sorts = [];
    foreach ($this->sortIdentifiers($view) as $id => $identifier) {
      $sorts[] = [
        'id' => $identifier,
        'label' => (string) ($view->sort[$id]->options['expose']['label'] ?? $identifier),
        'active' => $identifier === $active,
      ];
    }
    return $sorts;
  }

  /**
   * Describes the view's facets, as processed for the person.
   */
  private function facets(ViewExecutable $view): array {
    $facets = [];
    foreach ($view->filter as $filter) {
      if (!$filter instanceof FacetsFilter || !$filter->isExposed()) {
        continue;
      }
      $results = array_filter((array) ($filter->facet_results ?? []), fn ($result) => $result instanceof ResultInterface);
      // The website hides facets with nothing to choose from.
      if ($results === []) {
        continue;
      }
      $identifier = $filter->options['expose']['identifier'];
      $facets[] = [
        'id' => $identifier,
        // An unlabelled control is unusable, so fall back as sorts do.
        'label' => (string) ($filter->options['expose']['label'] ?: $identifier),
        'values' => $this->values($results),
      ];
    }
    return $facets;
  }

  /**
   * Describes facet values and their children.
   *
   * @param \Drupal\facets\Result\ResultInterface[] $results
   *   The facet results.
   */
  private function values(array $results): array {
    $values = [];
    foreach ($results as $result) {
      $values[] = [
        'value' => (string) $result->getRawValue(),
        'label' => (string) $result->getDisplayValue(),
        'count' => (int) $result->getCount(),
        'active' => $result->isActive(),
        'children' => $this->values($result->getChildren()),
      ];
    }
    return $values;
  }

}
