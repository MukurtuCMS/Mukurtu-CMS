<?php

declare(strict_types=1);

namespace Drupal\mukurtu_browse\Service;

use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Entity\EntityInterface;
use Drupal\Core\Entity\EntityRepositoryInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Language\LanguageManagerInterface;
use Drupal\mukurtu_search\NestedTermFacets;

/**
 * Translates between readable facet URLs and the views' exposed input.
 *
 * The browse and dictionary views filter with facets_exposed_filters, whose
 * checkboxes submit each value as its own key, for example
 * ?community_title[448]=448&category[68]=68. Readable URLs use a short key
 * and a comma-separated list instead, for example
 * ?community=nne-tribe-448&category=plants-68. Entity values end in the
 * entity's ID, which is all the site reads, so duplicate names, renames and
 * names in any script still work (#2522). The name before it is the label in
 * the site's default language, kept in its own script: transliteration turns
 * scripts such as Osage into "?".
 */
class FacetUrlCodec {

  /**
   * The database search view behind each page, keyed by route name.
   */
  const PAGES = [
    'mukurtu_browse.browse_page' => 'mukurtu_browse',
    'mukurtu_browse.browse_digital_heritage_page' => 'mukurtu_digital_heritage_browse',
    'mukurtu_dictionary.dictionary_page' => 'mukurtu_dictionary',
  ];

  /**
   * The readable URL key of each facet, keyed by view and filter identifier.
   *
   * Keys aren't translated, so a link works in every language.
   */
  const KEYS = [
    'mukurtu_browse' => [
      'community_title' => 'community',
      'cultural_protocols' => 'protocol',
      'lc_project' => 'project',
      'lc_label' => 'label',
      'type' => 'type',
      'category' => 'category',
      'collections' => 'collection',
      'media_type' => 'media',
      'keywords' => 'keyword',
    ],
    'mukurtu_digital_heritage_browse' => [
      'community_title' => 'community',
      'cultural_protocols' => 'protocol',
      'lc_project' => 'project',
      'lc_label' => 'label',
      'category' => 'category',
      'collections' => 'collection',
      'media_type' => 'media',
      'keywords' => 'keyword',
    ],
    'mukurtu_dictionary' => [
      'language' => 'language',
      'community' => 'community',
      'cultural_protocol' => 'protocol',
      'lc_project' => 'project',
      'lc_label' => 'label',
      'type' => 'type',
      'word_type' => 'word-type',
      'keyword' => 'keyword',
      'word_lists' => 'word-list',
      'glossary_entry' => 'letter',
    ],
  ];

  /**
   * The longest name kept in a URL value, in characters.
   */
  const MAX_SLUG_LENGTH = 60;

  /**
   * Whether the last encoding named an entity the viewer may not view.
   */
  protected bool $accessDependent = FALSE;

  /**
   * The entity facets found so far, keyed by view ID.
   *
   * @var array[]
   */
  protected array $entityFacets = [];

  public function __construct(
    protected ConfigFactoryInterface $configFactory,
    protected EntityTypeManagerInterface $entityTypeManager,
    protected EntityRepositoryInterface $entityRepository,
    protected LanguageManagerInterface $languageManager,
    protected ?NestedTermFacets $nestedTermFacets = NULL,
  ) {}

  /**
   * Gets the view behind a page route.
   *
   * @return string|null
   *   The view ID, or NULL if the route isn't a facet page or the site
   *   searches with Solr, whose facets use their own URLs.
   */
  public function getViewForRoute(string $route_name): ?string {
    if (!isset(self::PAGES[$route_name]) || $this->getBackend() !== 'db') {
      return NULL;
    }
    return self::PAGES[$route_name];
  }

  /**
   * Returns the search backend in use ('db' or 'solr').
   */
  public function getBackend(): string {
    return $this->configFactory->get('mukurtu_search.settings')->get('backend') ?? 'db';
  }

  /**
   * Gets a view's facet filters on entity IDs.
   *
   * @return array
   *   What each facet can hold, keyed by the facet's filter identifier. See
   *   \Drupal\mukurtu_search\NestedTermFacets::entityIdFieldTargets(). Also
   *   'access_check': FALSE if the facet lists labels of entities the viewer
   *   can't view, such as community-only communities.
   */
  public function getEntityFacets(string $view_id): array {
    if (isset($this->entityFacets[$view_id])) {
      return $this->entityFacets[$view_id];
    }
    $facets = [];
    // The service is optional so that Kernel tests can enable this module
    // without mukurtu_search.
    $filters = $this->nestedTermFacets
      ? ($this->configFactory->get("views.view.$view_id")->get('display.default.display_options.filters') ?? [])
      : [];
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
    return $this->entityFacets[$view_id] = $facets;
  }

  /**
   * Turns a label into the readable part of a URL value.
   *
   * Lowercases it and joins its words with hyphens. Letters, marks and
   * digits of every script are kept as they are.
   */
  public function slug(string $label): string {
    $slug = preg_replace('/[^\p{L}\p{M}\p{N}]+/u', '-', mb_strtolower($label)) ?? '';
    $slug = trim($slug, '-');
    if (mb_strlen($slug) > self::MAX_SLUG_LENGTH) {
      $slug = rtrim(mb_substr($slug, 0, self::MAX_SLUG_LENGTH), '-');
    }
    return $slug;
  }

  /**
   * Reads the entity ID at the end of a readable value.
   *
   * @return string|null
   *   The ID, or NULL if the value doesn't end in one.
   */
  public function idFromValue(string $value): ?string {
    return preg_match('/(?:^|-)(\d+)$/', $value, $matches) ? $matches[1] : NULL;
  }

  /**
   * Converts the views' exposed input into a readable query.
   *
   * Facets the view doesn't map to a readable key, and facets with a value
   * that can't be written readably, keep their exposed input form. So do
   * entity facets still on names: links from before #2522 that no single
   * entity matches. Everything else in the query is kept.
   *
   * @param string $view_id
   *   The view.
   * @param array $input
   *   The exposed input, such as a request's query.
   *
   * @return array
   *   The readable query.
   */
  public function toReadableQuery(string $view_id, array $input): array {
    $this->accessDependent = FALSE;
    $entity_facets = $this->getEntityFacets($view_id);
    $query = $input;
    foreach (self::KEYS[$view_id] ?? [] as $identifier => $key) {
      if (!isset($input[$identifier]) || !is_array($input[$identifier])) {
        continue;
      }
      // Checkboxes submit the value as the key: identifier[value]=value.
      $values = array_map('strval', array_keys($input[$identifier]));
      $readable = [];
      foreach ($values as $value) {
        if (isset($entity_facets[$identifier])) {
          if (!ctype_digit($value)) {
            continue 2;
          }
          $readable[] = $this->encodeEntity($entity_facets[$identifier], $value);
        }
        elseif ($value === '' || str_contains($value, ',')) {
          continue 2;
        }
        else {
          $readable[] = $value;
        }
      }
      // The readable key may be the identifier itself, so unset first.
      unset($query[$identifier]);
      if ($readable) {
        $query[$key] = implode(',', $readable);
      }
    }
    return $query;
  }

  /**
   * Converts a readable query into the views' exposed input.
   *
   * @param string $view_id
   *   The view.
   * @param array $query
   *   The request's query.
   *
   * @return array
   *   The exposed input, with each facet in the form its checkboxes submit.
   */
  public function toExposedInput(string $view_id, array $query): array {
    $entity_facets = $this->getEntityFacets($view_id);
    $input = $query;
    foreach (self::KEYS[$view_id] ?? [] as $identifier => $key) {
      if (!isset($query[$key]) || !is_string($query[$key])) {
        continue;
      }
      unset($input[$key]);
      $values = [];
      foreach (explode(',', $query[$key]) as $value) {
        $value = isset($entity_facets[$identifier]) ? $this->idFromValue($value) : $value;
        if ($value !== NULL && $value !== '') {
          $values[$value] = $value;
        }
      }
      if ($values) {
        $input[$identifier] = $values;
      }
    }
    return $input;
  }

  /**
   * Whether the last readable query named an access-checked entity.
   *
   * Such a query differs between people who can and can't view the entity,
   * so a response that carries it can't be cached for everyone.
   */
  public function lastQueryWasAccessDependent(): bool {
    return $this->accessDependent;
  }

  /**
   * Writes one entity facet value as its name and ID.
   *
   * @param array $target
   *   The facet's target, from getEntityFacets().
   * @param string $id
   *   The entity ID.
   *
   * @return string
   *   The name and ID, or the ID alone if the entity doesn't exist, has no
   *   name in letters or digits, or is one the viewer can't view on a facet
   *   that only lists viewable entities.
   */
  protected function encodeEntity(array $target, string $id): string {
    $entity = $this->entityTypeManager->getStorage($target['entity_type'])->load($id);
    if (!$entity instanceof EntityInterface) {
      return $id;
    }
    if ($target['access_check']) {
      $this->accessDependent = TRUE;
      if (!$entity->access('view')) {
        return $id;
      }
    }
    $langcode = $this->languageManager->getDefaultLanguage()->getId();
    $slug = $this->slug((string) $this->entityRepository->getTranslationFromContext($entity, $langcode)->label());
    return $slug === '' ? $id : "$slug-$id";
  }

}
