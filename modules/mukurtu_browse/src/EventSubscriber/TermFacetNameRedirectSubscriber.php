<?php

declare(strict_types=1);

namespace Drupal\mukurtu_browse\EventSubscriber;

use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\TypedData\TranslatableInterface;
use Drupal\Core\Routing\LocalRedirectResponse;
use Drupal\Core\Url;
use Drupal\mukurtu_search\NestedTermFacets;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * Redirects browse links that filter by a name to the entity's ID.
 *
 * Facets on the browse and dictionary pages used names, so older bookmarks
 * and links carry them, for example ?category[Arts]=Arts. The term facets
 * now use term IDs (#2522), and the Community, Collections and Word Lists
 * facets use entity IDs, since transliteration turned names in scripts such
 * as Osage into "?". A name that matches exactly one entity the facet can
 * hold is swapped for its ID; anything else is left alone.
 */
class TermFacetNameRedirectSubscriber implements EventSubscriberInterface {

  /**
   * The database search view behind each browse page, keyed by route name.
   */
  const PAGES = [
    'mukurtu_browse.browse_page' => 'mukurtu_browse',
    'mukurtu_browse.browse_digital_heritage_page' => 'mukurtu_digital_heritage_browse',
    'mukurtu_dictionary.dictionary_page' => 'mukurtu_dictionary',
  ];

  public function __construct(
    protected ConfigFactoryInterface $configFactory,
    protected EntityTypeManagerInterface $entityTypeManager,
    protected ?NestedTermFacets $nestedTermFacets = NULL,
  ) {}

  /**
   * {@inheritdoc}
   */
  public static function getSubscribedEvents(): array {
    // After routing (32), and before the Dynamic Page Cache (27) can serve a
    // cached response for the route.
    return [KernelEvents::REQUEST => ['redirectTermNames', 30]];
  }

  /**
   * Redirects to the same page with term names swapped for term IDs.
   */
  public function redirectTermNames(RequestEvent $event): void {
    $request = $event->getRequest();
    $route_name = (string) $request->attributes->get('_route');
    // The service is optional so that Kernel tests can enable this module
    // without mukurtu_search.
    if (!$this->nestedTermFacets || !$event->isMainRequest() || !isset(self::PAGES[$route_name]) || !$request->query->count()) {
      return;
    }
    if (($this->configFactory->get('mukurtu_search.settings')->get('backend') ?? 'db') !== 'db') {
      return;
    }

    $query = $request->query->all();
    $changed = FALSE;
    $cache_tags = [];
    foreach ($this->getEntityFacets(self::PAGES[$route_name]) as $identifier => $target) {
      if (!isset($query[$identifier]) || !is_array($query[$identifier])) {
        continue;
      }
      $values = [];
      foreach ($query[$identifier] as $key => $value) {
        $id = ctype_digit((string) $key) ? NULL : $this->findEntity($target['entity_type'], $target['bundles'], (string) $key, $target['access_check']);
        if ($id === NULL) {
          $values[$key] = $value;
          continue;
        }
        $values[$id] = $id;
        $changed = TRUE;
        // Renaming or deleting an entity changes where the name points.
        $cache_tags[] = $target['entity_type'] . '_list';
      }
      $query[$identifier] = $values;
    }

    if ($changed) {
      $url = Url::fromRoute($route_name, $request->attributes->get('_raw_variables')?->all() ?? [], ['query' => $query]);
      $response = new LocalRedirectResponse($url->toString(), 301);
      // The redirect is only right for this query string. Without this, the
      // Dynamic Page Cache would serve it for every query on the page.
      $response->getCacheableMetadata()
        ->addCacheContexts(['url.query_args'])
        ->addCacheTags(array_values(array_unique($cache_tags)));
      $event->setResponse($response);
    }
  }

  /**
   * Gets a view's facet filters on entity IDs.
   *
   * @return array
   *   What each facet can hold, keyed by the facet's URL identifier. See
   *   \Drupal\mukurtu_search\NestedTermFacets::entityIdFieldTargets(). Also
   *   'access_check': FALSE if the facet lists labels of entities the viewer
   *   can't view, such as community-only communities.
   */
  protected function getEntityFacets(string $view_id): array {
    $facets = [];
    $filters = $this->configFactory->get("views.view.$view_id")->get('display.default.display_options.filters') ?? [];
    foreach ($filters as $filter) {
      if (($filter['plugin_id'] ?? NULL) !== 'facets_filter' || !str_starts_with((string) ($filter['table'] ?? ''), 'search_api_index_')) {
        continue;
      }
      $index = $this->entityTypeManager->getStorage('search_api_index')->load(substr($filter['table'], strlen('search_api_index_')));
      if (!$index) {
        continue;
      }
      $fields = $this->nestedTermFacets->entityIdFieldTargets($index);
      $field_id = substr((string) ($filter['field'] ?? ''), strlen('facets_'));
      $identifier = $filter['expose']['identifier'] ?? NULL;
      if ($identifier && isset($fields[$field_id])) {
        $skip = !empty($filter['facet']['processor_configs']['translate_entity']['settings']['skip_access_check']);
        $facets[$identifier] = $fields[$field_id] + ['access_check' => !$skip];
      }
    }
    return $facets;
  }

  /**
   * Finds the one entity with a label, in the given bundles.
   *
   * @return string|null
   *   The entity ID, or NULL if no entity or more than one has the label, or
   *   the entity type has no label field.
   */
  protected function findEntity(string $entity_type_id, array $bundles, string $label, bool $access_check = TRUE): ?string {
    $entity_type = $this->entityTypeManager->getDefinition($entity_type_id, FALSE);
    $label_key = $entity_type?->getKey('label');
    if (!$label_key) {
      return NULL;
    }
    $storage = $this->entityTypeManager->getStorage($entity_type_id);
    $query = $storage->getQuery()
      ->accessCheck($access_check)
      ->condition($label_key, $label);
    $bundle_key = $entity_type->getKey('bundle');
    if ($bundles && $bundle_key) {
      $query->condition($bundle_key, $bundles, 'IN');
    }
    // The database may match more than the exact label: utf8mb4_general_ci
    // ignores case and treats all 4-byte characters, such as Osage letters,
    // as equal. Keep only exact matches, in any translation.
    $ids = [];
    foreach ($storage->loadMultiple($query->execute()) as $id => $entity) {
      $translations = $entity instanceof TranslatableInterface
        ? array_map($entity->getTranslation(...), array_keys($entity->getTranslationLanguages()))
        : [$entity];
      foreach ($translations as $translation) {
        if ($translation->label() === $label) {
          $ids[$id] = $id;
        }
      }
    }
    return count($ids) === 1 ? (string) reset($ids) : NULL;
  }

}
