<?php

declare(strict_types=1);

namespace Drupal\Tests\mukurtu_core\Kernel;

use Drupal\Core\Cache\CacheableMetadata;
use Drupal\Core\Session\AccountInterface;
use Drupal\KernelTests\KernelTestBase;
use Drupal\layout_builder\Entity\LayoutBuilderEntityViewDisplay;
use Drupal\mukurtu_core\Controller\FrontPageLayoutController;
use Drupal\node\Entity\Node;
use Drupal\node\Entity\NodeType;
use Drupal\node\NodeInterface;
use Drupal\path_alias\Entity\PathAlias;
use Drupal\Tests\user\Traits\UserCreationTrait;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Component\HttpFoundation\Request;

/**
 * Tests that the Landing Page links follow system.site:page.front.
 *
 * The dashboard link and the setup checklist task used to point at node 1, or
 * at whatever page.front was when menu links were last rebuilt. Migrated sites
 * rarely have their landing page at node 1.
 */
#[Group('mukurtu_core')]
class FrontPageLayoutRedirectTest extends KernelTestBase {

  use UserCreationTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'block_content',
    'dashboards',
    'field',
    'file',
    'geofield',
    'image',
    'layout_builder',
    'layout_discovery',
    'leaflet',
    'media',
    'mukurtu_core',
    'mukurtu_protocol',
    'node',
    'og',
    'options',
    'path_alias',
    'system',
    'taxonomy',
    'text',
    'user',
    'views',
  ];

  /**
   * A landing page node that is not node 1.
   */
  protected NodeInterface $landingPage;

  /**
   * A node whose bundle has no layout overrides.
   */
  protected NodeInterface $plainNode;

  /**
   * An account that can edit layouts and site settings.
   */
  protected AccountInterface $editor;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installEntitySchema('user');
    $this->installEntitySchema('node');
    $this->installEntitySchema('path_alias');
    $this->installEntitySchema('block_content');
    $this->installSchema('system', ['sequences']);
    $this->installSchema('node', ['node_access']);
    $this->installConfig(['system', 'node']);

    // The first user created is uid 1, which bypasses access checks.
    $this->createUser();

    NodeType::create(['type' => 'landing_page', 'name' => 'Landing Page'])->save();
    NodeType::create(['type' => 'plain', 'name' => 'Plain'])->save();
    LayoutBuilderEntityViewDisplay::create([
      'targetEntityType' => 'node',
      'bundle' => 'landing_page',
      'mode' => 'default',
      'status' => TRUE,
    ])
      ->enableLayoutBuilder()
      ->setOverridable()
      ->save();

    // Use up node 1 so the landing page proves the link does not assume it.
    $this->plainNode = Node::create(['type' => 'plain', 'title' => 'Plain', 'status' => TRUE]);
    $this->plainNode->save();
    $this->landingPage = Node::create(['type' => 'landing_page', 'title' => 'Home', 'status' => TRUE]);
    $this->landingPage->save();
    $this->assertNotEquals(1, $this->landingPage->id());

    $this->editor = $this->createUser([
      'access content',
      'administer site configuration',
      'bypass node access',
      'configure any layout',
    ]);
    $this->setCurrentUser($this->editor);
  }

  /**
   * Sets system.site:page.front.
   */
  protected function setFrontPage(string $path): void {
    $this->config('system.site')->set('page.front', $path)->save();
  }

  /**
   * Returns the route name the Landing Page link resolves to.
   */
  protected function resolvedRoute(?AccountInterface $account = NULL): string {
    $controller = FrontPageLayoutController::create($this->container);
    return $controller->resolveTarget($account ?? $this->editor, new CacheableMetadata())->getRouteName();
  }

  /**
   * A /node/{id} front page resolves to that node's layout page.
   */
  public function testNodePathResolvesToItsLayout(): void {
    $this->setFrontPage('/node/' . $this->landingPage->id());

    $controller = FrontPageLayoutController::create($this->container);
    $url = $controller->resolveTarget($this->editor, new CacheableMetadata());

    $this->assertSame('layout_builder.overrides.node.view', $url->getRouteName());
    $this->assertSame('/node/' . $this->landingPage->id() . '/layout', $url->toString());
  }

  /**
   * An aliased front page resolves to the aliased node's layout page.
   */
  public function testAliasResolvesToNodeLayout(): void {
    PathAlias::create([
      'path' => '/node/' . $this->landingPage->id(),
      'alias' => '/home',
    ])->save();
    $this->setFrontPage('/home');

    $controller = FrontPageLayoutController::create($this->container);
    $url = $controller->resolveTarget($this->editor, new CacheableMetadata());

    $this->assertSame('layout_builder.overrides.node.view', $url->getRouteName());
    $this->assertSame($this->landingPage->id(), $url->getRouteParameters()['node']);
  }

  /**
   * Front pages without an editable layout fall back to site settings.
   */
  public function testFrontPagesWithoutLayoutFallBack(): void {
    // The Drupal default, which migration sets when it skips the landing page.
    $this->setFrontPage('/node');
    $this->assertSame('system.site_information_settings', $this->resolvedRoute());

    // A node whose bundle has no layout overrides.
    $this->setFrontPage('/node/' . $this->plainNode->id());
    $this->assertSame('system.site_information_settings', $this->resolvedRoute());

    // A deleted node.
    $this->setFrontPage('/node/999');
    $this->assertSame('system.site_information_settings', $this->resolvedRoute());
  }

  /**
   * A user who cannot edit the layout is sent to site settings instead.
   */
  public function testNoLayoutAccessFallsBack(): void {
    $this->setFrontPage('/node/' . $this->landingPage->id());
    $settings_only = $this->createUser(['access content', 'administer site configuration']);

    $this->assertSame('system.site_information_settings', $this->resolvedRoute($settings_only));
  }

  /**
   * The redirect follows page.front changes without a menu rebuild.
   */
  public function testRedirectFollowsFrontPageChanges(): void {
    $this->setFrontPage('/node/' . $this->landingPage->id());
    $response = $this->container->get('http_kernel')->handle(Request::create('/dashboard/landing-page'));
    $this->assertSame(302, $response->getStatusCode());
    $this->assertStringEndsWith('/node/' . $this->landingPage->id() . '/layout', $response->headers->get('Location'));

    $this->setFrontPage('/node');
    $response = $this->container->get('http_kernel')->handle(Request::create('/dashboard/landing-page'));
    $this->assertSame(302, $response->getStatusCode());
    $this->assertStringEndsWith('/admin/config/system/site-information', $response->headers->get('Location'));
  }

  /**
   * Users who can reach neither target are denied.
   */
  public function testUserWithoutAccessIsDenied(): void {
    $this->setFrontPage('/node/' . $this->landingPage->id());
    $this->setCurrentUser($this->createUser(['access content']));

    $response = $this->container->get('http_kernel')->handle(Request::create('/dashboard/landing-page'));

    $this->assertSame(403, $response->getStatusCode());
  }

}
