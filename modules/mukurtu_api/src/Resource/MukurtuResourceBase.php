<?php

declare(strict_types=1);

namespace Drupal\mukurtu_api\Resource;

use Drupal\Core\Cache\CacheableMetadata;
use Drupal\Core\DependencyInjection\ContainerInjectionInterface;
use Drupal\Core\Entity\EntityRepositoryInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Http\Exception\CacheableBadRequestHttpException;
use Drupal\Core\Http\Exception\CacheableNotFoundHttpException;
use Drupal\Core\Session\AccountInterface;
use Drupal\Core\Url;
use Drupal\jsonapi\JsonApiResource\Link;
use Drupal\jsonapi\JsonApiResource\LinkCollection;
use Drupal\jsonapi\JsonApiResource\ResourceObject;
use Drupal\jsonapi\Query\OffsetPage;
use Drupal\jsonapi\ResourceType\ResourceType;
use Drupal\jsonapi\ResourceType\ResourceTypeAttribute;
use Drupal\jsonapi_resources\Resource\ResourceBase;
use Drupal\mukurtu_api\Serializer\ItemSerializer;
use Drupal\mukurtu_api\Serializer\ItemSummarizer;
use Drupal\mukurtu_api\Serializer\NormalizerContext;
use Drupal\node\NodeInterface;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpFoundation\Request;

/**
 * Shared parts of the Mukurtu Mobile app's JSON:API resources.
 *
 * The resource types aren't tied to an entity type, so a response holds only
 * what the serializer writes, and core JSON:API's standard resources can all
 * stay hidden.
 */
abstract class MukurtuResourceBase extends ResourceBase implements ContainerInjectionInterface {

  /**
   * Constructs a Mukurtu resource.
   */
  final public function __construct(
    protected readonly EntityRepositoryInterface $entityRepository,
    protected readonly EntityTypeManagerInterface $entityTypeManager,
    protected readonly ItemSerializer $serializer,
    protected readonly ItemSummarizer $summarizer,
    protected readonly AccountInterface $currentUser,
  ) {}

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container): static {
    return new static(
      $container->get('entity.repository'),
      $container->get('entity_type.manager'),
      $container->get(ItemSerializer::class),
      $container->get(ItemSummarizer::class),
      $container->get('current_user'),
    );
  }

  /**
   * The resource type for item documents.
   */
  protected static function itemType(): ResourceType {
    return static::resourceType('item', ['bundle', 'langcode', 'title', 'fields']);
  }

  /**
   * The resource type for item summaries.
   */
  protected static function summaryType(): ResourceType {
    return static::resourceType('item_summary', ['bundle', 'langcode', 'title', 'summary', 'media']);
  }

  /**
   * Builds a resource type that isn't tied to an entity type.
   */
  private static function resourceType(string $name, array $attributes): ResourceType {
    $fields = [];
    foreach ($attributes as $attribute) {
      $fields[$attribute] = new ResourceTypeAttribute($attribute);
    }
    // Not internal, locatable, not mutable, not versionable.
    $type = new ResourceType('mukurtu', $name, NULL, FALSE, TRUE, FALSE, FALSE, $fields);
    $type->setRelatableResourceTypes([]);
    return $type;
  }

  /**
   * Loads an item the person can view, in their language, or answers 404.
   *
   * An item that doesn't exist, isn't of the expected bundle, or that the
   * person can't view gets the same 404, so the API never confirms that an
   * item exists. The 404 carries the cacheability of the checks behind it.
   *
   * @return \Drupal\node\NodeInterface
   *   The item's translation.
   *
   * @throws \Drupal\Core\Http\Exception\CacheableNotFoundHttpException
   */
  protected function loadViewable(string $uuid, ?string $bundle, CacheableMetadata $cacheability): NodeInterface {
    // An item created later with this UUID changes the answer.
    $cacheability->addCacheTags(['node_list']);
    $node = $this->entityRepository->loadEntityByUuid('node', $uuid);
    if ($node instanceof NodeInterface && ($bundle === NULL || $node->bundle() === $bundle)) {
      $node = $this->serializer->translate($node, $cacheability);
      if (ItemSerializer::allows($node->access('view', $this->currentUser, TRUE), $cacheability)) {
        return $node;
      }
    }
    throw new CacheableNotFoundHttpException($cacheability);
  }

  /**
   * Loads an item's document, or answers 404 as loadViewable() does.
   *
   * @throws \Drupal\Core\Http\Exception\CacheableNotFoundHttpException
   */
  protected function loadDocument(string $uuid, ?string $bundle, CacheableMetadata $cacheability): array {
    $node = $this->loadViewable($uuid, $bundle, $cacheability);
    $document = $this->serializer->serialize($node, $this->currentUser, $cacheability);
    if ($document === NULL) {
      throw new CacheableNotFoundHttpException($cacheability);
    }
    return $document;
  }

  /**
   * Wraps an item document as a resource object.
   */
  protected function documentObject(array $document, CacheableMetadata $cacheability): ResourceObject {
    return new ResourceObject(
      $cacheability,
      static::itemType(),
      $document['id'],
      NULL,
      [
        'bundle' => $document['bundle'],
        'langcode' => $document['langcode'],
        'title' => $document['title'],
        'fields' => $document['fields'],
      ],
      new LinkCollection([]),
    );
  }

  /**
   * Gets the requested page, up to 50 results.
   *
   * @throws \Drupal\Core\Http\Exception\CacheableBadRequestHttpException
   */
  protected function page(Request $request, CacheableMetadata $cacheability): OffsetPage {
    $page = OffsetPage::createFromQueryParameter($request->query->all(OffsetPage::KEY_NAME));
    $offset = filter_var($page->getOffset(), FILTER_VALIDATE_INT, ['options' => ['min_range' => 0]]);
    $size = filter_var($page->getSize(), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
    if ($offset === FALSE || $size === FALSE) {
      throw new CacheableBadRequestHttpException($cacheability, 'The page offset must be 0 or more, and the page limit must be 1 or more.');
    }
    return new OffsetPage($offset, min($size, OffsetPage::SIZE_MAX));
  }

  /**
   * Builds summary resource objects for items the person can view.
   *
   * @param \Drupal\node\NodeInterface[] $nodes
   *   The items' translations, already access-checked.
   * @param \Drupal\mukurtu_api\Serializer\NormalizerContext $context
   *   The normalizer context.
   *
   * @return \Drupal\jsonapi\JsonApiResource\ResourceObject[]
   *   The summaries.
   */
  protected function summaryObjects(array $nodes, NormalizerContext $context): array {
    $objects = [];
    foreach ($nodes as $node) {
      $summary = $this->summarizer->summarize($node, $context);
      $objects[] = new ResourceObject(
        $context->cacheability,
        static::summaryType(),
        $summary['id'],
        NULL,
        array_diff_key($summary, ['id' => TRUE]),
        new LinkCollection([]),
      );
    }
    return $objects;
  }

  /**
   * Builds the self, first, previous and next links for a page.
   */
  protected function pagerLinks(Request $request, OffsetPage $page, int $total): LinkCollection {
    $links = new LinkCollection([]);
    $offset = $page->getOffset();
    $size = $page->getSize();
    $pages = ['self' => $offset];
    if ($offset > 0) {
      $pages['first'] = 0;
      $pages['prev'] = max(0, $offset - $size);
    }
    if ($offset + $size < $total) {
      $pages['next'] = $offset + $size;
    }
    $query = $request->query->all();
    $path = $request->getSchemeAndHttpHost() . $request->getBaseUrl() . $request->getPathInfo();
    foreach ($pages as $rel => $page_offset) {
      $query[OffsetPage::KEY_NAME] = [
        OffsetPage::OFFSET_KEY => $page_offset,
        OffsetPage::SIZE_KEY => $size,
      ];
      $url = Url::fromUri($path, ['query' => $query]);
      $links = $links->withLink($rel, new Link(new CacheableMetadata(), $url, $rel));
    }
    return $links;
  }

}
