<?php

declare(strict_types=1);

namespace Drupal\mukurtu_browse\EventSubscriber;

use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Routing\LocalRedirectResponse;
use Drupal\Core\TypedData\TranslatableInterface;
use Drupal\Core\Url;
use Drupal\mukurtu_browse\Service\FacetUrlCodec;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * Keeps facet URLs on the browse and dictionary pages readable.
 *
 * The facet checkboxes submit ?community_title[448]=448&category[68]=68.
 * This redirects that, and every other form of a facet link, to the readable
 * form, for example ?community=nne-tribe-448&category=plants-68 (#659). It
 * also redirects a readable link whose name is out of date, such as after a
 * rename. A readable request is passed to the view as exposed input.
 *
 * Facets on these pages used names, so older bookmarks and links carry them,
 * for example ?category[Arts]=Arts. The term facets now use term IDs (#2522),
 * and the Community, Collections and Word Lists facets use entity IDs, since
 * transliteration turned names in scripts such as Osage into "?". A name
 * that matches exactly one entity the facet can hold is swapped for its ID;
 * anything else is left alone.
 *
 * @see \Drupal\mukurtu_browse\Service\FacetUrlCodec
 * @see \Drupal\mukurtu_browse\Hook\FacetUrlHooks::viewsPreView()
 */
class TermFacetNameRedirectSubscriber implements EventSubscriberInterface {

  /**
   * The database search view behind each browse page, keyed by route name.
   */
  const PAGES = FacetUrlCodec::PAGES;

  /**
   * The request attribute that carries a readable request's exposed input.
   *
   * An array with 'view', the view ID, and 'input', its exposed input.
   */
  const INPUT_ATTRIBUTE = '_mukurtu_facet_input';

  public function __construct(
    protected EntityTypeManagerInterface $entityTypeManager,
    protected FacetUrlCodec $codec,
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
   * Redirects facet links to their readable form, or reads a readable one.
   */
  public function redirectTermNames(RequestEvent $event): void {
    $request = $event->getRequest();
    $route_name = (string) $request->attributes->get('_route');
    if (!$event->isMainRequest() || !$request->query->count()) {
      return;
    }
    $view_id = $this->codec->getViewForRoute($route_name);
    if ($view_id === NULL) {
      return;
    }

    $query = $request->query->all();
    [$input, $cache_tags] = $this->swapNamesForIds($view_id, $this->codec->toExposedInput($view_id, $query));
    $readable = $this->codec->toReadableQuery($view_id, $input);

    if (!$this->sameQuery($readable, $query)) {
      foreach ($this->codec->getEntityFacets($view_id) as $identifier => $target) {
        if (isset($input[$identifier])) {
          // Renaming or deleting an entity changes the readable form.
          $cache_tags[] = $target['entity_type'] . '_list';
        }
      }
      $url = Url::fromRoute($route_name, $request->attributes->get('_raw_variables')?->all() ?? [], ['query' => $readable]);
      // Commas separate values and are allowed in a query string, so keep
      // them readable rather than as %2C.
      $response = new LocalRedirectResponse(str_replace('%2C', ',', $url->toString()), 301);
      // The redirect is only right for this query string. Without this, the
      // Dynamic Page Cache would serve it for every query on the page.
      $cacheability = $response->getCacheableMetadata()
        ->addCacheContexts(['url.query_args'])
        ->addCacheTags(array_values(array_unique($cache_tags)));
      // The name of an entity the facet only lists to people who can view it
      // must not reach anyone else through a cached redirect.
      if ($this->codec->lastQueryWasAccessDependent()) {
        $cacheability->setCacheMaxAge(0);
      }
      $event->setResponse($response);
      return;
    }

    if (!$this->sameQuery($input, $query)) {
      $request->attributes->set(self::INPUT_ATTRIBUTE, ['view' => $view_id, 'input' => $input]);
    }
  }

  /**
   * Whether two queries hold the same values, in any order.
   */
  protected function sameQuery(array $a, array $b): bool {
    $normalize = static function (array $query) use (&$normalize): array {
      ksort($query);
      return array_map(static fn ($value) => is_array($value) ? $normalize($value) : (string) $value, $query);
    };
    return $normalize($a) === $normalize($b);
  }

  /**
   * Swaps names in exposed input for the IDs of the entities they name.
   *
   * @return array
   *   The exposed input, and the cache tags of the entity types looked up.
   */
  protected function swapNamesForIds(string $view_id, array $input): array {
    $cache_tags = [];
    foreach ($this->codec->getEntityFacets($view_id) as $identifier => $target) {
      if (!isset($input[$identifier]) || !is_array($input[$identifier])) {
        continue;
      }
      $values = [];
      foreach ($input[$identifier] as $key => $value) {
        $id = ctype_digit((string) $key) ? NULL : $this->findEntity($target['entity_type'], $target['bundles'], (string) $key, $target['access_check']);
        if ($id === NULL) {
          $values[$key] = $value;
          continue;
        }
        $values[$id] = $id;
        // Renaming or deleting an entity changes where the name points.
        $cache_tags[] = $target['entity_type'] . '_list';
      }
      $input[$identifier] = $values;
    }
    return [$input, $cache_tags];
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
