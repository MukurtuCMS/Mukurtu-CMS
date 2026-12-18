<?php

declare(strict_types=1);

namespace Drupal\mukurtu_content_warnings;

use Drupal\Component\Utility\Html;
use Drupal\Core\Cache\CacheableMetadata;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Config\ImmutableConfig;
use Drupal\Core\Entity\EntityRepositoryInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\StringTranslation\StringTranslationTrait;
use Drupal\mukurtu_core\Entity\PeopleInterface;
use Drupal\node\NodeInterface;
use Drupal\taxonomy\TermInterface;

/**
 * Works out which content warnings apply to a media item.
 *
 * The website's media display and the Mukurtu API both use this, so the
 * app shows the same warnings as the site.
 */
class MediaContentWarnings {

  use StringTranslationTrait;

  /**
   * The Mukurtu content warnings settings.
   */
  protected ImmutableConfig $settings;

  /**
   * Constructs a MediaContentWarnings object.
   *
   * @param \Drupal\Core\Config\ConfigFactoryInterface $configFactory
   *   The config factory.
   * @param \Drupal\Core\Entity\EntityTypeManagerInterface $entityTypeManager
   *   The entity type manager.
   * @param \Drupal\Core\Entity\EntityRepositoryInterface $entityRepository
   *   The entity repository.
   */
  public function __construct(
    ConfigFactoryInterface $configFactory,
    protected EntityTypeManagerInterface $entityTypeManager,
    protected EntityRepositoryInterface $entityRepository,
  ) {
    $this->settings = $configFactory->get('mukurtu_content_warnings.settings');
  }

  /**
   * Whether warnings are shown on media in a view mode.
   *
   * @param string $view_mode
   *   The media view mode.
   * @param \Drupal\Core\Cache\CacheableMetadata $cacheability
   *   Receives the settings as a dependency, so turning a view mode back on
   *   takes effect without a cache clear.
   */
  public function appliesToViewMode(string $view_mode, CacheableMetadata $cacheability): bool {
    $cacheability->addCacheableDependency($this->settings);
    // NULL means not configured yet, which allows every view mode. An empty
    // list means an admin unchecked them all.
    $allowed_modes = $this->settings->get('warning_view_modes');
    return $allowed_modes === NULL || in_array($view_mode, $allowed_modes, TRUE);
  }

  /**
   * Gets the warnings for a media item.
   *
   * @param \Drupal\mukurtu_core\Entity\PeopleInterface $entity
   *   A media item that has people associated with it.
   * @param \Drupal\Core\Cache\CacheableMetadata $cacheability
   *   Receives everything the warnings depend on, even when none applies.
   *
   * @return string[]
   *   The warning texts, as plain text. Warnings with the same text appear
   *   once.
   */
  public function getWarnings(PeopleInterface $entity, CacheableMetadata $cacheability): array {
    $cacheability->addCacheableDependency($this->settings)
      ->addCacheableDependency($entity)
      // Deceased warnings depend on whether a person record with the same
      // people term exists, so any change to a person record can matter.
      ->addCacheTags(['node_list:person']);
    // Any change to a person, such as being marked deceased, changes the
    // warnings, even when none applies yet.
    foreach ($entity->getPeopleTerms() as $term) {
      $cacheability->addCacheableDependency($term);
    }
    if ($entity->hasField('field_contributor')) {
      foreach ($entity->get('field_contributor')->referencedEntities() as $term) {
        $cacheability->addCacheableDependency($term);
      }
    }
    // Moving a media tag, or one of its ancestors, can change which warnings
    // apply, even when none applies yet.
    $media_tags = $this->getMediaTagsWithAncestors($entity);
    foreach ($media_tags as $media_tag) {
      $cacheability->addCacheableDependency($media_tag);
    }
    $warnings = array_merge(
      $this->getPeopleWarnings($entity, $cacheability),
      $this->getTaxonomyWarnings(array_keys($media_tags)),
    );
    return $this->removeDuplicateWarnings($warnings);
  }

  /**
   * Remove warnings whose text matches a warning earlier in the list.
   *
   * Two media tags can be configured with the same warning text, and showing
   * the same sentence twice only makes the overlay longer.
   *
   * @param string[] $warnings
   *   Warning texts.
   *
   * @return string[]
   *   The warnings, keeping the first of each distinct text.
   */
  protected function removeDuplicateWarnings(array $warnings): array {
    $seen = [];
    $unique = [];
    foreach ($warnings as $warning) {
      $text = trim($warning);
      if (isset($seen[$text])) {
        continue;
      }
      $seen[$text] = TRUE;
      $unique[] = $warning;
    }
    return $unique;
  }

  /**
   * Gets the warning about deceased people, if one applies.
   *
   * @return string[]
   *   No warnings or one.
   */
  protected function getPeopleWarnings(PeopleInterface $entity, CacheableMetadata $cacheability): array {
    if (!$this->settings->get('people_warnings.enabled')) {
      return [];
    }
    $person_nodes = $this->getDeceasedPersonNodes($entity);
    if (empty($person_nodes)) {
      return [];
    }
    foreach ($person_nodes as $node) {
      $cacheability->addCacheableDependency($node);
    }
    $names = array_map(fn(NodeInterface $node) => $this->entityRepository->getTranslationFromContext($node)->label(), $person_nodes);
    if (count($person_nodes) > 1) {
      $warning_template = $this->settings->get('people_warnings.warning_multiple');
      // The names are plain text and Twig escapes the warning when it prints
      // it, so decode the escaping the placeholders add.
      $list = array_shift($names);
      foreach ($names as $name) {
        $list = Html::decodeEntities((string) $this->t('@list, @name', [
          '@list' => $list,
          '@name' => $name,
        ], ['context' => 'Content warning list of names']));
      }
      return [str_replace("[names]", $list, $warning_template)];
    }
    $warning_template = $this->settings->get('people_warnings.warning_single');
    return [str_replace("[name]", reset($names), $warning_template)];
  }

  /**
   * Gets an entity's media tags and every term they're nested under.
   *
   * A warning on a term applies to media tagged with any term nested under it
   * (#2524), so a new nested term is covered with no settings change.
   *
   * @return \Drupal\taxonomy\TermInterface[]
   *   The terms, keyed by term ID.
   */
  protected function getMediaTagsWithAncestors(PeopleInterface $entity): array {
    if (!$this->settings->get('taxonomy_warnings')) {
      return [];
    }
    /** @var \Drupal\taxonomy\TermStorageInterface $storage */
    $storage = $this->entityTypeManager->getStorage('taxonomy_term');
    $terms = [];
    foreach ($entity->get('field_media_tags')->referencedEntities() as $media_tag) {
      $terms += $storage->loadAllParents($media_tag->id());
    }
    return $terms;
  }

  /**
   * Gets the warnings set for some media tags.
   *
   * @param array $tids
   *   The IDs of the media tags and the terms they're nested under.
   *
   * @return string[]
   *   Warning texts.
   */
  protected function getTaxonomyWarnings(array $tids): array {
    $taxonomy_warnings = $this->settings->get('taxonomy_warnings') ?: [];
    $warnings = [];
    foreach ($taxonomy_warnings as $warning) {
      if (in_array($warning['term'], $tids) && !isset($warnings[$warning['warning']])) {
        $warnings[$warning['warning']] = $warning['warning'];
      }
    }
    return array_values($warnings);
  }

  /**
   * Get the deceased person nodes associated with the entity's people terms.
   *
   * @return \Drupal\node\NodeInterface[]
   *   Person nodes marked deceased that reference the entity's people terms.
   */
  protected function getDeceasedPersonNodes(PeopleInterface $entity): array {
    $people_terms = $entity->getPeopleTerms();
    $contributor_terms = $entity->hasField('field_contributor')
      ? $entity->get('field_contributor')->referencedEntities()
      : [];
    $all_terms = array_merge($people_terms, $contributor_terms);
    if (empty($all_terms)) {
      return [];
    }
    $tids = array_map(fn(TermInterface $term) => $term->id(), $all_terms);
    $query = $this->entityTypeManager->getStorage('node')->getQuery();
    $nids = $query->condition('type', 'person')
      ->condition('field_deceased', TRUE)
      ->condition('field_other_names.entity:taxonomy_term.tid', $tids, 'IN')
      ->accessCheck(FALSE)
      ->execute();
    if (empty($nids)) {
      return [];
    }
    return $this->entityTypeManager->getStorage('node')->loadMultiple($nids);
  }

}
