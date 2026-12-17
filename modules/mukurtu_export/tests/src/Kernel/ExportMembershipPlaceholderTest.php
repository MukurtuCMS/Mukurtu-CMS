<?php

declare(strict_types=1);

namespace Drupal\Tests\mukurtu_export\Kernel;

use Drupal\mukurtu_export\Entity\ExportList;
use Drupal\mukurtu_export\ExportMembershipLazyBuilder;
use Drupal\node\Entity\Node;
use Drupal\node\NodeInterface;
use Drupal\Tests\mukurtu_protocol\Kernel\ProtocolAwareEntityTestBase;
use PHPUnit\Framework\Attributes\Group;

/**
 * Tests that "In N export lists" renders as a placeholder (#2911).
 *
 * Which lists hold an item depends on the viewer. Built inside the item,
 * that made every item page vary per user for people with export access,
 * so the dynamic page cache stored none of them.
 *
 * @see \Drupal\mukurtu_export\ExportMembershipLazyBuilder
 */
#[Group('mukurtu_export')]
class ExportMembershipPlaceholderTest extends ProtocolAwareEntityTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'mukurtu_export',
    'mukurtu_multipage_items',
  ];

  /**
   * The item the lists hold.
   */
  protected NodeInterface $node;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installEntitySchema('export_list');

    $exporter = $this->createUser(['access mukurtu export']);
    $this->setCurrentUser($exporter);
    $this->currentUser = $exporter;

    $this->node = Node::create([
      'type' => 'protocol_aware_content',
      'title' => 'Item',
      'uid' => $exporter->id(),
    ]);
    $this->node->save();
  }

  /**
   * Creates a list holding the node.
   */
  private function createList(string $label, int $uid, bool $siteWide = FALSE): ExportList {
    $list = ExportList::create(['label' => $label, 'uid' => $uid, 'site_wide' => $siteWide]);
    $list->setItems(['node' => [$this->node->id() => $this->node->id()]]);
    $list->save();
    return $list;
  }

  /**
   * The item's full view gets a placeholder and doesn't vary by user.
   */
  public function testEntityViewAddsPlaceholder(): void {
    $build = [];
    mukurtu_export_entity_view($build, $this->node, NULL, 'full');

    $this->assertSame(
      [ExportMembershipLazyBuilder::class . '::buildEntityMembership', ['node', (string) $this->node->id()]],
      $build['export_list_membership']['#lazy_builder'],
    );
    $this->assertTrue($build['export_list_membership']['#create_placeholder']);
    $this->assertNotContains('user', $build['#cache']['contexts'] ?? []);
  }

  /**
   * The builder counts the viewer's own and site-wide lists, not others'.
   */
  public function testEntityMembershipCountsTheViewersLists(): void {
    $own = $this->createList('Mine', (int) $this->currentUser->id());
    $siteWide = $this->createList('Everyone', (int) $this->createUser()->id(), TRUE);
    $others = $this->createList('Theirs', (int) $this->createUser()->id());

    $build = ExportMembershipLazyBuilder::buildEntityMembership('node', (string) $this->node->id());

    $this->assertSame('In 2 export lists', (string) $build['summary']['#value']);
    $this->assertContains('user', $build['#cache']['contexts']);
    $this->assertContains('export_list_list', $build['#cache']['tags']);
    foreach ([$own, $siteWide] as $list) {
      $this->assertContains("export_list:{$list->id()}", $build['#cache']['tags']);
    }
    $this->assertNotContains("export_list:{$others->id()}", $build['#cache']['tags']);

    // The callback is trusted, so the renderer runs it.
    $element = ExportMembershipLazyBuilder::placeholder('buildEntityMembership', ['node', (string) $this->node->id()]);
    unset($element['#create_placeholder']);
    $html = (string) $this->container->get('renderer')->renderInIsolation($element);
    $this->assertStringContainsString('In 2 export lists', $html);
    $this->assertStringContainsString('Mine', $html);
    $this->assertStringNotContainsString('Theirs', $html);
  }

  /**
   * The tabs dropdown shows the count and attaches its script.
   */
  public function testTasksMembership(): void {
    $this->createList('Mine', (int) $this->currentUser->id());

    $build = ExportMembershipLazyBuilder::buildTasksMembership((string) $this->node->id());

    $this->assertSame('In 1 list', (string) $build['summary']['#value']);
    $this->assertContains('mukurtu_export/export_list_dropdown', $build['#attached']['library']);
    $this->assertContains('user', $build['#cache']['contexts']);
  }

  /**
   * With no list holding the item, nothing shows, but a new list shows it.
   */
  public function testNoMembershipIsEmptyButInvalidated(): void {
    $build = ExportMembershipLazyBuilder::buildEntityMembership('node', (string) $this->node->id());

    $this->assertArrayNotHasKey('summary', $build);
    $this->assertContains('user', $build['#cache']['contexts']);
    $this->assertContains('export_list_list', $build['#cache']['tags']);
  }

}
