<?php

declare(strict_types=1);

namespace Drupal\Tests\mukurtu_workflows\Kernel;

use Drupal\Tests\content_moderation\Traits\ContentModerationTestTrait;
use Drupal\Tests\mukurtu_protocol\Kernel\ProtocolAwareEntityTestBase;
use Drupal\node\Entity\Node;
use Drupal\node\NodeInterface;
use Drupal\user\Entity\Role;
use PHPUnit\Framework\Attributes\Group;

/**
 * Tests the cacheability the review panel adds to the node render.
 *
 * Whether the panel shows, and which buttons it offers, depends on the
 * viewer's protocol roles and on transition grants held by OG roles. The
 * render must vary by OG role and be invalidated when OG roles change, and
 * it must say so even when no panel is shown. Otherwise a render cached
 * before a user became a steward, or before a grant was added, keeps
 * hiding the panel until caches are cleared.
 */
#[Group('mukurtu_workflows')]
class ReviewPanelCacheabilityTest extends ProtocolAwareEntityTestBase {

  use ContentModerationTestTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'mukurtu_workflows',
  ];

  /**
   * A draft node owned by the default current user.
   */
  protected NodeInterface $node;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();

    $this->installEntitySchema('content_moderation_state');
    $this->installSchema('mukurtu_workflows', ['mukurtu_review_note']);

    $workflow = $this->createEditorialWorkflow();
    $this->addEntityTypeAndBundleToWorkflow($workflow, 'node', 'protocol_aware_content');

    $this->node = Node::create([
      'type' => 'protocol_aware_content',
      'title' => $this->randomString(),
      'uid' => $this->currentUser->id(),
      'moderation_state' => 'draft',
    ]);
    $this->node->save();
  }

  /**
   * Runs the panel preprocess for the full view of the test node.
   */
  protected function preprocessPanel(): array {
    $variables = [
      'view_mode' => 'full',
      'node' => Node::load($this->node->id()),
      'title_prefix' => [],
    ];
    mukurtu_workflows_preprocess_node($variables);
    $this->assertArrayHasKey('review_panel', $variables['title_prefix']);
    return $variables['title_prefix']['review_panel'];
  }

  /**
   * Asserts the panel element varies by OG role and clears on role changes.
   */
  protected function assertPanelCacheability(array $element): void {
    $contexts = $element['#cache']['contexts'] ?? [];
    $tags = $element['#cache']['tags'] ?? [];
    $this->assertContains('og_role', $contexts);
    $this->assertContains('user', $contexts);
    $this->assertContains('user.permissions', $contexts);
    $this->assertContains('config:og_role_list', $tags);
    $this->assertContains('node:' . $this->node->id(), $tags);
    $this->assertContains('config:workflows.workflow.editorial', $tags);
  }

  /**
   * A viewer with no edit access gets no panel, but the cacheability.
   */
  public function testNoPanelStillCarriesCacheability(): void {
    $this->setCurrentUser($this->createUser());

    $element = $this->preprocessPanel();

    $this->assertArrayNotHasKey('#theme', $element);
    $this->assertPanelCacheability($element);
  }

  /**
   * A viewer who gets the panel gets the same cacheability.
   */
  public function testPanelCarriesCacheability(): void {
    $role = Role::create(['id' => 'reviewer', 'label' => 'Reviewer']);
    $role->grantPermission('bypass node access');
    $role->grantPermission('use editorial transition create_new_draft');
    $role->grantPermission('use editorial transition publish');
    $role->save();
    $reviewer = $this->createUser();
    $reviewer->addRole('reviewer');
    $reviewer->save();
    $this->setCurrentUser($reviewer);

    $element = $this->preprocessPanel();

    $this->assertSame('mukurtu_review_panel', $element['#theme']);
    $this->assertPanelCacheability($element);
  }

}
