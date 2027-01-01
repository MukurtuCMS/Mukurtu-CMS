<?php

declare(strict_types=1);

namespace Drupal\mukurtu_core\Service;

use Drupal\Core\Access\AccessResult;
use Drupal\Core\Access\AccessResultInterface;
use Drupal\Core\Cache\CacheableMetadata;
use Drupal\Core\Database\Connection;
use Drupal\Core\Database\Query\SelectInterface;
use Drupal\Core\Entity\EntityFieldManagerInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Field\FieldTypePluginManagerInterface;
use Drupal\Core\Field\Plugin\Field\FieldType\EntityReferenceItem;
use Drupal\Core\Session\AccountInterface;
use Drupal\Core\Session\AccountProxyInterface;
use Drupal\mukurtu_core\Plugin\Field\FieldType\EntityReferenceRoleItem;
use Drupal\mukurtu_protocol\CulturalProtocols;
use Drupal\og\Og;
use Drupal\taxonomy\TermInterface;

/**
 * Decides which taxonomy terms a visitor can see (#2643, #2785).
 *
 * A term's name can be sensitive, such as a person's name or a restricted
 * word, so the name is only shown to someone who can see something using it.
 * A term shows if the visitor can see a content item, a media item, or a
 * paragraph on a content item that uses it, or that uses any term nested
 * under it, because many parents have no content of their own.
 *
 * People who can create or edit content that uses a vocabulary see all of its
 * terms. The term field's suggestions already offer them every term as they
 * type, and a term on a draft they work on must not show as restricted.
 */
class TermVisibility {

  /**
   * Vocabularies that aren't used on content items, so have no public pages.
   */
  const NON_CONTENT_VOCABULARIES = [
    'community_type',
    'interpersonal_relationship',
    'media_tag',
  ];

  /**
   * The most levels of nested paragraphs followed up to a content item.
   */
  const MAX_PARAGRAPH_DEPTH = 10;

  /**
   * The most IDs put in one IN condition.
   *
   * Each ID is its own placeholder, and MySQL allows 65,535 per statement.
   */
  const CHUNK_SIZE = 1000;

  /**
   * Visible term IDs, keyed by vocabulary ID and then user ID.
   */
  protected array $visible = [];

  /**
   * Term reference fields, keyed by entity type ID and then vocabulary ID.
   */
  protected array $termFields = [];

  public function __construct(
    protected Connection $database,
    protected EntityTypeManagerInterface $entityTypeManager,
    protected AccountProxyInterface $currentUser,
    protected EntityFieldManagerInterface $entityFieldManager,
    protected FieldTypePluginManagerInterface $fieldTypeManager,
    protected array $cacheContexts = [],
  ) {}

  /**
   * Whether a vocabulary's terms can appear on public pages.
   */
  public function isPublicVocabulary(string $vid): bool {
    return !in_array($vid, static::NON_CONTENT_VOCABULARIES, TRUE);
  }

  /**
   * Whether someone can see a term.
   *
   * People who can edit a term always can, so they can reach what they manage.
   */
  public function isVisible(TermInterface $term, ?AccountInterface $account = NULL): bool {
    $account ??= $this->currentUser;
    return $term->access('update', $account)
      || in_array((int) $term->id(), $this->getVisibleTermIds($term->bundle(), $account), TRUE);
  }

  /**
   * Decides whether someone can see a term, for hook_ENTITY_TYPE_access().
   *
   * Core checks 'view' for a term's name too, so this covers every place the
   * name is shown, including JSON:API and term reference fields. Terms in
   * vocabularies that aren't used on content are left to core (#2785).
   */
  public function access(TermInterface $term, AccountInterface $account): AccessResultInterface {
    $vid = $term->bundle();
    if (!$this->isPublicVocabulary($vid)) {
      return AccessResult::neutral();
    }
    $cacheability = $this->getCacheability($vid)->addCacheableDependency($term);
    if ($this->isVisible($term, $account)) {
      return AccessResult::neutral()->addCacheableDependency($cacheability);
    }
    return AccessResult::forbidden()->addCacheableDependency($cacheability);
  }

  /**
   * Gets the IDs of the terms in a vocabulary that someone can see.
   *
   * @return int[]
   *   Term IDs.
   */
  public function getVisibleTermIds(string $vid, ?AccountInterface $account = NULL): array {
    $account ??= $this->currentUser;
    $uid = (int) $account->id();
    if (isset($this->visible[$vid][$uid])) {
      return $this->visible[$vid][$uid];
    }
    if (!$this->isPublicVocabulary($vid)) {
      return $this->visible[$vid][$uid] = [];
    }

    $parents = $this->getParents($vid);
    if ($this->canTag($vid, $account)) {
      return $this->visible[$vid][$uid] = array_keys($parents);
    }

    $visible = $this->withAncestors($this->getUsedTermIds($vid, $account), $parents);

    $vocabulary = $this->entityTypeManager->getStorage('taxonomy_vocabulary')->load($vid);
    if ($vocabulary?->getThirdPartySetting('mukurtu_taxonomy', 'show_unused_terms')) {
      // A role stored on a field whose roles are turned off, or on a bundle
      // that doesn't allow this vocabulary for roles, is hidden rather than
      // unused. Counting it as unused would make a role used only on
      // restricted content public, so every stored role counts here even
      // though only enabled, permitted role use counts as visible above.
      $used = $this->withAncestors(array_merge(
        $this->getUsedTermIds($vid),
        $this->getStoredRoleTermIds($vid),
      ), $parents);
      $visible = array_merge($visible, array_diff(array_keys($parents), $used));
    }

    return $this->visible[$vid][$uid] = array_values(array_unique($visible));
  }

  /**
   * Gets the cacheability of anything that depends on this check.
   */
  public function getCacheability(string $vid): CacheableMetadata {
    $contexts = ['user.node_grants:view', 'user.permissions'];
    // Media access and the right to create content follow the person's
    // protocol and community memberships.
    if (in_array('mukurtu_memberships', $this->cacheContexts, TRUE)) {
      $contexts[] = 'mukurtu_memberships';
    }
    return (new CacheableMetadata())
      ->addCacheContexts($contexts)
      ->addCacheTags([
        'node_list',
        'media_list',
        'paragraph_list',
        "taxonomy_term_list:$vid",
        "config:taxonomy.vocabulary.$vid",
        'config:' . EntityReferenceRoleItem::SETTINGS,
      ]);
  }

  /**
   * Gets the terms in a vocabulary used on published items.
   *
   * @param string $vid
   *   The vocabulary ID.
   * @param \Drupal\Core\Session\AccountInterface|null $account
   *   Only count items this account can view, or NULL to count all of them.
   *
   * @return int[]
   *   Term IDs.
   */
  protected function getUsedTermIds(string $vid, ?AccountInterface $account = NULL): array {
    return array_values(array_unique(array_merge(
      $this->getTermIdsOnContent($vid, $account),
      $this->getTermIdsOnMedia($vid, $account),
      $this->getTermIdsOnParagraphs($vid, $account),
    )));
  }

  /**
   * Gets the terms in a vocabulary used on published content items.
   *
   * @return int[]
   *   Term IDs.
   */
  protected function getTermIdsOnContent(string $vid, ?AccountInterface $account = NULL): array {
    $query = $this->database->select('taxonomy_index', 'ti');
    $query->join('taxonomy_term_data', 'td', 'td.tid = ti.tid');
    $query->condition('td.vid', $vid);
    $query->addField('ti', 'tid');
    $query->distinct();
    if ($account) {
      $query->join('node_field_data', 'nfd', 'nfd.nid = ti.nid AND nfd.default_langcode = 1');
      $query->condition('nfd.status', 1);
      $this->addNodeAccess($query, $account);
    }
    $tids = $query->execute()->fetchCol();

    // taxonomy_index only records a person field's target_id, never the
    // role term in its role_target_id column (#3012), so role fields on
    // content items are read from their own tables, as media fields are.
    // Only bundles that allow this vocabulary for roles count, and only
    // the default translation's rows, matching the taxonomy_index path: a
    // role kept on another bundle or only in a translation isn't shown.
    foreach ($this->getTermFields('node', $vid) as [$table, $column, $bundles, $is_role]) {
      if (!$is_role) {
        continue;
      }
      $query = $this->database->select($table, 'f');
      $query->join('taxonomy_term_data', 'td', "td.tid = f.$column");
      $query->join('node_field_data', 'nfd', 'nfd.nid = f.entity_id AND nfd.default_langcode = 1 AND nfd.langcode = f.langcode');
      $query->condition('td.vid', $vid);
      $query->condition('f.deleted', 0);
      $query->condition('f.bundle', $bundles, 'IN');
      $query->addField('f', $column, 'tid');
      $query->distinct();
      if ($account) {
        $query->condition('nfd.status', 1);
        $this->addNodeAccess($query, $account);
      }
      $tids = array_merge($tids, $query->execute()->fetchCol());
    }
    return array_map('intval', $tids);
  }

  /**
   * Gets every role term stored in a vocabulary, shown or not.
   *
   * Roles are kept when they are turned off for a field, and a stored role
   * can sit on a bundle that no longer allows its vocabulary, on a draft,
   * or only in a translation. None of that makes the term unused, so this
   * reads the role columns directly with no bundle, language or status
   * filter. It is only for deciding which terms are genuinely unused;
   * visible use is getUsedTermIds().
   *
   * @return int[]
   *   Term IDs.
   */
  protected function getStoredRoleTermIds(string $vid): array {
    $tids = [];
    foreach (['node', 'media', 'paragraph'] as $entity_type_id) {
      if (!$this->entityTypeManager->hasDefinition($entity_type_id)) {
        continue;
      }
      foreach ($this->getTermFields($entity_type_id, $vid, TRUE) as [$table, $column, , $is_role]) {
        if (!$is_role) {
          continue;
        }
        $query = $this->database->select($table, 'f');
        $query->join('taxonomy_term_data', 'td', "td.tid = f.$column");
        $query->condition('td.vid', $vid);
        $query->condition('f.deleted', 0);
        $query->addField('f', $column, 'tid');
        $query->distinct();
        $tids = array_merge($tids, $query->execute()->fetchCol());
      }
    }
    return array_map('intval', $tids);
  }

  /**
   * Gets the terms in a vocabulary used on published media.
   *
   * Core's taxonomy_index only records content items, so each media term
   * field's own table is read instead.
   *
   * @return int[]
   *   Term IDs.
   */
  protected function getTermIdsOnMedia(string $vid, ?AccountInterface $account = NULL): array {
    if (!$this->entityTypeManager->hasDefinition('media')) {
      return [];
    }
    $tids = [];
    foreach ($this->getTermFields('media', $vid) as [$table, $column, $bundles, $is_role]) {
      $query = $this->database->select($table, 'f');
      $query->join('taxonomy_term_data', 'td', "td.tid = f.$column");
      // A role counts only on bundles that allow its vocabulary and only
      // in the default translation, as on content items.
      $join = 'mfd.mid = f.entity_id AND mfd.default_langcode = 1'
        . ($is_role ? ' AND mfd.langcode = f.langcode' : '');
      $query->join('media_field_data', 'mfd', $join);
      $query->condition('td.vid', $vid);
      $query->condition('f.deleted', 0);
      if ($is_role) {
        $query->condition('f.bundle', $bundles, 'IN');
      }
      $query->condition('mfd.status', 1);
      $query->addField('f', $column, 'tid');
      $query->distinct();
      if ($account) {
        // Filtered by protocol in mukurtu_protocol_query_media_access_alter().
        $query->addTag('media_access');
        $query->addMetaData('account', $account);
      }
      $tids = array_merge($tids, $query->execute()->fetchCol());
    }
    return array_map('intval', $tids);
  }

  /**
   * Gets the terms in a vocabulary used on paragraphs of published content.
   *
   * A paragraph counts if it is still part of a content item, through any
   * number of nested paragraphs, and that content item is published and
   * viewable. Paragraphs left behind by older revisions don't count.
   *
   * @return int[]
   *   Term IDs.
   */
  protected function getTermIdsOnParagraphs(string $vid, ?AccountInterface $account = NULL): array {
    if (!$this->entityTypeManager->hasDefinition('paragraph')) {
      return [];
    }

    // Term IDs keyed by paragraph ID.
    $terms = [];
    foreach ($this->getTermFields('paragraph', $vid) as [$table, $column, $bundles, $is_role]) {
      $query = $this->database->select($table, 'f');
      $query->join('taxonomy_term_data', 'td', "td.tid = f.$column");
      // A role counts only on bundles that allow its vocabulary and only
      // in the default translation, as on content items.
      $join = 'p.id = f.entity_id AND p.default_langcode = 1'
        . ($is_role ? ' AND p.langcode = f.langcode' : '');
      $query->join('paragraphs_item_field_data', 'p', $join);
      $query->condition('td.vid', $vid);
      $query->condition('f.deleted', 0);
      if ($is_role) {
        $query->condition('f.bundle', $bundles, 'IN');
      }
      $query->condition('p.status', 1);
      $query->addField('f', 'entity_id', 'pid');
      $query->addField('f', $column, 'tid');
      foreach ($query->execute() as $row) {
        $terms[(int) $row->pid][(int) $row->tid] = TRUE;
      }
    }
    if (!$terms) {
      return [];
    }

    // Walk each paragraph up to the content item it's on.
    $hosts = $this->getParagraphHosts(array_keys($terms));
    if (!$hosts) {
      return [];
    }

    $viewable = [];
    foreach (array_chunk(array_unique($hosts), static::CHUNK_SIZE) as $nids) {
      $query = $this->database->select('node_field_data', 'nfd');
      $query->addField('nfd', 'nid');
      $query->condition('nfd.nid', $nids, 'IN');
      $query->condition('nfd.default_langcode', 1);
      $query->condition('nfd.status', 1);
      if ($account) {
        $this->addNodeAccess($query, $account);
      }
      $viewable += array_fill_keys(array_map('intval', $query->execute()->fetchCol()), TRUE);
    }

    $tids = [];
    foreach ($hosts as $pid => $nid) {
      if (isset($viewable[$nid])) {
        $tids += $terms[$pid];
      }
    }
    return array_keys($tids);
  }

  /**
   * Finds the content item each paragraph is part of.
   *
   * @param int[] $pids
   *   Paragraph IDs.
   *
   * @return int[]
   *   Content item IDs keyed by paragraph ID. Paragraphs that aren't part of
   *   a content item's current revision are left out.
   */
  protected function getParagraphHosts(array $pids): array {
    // The paragraph each starting paragraph has reached, keyed by the
    // starting paragraph's ID.
    $current = array_combine($pids, $pids);
    $hosts = [];
    for ($depth = 0; $current && $depth < static::MAX_PARAGRAPH_DEPTH; $depth++) {
      $parents = $this->getParagraphParents(array_unique($current));
      $next = [];
      foreach ($current as $start => $pid) {
        [$type, $id] = $parents[$pid] ?? [NULL, NULL];
        if ($type === 'node') {
          $hosts[$start] = $id;
        }
        elseif ($type === 'paragraph') {
          $next[$start] = $id;
        }
      }
      $current = $next;
    }
    return $hosts;
  }

  /**
   * Gets the parent of each paragraph, if it still references the paragraph.
   *
   * @param int[] $pids
   *   Paragraph IDs.
   *
   * @return array
   *   [parent entity type ID, parent ID] pairs, keyed by paragraph ID.
   */
  protected function getParagraphParents(array $pids): array {
    $rows = [];
    foreach (array_chunk($pids, static::CHUNK_SIZE) as $chunk) {
      $rows = array_merge($rows, $this->database->select('paragraphs_item_field_data', 'p')
        ->fields('p', ['id', 'parent_type', 'parent_id', 'parent_field_name'])
        ->condition('p.id', $chunk, 'IN')
        ->condition('p.default_langcode', 1)
        ->execute()
        ->fetchAll());
    }

    // Paragraphs to confirm, grouped by the parent field that should hold them.
    $claims = [];
    foreach ($rows as $row) {
      if (in_array($row->parent_type, ['node', 'paragraph'], TRUE) && $row->parent_field_name) {
        $claims[$row->parent_type][$row->parent_field_name][(int) $row->id] = (int) $row->parent_id;
      }
    }

    $parents = [];
    foreach ($claims as $type => $fields) {
      $storage_definitions = $this->entityFieldManager->getFieldStorageDefinitions($type);
      $table_mapping = $this->entityTypeManager->getStorage($type)->getTableMapping();
      foreach ($fields as $field_name => $claimed) {
        $storage_definition = $storage_definitions[$field_name] ?? NULL;
        if (!$storage_definition || !$table_mapping->requiresDedicatedTableStorage($storage_definition)) {
          continue;
        }
        $column = $table_mapping->getFieldColumnName($storage_definition, 'target_id');
        foreach (array_chunk(array_keys($claimed), static::CHUNK_SIZE) as $chunk) {
          $query = $this->database->select($table_mapping->getDedicatedDataTableName($storage_definition), 'f');
          $query->addField('f', 'entity_id');
          $query->addField('f', $column, 'pid');
          $query->condition("f.$column", $chunk, 'IN');
          $query->condition('f.deleted', 0);
          foreach ($query->execute() as $row) {
            $pid = (int) $row->pid;
            if (($claimed[$pid] ?? NULL) === (int) $row->entity_id) {
              $parents[$pid] = [$type, (int) $row->entity_id];
            }
          }
        }
      }
    }
    return $parents;
  }

  /**
   * Whether someone can create or edit content or media using a vocabulary.
   *
   * Editing counts too, for roles such as the submission reviewer that can
   * edit media they can't create.
   */
  protected function canTag(string $vid, AccountInterface $account): bool {
    foreach (['node' => 'content', 'media' => 'media'] as $entity_type_id => $noun) {
      if (!$this->entityTypeManager->hasDefinition($entity_type_id)) {
        continue;
      }
      $handler = $this->entityTypeManager->getAccessControlHandler($entity_type_id);
      foreach ($this->getTermFields($entity_type_id, $vid) as [, , $bundles]) {
        foreach ($bundles as $bundle) {
          if ($handler->createAccess($bundle, $account)
            || $account->hasPermission("edit any $bundle $noun")
            || $account->hasPermission("edit own $bundle $noun")
            || $this->canEditViaProtocol($entity_type_id, $bundle, $account)) {
            return TRUE;
          }
        }
      }
    }
    return FALSE;
  }

  /**
   * Whether a protocol role lets someone edit content or media of a type.
   *
   * Content and media access in Mukurtu follow protocol roles, which name the
   * permission "edit" for content and "update" for media.
   */
  protected function canEditViaProtocol(string $entity_type_id, string $bundle, AccountInterface $account): bool {
    if (!class_exists(Og::class) || !class_exists(CulturalProtocols::class) || !$this->entityTypeManager->hasDefinition('og_membership')) {
      return FALSE;
    }
    $permissions = $entity_type_id === 'node'
      ? ["edit any $bundle content", "edit own $bundle content"]
      : ["update any $bundle media", "update own $bundle media"];
    foreach (Og::getMemberships($account) as $membership) {
      if ($membership->getGroupEntityType() !== 'protocol') {
        continue;
      }
      $protocol = $membership->getGroup();
      if (!$protocol || CulturalProtocols::isUserBlockedFromProtocolViaCommunity($account, $protocol)) {
        continue;
      }
      foreach ($permissions as $permission) {
        if ($membership->hasPermission($permission)) {
          return TRUE;
        }
      }
    }
    return FALSE;
  }

  /**
   * Gets the fields on an entity type that can reference a vocabulary.
   *
   * @param bool $include_hidden_roles
   *   Include every person field's role column, even where roles are
   *   turned off for the field or the bundle doesn't allow this vocabulary
   *   for roles. Only for counting stored roles; visible use and who can
   *   tag must use the default, which counts a role only where it is
   *   actually shown.
   *
   * @return array
   *   [table name, term ID column, bundles, is role column] for each field
   *   column that can hold a term from the vocabulary. A person field can
   *   appear twice: once for its target_id and once for its role_target_id.
   *   Only fields stored in their own table are included.
   */
  protected function getTermFields(string $entity_type_id, string $vid, bool $include_hidden_roles = FALSE): array {
    $cache_key = $vid . ($include_hidden_roles ? ':stored' : '');
    if (isset($this->termFields[$entity_type_id][$cache_key])) {
      return $this->termFields[$entity_type_id][$cache_key];
    }
    $fields = [];
    $map = $this->entityFieldManager->getFieldMap()[$entity_type_id] ?? [];
    if ($map) {
      $field_types = $this->fieldTypeManager->getDefinitions();
      $storage_definitions = $this->entityFieldManager->getFieldStorageDefinitions($entity_type_id);
      $table_mapping = $this->entityTypeManager->getStorage($entity_type_id)->getTableMapping();
      foreach ($map as $field_name => $info) {
        $storage_definition = $storage_definitions[$field_name] ?? NULL;
        // Any entity reference field type, such as Mukurtu's People fields,
        // matching how core decides what goes in taxonomy_index.
        $class = $field_types[$info['type']]['class'] ?? '';
        if (!$storage_definition
          || !is_a($class, EntityReferenceItem::class, TRUE)
          || $storage_definition->getSetting('target_type') !== 'taxonomy_term'
          || !$table_mapping->requiresDedicatedTableStorage($storage_definition)) {
          continue;
        }
        $bundles = [];
        $role_bundles = [];
        foreach ($info['bundles'] as $bundle) {
          $definition = $this->entityFieldManager->getFieldDefinitions($entity_type_id, $bundle)[$field_name] ?? NULL;
          if (!$definition) {
            continue;
          }
          $targets = $definition->getSetting('handler_settings')['target_bundles'] ?? NULL;
          if (empty($targets) || isset($targets[$vid])) {
            $bundles[] = $bundle;
          }
          // A person field's role terms come from its own vocabularies,
          // not the ones its target_id can reference (#3012). Roles that
          // are turned off for the field are hidden, so they don't count
          // as visible use, but they are still stored and must not make
          // the term count as unused.
          if ($info['type'] === 'mukurtu_entity_reference_role') {
            if ($include_hidden_roles) {
              $role_bundles[] = $bundle;
            }
            elseif (EntityReferenceRoleItem::rolesEnabled($field_name)) {
              $role_targets = $definition->getSetting('role_target_bundles') ?: [];
              if (isset($role_targets[$vid])) {
                $role_bundles[] = $bundle;
              }
            }
          }
        }
        if ($bundles) {
          $fields[$field_name] = [
            $table_mapping->getDedicatedDataTableName($storage_definition),
            $table_mapping->getFieldColumnName($storage_definition, 'target_id'),
            $bundles,
            FALSE,
          ];
        }
        if ($role_bundles) {
          $fields[$field_name . ':role'] = [
            $table_mapping->getDedicatedDataTableName($storage_definition),
            $table_mapping->getFieldColumnName($storage_definition, 'role_target_id'),
            $role_bundles,
            TRUE,
          ];
        }
      }
    }
    return $this->termFields[$entity_type_id][$cache_key] = $fields;
  }

  /**
   * Limits a query on node_field_data to content someone can view.
   */
  protected function addNodeAccess(SelectInterface $query, AccountInterface $account): void {
    $query->addTag('node_access');
    $query->addMetaData('account', $account);
    $query->addMetaData('base_table', 'node_field_data');
  }

  /**
   * Gets each term's parent in a vocabulary.
   *
   * @return int[]
   *   Parent IDs keyed by term ID, with 0 for a top-level term.
   */
  protected function getParents(string $vid): array {
    $rows = $this->database->select('taxonomy_term__parent', 'p')
      ->fields('p', ['entity_id', 'parent_target_id'])
      ->condition('p.bundle', $vid)
      ->execute()
      ->fetchAllKeyed();
    return array_map('intval', $rows);
  }

  /**
   * Adds every term's ancestors to a list of terms.
   *
   * @return int[]
   *   Term IDs.
   */
  protected function withAncestors(array $tids, array $parents): array {
    $found = array_fill_keys($tids, TRUE);
    foreach ($tids as $tid) {
      while (($tid = $parents[$tid] ?? 0) && !isset($found[$tid])) {
        $found[$tid] = TRUE;
      }
    }
    return array_keys($found);
  }

}
