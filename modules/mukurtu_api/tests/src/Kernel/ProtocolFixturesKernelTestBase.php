<?php

declare(strict_types=1);

namespace Drupal\Tests\mukurtu_api\Kernel;

use Drupal\Core\Cache\CacheableMetadata;
use Drupal\Core\Entity\Entity\EntityViewDisplay;
use Drupal\Core\PageCache\ResponsePolicy\KillSwitch;
use Drupal\Core\Session\AccountInterface;
use Drupal\Core\Session\AnonymousUserSession;
use Drupal\field\Entity\FieldConfig;
use Drupal\field\Entity\FieldStorageConfig;
use Drupal\file\Entity\File;
use Drupal\filter\Entity\FilterFormat;
use Drupal\KernelTests\KernelTestBase;
use Drupal\media\Entity\Media;
use Drupal\mukurtu_api\Serializer\ItemSerializer;
use Drupal\mukurtu_multipage_items\Entity\MultipageItem;
use Drupal\mukurtu_protocol\Entity\Community;
use Drupal\mukurtu_protocol\Entity\Protocol;
use Drupal\node\Entity\Node;
use Drupal\node\Entity\NodeType;
use Drupal\node\NodeAccessRebuild;
use Drupal\og\Og;
use Drupal\paragraphs\Entity\Paragraph;
use Drupal\paragraphs\Entity\ParagraphsType;
use Drupal\taxonomy\Entity\Term;
use Drupal\taxonomy\Entity\Vocabulary;
use Drupal\Tests\media\Traits\MediaTypeCreationTrait;
use Drupal\user\Entity\Role;
use Drupal\user\Entity\User;
use Drupal\user\RoleInterface;
use Symfony\Component\HttpFoundation\Request;

/**
 * Shared protocol fixtures for the Mukurtu API tests.
 *
 * Sets up an open and a strict protocol, a member of the strict one, an
 * outsider, and one open and one restricted copy of each kind of content.
 * Every restricted fixture has "SECRET" in its label or text, so a test
 * checks the encoded document for that marker.
 */
abstract class ProtocolFixturesKernelTestBase extends KernelTestBase {

  use MediaTypeCreationTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'content_moderation',
    'entity_reference_revisions',
    'field',
    'file',
    'filter',
    'geofield',
    'image',
    'jsonapi',
    'jsonapi_resources',
    'link',
    'leaflet',
    'media',
    'mukurtu_api',
    'mukurtu_api_test',
    'mukurtu_collection',
    'mukurtu_content_warnings',
    'mukurtu_core',
    'mukurtu_drafts',
    'mukurtu_local_contexts',
    'mukurtu_multipage_items',
    'mukurtu_protocol',
    'mukurtu_taxonomy',
    'flat_taxonomy',
    'node',
    'og',
    'options',
    'paragraphs',
    'path',
    'path_alias',
    'serialization',
    'system',
    'taxonomy',
    'text',
    'user',
    'workflows',
  ];

  /**
   * Someone signed in but in no protocol.
   */
  protected AccountInterface $outsider;

  /**
   * A member of strict protocol A.
   */
  protected AccountInterface $member;

  /**
   * Content, keyed by a short name such as 'open_node' or 'secret_media'.
   *
   * @var \Drupal\Core\Entity\EntityInterface[]
   */
  protected array $fixtures = [];

  /**
   * {@inheritdoc}
   */
  protected function setUpFilesystem(): void {
    parent::setUpFilesystem();
    // Register the private stream wrapper before the container is built.
    $this->setSetting('file_private_path', $this->siteDirectory . '/private');
  }

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();

    $this->installConfig(['field', 'system', 'image', 'file', 'og', 'media', 'taxonomy', 'node', 'filter']);
    $entityTypes = [
      'community', 'file', 'media', 'multipage_item', 'node', 'og_membership',
      'paragraph', 'path_alias', 'protocol', 'taxonomy_term', 'user', 'workflow',
    ];
    foreach ($entityTypes as $entityType) {
      $this->installEntitySchema($entityType);
    }
    $this->installSchema('file', 'file_usage');
    $this->installSchema('node', ['node_access']);
    $this->installSchema('mukurtu_protocol', ['mukurtu_protocol_map', 'mukurtu_protocol_access']);

    // Burn uid 1, which bypasses every access check, and run fixture setup
    // as it so CulturalProtocolItem::preSave() keeps the protocols we set.
    $admin = User::create(['name' => 'uid1-placeholder', 'status' => 1]);
    $admin->save();
    $this->container->get('current_user')->setAccount($admin);

    // The view permissions mukurtu_install() grants on a new site.
    $anonymous = Role::create(['id' => RoleInterface::ANONYMOUS_ID, 'label' => 'Anonymous']);
    $authenticated = Role::create(['id' => RoleInterface::AUTHENTICATED_ID, 'label' => 'Authenticated']);
    foreach (['access content', 'view media', 'view published community entities'] as $permission) {
      $anonymous->grantPermission($permission);
      $authenticated->grantPermission($permission);
    }
    $authenticated->grantPermission('view published protocol control entities');
    $anonymous->save();
    $authenticated->save();

    Og::addGroup('community', 'community');
    Og::addGroup('protocol', 'protocol');
    \Drupal::service(NodeAccessRebuild::class)->rebuild();

    $this->createContentModel();
    $this->createFixtures();
    $this->container->get('router.builder')->rebuild();
  }

  /**
   * Creates a node type, vocabulary, paragraph type and media type.
   */
  protected function createContentModel(): void {
    NodeType::create(['type' => 'thing', 'name' => 'Thing'])->save();
    NodeType::create(['type' => 'collection', 'name' => 'Collection'])->save();
    $this->config('mukurtu_multipage_items.settings')
      ->set('bundles_config', ['thing' => TRUE])
      ->save();
    Vocabulary::create(['vid' => 'keywords', 'name' => 'Keywords'])->save();
    ParagraphsType::create(['id' => 'text_block', 'label' => 'Text block'])->save();
    $this->createMediaType('file', ['id' => 'document']);
    // Media files live in private storage on real sites.
    FieldStorageConfig::load('media.field_media_file')
      ->setSetting('uri_scheme', 'private')
      ->save();

    $fields = [
      ['paragraph', 'text_block', 'field_text', 'string', []],
      ['media', 'document', 'field_media_tags', 'entity_reference', ['target_type' => 'taxonomy_term']],
      ['node', 'thing', 'field_test_keywords', 'entity_reference', ['target_type' => 'taxonomy_term']],
      ['node', 'thing', 'field_test_media', 'entity_reference', ['target_type' => 'media']],
      ['node', 'thing', 'field_test_blocks', 'entity_reference_revisions', ['target_type' => 'paragraph']],
      ['node', 'thing', 'field_test_related', 'entity_reference', ['target_type' => 'node']],
      ['node', 'thing', 'field_test_people', 'entity_reference', ['target_type' => 'user']],
      ['node', 'thing', 'field_test_body', 'text_long', []],
      ['node', 'thing', 'field_test_rights', 'list_string', [
        'allowed_values' => ['open' => 'Open to all', 'ask' => 'Ask first'],
      ]],
      ['node', 'thing', 'field_test_link', 'link', []],
      ['node', 'thing', 'field_test_note', 'string', []],
    ];
    foreach ($fields as [$entityType, $bundle, $name, $type, $settings]) {
      FieldStorageConfig::create([
        'entity_type' => $entityType,
        'field_name' => $name,
        'type' => $type,
        'settings' => $settings,
        'cardinality' => -1,
      ])->save();
      FieldConfig::create([
        'entity_type' => $entityType,
        'bundle' => $bundle,
        'field_name' => $name,
        'label' => ucfirst(str_replace(['field_test_', 'field_', '_'], ['', '', ' '], $name)),
      ])->save();
    }

    // A text format that drops scripts, as every site format does.
    FilterFormat::create([
      'format' => 'basic',
      'name' => 'Basic',
      'filters' => [
        'filter_html' => [
          'status' => TRUE,
          'settings' => ['allowed_html' => '<p> <strong>'],
        ],
      ],
    ])->save();

    // The item's default display. Its own order differs from the order the
    // fields were created in, and field_test_note is left out.
    $display = EntityViewDisplay::create([
      'targetEntityType' => 'node',
      'bundle' => 'thing',
      'mode' => 'default',
      'status' => TRUE,
    ]);
    $components = [
      'field_test_body',
      'field_test_keywords',
      'field_test_media',
      'field_test_blocks',
      'field_test_related',
      'field_test_people',
      'field_test_rights',
      'field_test_link',
    ];
    foreach ($components as $weight => $name) {
      $display->setComponent($name, ['weight' => $weight]);
    }
    $display->removeComponent('field_test_note');
    $display->save();
    EntityViewDisplay::create([
      'targetEntityType' => 'paragraph',
      'bundle' => 'text_block',
      'mode' => 'default',
      'status' => TRUE,
    ])->setComponent('field_text', ['weight' => 0])->save();
  }

  /**
   * Builds an item document as the given account.
   *
   * @return array{0: array|null, 1: \Drupal\Core\Cache\CacheableMetadata}
   *   The document, or NULL if refused, and its cacheability.
   */
  protected function document(string $key, AccountInterface $account): array {
    $this->resetRequestState();
    $this->container->get('current_user')->setAccount($account);
    $cacheability = new CacheableMetadata();
    $entity = $this->container->get('entity_type.manager')
      ->getStorage($this->fixtures[$key]->getEntityTypeId())
      ->load($this->fixtures[$key]->id());
    $document = $this->container->get(ItemSerializer::class)->serialize($entity, $account, $cacheability);
    return [$document, $cacheability];
  }

  /**
   * Gets a field from a document by name, or NULL if it isn't there.
   */
  protected function field(array $document, string $name): ?array {
    foreach ($document['fields'] as $field) {
      if ($field['name'] === $name) {
        return $field;
      }
    }
    return NULL;
  }

  /**
   * Creates one open and one strict copy of each kind of content.
   */
  protected function createFixtures(): void {
    $community = Community::create(['name' => 'Open community', 'field_access_mode' => 'public']);
    $community->save();
    $open = Protocol::create([
      'name' => 'Open protocol',
      'field_communities' => [$community->id()],
      'field_access_mode' => 'open',
    ]);
    $open->save();
    $strict = Protocol::create([
      'name' => 'SECRET protocol A',
      'field_communities' => [$community->id()],
      'field_access_mode' => 'strict',
    ]);
    $strict->save();
    $secretCommunity = Community::create(['name' => 'SECRET community', 'field_access_mode' => 'community-only']);
    $secretCommunity->save();
    $this->fixtures += [
      'open_protocol' => $open,
      'secret_protocol' => $strict,
      'secret_community' => $secretCommunity,
    ];

    $this->outsider = User::create(['name' => 'outsider', 'status' => 1]);
    $this->outsider->save();
    $this->member = User::create(['name' => 'member-a', 'status' => 1]);
    $this->member->save();
    $strict->addMember($this->member);
    $secretCommunity->addMember($this->member);

    $this->container->get('file_system')->mkdir('private://', NULL, TRUE);
    foreach (['open' => $open, 'secret' => $strict] as $key => $protocol) {
      $label = $key === 'secret' ? 'SECRET' : 'Public';

      $file = File::create([
        'uri' => "private://$key-file.txt",
        'filename' => "$label-file.txt",
        'status' => 1,
      ]);
      file_put_contents($file->getFileUri(), 'test');
      $file->save();

      $media = Media::create([
        'bundle' => 'document',
        'name' => "$label media",
        'field_media_file' => $file,
        'status' => 1,
      ]);
      $media->setSharingSetting('any');
      $media->setProtocols([$protocol]);
      $media->save();

      $term = Term::create(['vid' => 'keywords', 'name' => "$label term"]);
      $term->save();

      $paragraph = Paragraph::create(['type' => 'text_block', 'field_text' => "$label paragraph"]);

      $node = Node::create([
        'type' => 'thing',
        'title' => "$label node",
        'status' => 1,
        'uid' => $this->container->get('current_user')->id(),
        'field_test_keywords' => [$term],
        'field_test_media' => [$media],
        'field_test_blocks' => [$paragraph],
      ]);
      $node->setSharingSetting('any');
      $node->setProtocols([$protocol]);
      $node->save();

      $this->fixtures += [
        "{$key}_file" => $file,
        "{$key}_media" => $media,
        "{$key}_term" => $term,
        "{$key}_paragraph" => $node->get('field_test_blocks')->entity,
        "{$key}_node" => $node,
      ];
    }

    // An open item that points at restricted media and a restricted item, as
    // when a public item has one sensitive attachment.
    $mixed = Node::create([
      'type' => 'thing',
      'title' => 'Public node with restricted media',
      'status' => 1,
      'field_test_media' => [$this->fixtures['secret_media']],
      'field_test_related' => [$this->fixtures['secret_node']],
    ]);
    $mixed->setSharingSetting('any');
    $mixed->setProtocols([$open]);
    $mixed->save();
    $this->fixtures['mixed_node'] = $mixed;

    // Collections: mukurtu_collection_entity_access() allows viewing every
    // collection, so only the protocol access handler can keep this hidden.
    $collection = Node::create(['type' => 'collection', 'title' => 'SECRET collection', 'status' => 1]);
    $collection->setSharingSetting('any');
    $collection->setProtocols([$strict]);
    $collection->save();
    $this->fixtures['secret_collection'] = $collection;

    // A multipage item takes its access from its first page.
    $multipage = MultipageItem::create([
      'title' => 'SECRET multipage',
      'field_pages' => [$this->fixtures['secret_node']],
      'status' => 1,
    ]);
    $multipage->save();
    $this->fixtures['secret_multipage'] = $multipage;
  }

  /**
   * Sends a GET request as someone and decodes the JSON:API response.
   *
   * @return array{0: int, 1: array, 2: \Symfony\Component\HttpFoundation\Response}
   *   The status code, the decoded body and the response.
   */
  protected function get(string $path, AccountInterface $account): array {
    $this->resetRequestState();
    $this->container->get('current_user')->setAccount($account);
    $request = Request::create($path);
    $request->headers->set('Accept', 'application/vnd.api+json');
    $response = $this->container->get('http_kernel')->handle($request);
    return [$response->getStatusCode(), json_decode((string) $response->getContent(), TRUE) ?? [], $response];
  }

  /**
   * Clears what a real site would not carry from one request to the next.
   *
   * A Kernel test runs every request in one PHP process, so in-memory caches,
   * queued messages and the page cache kill switch otherwise leak between
   * requests. Persistent caches, such as the dynamic page cache, are kept.
   */
  protected function resetRequestState(): void {
    $this->container->get('messenger')->deleteAll();
    $this->container->set('page_cache_kill_switch', new KillSwitch());
    $this->container->get('entity.memory_cache')->deleteAll();
    $this->container->get('cache.static')->deleteAll();
    $entityTypeManager = $this->container->get('entity_type.manager');
    foreach (array_keys($entityTypeManager->getDefinitions()) as $entityTypeId) {
      if ($entityTypeManager->hasHandler($entityTypeId, 'access')) {
        $entityTypeManager->getAccessControlHandler($entityTypeId)->resetCache();
      }
    }
    drupal_static_reset();
  }

  /**
   * People who should learn nothing about strict protocol A.
   *
   * @return \Drupal\Core\Session\AccountInterface[]
   *   Keyed by a short description.
   */
  protected function nonMembers(): array {
    return ['anonymous' => new AnonymousUserSession(), 'outsider' => $this->outsider];
  }

}
