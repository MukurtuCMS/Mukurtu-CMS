<?php

declare(strict_types=1);

namespace Drupal\mukurtu_migrate;

use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Database\Connection;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\StringTranslation\StringTranslationTrait;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\node\NodeInterface;

/**
 * Keeps Mukurtu 3 content from being written onto the install-time homepage.
 *
 * Installing Mukurtu creates a landing page and makes it the front page. It
 * is usually node 1. The Mukurtu 3 node migrations keep each node's ID, so
 * the Mukurtu 3 node with that ID would be written onto the homepage,
 * replacing its title and losing the fields a landing page doesn't have.
 *
 * Before a migration, an unedited homepage with a colliding ID is removed:
 * its Layout Builder content lives in the landing page display defaults, so
 * nothing is lost, and the migration can create a new one when it finishes.
 * An edited homepage is left alone and the migration doesn't start.
 *
 * @see https://github.com/MukurtuCMS/Mukurtu-CMS/issues/3023
 */
class InstallHomepage {

  use StringTranslationTrait;

  /**
   * The title the install gives the homepage.
   *
   * @see \Drupal\mukurtu_landing_page\DefaultLandingPage::createDefaultLandingPage()
   */
  const TITLE = 'Mukurtu Homepage';

  /**
   * The Layout Builder field that holds a node's own layout.
   */
  const LAYOUT_FIELD = 'layout_builder__layout';

  /**
   * Constructs an InstallHomepage object.
   */
  public function __construct(
    protected EntityTypeManagerInterface $entityTypeManager,
    protected ConfigFactoryInterface $configFactory,
  ) {}

  /**
   * Returns the front page if it is a landing page node.
   */
  public function load(): ?NodeInterface {
    if (!$this->entityTypeManager->hasDefinition('node')) {
      return NULL;
    }
    $front = (string) $this->configFactory->get('system.site')->get('page.front');
    if (!preg_match('#^/node/(\d+)$#', $front, $matches)) {
      return NULL;
    }
    $node = $this->entityTypeManager->getStorage('node')->load($matches[1]);
    return $node instanceof NodeInterface && $node->bundle() === 'landing_page' ? $node : NULL;
  }

  /**
   * Whether a homepage is exactly as the install created it.
   *
   * Landing pages save a new revision on every edit, and a page's own layout
   * is stored on the node, so one revision, the install title, no layout of
   * its own and no translations mean nobody has changed it.
   */
  public function isUnedited(NodeInterface $node): bool {
    if ($node->getUntranslated()->label() !== self::TITLE || count($node->getTranslationLanguages()) > 1) {
      return FALSE;
    }
    if ($node->hasField(self::LAYOUT_FIELD) && !$node->get(self::LAYOUT_FIELD)->isEmpty()) {
      return FALSE;
    }
    $revisions = $this->entityTypeManager->getStorage('node')->getQuery()
      ->allRevisions()
      ->accessCheck(FALSE)
      ->condition('nid', $node->id())
      ->count()
      ->execute();
    return (int) $revisions === 1;
  }

  /**
   * Whether the site's only content is the unedited install homepage.
   */
  public function isOnlyUneditedHomepage(array $node_ids): bool {
    if (count($node_ids) !== 1) {
      return FALSE;
    }
    $homepage = $this->load();
    return $homepage && (int) reset($node_ids) === (int) $homepage->id() && $this->isUnedited($homepage);
  }

  /**
   * Returns the homepage if a Mukurtu 3 node has the same ID.
   */
  protected function collidingHomepage(Connection $source): ?NodeInterface {
    $homepage = $this->load();
    if (!$homepage) {
      return NULL;
    }
    $count = $source->select('node', 'n')
      ->condition('n.nid', $homepage->id())
      ->countQuery()
      ->execute()
      ->fetchField();
    return $count ? $homepage : NULL;
  }

  /**
   * Returns why a migration can't start, if the homepage is in the way.
   *
   * @param \Drupal\Core\Database\Connection $source
   *   The Mukurtu 3 database.
   *
   * @return \Drupal\Core\StringTranslation\TranslatableMarkup|null
   *   The error, or NULL if the migration can start.
   */
  public function checkSource(Connection $source): ?TranslatableMarkup {
    $homepage = $this->collidingHomepage($source);
    if (!$homepage || $this->isUnedited($homepage)) {
      return NULL;
    }
    return $this->t("This site's homepage (node @nid) has been changed since install, and Mukurtu 3 content with the same ID would replace it. Delete the homepage, run the migration, then set up the homepage again.", ['@nid' => $homepage->id()]);
  }

  /**
   * Removes an unedited homepage that a Mukurtu 3 node would overwrite.
   *
   * The front page is set to Drupal's default, so it never shows the
   * migrated node that takes the homepage's ID. The migration sets a new
   * homepage when it finishes.
   *
   * @param \Drupal\Core\Database\Connection $source
   *   The Mukurtu 3 database.
   *
   * @return \Drupal\Core\StringTranslation\TranslatableMarkup|null
   *   A notice saying the homepage was removed, or NULL if it wasn't.
   */
  public function clearForSource(Connection $source): ?TranslatableMarkup {
    $homepage = $this->collidingHomepage($source);
    if (!$homepage || !$this->isUnedited($homepage)) {
      return NULL;
    }
    $nid = $homepage->id();
    $homepage->delete();
    $this->configFactory->getEditable('system.site')->set('page.front', '/node')->save();
    return $this->t('Removed the default homepage (node @nid) so Mukurtu 3 content with the same ID can keep it.', ['@nid' => $nid]);
  }

}
