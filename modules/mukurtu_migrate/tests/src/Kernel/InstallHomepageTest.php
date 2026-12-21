<?php

declare(strict_types=1);

namespace Drupal\Tests\mukurtu_migrate\Kernel;

use Drupal\language\Entity\ConfigurableLanguage;
use Drupal\mukurtu_migrate\InstallHomepage;
use Drupal\node\Entity\Node;
use Drupal\node\Entity\NodeType;
use Drupal\node\NodeInterface;
use Drupal\Tests\migrate\Kernel\MigrateTestBase;
use PHPUnit\Framework\Attributes\Group;

/**
 * Tests that Mukurtu 3 content isn't written onto the install homepage.
 *
 * @see \Drupal\mukurtu_migrate\InstallHomepage
 * @see https://github.com/MukurtuCMS/Mukurtu-CMS/issues/3023
 */
#[Group('mukurtu_migrate')]
class InstallHomepageTest extends MigrateTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system',
    'user',
    'field',
    'filter',
    'text',
    'node',
    'language',
    'content_translation',
    'migrate',
    'migrate_drupal',
    'migrate_plus',
    'search_api',
    'mukurtu_migrate',
  ];

  /**
   * The service under test.
   */
  protected InstallHomepage $installHomepage;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installEntitySchema('user');
    $this->installEntitySchema('node');
    $this->installSchema('node', ['node_access']);
    $this->installConfig(['system', 'filter', 'node', 'language']);
    NodeType::create(['type' => 'landing_page', 'name' => 'Landing page', 'new_revision' => TRUE])->save();
    NodeType::create(['type' => 'page', 'name' => 'Basic page'])->save();
    ConfigurableLanguage::createFromLangcode('es')->save();
    $this->installHomepage = $this->container->get('mukurtu_migrate.install_homepage');

    // The Mukurtu 3 site has nodes 1 and 5.
    $this->sourceDatabase->schema()->createTable('node', [
      'fields' => [
        'nid' => ['type' => 'int', 'not null' => TRUE],
        'type' => ['type' => 'varchar', 'length' => 32, 'not null' => TRUE],
      ],
      'primary key' => ['nid'],
    ]);
    foreach ([1, 5] as $nid) {
      $this->sourceDatabase->insert('node')->fields(['nid' => $nid, 'type' => 'page'])->execute();
    }
  }

  /**
   * Creates the homepage as the install does, and makes it the front page.
   */
  protected function createHomepage(int $nid = 1): NodeInterface {
    $node = Node::create([
      'nid' => $nid,
      'type' => 'landing_page',
      'title' => InstallHomepage::TITLE,
      'uid' => 0,
      'status' => 1,
    ]);
    $node->save();
    $this->config('system.site')->set('page.front', '/node/' . $nid)->save();
    return $node;
  }

  /**
   * The front page is the homepage only if it is a landing page node.
   */
  public function testLoad(): void {
    $this->assertNull($this->installHomepage->load());

    $homepage = $this->createHomepage();
    $this->assertSame($homepage->id(), $this->installHomepage->load()->id());

    $this->config('system.site')->set('page.front', '/browse')->save();
    $this->assertNull($this->installHomepage->load());

    $page = Node::create(['type' => 'page', 'title' => 'About', 'uid' => 0]);
    $page->save();
    $this->config('system.site')->set('page.front', '/node/' . $page->id())->save();
    $this->assertNull($this->installHomepage->load());
  }

  /**
   * Only a homepage nobody has changed counts as unedited.
   */
  public function testIsUnedited(): void {
    $homepage = $this->createHomepage();
    $this->assertTrue($this->installHomepage->isUnedited($homepage));

    // A new revision, as every edit of a landing page makes.
    $homepage->setNewRevision();
    $homepage->save();
    $this->assertFalse($this->installHomepage->isUnedited($homepage));

    // A changed title, even saved without a new revision.
    $renamed = $this->createHomepage(2);
    $renamed->setTitle('Welcome')->save();
    $this->assertFalse($this->installHomepage->isUnedited($renamed));

    // A translation.
    $translated = $this->createHomepage(3);
    $translated->addTranslation('es', ['title' => 'Inicio'])->save();
    $this->assertFalse($this->installHomepage->isUnedited(Node::load(3)));
  }

  /**
   * Only the unedited homepage on its own doesn't count as site content.
   */
  public function testIsOnlyUneditedHomepage(): void {
    $homepage = $this->createHomepage();
    $this->assertTrue($this->installHomepage->isOnlyUneditedHomepage([$homepage->id() => $homepage->id()]));
    $this->assertFalse($this->installHomepage->isOnlyUneditedHomepage([]));

    $page = Node::create(['type' => 'page', 'title' => 'About', 'uid' => 0]);
    $page->save();
    $both = [$homepage->id() => $homepage->id(), $page->id() => $page->id()];
    $this->assertFalse($this->installHomepage->isOnlyUneditedHomepage($both));
    $this->assertFalse($this->installHomepage->isOnlyUneditedHomepage([$page->id() => $page->id()]));

    $homepage->setNewRevision();
    $homepage->save();
    $this->assertFalse($this->installHomepage->isOnlyUneditedHomepage([$homepage->id() => $homepage->id()]));
  }

  /**
   * An unedited homepage in the way is removed, and the front page reset.
   */
  public function testUneditedCollidingHomepageIsRemoved(): void {
    $this->createHomepage(1);
    $this->assertNull($this->installHomepage->checkSource($this->sourceDatabase));

    $notice = $this->installHomepage->clearForSource($this->sourceDatabase);
    $this->assertSame('Removed the default homepage (node 1) so Mukurtu 3 content with the same ID can keep it.', (string) $notice);
    $this->assertNull(Node::load(1));
    $this->assertSame('/node', $this->config('system.site')->get('page.front'));
  }

  /**
   * An edited homepage in the way stops the migration and is kept.
   */
  public function testEditedCollidingHomepageIsKept(): void {
    $homepage = $this->createHomepage(5);
    $homepage->setNewRevision();
    $homepage->save();

    $error = $this->installHomepage->checkSource($this->sourceDatabase);
    $this->assertSame("This site's homepage (node 5) has been changed since install, and Mukurtu 3 content with the same ID would replace it. Delete the homepage, run the migration, then set up the homepage again.", (string) $error);
    $this->assertNull($this->installHomepage->clearForSource($this->sourceDatabase));
    $this->assertNotNull(Node::load(5));
    $this->assertSame('/node/5', $this->config('system.site')->get('page.front'));
  }

  /**
   * A homepage no Mukurtu 3 node would overwrite is left alone.
   */
  public function testHomepageWithoutCollisionIsKept(): void {
    $this->createHomepage(2);
    $this->assertNull($this->installHomepage->checkSource($this->sourceDatabase));
    $this->assertNull($this->installHomepage->clearForSource($this->sourceDatabase));
    $this->assertNotNull(Node::load(2));
    $this->assertSame('/node/2', $this->config('system.site')->get('page.front'));

    // An edited one too.
    $homepage = Node::load(2);
    $homepage->setNewRevision();
    $homepage->save();
    $this->assertNull($this->installHomepage->checkSource($this->sourceDatabase));
  }

}
