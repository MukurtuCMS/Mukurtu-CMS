<?php

declare(strict_types=1);

namespace Drupal\mukurtu_api\Serializer;

use Drupal\Component\Utility\SortArray;
use Drupal\Core\Access\AccessResultInterface;
use Drupal\Core\Cache\CacheableMetadata;
use Drupal\Core\Entity\ContentEntityInterface;
use Drupal\Core\Entity\Display\EntityViewDisplayInterface;
use Drupal\Core\Entity\EntityRepositoryInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Field\FieldDefinitionInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\mukurtu_api\Serializer\Normalizer\FieldNormalizerInterface;

/**
 * Turns an item into an item document for the Mukurtu Mobile app.
 *
 * A document never shows more than the website shows the same person. It
 * holds the fields of the item's "full" display, in that order, and each
 * field and referenced entity passes the same access checks as on the site.
 * The cacheability of every check, including the ones that hid something, is
 * added to the caller's cacheability.
 *
 * Formatted text is rendered with the site's text filters, which run as the
 * current user. Pass the current user as the account.
 *
 * Content, including term and media names, comes in the content language,
 * with fallback; each part's langcode says which language it's in. Field
 * labels and list labels are interface text, so they come in the interface
 * language, as on the website. The site negotiates the two separately (see
 * docs/content-language-policy.md), so a document can mix them.
 */
final class ItemSerializer {

  /**
   * The view mode whose display an item document follows.
   */
  const VIEW_MODE = 'full';

  /**
   * Constructs an ItemSerializer.
   *
   * @param \Drupal\Core\Entity\EntityTypeManagerInterface $entityTypeManager
   *   The entity type manager.
   * @param \Drupal\Core\Entity\EntityRepositoryInterface $entityRepository
   *   The entity repository.
   * @param iterable<\Drupal\mukurtu_api\Serializer\Normalizer\FieldNormalizerInterface> $normalizers
   *   The field normalizers, in the order they're asked.
   */
  public function __construct(
    private readonly EntityTypeManagerInterface $entityTypeManager,
    private readonly EntityRepositoryInterface $entityRepository,
    private readonly iterable $normalizers,
  ) {}

  /**
   * Builds the document for an item, or NULL if the person can't view it.
   *
   * @param \Drupal\Core\Entity\ContentEntityInterface $entity
   *   The item.
   * @param \Drupal\Core\Session\AccountInterface $account
   *   The person the document is for.
   * @param \Drupal\Core\Cache\CacheableMetadata $cacheability
   *   Receives the cacheability of the document, or of the refusal.
   *
   * @return array|null
   *   The document: id, entity_type, bundle, langcode, title and fields.
   */
  public function serialize(ContentEntityInterface $entity, AccountInterface $account, CacheableMetadata $cacheability): ?array {
    // Check the translation the person would get: each translation has its
    // own published status.
    $entity = $this->translate($entity, $cacheability);
    if (!static::allows($entity->access('view', $account, TRUE), $cacheability)) {
      return NULL;
    }
    $context = new NormalizerContext($account, $cacheability, $this);
    return [
      'id' => $entity->uuid(),
      'entity_type' => $entity->getEntityTypeId(),
      'bundle' => $entity->bundle(),
      'langcode' => $entity->language()->getId(),
      'title' => (string) $entity->label(),
      'fields' => $this->fields($entity, self::VIEW_MODE, $context),
    ];
  }

  /**
   * Normalizes the fields an entity's view display shows, in display order.
   *
   * The caller has already checked access to the entity and translated it.
   *
   * @param \Drupal\Core\Entity\ContentEntityInterface $entity
   *   The entity.
   * @param string $view_mode
   *   The view mode. Falls back to the default display, as the site does.
   * @param \Drupal\mukurtu_api\Serializer\NormalizerContext $context
   *   The account, cacheability and serializer.
   *
   * @return array
   *   A list of fields, each with name, label, type and value. Fields the
   *   person can't view, and fields with nothing to show, are left out.
   */
  public function fields(ContentEntityInterface $entity, string $view_mode, NormalizerContext $context): array {
    $display = $this->loadDisplay($entity, $view_mode, $context->cacheability);
    if (!$display) {
      return [];
    }
    // Field and list labels are interface text, in the interface language.
    $context->cacheability->addCacheContexts(['languages:language_interface']);
    $components = $display->getComponents();
    uasort($components, [SortArray::class, 'sortByWeightElement']);
    // Core adds the title and author to every node display. The page shows
    // the title as its heading, which the document has already, and Mukurtu
    // content types don't show the author.
    $entity_type = $entity->getEntityType();
    $skip = array_filter([
      $entity_type->getKey('label'),
      $entity_type->getKey('owner'),
      $entity_type->getKey('uid'),
    ]);
    $fields = [];
    foreach ($components as $name => $component) {
      if (in_array($name, $skip, TRUE) || !$entity->hasField($name)) {
        // An extra field, such as links, that has no values of its own.
        continue;
      }
      $items = $entity->get($name);
      $definition = $items->getFieldDefinition();
      $normalizer = $this->normalizer($definition);
      if (!$normalizer) {
        continue;
      }
      $access = $items->access('view', $context->account, TRUE);
      $context->cacheability->addCacheableDependency($access);
      if (!$access->isAllowed()) {
        continue;
      }
      $value = $normalizer->normalize($items, $component, $context);
      if ($value === []) {
        continue;
      }
      $fields[] = [
        'name' => $name,
        'label' => (string) $definition->getLabel(),
        'type' => $definition->getType(),
        'value' => $value,
      ];
    }
    return $fields;
  }

  /**
   * Keeps an entity access result's cacheability and says if it allows.
   *
   * Mukurtu's node and media access refusals don't say whose access they
   * depend on: they carry no user or grants cache context. Cached as they
   * are, one person's refusal could be served to someone allowed, or the
   * reverse. So a refusal also varies by person.
   */
  public static function allows(AccessResultInterface $access, CacheableMetadata $cacheability): bool {
    $cacheability->addCacheableDependency($access);
    if ($access->isAllowed()) {
      return TRUE;
    }
    $cacheability->addCacheContexts(['user']);
    return FALSE;
  }

  /**
   * Gets the entity in the request's content language, with fallback.
   */
  public function translate(ContentEntityInterface $entity, CacheableMetadata $cacheability): ContentEntityInterface {
    $cacheability->addCacheContexts(['languages:language_content']);
    $translation = $this->entityRepository->getTranslationFromContext($entity);
    $cacheability->addCacheableDependency($translation);
    return $translation;
  }

  /**
   * Loads the view display the site uses for a view mode.
   */
  private function loadDisplay(ContentEntityInterface $entity, string $view_mode, CacheableMetadata $cacheability): ?EntityViewDisplayInterface {
    // Turning on a view mode's own display changes which display is used.
    $cacheability->addCacheTags(['config:entity_view_display_list']);
    $storage = $this->entityTypeManager->getStorage('entity_view_display');
    $prefix = $entity->getEntityTypeId() . '.' . $entity->bundle() . '.';
    foreach (array_unique([$view_mode, 'default']) as $mode) {
      $display = $storage->load($prefix . $mode);
      if ($display instanceof EntityViewDisplayInterface && $display->status()) {
        $cacheability->addCacheableDependency($display);
        return $display;
      }
    }
    return NULL;
  }

  /**
   * Gets the first normalizer that handles a field.
   */
  private function normalizer(FieldDefinitionInterface $definition): ?FieldNormalizerInterface {
    foreach ($this->normalizers as $normalizer) {
      if ($normalizer->applies($definition)) {
        return $normalizer;
      }
    }
    return NULL;
  }

}
